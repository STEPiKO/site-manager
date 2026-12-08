"""Строгая mount policy debian13-managed-v1. Только kernel proc metadata, без subprocess."""
import os
import posixpath
import re
from dataclasses import dataclass


class Uncertain(Exception):
    """Фиксированный reason code без внешних данных."""


@dataclass(frozen=True)
class Mount:
    id: int
    parent: int
    device: tuple[int, int]
    root: str
    point: str
    filesystem: str
    options: frozenset[str]


def unescape(value):
    if re.search(r'\\(?!040|011|012|134)', value):
        raise Uncertain('mountinfo_malformed')
    result = re.sub(r'\\(040|011|012|134)', lambda match: chr(int(match[1], 8)), value)
    if any(ord(char) < 32 or ord(char) == 127 for char in result):
        raise Uncertain('mountinfo_malformed')
    return result


def mount_path(value):
    value = unescape(value)
    if not value.startswith('/') or posixpath.normpath(value) != value or value.startswith('//'):
        raise Uncertain('mountinfo_malformed')
    return value


def parse_mountinfo(raw, budget):
    if type(raw) is not bytes or len(raw) > 262144:
        raise Uncertain('mountinfo_limit')
    result = {}
    for line in raw.split(b'\n'):
        if not line:
            continue
        budget.tick(entries=1)
        if len(line) > 8192:
            raise Uncertain('mountinfo_limit')
        try:
            words = line.decode('utf-8', errors='strict').split(' ')
            separator = words.index('-')
            if separator < 6 or len(words) != separator + 4 or any(not word for word in words):
                raise ValueError()
            if not all(re.fullmatch(r'[1-9][0-9]{0,9}', word) for word in words[:2]):
                raise ValueError()
            identity, parent = map(int, words[:2])
            device = words[2].split(':')
            if len(device) != 2 or not all(re.fullmatch(r'0|[1-9][0-9]{0,9}', word) for word in device):
                raise ValueError()
            if identity == parent or identity in result:
                raise ValueError()
            for optional in words[6:separator]:
                if optional != 'unbindable' and not re.fullmatch(r'(shared|master|propagate_from):[1-9][0-9]{0,9}', optional):
                    raise ValueError()
            filesystem = words[separator + 1]
            if not re.fullmatch(r'[a-zA-Z0-9_.-]+', filesystem):
                raise ValueError()
            unescape(words[separator + 2])
            options = words[5].split(',') + words[separator + 3].split(',')
            if any(not word or '\\' in word or any(ord(c) < 33 or ord(c) == 127 for c in word) for word in options):
                raise ValueError()
            if not ({'ro', 'rw'} & set(options)):
                raise ValueError()
            result[identity] = Mount(identity, parent, tuple(map(int, device)), mount_path(words[3]),
                                     mount_path(words[4]), filesystem, frozenset(options))
        except (ValueError, UnicodeError, IndexError) as error:
            raise Uncertain('mountinfo_malformed') from error
    if not result:
        raise Uncertain('mountinfo_malformed')
    return result


class MountPolicy:
    # Разрешены целые ext4 filesystems лишь на этих административных границах.
    PERSISTENT = frozenset(('/',))

    def __init__(self, budget, *, mountinfo=None, descriptor_id=None, device=None):
        self.budget = budget
        self.read_mountinfo = mountinfo or (lambda: self.read_proc('/proc/self/mountinfo', 262144))
        self.descriptor_id = descriptor_id or self.read_descriptor_id
        self.device = device or (lambda fd: (os.major(os.fstat(fd).st_dev), os.minor(os.fstat(fd).st_dev)))
        self.initial = self.read_mountinfo()
        self.mounts = parse_mountinfo(self.initial, budget)
        self.observed = {}

    def read_proc(self, path, limit):
        self.budget.tick()
        fd = os.open(path, os.O_RDONLY | os.O_CLOEXEC | os.O_NOFOLLOW | os.O_NONBLOCK)
        try:
            chunks = []
            size = 0
            while True:
                self.budget.tick()
                chunk = os.read(fd, min(4096, limit + 1 - size))
                size += len(chunk)
                self.budget.tick(size=len(chunk))
                if size > limit:
                    raise Uncertain('mountinfo_limit')
                if not chunk:
                    break
                chunks.append(chunk)
            return b''.join(chunks)
        finally:
            os.close(fd)

    def read_descriptor_id(self, fd):
        raw = self.read_proc('/proc/self/fdinfo/' + str(fd), 4096)
        values = [line for line in raw.split(b'\n') if line.startswith(b'mnt_id:')]
        if len(values) != 1 or not re.fullmatch(rb'mnt_id:[ \t]+[1-9][0-9]{0,9}', values[0]):
            raise Uncertain('mount_identity_unavailable')
        return int(values[0].split(b':')[1])

    def covering(self, path):
        matches = [mount for mount in self.mounts.values()
                   if path == mount.point or path.startswith(mount.point.rstrip('/') + '/')]
        if not matches:
            raise Uncertain('mount_unconfirmed')
        longest = max(len(mount.point) for mount in matches)
        candidates = [mount for mount in matches if len(mount.point) == longest]
        if len(candidates) != 1:
            raise Uncertain('mount_ambiguous')
        return candidates[0]

    def check(self, fd, path, parent_path=None):
        self.budget.tick()
        identity = self.descriptor_id(fd)
        mount = self.mounts.get(identity)
        if mount is None or mount != self.covering(path) or self.device(fd) != mount.device:
            raise Uncertain('mount_unconfirmed')
        if mount.root != '/' or sum(item.device == mount.device for item in self.mounts.values()) != 1:
            raise Uncertain('mount_bind_or_ambiguous')
        if 'noacl' in mount.options or 'bind' in mount.options or 'rbind' in mount.options:
            raise Uncertain('mount_options_unsupported')
        if mount.filesystem == 'ext4':
            if mount.point not in self.PERSISTENT or mount.device[0] == 0:
                raise Uncertain('mount_transition_unsupported')
        elif mount.filesystem == 'tmpfs':
            if mount.point != '/run' or not (path == '/run' or path.startswith('/run/')) or mount.device[0] != 0:
                raise Uncertain('mount_transition_unsupported')
        else:
            raise Uncertain('filesystem_unsupported')
        if parent_path is not None:
            parent = self.covering(parent_path)
            if parent.id != mount.id and (path != mount.point or mount.parent != parent.id):
                raise Uncertain('mount_transition_unsupported')
        elif path != '/' or mount.point != '/':
            raise Uncertain('mount_unconfirmed')
        self.observed[fd] = (identity, path, parent_path)

    def validate(self):
        self.budget.tick()
        if self.read_mountinfo() != self.initial:
            raise Uncertain('mount_snapshot_changed')
        for fd, (identity, path, parent) in list(self.observed.items()):
            if self.descriptor_id(fd) != identity:
                raise Uncertain('mount_snapshot_changed')
            self.check(fd, path, parent)
