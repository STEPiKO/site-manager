"""Read-only offline observers. Не импортируются рабочим privileged helper."""
import errno
import hashlib
import json
import io
import os
import re
import stat
import struct
import time
from dataclasses import dataclass
from enum import Enum

from preflight_protocol import POLICY, Parameters, decode_response
from preflight_mounts import MountPolicy, Uncertain


class State(str, Enum):
    CLEAR = 'clear'
    CONFLICT = 'conflict'
    UNKNOWN = 'unknown'


@dataclass(frozen=True)
class Evidence:
    source: str
    resource: str
    result: str

    def as_dict(self):
        return {'source': self.source, 'resource': self.resource, 'result': self.result}


@dataclass(frozen=True)
class Observation:
    id: str
    state: State
    reason_code: str
    evidence: tuple[Evidence, ...] = ()

    def category(self):
        if self.state != State.CONFLICT and (re.fullmatch(r'(?:nginx|fpm\.8\.[45])\.loaded_state|fpm\.8\.[45]\.ram', self.id)
                or (self.id in ('fpm.8.4.declared_graph', 'fpm.8.5.declared_graph') and self.reason_code == 'administratively_out_of_scope')):
            return 'diagnostic'
        if self.id == 'managed_profile' or self.id.startswith('prerequisite.') or self.id == 'admission.configtest_reload':
            return 'administrative'
        return 'mandatory'

    def as_dict(self):
        return {'id': self.id, 'state': self.state.value, 'reason_code': self.reason_code,
                'evidence': [item.as_dict() for item in self.evidence]}


@dataclass
class Budget:
    seconds: float = 5.0
    max_depth: int = 16
    max_entries: int = 4096
    max_bytes: int = 1048576
    max_fds: int = 256
    clock: object = time.monotonic

    def __post_init__(self):
        self.until = self.clock() + self.seconds
        self.entries = 0
        self.bytes = 0

    def tick(self, *, entries=0, size=0):
        if self.clock() >= self.until:
            raise Uncertain('deadline_exceeded')
        self.entries += entries
        self.bytes += size
        if self.entries > self.max_entries or self.bytes > self.max_bytes:
            raise Uncertain('resource_limit')


def stamp(info):
    return (info.st_dev, info.st_ino, info.st_mode, info.st_uid, info.st_gid,
            info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns)


def check_acl(raw, mode=None):
    """Linux POSIX ACL xattr v2; неизвестные форматы fail closed."""
    if len(raw) < 28 or len(raw) > 1028 or (len(raw) - 4) % 8 or struct.unpack_from('<I', raw)[0] != 2:
        raise Uncertain('acl_unsupported')
    rows = list(struct.iter_unpack('<HHI', raw[4:]))
    tags = [row[0] for row in rows]
    if not re.fullmatch(r'12*48*X?Z', ''.join({1: '1', 2: '2', 4: '4', 8: '8', 16: 'X', 32: 'Z'}.get(t, '?') for t in tags)):
        raise Uncertain('acl_unsupported')
    seen = set()
    for tag, perm, identity in rows:
        if perm > 7 or (tag in (2, 8)) == (identity == 0xffffffff) or (tag, identity) in seen:
            raise Uncertain('acl_unsupported')
        seen.add((tag, identity))
    for named_tag in (2, 8):
        identities = [identity for tag, _, identity in rows if tag == named_tag]
        if identities != sorted(identities):
            raise Uncertain('acl_unsupported')
    values = {tag: perm for tag, perm, _ in rows if tag not in (2, 8)}
    if any(tag in (2, 8) for tag in tags) and 16 not in tags:
        raise Uncertain('acl_unsupported')
    mask = values.get(16, 7)
    if mode is not None and (values[1], values.get(16, values[4]), values[32]) != ((mode >> 6) & 7, (mode >> 3) & 7, mode & 7):
        raise Uncertain('acl_mode_mismatch')
    if values[32] & 2 or any(perm & mask & 2 for tag, perm, _ in rows if tag in (2, 4, 8)):
        raise Uncertain('acl_untrusted_write')


class DescriptorTree:
    """root_fd — внутренний trust anchor. trusted_uid подменяется только в non-root тестах."""
    def __init__(self, root_fd, budget=None, *, trusted_uid=0, mounts=None):
        self.budget = budget or Budget()
        self.trusted_uid = trusted_uid
        self.mounts = mounts or MountPolicy(self.budget)
        self.paths = {}
        self.nodes = []
        self.root = os.dup(root_fd)
        self.nodes.append((self.root, None, None, None))
        self.paths[self.root] = '/'
        self.absent = []
        self.leaves = []
        self.listings = []
        self.read_hashes = {}
        self.read_links = {}
        try:
            info = self.trusted(self.root, directory=True, path='/')
            self.nodes[0] = (self.root, None, None, stamp(info))
        except BaseException:
            self.close()
            raise

    def close(self):
        for fd, _, _, _ in reversed(self.nodes):
            self.mounts.observed.pop(fd, None)
            os.close(fd)
        self.nodes.clear()

    def trusted(self, fd, *, directory, path=None, parent_path=None):
        self.budget.tick()
        before = os.fstat(fd)
        valid_type = stat.S_ISDIR(before.st_mode) if directory else stat.S_ISREG(before.st_mode)
        if not valid_type or before.st_uid != self.trusted_uid or before.st_mode & 0o022:
            raise Uncertain('untrusted_metadata')
        if not directory and before.st_nlink != 1:
            raise Uncertain('untrusted_hardlink')
        self.mounts.check(fd, path or self.paths[fd], parent_path if path is not None else (os.path.dirname(self.paths[fd]) if self.paths[fd] != '/' else None))
        names = os.listxattr(fd)
        self.budget.tick(size=sum(len(os.fsencode(name)) for name in names))
        supported = {'system.posix_acl_access', 'system.posix_acl_default'}
        if any('acl' in name.lower() and name not in supported for name in names):
            raise Uncertain('acl_unsupported')
        for name in supported:
            try:
                raw = os.getxattr(fd, name)
            except OSError as error:
                if error.errno == errno.ENODATA:
                    continue
                raise Uncertain('acl_unavailable') from error
            self.budget.tick(size=len(raw))
            if name.endswith('default') and not directory:
                raise Uncertain('acl_unsupported')
            check_acl(raw, before.st_mode if name.endswith('access') else None)
        if stamp(before) != stamp(os.fstat(fd)):
            raise Uncertain('snapshot_changed')
        return before

    def parts(self, path):
        self.budget.tick()
        pieces = path.split('/')
        if not path.startswith('/') or any(p in ('', '.', '..') for p in pieces[1:]):
            raise Uncertain('invalid_internal_path')
        if len(pieces) - 1 > self.budget.max_depth:
            raise Uncertain('depth_limit')
        return pieces[1:]

    def opened(self, parent, name, *, directory):
        self.budget.tick()
        if len(self.nodes) >= self.budget.max_fds:
            raise Uncertain('resource_limit')
        before = os.stat(name, dir_fd=parent, follow_symlinks=False)
        if stat.S_ISLNK(before.st_mode):
            raise Uncertain('untrusted_symlink')
        if not (stat.S_ISDIR(before.st_mode) if directory else stat.S_ISREG(before.st_mode)):
            raise Uncertain('unexpected_type')
        flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK
        if directory:
            flags |= os.O_DIRECTORY
        fd = os.open(name, flags, dir_fd=parent)
        try:
            path = self.paths[parent].rstrip('/') + '/' + name
            info = self.trusted(fd, directory=directory, path=path, parent_path=self.paths[parent])
            if stamp(info) != stamp(before):
                raise Uncertain('snapshot_changed')
            self.nodes.append((fd, parent, name, stamp(info)))
            self.paths[fd] = path
            return fd
        except BaseException:
            self.mounts.observed.pop(fd, None)
            os.close(fd)
            raise

    def parent(self, path):
        pieces = self.parts(path)
        fd = self.root
        for name in pieces[:-1]:
            try:
                fd = self.opened(fd, name, directory=True)
            except FileNotFoundError as error:
                raise Uncertain('parent_missing') from error
        return fd, pieces[-1]

    def vacancy(self, path):
        parent, name = self.parent(path)
        self.budget.tick()
        try:
            info = os.stat(name, dir_fd=parent, follow_symlinks=False)
        except FileNotFoundError:
            if self.mounts.covering(path).id != self.mounts.covering(self.paths[parent]).id:
                raise Uncertain('mount_unconfirmed')
            self.absent.append((parent, name))
            return State.CLEAR, 'trusted_parent_absent'
        if len(self.nodes) >= self.budget.max_fds:
            raise Uncertain('resource_limit')
        # O_PATH проверяет mount identity leaf без открытия device/FIFO для I/O.
        leaf = os.open(name, os.O_PATH | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=parent)
        try:
            if stamp(os.fstat(leaf)) != stamp(info):
                raise Uncertain('snapshot_changed')
            path = self.paths[parent].rstrip('/') + '/' + name
            self.mounts.check(leaf, path, self.paths[parent])
            self.nodes.append((leaf, parent, name, stamp(info)))
            self.paths[leaf] = path
        except BaseException:
            self.mounts.observed.pop(leaf, None)
            os.close(leaf)
            raise
        self.leaves.append((parent, name, stamp(info)))
        if stat.S_ISLNK(info.st_mode):
            reason = 'existing_symlink'
        elif stat.S_ISREG(info.st_mode) and info.st_nlink != 1:
            reason = 'existing_hardlink'
        elif stat.S_ISSOCK(info.st_mode):
            reason = 'existing_socket'
        elif stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode):
            reason = 'resource_exists'
        else:
            reason = 'existing_special_object'
        # Leaf не открывается: FIFO/device/socket не должны приводить к I/O.
        return State.CONFLICT, reason

    def entries(self, directory):
        parent, name = self.parent(directory)
        fd = self.opened(parent, name, directory=True)
        names = self.directory_names(fd)
        self.listings.append((fd, names))
        return names

    def directory_names(self, fd):
        names = []
        with os.scandir(fd) as iterator:
            for entry in iterator:
                self.budget.tick(entries=1, size=len(os.fsencode(entry.name)))
                names.append(entry.name)
        return sorted(names)

    def read(self, path):
        parent, name = self.parent(path)
        fd = self.opened(parent, name, directory=False)
        chunks = []
        while True:
            self.budget.tick()
            chunk = os.read(fd, min(4096, max(1, self.budget.max_bytes - self.budget.bytes + 1)))
            self.budget.tick(size=len(chunk))
            if not chunk:
                break
            chunks.append(chunk)
        raw = b''.join(chunks)
        digest = hashlib.sha256(raw).hexdigest()
        if path in self.read_hashes and self.read_hashes[path] != digest:
            raise Uncertain('snapshot_changed')
        self.read_hashes[path] = digest
        return raw

    def validate(self):
        self.mounts.validate()
        # Повторно проверяем связь names→descriptors и неизменность metadata/ACL ctime.
        for fd, parent, name, saved in self.nodes:
            self.budget.tick()
            if stamp(os.fstat(fd)) != saved or (parent is not None and stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)) != saved):
                raise Uncertain('snapshot_changed')
        for parent, name, saved in self.leaves:
            self.budget.tick()
            if stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)) != saved:
                raise Uncertain('snapshot_changed')
        for parent, name in self.absent:
            self.budget.tick()
            try:
                os.stat(name, dir_fd=parent, follow_symlinks=False)
            except FileNotFoundError:
                continue
            raise Uncertain('snapshot_changed')
        for fd, saved in self.listings:
            if self.directory_names(fd) != saved:
                raise Uncertain('snapshot_changed')


def reason(error):
    if isinstance(error, Uncertain):
        return str(error)
    if isinstance(error, PermissionError):
        return 'permission_denied'
    if isinstance(error, FileNotFoundError):
        return 'required_file_missing'
    return 'observation_unavailable'


def ascii_alias(value, canonicalizer=None):
    if canonicalizer is not None:
        try:
            return canonicalizer(value)
        except (ValueError, UnicodeError):
            raise Uncertain('legacy_alias_unverified') from None
    # PHP DomainName: сначала controls, затем trim только ASCII space.
    if not value.isascii() or re.search(r'[\x00-\x1f\x7f]', value):
        raise Uncertain('legacy_alias_unverified')
    value = value.strip(' ').lower()
    if value.endswith('.'):
        value = value[:-1]
    if len(value) > 253 or '.' not in value or re.fullmatch(r'[0-9.]+', value):
        raise Uncertain('legacy_alias_unverified')
    for label in value.split('.'):
        if (not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label)
                or label.startswith('xn--') or label[2:4] == '--'):
            raise Uncertain('legacy_alias_unverified')
    return value


def legacy_alias_state(name, resource, domain, canonicalizer=None):
    suffix = '.yaml' if resource == 'registry' else '.conf' if resource.startswith('nginx') else None
    # Инфраструктурный suffix удаляется ДО DomainName trim/lowercase, case-sensitive.
    candidates = [name]
    if suffix and name.endswith(suffix):
        stripped = name[:-len(suffix)]
        candidates = [stripped] if resource == 'registry' else [name, stripped]
    uncertain = bool(suffix and not name.endswith(suffix) and name.strip(' ').lower().removesuffix('.').endswith(suffix))
    for candidate in candidates:
        try:
            if ascii_alias(candidate, canonicalizer) == domain:
                return State.CONFLICT
        except Uncertain:
            # Один простой ASCII label не может стать многокомпонентным domain.
            label = candidate.strip(' ').lower().removesuffix('.')
            if not (candidate.isascii() and re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label)
                    and not label.startswith('xn--') and label[2:4] != '--'):
                uncertain = True
    return State.UNKNOWN if uncertain else State.CLEAR


def filesystem(tree, parameters):
    checks = []
    paths = parameters.infrastructure()
    for resource, path in paths.items():
        if path is None:
            continue
        try:
            state, code = tree.vacancy(path)
            evidence = (Evidence('filesystem', resource, 'absent' if state == State.CLEAR else 'present'),)
        except (OSError, Uncertain) as error:
            state, code, evidence = State.UNKNOWN, reason(error), ()
        checks.append(Observation('fs.' + resource, state, code, evidence))
    roots = {'source': '/var/www', 'runtime': '/var/lib/sites', 'logs': '/var/log/sites',
             'nginx': '/etc/nginx/sites-available', 'nginx_enabled': '/etc/nginx/sites-enabled',
             'registry': '/etc/site-manager/sites'}
    for resource, directory in roots.items():
        try:
            names = tree.entries(directory)
            uncertain = False
            conflict = False
            for name in names:
                tree.budget.tick()
                alias = legacy_alias_state(name, resource, parameters.domain_ascii, getattr(tree, 'canonical_domain', None))
                uncertain = uncertain or alias == State.UNKNOWN
                conflict = conflict or alias == State.CONFLICT
            state = State.CONFLICT if conflict else State.UNKNOWN if uncertain else State.CLEAR
            code = 'legacy_alias_exists' if conflict else 'legacy_alias_unverified' if uncertain else 'legacy_ascii_absent'
            evidence = () if state == State.UNKNOWN else (Evidence('filesystem', resource, 'present' if conflict else 'absent'),)
        except (OSError, Uncertain) as error:
            state, code, evidence = State.UNKNOWN, reason(error), ()
        checks.append(Observation('legacy.' + resource, state, code, evidence))
    return checks


def lines(raw):
    try:
        text = raw.decode('utf-8')
    except UnicodeError as error:
        raise Uncertain('malformed_local_files') from error
    if re.search(r'[\x00-\x08\x0b-\x1f\x7f]', text):
        raise Uncertain('malformed_local_files')
    # Только LF, как в local files; Unicode splitlines не эквивалентен libc parser.
    with io.StringIO(text) as stream:
        while True:
            row = stream.readline(4098)
            if not row:
                break
            row = row.removesuffix('\n')
            if len(row) > 4096:
                raise Uncertain('malformed_local_files')
            yield row


def local_policy(raw, budget):
    databases = {}
    for row in lines(raw):
        budget.tick(entries=1)
        row = row.partition('#')[0].strip(' \t')
        if not row.isascii():
            raise Uncertain('unsupported_nss_policy')
        if not row:
            continue
        if ':' not in row:
            raise Uncertain('unsupported_nss_policy')
        key, value = row.split(':', 1)
        key = key.strip()
        if key in ('passwd', 'group', 'initgroups'):
            if key in databases or value.split() != ['files']:
                raise Uncertain('unsupported_nss_policy')
            databases[key] = value
    if not {'passwd', 'group'}.issubset(databases):
        raise Uncertain('unsupported_nss_policy')


def database(raw, kind, budget):
    records, ids = {}, set()
    for row in lines(raw):
        budget.tick(entries=1)
        if not row or row.startswith('#'):
            continue
        fields = row.split(':')
        if len(fields) != (7 if kind == 'passwd' else 4):
            raise Uncertain('malformed_local_files')
        name = fields[0]
        if not re.fullmatch(r'[a-z_][a-z0-9_-]{0,31}\$?', name) or name in records:
            raise Uncertain('ambiguous_local_files')
        numbers = fields[2:4] if kind == 'passwd' else fields[2:3]
        if any(not re.fullmatch(r'0|[1-9][0-9]{0,9}', number) or int(number) >= 0xffffffff for number in numbers):
            raise Uncertain('malformed_local_files')
        identity = int(fields[2])
        if identity in ids:
            raise Uncertain('ambiguous_local_files')
        ids.add(identity)
        members = fields[3].split(',') if kind == 'group' and fields[3] else []
        if kind == 'group' and (len(members) != len(set(members)) or any(not re.fullmatch(r'[a-z_][a-z0-9_-]{0,31}\$?', member) for member in members)):
            raise Uncertain('malformed_local_files')
        records[name] = (identity, int(fields[3]) if kind == 'passwd' else members)
    return records


def nss(tree, parameters):
    targets = [('passwd', parameters.identity, False, 'runtime_user'),
               ('group', parameters.identity, False, 'runtime_group'),
               ('passwd', 'web', True, 'web'), ('passwd', 'www-data', True, 'www_data_user'),
               ('group', 'www-data', True, 'www_data_group'), ('group', 'adm', True, 'adm')]
    try:
        local_policy(tree.read('/etc/nsswitch.conf'), tree.budget)
        passwd = database(tree.read('/etc/passwd'), 'passwd', tree.budget)
        groups = database(tree.read('/etc/group'), 'group', tree.budget)
        if passwd.get('root', (None,))[0] != 0 or groups.get('root', (None,))[0] != 0:
            raise Uncertain('ambiguous_local_files')
        result = []
        for kind, name, required, resource in targets:
            records = passwd if kind == 'passwd' else groups
            found = name in records
            if required:
                if not found or records[name][0] == 0:
                    state, code = State.UNKNOWN, 'required_identity_unverified'
                elif kind == 'passwd' and records[name][1] not in {record[0] for record in groups.values()}:
                    state, code = State.UNKNOWN, 'primary_group_unverified'
                else:
                    state, code = State.CLEAR, 'local_identity_present'
            else:
                state, code = (State.CONFLICT, 'runtime_identity_exists') if found else (State.CLEAR, 'local_identity_absent')
            evidence = () if state == State.UNKNOWN else (Evidence('local_files', resource, 'present' if found else 'absent'),)
            result.append(Observation('nss.' + resource, state, code, evidence))
        membership = any(parameters.identity in members for _, members in groups.values())
        result.append(Observation('nss.runtime_membership', State.CONFLICT if membership else State.CLEAR,
                                  'runtime_membership_exists' if membership else 'local_membership_absent'))
        return result
    except (OSError, Uncertain) as error:
        return [Observation('nss.' + resource, State.UNKNOWN, reason(error)) for _, _, _, resource in targets]


def observe(parameters: Parameters, correlation_id: str, tree: DescriptorTree):
    """Offline caller предоставляет trust anchor; request не содержит paths/UID настройки."""
    from preflight_configuration import configuration
    from preflight_profile import admission
    checks = filesystem(tree, parameters) + nss(tree, parameters) + configuration(tree, parameters) + admission(tree, parameters)
    try:
        tree.validate()
    except (OSError, Uncertain) as error:
        code = reason(error) if isinstance(error, Uncertain) else 'snapshot_changed'
        checks = [Observation(check.id, State.UNKNOWN, code) for check in checks]
    checks.extend([Observation('idna', State(parameters.idna_state()),
                               'icu_validation_pending' if parameters.idna_state() == 'unknown' else 'ascii_syntax_valid'),
                   Observation('authoritative_preflight', State.UNKNOWN, 'not_implemented')])
    value = {'version': 2, 'status': 'ok', 'correlation_id': correlation_id, 'policy_version': POLICY,
             'readiness': 'blocked', 'checks': [check.as_dict() for check in checks], 'snapshot': None}
    raw = json.dumps(value, separators=(',', ':')).encode()
    decode_response(raw)
    return raw


def preflight(parameters: Parameters, correlation_id: str):
    """Read-only offline API, не entrypoint и не часть privileged dispatch."""
    root = None
    tree = None
    budget = Budget()
    try:
        budget.tick()
        root = os.open('/', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK)
        tree = DescriptorTree(root, budget)
        return observe(parameters, correlation_id, tree)
    except (OSError, Uncertain) as error:
        value = {'version': 2, 'status': 'unavailable', 'correlation_id': correlation_id,
                 'policy_version': POLICY, 'readiness': 'blocked', 'snapshot': None,
                 'checks': [Observation('filesystem_trust', State.UNKNOWN, reason(error)).as_dict()]}
        raw = json.dumps(value, separators=(',', ':')).encode()
        decode_response(raw)
        return raw
    finally:
        if tree is not None:
            tree.close()
        if root is not None:
            os.close(root)
