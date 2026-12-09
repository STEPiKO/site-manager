#!/usr/bin/python3
"""Одноразовый непривилегированный сбор candidate; approval не выдаётся."""
import argparse
import glob
import hashlib
import json
import os
from pathlib import Path
import platform
import re
import stat
import subprocess

ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C', 'LANG': 'C'}


class Collector:
    def __init__(self, masters):
        arch = platform.machine()
        triplet = {'aarch64': 'aarch64-linux-gnu', 'x86_64': 'x86_64-linux-gnu'}[arch]
        self.data = dict(version=2, policy='debian13-admin-v2', machine_id=None,
                         architecture=arch, icu_library=f'/usr/lib/{triplet}/libicuuc.so.76.1',
                         files={}, directories={}, links={}, absent=[], trusted_files=[], php_masters=masters)
        self.evidence = {}
        self.issues = set()
        self.seen = set()
        self.total = 0
        self.trusted_seeds = set()
        self.dynamic = ['/etc/nginx/sites-available', '/etc/nginx/sites-enabled'] + [
            f'/etc/php/{v}/fpm/pool.d' for v in masters]

    def issue(self, kind, path):
        self.issues.add(f'{kind}: {path}')

    def run(self, args):
        try:
            result = subprocess.run(args, env=ENV, cwd='/', stdin=subprocess.DEVNULL,
                                    stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                    text=True, timeout=30, check=False)
            if result.returncode:
                self.issue('unavailable command', ' '.join(args))
                return None
            return result.stdout.strip()
        except (OSError, subprocess.TimeoutExpired, UnicodeError):
            self.issue('unavailable command', ' '.join(args))
            return None

    def add(self, name, recursive=False):
        path = os.path.normpath(name)
        if any(path == root or path.startswith(root + '/') for root in self.dynamic):
            return
        if path in self.seen:
            return
        self.seen.add(path)
        # Содержимое credential databases никогда не читается и не хешируется.
        if path in ('/etc/shadow', '/etc/gshadow', '/etc/shadow-', '/etc/gshadow-'):
            self.issue('excluded credential database', path)
            return
        try:
            info = os.lstat(path)
            canonical = os.path.realpath(path, strict=True)
            if canonical not in ('/usr', '/etc') and not canonical.startswith(('/usr/', '/etc/')):
                self.issue('unsupported authority path', path)
                return
            self.evidence[path] = dict(uid=info.st_uid, gid=info.st_gid,
                                      mode=oct(stat.S_IMODE(info.st_mode)), nlink=info.st_nlink,
                                      canonical=canonical)
            if info.st_uid != 0 or info.st_mode & 0o022 and not stat.S_ISLNK(info.st_mode):
                self.issue('unsafe ownership/mode', path)
            self.evidence[path]['acl'] = self.run(['/usr/bin/getfacl', '-cp', '--', path])
            if stat.S_ISLNK(info.st_mode):
                target = os.readlink(path)
                self.data['links'][path] = target
                self.add(os.path.normpath(os.path.join(os.path.dirname(path), target)), recursive)
                return
            if path != canonical:
                # Фиксируем промежуточные symlinks, включая usr-merge.
                for parent in Path(path).parents:
                    if parent.is_symlink():
                        self.add(str(parent))
                self.add(canonical, recursive)
                return
            if stat.S_ISDIR(info.st_mode):
                names = sorted(os.listdir(path))
                if path in ('/usr', '/etc'):
                    self.issue('unsupported schema directory root', path)
                else:
                    self.data['directories'][path] = names
                if recursive:
                    for entry in names:
                        self.add(path + '/' + entry, True)
                return
            if not stat.S_ISREG(info.st_mode):
                self.issue('unsupported file type', path)
                return
            if info.st_nlink != 1:
                self.issue('unsafe hardlinks', path)
            self.evidence[path]['package'] = self.run(['/usr/bin/dpkg-query', '-S', path])
            # Native binaries/modules принадлежат TCB: metadata вместо hash closure.
            if path.startswith('/usr/') and (path in self.trusted_seeds or '.so' in Path(path).name):
                self.data['trusted_files'].append(path)
                return
            digest = hashlib.sha256()
            with open(path, 'rb') as stream:
                for chunk in iter(lambda: stream.read(1048576), b''):
                    digest.update(chunk)
            after = os.stat(path)
            if (info.st_ino, info.st_size, info.st_mtime_ns, info.st_ctime_ns) != (
                    after.st_ino, after.st_size, after.st_mtime_ns, after.st_ctime_ns):
                self.issue('changed during collection', path)
            self.data['files'][path] = digest.hexdigest()
            self.total += info.st_size
            if info.st_size > 33554432:
                self.issue('limit file bytes', path)
        except FileNotFoundError:
            # Отсутствие с проверяемым parent; dangling links остаются UNKNOWN.
            if os.path.isdir(os.path.dirname(path)) and not os.path.lexists(path):
                self.data['absent'].append(path)
            self.issue('unavailable path', path)
        except (OSError, ValueError):
            self.issue('unavailable read', path)

    def collect(self):
        try:
            self.data['machine_id'] = Path('/etc/machine-id').read_text().strip()
        except OSError:
            self.issue('unavailable', '/etc/machine-id')
        seeds = [self.data['icu_library'], '/usr/bin/python3', '/usr/sbin/nginx',
                 '/usr/bin/systemctl', '/usr/sbin/useradd', '/usr/sbin/userdel',
                 '/usr/sbin/groupadd', '/usr/sbin/groupdel',
                 '/etc/ld.so.conf', '/etc/ld.so.preload', '/etc/login.defs',
                 '/etc/default/useradd', '/etc/nsswitch.conf']
        roots = ['/etc/systemd/system/service.d', '/etc/nginx', '/etc/ld.so.conf.d', '/etc/shadow-maint', '/etc/pam.d',
                 '/usr/lib/nginx/modules']
        for version in self.data['php_masters']:
            seeds.append('/usr/sbin/php-fpm' + version)
            roots += [f'/etc/php/{version}/fpm', f'/etc/php/{version}/mods-available']
        # Только установленные modules/extensions: библиотеки TCB не перечисляются.
        for pattern in ['/usr/lib/php/*/*.so']:
            seeds += glob.glob(pattern)
        self.trusted_seeds = {os.path.realpath(path) for path in seeds if path.startswith('/usr/')}
        for unit in ['nginx.service'] + [f'php{v}-fpm.service' for v in self.data['php_masters']]:
            result = self.run(['/usr/bin/systemctl', 'show', unit,
                               '--property=FragmentPath,DropInPaths', '--no-pager'])
            for line in (result or '').splitlines():
                _, _, value = line.partition('=')
                seeds += value.split()
            seeds += ['/etc/systemd/system/' + unit, '/usr/lib/systemd/system/' + unit]
            for base in ['/etc/systemd/system', '/usr/lib/systemd/system']:
                roots.append(base + '/' + unit + '.d')
            self.issue('UNKNOWN unit Exec/EnvironmentFile and runtime overrides review', unit)
        for path in seeds:
            self.add(path)
        for path in roots:
            self.add(path, True)
        if os.path.lexists('/etc/ld.so.preload'):
            self.issue('BLOCKED preload exists', '/etc/ld.so.preload')
        self.issue('UNKNOWN administrative closure', 'includes, selected modules, ini, hooks, units and external paths require review')
        self.issue('review required', 'Debian packages/native loader are TCB; package ownership is diagnostic only')
        self.issue('UNKNOWN snapshot', 'collection has no operation lock; reconcile drift before approval')
        for field, limit in [('files', 128), ('directories', 32), ('links', 64), ('absent', 32), ('trusted_files', 64)]:
            if len(self.data[field]) > limit:
                self.issue('limit ' + field, str(len(self.data[field])))
        for path, names in self.data['directories'].items():
            if len(names) > 1024:
                self.issue('limit directory entries', path)
        for path, target in self.data['links'].items():
            if len(target) > 1024:
                self.issue('limit link target', path)
        for path in self.data['files']:
            if not re.fullmatch(r'/[A-Za-z0-9_./+-]+', path):
                self.issue('invalid schema path', path)
        if self.total > 134217728:
            self.issue('limit total bytes', str(self.total))
        for path in self.data['absent']:
            if not path.startswith(('/etc/', '/usr/')):
                self.issue('invalid schema absence path', path)
        targets = set(self.data['trusted_files']) | set(self.data['files']) | set(self.data['directories']) | set(self.data['links'])
        for path, target in self.data['links'].items():
            resolved = os.path.normpath(os.path.join(os.path.dirname(path), target))
            if resolved not in targets:
                self.issue('unrepresented symlink target', path)
        self.data['absent'] = sorted(set(self.data['absent']))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', required=True, help='Новый каталог вне Git')
    parser.add_argument('--php', nargs='+', choices=['8.4', '8.5'], default=['8.4'])
    args = parser.parse_args()
    if os.geteuid() == 0:
        parser.error('Запускайте непривилегированным пользователем; denied reads = unavailable')
    if platform.machine() not in ('aarch64', 'x86_64'):
        parser.error('Неподдерживаемая архитектура')
    os.umask(0o077)
    output = Path(args.output).absolute()
    if output.name == 'site-manager' or str(output).startswith(('/etc/', '/usr/')):
        parser.error('Требуется отдельный каталог evidence вне системных путей')
    output.mkdir(mode=0o700, parents=False, exist_ok=False)
    collector = Collector(sorted(set(args.php)))
    collector.collect()
    raw = json.dumps(collector.data, sort_keys=True, separators=(',', ':')) + '\n'
    if len(raw.encode()) > 32768:
        collector.issue('limit JSON bytes', str(len(raw.encode())))
    report = dict(approved=False, status='UNKNOWN', candidate_usable=False,
                  counts={key: len(collector.data[key]) for key in ('files', 'directories', 'links', 'absent')},
                  issues=sorted(collector.issues))
    for name, value in [('candidate.json', raw),
                        ('evidence.json', json.dumps(collector.evidence, indent=2, sort_keys=True) + '\n'),
                        ('report.json', json.dumps(report, indent=2, ensure_ascii=False) + '\n')]:
        with (output / name).open('x') as stream:
            stream.write(value)
    print(json.dumps(dict(output=str(output), approved=False, status='UNKNOWN',
                          issues=len(collector.issues), counts=report['counts'])))
    return 2  # UNKNOWN требует review; exit 0 не имитируется.


if __name__ == '__main__':
    raise SystemExit(main())
