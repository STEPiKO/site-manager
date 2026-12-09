"""Контролируемый profile delta и compare-and-replace под общим operation lock."""
import os
import stat
import uuid

from preflight_protocol import load
from preflight_profile import PROFILE_PATH, read_profile
from preflight_observers import stamp
from provisioning_executor import Kind
from provisioning_storage import digest, encode, write_all
from provisioning_accounts import ACCOUNT_PATHS, rows, without


class Baseline:
    def __init__(self, tree_factory, accounts):
        self.tree_factory = tree_factory
        self.accounts = accounts

    def backup(self, budget):
        tree = self.tree_factory(budget)
        try:
            profile = read_profile(tree)
            if profile['version'] != 2:
                raise ValueError('admission_profile_required')
            raw = tree.read(PROFILE_PATH)
            self.verify(tree, profile)
            tree.validate()
        finally:
            tree.close()
        return {'profile': raw.hex(), 'accounts': {path: raw.hex() for path, raw in self.accounts.snapshot(budget).items()}}

    def verify(self, tree, profile):
        for path, checksum in profile['baseline']['files'].items():
            if digest(tree.read(path)) != checksum:
                raise ValueError('baseline_file_drift')
        for path, expected in profile['baseline']['directories'].items():
            if tree.entries(path) != expected:
                raise ValueError('baseline_directory_drift')
        for path, expected in profile['baseline']['links'].items():
            parent, name = tree.parent(path)
            info = os.stat(name, dir_fd=parent, follow_symlinks=False)
            if not stat.S_ISLNK(info.st_mode) or info.st_uid != tree.trusted_uid or info.st_nlink != 1:
                raise ValueError('baseline_link_unsafe')
            if os.readlink(name, dir_fd=parent) != expected:
                raise ValueError('baseline_link_drift')
            tree.leaves.append((parent, name, stamp(info)))

    def update(self, backup, site, actions, records, budget):
        original = bytes.fromhex(backup['profile'])
        desired = load(original, 32768)
        account_now = self.accounts.snapshot(budget)
        for path in ACCOUNT_PATHS:
            before = bytes.fromhex(backup['accounts'][path])
            expected_rows = [r['account']['rows'][path] for r in records.values()
                             if 'account' in r and path in r['account']['rows']]
            if len(expected_rows) != 1 or rows(account_now[path]).get(site.identity) != expected_rows[0] or without(account_now[path], site.identity) != before:
                raise ValueError('account_baseline_delta_unverified')
        for path in ('/etc/passwd', '/etc/group'):
            if desired['baseline']['files'].get(path) != digest(bytes.fromhex(backup['accounts'][path])):
                raise ValueError('account_baseline_incomplete')
            desired['baseline']['files'][path] = digest(account_now[path])
        for item in actions:
            if not item.target.startswith(('/etc/nginx/', '/etc/php/')):
                continue
            directory, name = item.target.rsplit('/', 1)
            listing = desired['baseline']['directories'].get(directory)
            if listing is None or name in listing:
                raise ValueError('baseline_parent_incomplete')
            listing.append(name)
            listing.sort()
            if item.kind == Kind.SYMLINK:
                desired['baseline']['links'][item.target] = item.content
            elif item.kind == Kind.FILE:
                desired['baseline']['files'][item.target] = digest(item.content.encode())
            else:
                raise ValueError('unsupported_baseline_delta')
        raw = encode(desired)
        if len(raw) > 32768 or len(desired['baseline']['files']) > 64 or len(desired['baseline']['links']) > 32:
            raise ValueError('baseline_limit')
        tree = self.tree_factory(budget)
        try:
            if tree.read(PROFILE_PATH) != original:
                raise ValueError('profile_cas_conflict')
            self.verify(tree, desired)
            tree.validate()
        finally:
            tree.close()
        self.replace(original, raw, budget)
        return digest(raw)

    def restore(self, backup, expected_after, budget):
        original = bytes.fromhex(backup['profile'])
        tree = self.tree_factory(budget)
        try:
            current = tree.read(PROFILE_PATH)
            if current != original and digest(current) != expected_after:
                raise ValueError('profile_restore_conflict')
            self.verify(tree, load(original, 32768))
            tree.validate()
        finally:
            tree.close()
        # Никогда не перезаписываем passwd/shadow backup: только доказанный inverse delta.
        if self.accounts.snapshot(budget) != {p: bytes.fromhex(v) for p, v in backup['accounts'].items()}:
            raise ValueError('account_restore_unverified')
        if current != original:
            self.replace(current, original, budget)

    def replace(self, expected, replacement, budget):
        tree = self.tree_factory(budget)
        temp = None
        try:
            if tree.read(PROFILE_PATH) != expected:
                raise ValueError('profile_cas_conflict')
            parent, name = tree.parent(PROFILE_PATH)
            original = os.stat(name, dir_fd=parent, follow_symlinks=False)
            tree.validate()
            temp = '.profile-' + uuid.uuid4().hex
            fd = os.open(temp, os.O_RDWR | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600, dir_fd=parent)
            try:
                os.fchown(fd, original.st_uid, original.st_gid)
                os.fchmod(fd, stat.S_IMODE(original.st_mode))
                write_all(fd, replacement, budget)
                os.fsync(fd)
                tree.trusted(fd, directory=False, path=PROFILE_PATH, parent_path='/etc/site-manager')
                # CAS не защищает от hostile root вне общего lock — это trust assumption.
                if stamp(original) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
                    raise ValueError('profile_cas_race')
                os.replace(temp, name, src_dir_fd=parent, dst_dir_fd=parent)
                temp = None
                os.fsync(parent)
            finally:
                os.close(fd)
        finally:
            if temp is not None:
                os.unlink(temp, dir_fd=parent)
                os.fsync(parent)
            tree.close()
