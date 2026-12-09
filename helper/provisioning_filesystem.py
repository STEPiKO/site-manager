"""Реальные descriptor-based mutations фиксированного resource plan, без CLI endpoint."""
import errno
import hashlib
import os
import stat
import struct
from contextlib import contextmanager
from dataclasses import replace

from preflight_observers import stamp
from provisioning_executor import Kind, MutationRejected
from provisioning_storage import write_all


def inode(info):
    return [info.st_dev, info.st_ino, stat.S_IFMT(info.st_mode)]


def acl_bytes(rows, identities):
    encoded = []
    for row in rows:
        kind, name, permissions = row.split(':')
        tag = {('u', False): 1, ('u', True): 2, ('g', False): 4, ('g', True): 8,
               ('m', False): 16, ('o', False): 32}[(kind, bool(name))]
        identity = identities(kind, name) if name else 0xffffffff
        perm = sum(bit for letter, bit in (('r', 4), ('w', 2), ('x', 1)) if letter in permissions)
        encoded.append((tag, identity, perm))
    encoded.sort()
    return struct.pack('<I', 2) + b''.join(struct.pack('<HHI', tag, perm, identity) for tag, identity, perm in encoded)


class FilesystemMutations:
    def __init__(self, tree_factory, identities, *, uid=0):
        self.tree_factory = tree_factory
        self.uid = uid
        self.identities = identities

    @contextmanager
    def parent(self, path, records, budget):
        tree = self.tree_factory(budget)
        try:
            parts = tree.parts(path)
            fd = tree.root
            current = ''
            for name in parts[:-1]:
                current += '/' + name
                record = records.get(current)
                if record is None:
                    fd = tree.opened(fd, name, directory=True)
                else:
                    opened = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=fd)
                    try:
                        if self.signature(opened, Kind.DIRECTORY, budget) != record['signature']:
                            raise ValueError('owned_parent_changed')
                        tree.mounts.check(opened, current, tree.paths[fd])
                        if stamp(os.fstat(opened)) != stamp(os.stat(name, dir_fd=fd, follow_symlinks=False)):
                            raise ValueError('parent_race')
                        tree.paths[opened] = current
                        tree.nodes.append((opened, fd, name, stamp(os.fstat(opened))))
                        fd = opened
                    except BaseException:
                        tree.mounts.observed.pop(opened, None)
                        os.close(opened)
                        raise
            tree.validate()
            # Не создавать ресурс на неподтверждённой mount boundary.
            if tree.mounts.covering(path).id != tree.mounts.covering(tree.paths[fd]).id:
                raise ValueError('mount_transition')
            yield tree, fd, parts[-1]
            # Parent mtime/nlink меняются нашей mutation, но bindings/owner/mode — нет.
            tree.mounts.validate()
            for node, parent, name, saved in tree.nodes:
                budget.tick()
                now = os.fstat(node)
                if (now.st_dev, now.st_ino, now.st_mode, now.st_uid, now.st_gid) != tuple(saved[:5]):
                    raise ValueError('parent_changed')
                if parent is not None and stamp(now) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
                    raise ValueError('parent_rebound')
        finally:
            tree.close()

    def check_mount(self, tree, fd, path, parent):
        try:
            tree.mounts.check(fd, path, tree.paths[parent])
        finally:
            tree.mounts.observed.pop(fd, None)

    def signature(self, fd, kind, budget):
        before = os.fstat(fd)
        if not (stat.S_ISDIR(before.st_mode) if kind == Kind.DIRECTORY else stat.S_ISREG(before.st_mode)):
            raise ValueError('unexpected_type')
        if kind != Kind.DIRECTORY and before.st_nlink != 1:
            raise ValueError('hardlink')
        attrs = {}
        for name in os.listxattr(fd):
            if name not in ('system.posix_acl_access', 'system.posix_acl_default'):
                raise ValueError('unsupported_xattr')
            raw = os.getxattr(fd, name)
            budget.tick(size=len(raw))
            attrs[name] = raw.hex()
        checksum = None
        if kind == Kind.FILE:
            checksum = hashlib.sha256()
            os.lseek(fd, 0, os.SEEK_SET)
            while True:
                budget.tick()
                chunk = os.read(fd, 65536)
                budget.tick(size=len(chunk))
                if not chunk:
                    break
                checksum.update(chunk)
            checksum = checksum.hexdigest()
        if stamp(before) != stamp(os.fstat(fd)):
            raise ValueError('resource_race')
        return {'inode': inode(before), 'uid': before.st_uid, 'gid': before.st_gid,
                'mode': stat.S_IMODE(before.st_mode), 'xattrs': attrs, 'digest': checksum}

    def link_signature(self, parent, name):
        before = os.stat(name, dir_fd=parent, follow_symlinks=False)
        if not stat.S_ISLNK(before.st_mode) or before.st_uid != self.uid or before.st_nlink != 1:
            raise ValueError('unsafe_link')
        target = os.readlink(name, dir_fd=parent)
        if stamp(before) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
            raise ValueError('link_race')
        return {'inode': inode(before), 'uid': before.st_uid, 'gid': before.st_gid,
                'mode': stat.S_IMODE(before.st_mode), 'target': target}

    def create(self, resource, records, budget):
        with self.parent(resource.target, records, budget) as (tree, parent, name):
            try:
                os.stat(name, dir_fd=parent, follow_symlinks=False)
            except FileNotFoundError:
                pass
            else:
                raise MutationRejected('resource_exists')
            if resource.kind == Kind.SYMLINK:
                os.symlink(resource.content, name, dir_fd=parent)
                os.fsync(parent)
                return self.link_signature(parent, name)
            if resource.kind == Kind.DIRECTORY:
                os.mkdir(name, 0o700, dir_fd=parent)
                fd = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=parent)
            elif resource.kind == Kind.FILE:
                fd = os.open(name, os.O_RDWR | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600, dir_fd=parent)
            else:
                raise ValueError('unsupported_resource')
            try:
                # Не наследуем ACL/default ACL административного parent.
                for attr in ('system.posix_acl_access', 'system.posix_acl_default'):
                    try:
                        os.removexattr(fd, attr)
                    except OSError as error:
                        if error.errno != errno.ENODATA:
                            raise
                os.fchmod(fd, 0o700 if resource.kind == Kind.DIRECTORY else 0o600)
                if resource.kind == Kind.FILE:
                    write_all(fd, resource.content.encode(), budget)
                os.fsync(fd)
                os.fsync(parent)
                if stamp(os.fstat(fd)) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
                    raise ValueError('created_resource_rebound')
                self.check_mount(tree, fd, resource.target, parent)
                return self.signature(fd, resource.kind, budget)
            finally:
                os.close(fd)

    def finish_metadata(self, resource, record, records, budget):
        if resource.kind == Kind.SYMLINK:
            return record['signature']
        with self.parent(resource.target, records, budget) as (tree, parent, name):
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC |
                         (os.O_DIRECTORY if resource.kind == Kind.DIRECTORY else 0), dir_fd=parent)
            try:
                self.check_mount(tree, fd, resource.target, parent)
                if self.signature(fd, resource.kind, budget) != record['signature']:
                    raise ValueError('metadata_drift')
                os.fchown(fd, self.identities('u', resource.owner), self.identities('g', resource.group))
                for attr in ('system.posix_acl_access', 'system.posix_acl_default'):
                    try:
                        os.removexattr(fd, attr)
                    except OSError as error:
                        if error.errno != errno.ENODATA:
                            raise
                os.fchmod(fd, resource.mode)
                if resource.access_acl:
                    os.setxattr(fd, 'system.posix_acl_access', acl_bytes(resource.access_acl, self.identities))
                if resource.default_acl:
                    os.setxattr(fd, 'system.posix_acl_default', acl_bytes(resource.default_acl, self.identities))
                os.fsync(fd)
                signature = self.signature(fd, resource.kind, budget)
                if stamp(os.fstat(fd)) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
                    raise ValueError('metadata_rebound')
                if signature['mode'] != resource.mode:
                    raise ValueError('metadata_mode_mismatch')
                return signature
            finally:
                os.close(fd)

    def freeze(self, resource, record, records, budget):
        frozen = replace(resource, owner='root', group='root', mode=0o700, access_acl=(), default_acl=())
        return self.finish_metadata(frozen, record, records, budget)

    def verify(self, resource, record, records, budget):
        with self.parent(resource.target, records, budget) as (tree, parent, name):
            if resource.kind == Kind.SYMLINK:
                actual = self.link_signature(parent, name)
            else:
                fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC |
                             (os.O_DIRECTORY if resource.kind == Kind.DIRECTORY else 0), dir_fd=parent)
                try:
                    self.check_mount(tree, fd, resource.target, parent)
                    actual = self.signature(fd, resource.kind, budget)
                finally:
                    os.close(fd)
            if actual != record['signature']:
                raise ValueError('owned_resource_changed')

    def remove(self, resource, record, records, budget):
        with self.parent(resource.target, records, budget) as (tree, parent, name):
            if resource.kind == Kind.SYMLINK:
                actual = self.link_signature(parent, name)
                if actual != record['signature']:
                    raise ValueError('owned_link_changed')
                os.unlink(name, dir_fd=parent)
            else:
                fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC |
                             (os.O_DIRECTORY if resource.kind == Kind.DIRECTORY else 0), dir_fd=parent)
                try:
                    self.check_mount(tree, fd, resource.target, parent)
                    if self.signature(fd, resource.kind, budget) != record['signature']:
                        raise ValueError('owned_resource_changed')
                    if stamp(os.fstat(fd)) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
                        raise ValueError('delete_race')
                    if resource.kind == Kind.DIRECTORY:
                        os.rmdir(name, dir_fd=parent)  # Только пустой каталог, без recursive delete.
                    else:
                        os.unlink(name, dir_fd=parent)
                finally:
                    os.close(fd)
            os.fsync(parent)
