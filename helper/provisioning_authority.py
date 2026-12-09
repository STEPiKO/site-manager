"""Code-reviewed admission pins. Никакой административный JSON не выдаёт approval сам."""
import hashlib
import os
import platform
import posixpath
import re
import stat

from preflight_protocol import fields, load

AUTHORITY_POLICY = 'debian13-admin-v2'
from preflight_observers import Budget, Uncertain

AUTHORITY_PATH = '/etc/site-manager/authority.json'
# Pins относятся только к schema v2: Debian TCB + reviewed administrative policy.
# Одного root ownership/manifest hash недостаточно для происхождения и semantic trust.
APPROVED = {
    'icu': '5679792643f6a930672665dde0a5b73b8fdd52878beabb3999ab3ba98afff09f',
    'commands': '5679792643f6a930672665dde0a5b73b8fdd52878beabb3999ab3ba98afff09f',
    'execution': '5679792643f6a930672665dde0a5b73b8fdd52878beabb3999ab3ba98afff09f',
}


def approved():
    return all(type(value) is str and re.fullmatch('[a-f0-9]{64}', value) for value in APPROVED.values())


class Authority:
    def __init__(self):
        self.document = None
        self.validated = False

    def verify(self, tree):
        self.validated = False
        if not approved():
            raise Uncertain('security_approvals_pending')
        raw = tree.read(AUTHORITY_PATH)
        checksum = hashlib.sha256(raw).hexdigest()
        if any(pin != checksum for pin in APPROVED.values()):
            raise Uncertain('authority_not_reviewed')
        value = load(raw, 32768)
        fields(value, ('version', 'policy', 'machine_id', 'architecture', 'icu_library', 'files', 'directories', 'links', 'absent', 'php_masters', 'trusted_files'))
        if (type(value['version']) is not int or value['version'] != 2 or value['policy'] != AUTHORITY_POLICY
                or value['architecture'] not in ('x86_64', 'aarch64') or value['architecture'] != platform.machine()
                or value['machine_id'] != tree.read('/etc/machine-id').decode().strip()
                or value['php_masters'] not in (['8.4'], ['8.5'], ['8.4', '8.5'])):
            raise Uncertain('authority_scope_invalid')
        library = '/usr/lib/' + ('x86_64-linux-gnu' if value['architecture'] == 'x86_64' else 'aarch64-linux-gnu') + '/libicuuc.so.76.1'
        if value['icu_library'] != library or type(value['files']) is not dict or not 1 <= len(value['files']) <= 128:
            raise Uncertain('authority_files_invalid')
        dynamic = ('/etc/nginx/sites-available', '/etc/nginx/sites-enabled') + tuple('/etc/php/' + v + '/fpm/pool.d' for v in value['php_masters'])
        trusted = value['trusted_files']
        if (type(trusted) is not list or len(trusted) > 64 or
                any(type(path) is not str for path in trusted) or len(set(trusted)) != len(trusted)):
            raise Uncertain('authority_trusted_files_invalid')
        if any(key.startswith(('LD_', 'DYLD_')) or key in ('GLIBC_TUNABLES', 'GCONV_PATH', 'LOCPATH', 'ICU_DATA', 'ICU_TIMEZONE_FILES_DIR') for key in os.environ):
            raise Uncertain('loader_override')
        if type(value['links']) is not dict or len(value['links']) > 64:
            raise Uncertain('authority_links_invalid')
        def resolve(path):
            seen = set()
            while True:
                pieces = path.split('/')
                replacement = None
                for index in range(2, len(pieces) + 1):
                    prefix = '/'.join(pieces[:index])
                    if prefix in value['links']:
                        if prefix in seen or type(value['links'][prefix]) is not str:
                            raise Uncertain('authority_link_cycle')
                        seen.add(prefix)
                        replacement = posixpath.normpath(posixpath.join(posixpath.dirname(prefix), value['links'][prefix]))
                        path = replacement + ('/' + '/'.join(pieces[index:]) if pieces[index:] else '')
                        break
                if replacement is None:
                    return path
        required = {library, '/usr/bin/python3', '/usr/sbin/nginx', '/usr/sbin/useradd',
                    '/usr/sbin/groupadd', '/usr/sbin/userdel', '/usr/sbin/groupdel', '/usr/bin/systemctl'}
        required.update('/usr/sbin/php-fpm' + version for version in value['php_masters'])
        if not {resolve(path) for path in required}.issubset(trusted):
            raise Uncertain('authority_incomplete')
        admin = {'/etc/login.defs', '/etc/default/useradd', '/etc/nsswitch.conf',
                 '/etc/nginx/nginx.conf', '/etc/ld.so.conf'}
        for version in value['php_masters']:
            admin.update(('/etc/php/' + version + '/fpm/php.ini',
                          '/etc/php/' + version + '/fpm/php-fpm.conf'))
        if not {resolve(path) for path in admin}.issubset(value['files']):
            raise Uncertain('authority_admin_incomplete')
        units = ['nginx.service'] + ['php' + v + '-fpm.service' for v in value['php_masters']]
        for unit in units:
            override = '/etc/systemd/system/' + unit
            if override not in value['files'] and override not in value['links'] and override not in value['absent']:
                raise Uncertain('authority_unit_override_scope_incomplete')
            if resolve('/usr/lib/systemd/system/' + unit) not in value['files']:
                raise Uncertain('authority_unit_incomplete')
        administrative_dirs = ['/etc/nginx/modules-enabled', '/etc/ld.so.conf.d',
                               '/etc/shadow-maint', '/etc/pam.d', '/etc/systemd/system/service.d']
        administrative_dirs += ['/etc/php/' + v + '/fpm/conf.d' for v in value['php_masters']]
        administrative_dirs += ['/etc/systemd/system/' + unit + '.d' for unit in units]
        for path in administrative_dirs:
            if path not in value['directories'] and path not in value['absent']:
                raise Uncertain('authority_extension_scope_incomplete')
        common_dropins = '/etc/systemd/system/service.d'
        if common_dropins in value['directories']:
            listing = value['directories'][common_dropins]
            if type(listing) is not list:
                raise Uncertain('authority_directories_invalid')
            for name in listing:
                if (type(name) is not str or name in ('', '.', '..') or '/' in name
                        or resolve(common_dropins + '/' + name) not in value['files']):
                    raise Uncertain('authority_service_dropin_content_incomplete')
        # Runtime unit overrides/generators не входят в поддерживаемый managed profile.
        if tree.vacancy('/run/systemd')[0].value != 'clear':
            entries = tree.entries('/run/systemd')
            for name in ('system', 'generator', 'generator.early', 'generator.late', 'transient'):
                if name in entries:
                    names = tree.entries('/run/systemd/' + name)
                    if any(unit in names or unit + '.d' in names for unit in units) or 'service.d' in names:
                        raise Uncertain('runtime_service_override')
        # Конкретные includes/extensions/hooks/units входят в reviewed manifest.
        # Системные библиотеки, loader cache и generated package artifacts — TCB.
        native = Budget(seconds=max(0, tree.budget.until - tree.budget.clock()), max_bytes=134217728,
                        clock=tree.budget.clock)
        native.until = tree.budget.until
        cache = {'/': tree.root}
        def parent(path):
            parts = tree.parts(posixpath.join(resolve(posixpath.dirname(path)), posixpath.basename(path)))
            fd, current = tree.root, ''
            for name in parts[:-1]:
                current += '/' + name
                if current not in cache:
                    cache[current] = tree.opened(fd, name, directory=True)
                fd = cache[current]
            return fd, parts[-1]
        for path in trusted:
            if (not path.startswith('/usr/') or resolve(path) != path or
                    not re.fullmatch(r'/[A-Za-z0-9_./+-]+', path)):
                raise Uncertain('authority_trusted_path_invalid')
            directory, name = parent(path)
            fd = tree.opened(directory, name, directory=False)
            if path in {resolve(item) for item in required - {library}} and not os.fstat(fd).st_mode & 0o111:
                raise Uncertain('authority_not_executable')
        for path, expected in value['files'].items():
            tree.budget.tick(entries=1)
            if any(resolve(path) == root or resolve(path).startswith(root + '/') for root in dynamic):
                raise Uncertain('authority_managed_closure_conflict')
            if (not path.startswith(('/usr/', '/etc/')) or not re.fullmatch(r'/[A-Za-z0-9_./+-]+', path)
                    or type(expected) is not str or not re.fullmatch('[a-f0-9]{64}', expected)):
                raise Uncertain('authority_path_invalid')
            directory, name = parent(path)
            fd = tree.opened(directory, name, directory=False)
            if os.fstat(fd).st_size > 33554432:
                raise Uncertain('authority_file_limit')
            checksum = hashlib.sha256()
            while True:
                chunk = os.read(fd, 65536)
                native.tick(size=len(chunk))
                if not chunk:
                    break
                checksum.update(chunk)
            if checksum.hexdigest() != expected:
                raise Uncertain('authority_file_drift')
        if type(value['directories']) is not dict or len(value['directories']) > 32:
            raise Uncertain('authority_directories_invalid')
        for path, listing in value['directories'].items():
            if any(resolve(path) == root or resolve(path).startswith(root + '/') for root in dynamic):
                raise Uncertain('authority_managed_closure_conflict')
            if not path.startswith(('/etc/', '/usr/')) or type(listing) is not list or len(listing) > 1024 or tree.entries(resolve(path)) != listing:
                raise Uncertain('authority_membership_drift')
        if type(value['links']) is not dict or len(value['links']) > 64:
            raise Uncertain('authority_links_invalid')
        for path, target in value['links'].items():
            if any(resolve(path) == root or resolve(path).startswith(root + '/') for root in dynamic):
                raise Uncertain('authority_managed_closure_conflict')
            if (type(path) is not str or type(target) is not str or len(target) > 1024
                    or not (path.startswith(('/usr/', '/etc/')) or path in ('/bin', '/sbin', '/lib', '/lib64'))):
                raise Uncertain('authority_links_invalid')
            # Разрешаем aliases родителей, но сам link проверяем через lstat.
            directory, name = parent(posixpath.join(resolve(posixpath.dirname(path)), posixpath.basename(path)))
            info = os.stat(name, dir_fd=directory, follow_symlinks=False)
            resolved = posixpath.normpath(posixpath.join(posixpath.dirname(path), target))
            if (not stat.S_ISLNK(info.st_mode) or info.st_uid != tree.trusted_uid or info.st_nlink != 1
                    or os.readlink(name, dir_fd=directory) != target
                    or resolved not in set(value['files']) | set(value['directories']) | set(value['links']) | set(trusted)):
                raise Uncertain('authority_link_unverified')
            from preflight_observers import stamp
            tree.leaves.append((directory, name, stamp(info)))
        for link in value['links']:
            seen = set()
            while link in value['links']:
                if link in seen:
                    raise Uncertain('authority_link_cycle')
                seen.add(link)
                link = posixpath.normpath(posixpath.join(posixpath.dirname(link), value['links'][link]))
        # Includes/module/ini/unit/hook closure и точная membership утверждаются review pins.
        if type(value['absent']) is not list or '/etc/ld.so.preload' not in value['absent'] or len(value['absent']) > 32:
            raise Uncertain('authority_absence_invalid')
        for path in value['absent']:
            if type(path) is not str or not path.startswith(('/etc/', '/usr/')) or tree.vacancy(posixpath.join(resolve(posixpath.dirname(path)), posixpath.basename(path)))[0].value != 'clear':
                raise Uncertain('authority_absence_unverified')
        tree.validate()
        self.document = value
        self.validated = True
        return self

    def require(self):
        if not self.validated or not approved():
            raise PermissionError('privileged_execution_not_approved')
