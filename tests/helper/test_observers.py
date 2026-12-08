import errno
import importlib.util
import json
import os
import pathlib
import socket
import struct
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = pathlib.Path(__file__).parents[2]
sys.path.insert(0, str(ROOT/'helper'))
import preflight_observers as o
import preflight_protocol as p
sys.path.insert(0, str(ROOT/'tests/fixtures'))
from mount_environment import controlled_mounts


def acl(*rows):
    return struct.pack('<I', 2) + b''.join(struct.pack('<HHI', tag, perm, identity) for tag, perm, identity in rows)


class ObserverTests(unittest.TestCase):
    def setUp(self):
        # Fixtures не наследуют umask запускающего пользователя; восстановление
        # выполняется также при ошибке setUp. Production policy не меняется.
        self.addCleanup(os.umask, os.umask(0o022))
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.base = pathlib.Path(self.temp.name)
        for name in ('etc/site-manager/sites', 'etc/nginx/sites-available', 'etc/nginx/sites-enabled',
                     'etc/php/8.4/fpm/pool.d', 'var/www', 'var/lib/sites', 'var/log/sites', 'run/php'):
            (self.base/name).mkdir(parents=True, exist_ok=True)
        self.write('etc/nsswitch.conf', 'passwd: files\ngroup: files\nhosts: files dns\n')
        self.write('etc/passwd', 'root:x:0:0:root:/root:/bin/sh\nweb:x:1000:1000::/var/www/web:/bin/bash\nwww-data:x:33:33::/var/www:/usr/sbin/nologin\n')
        self.write('etc/group', 'root:x:0:\nweb:x:1000:\nwww-data:x:33:\nadm:x:4:\n')
        self.anchor = os.open(self.base, os.O_RDONLY | os.O_DIRECTORY)
        self.addCleanup(os.close, self.anchor)
        self.parameters = p.Parameters('example.com', 'php', '8.4', 'public')

    def write(self, name, data):
        (self.base/name).write_text(data)

    def tree(self, **kwargs):
        budget = o.Budget(**kwargs)
        tree = o.DescriptorTree(self.anchor, budget, trusted_uid=os.getuid(), mounts=controlled_mounts(budget))
        self.addCleanup(tree.close)
        return tree

    def collect(self, tree=None):
        result = json.loads(o.observe(self.parameters, 'a'*32, tree or self.tree()))
        self.assertEqual('blocked', result['readiness'])
        self.assertIsNone(result['snapshot'])
        p.decode_response(json.dumps(result).encode())
        return {row['id']: row for row in result['checks']}

    def test_trusted_absence_and_local_lookup(self):
        checks = self.collect()
        self.assertEqual('clear', checks['fs.source']['state'])
        self.assertEqual('parent_missing', checks['fs.document_root']['reason_code'])
        self.assertEqual('clear', checks['nss.runtime_user']['state'])
        self.assertEqual('local_identity_present', checks['nss.web']['reason_code'])
        self.assertEqual('unknown', checks['configuration_coverage']['state'])
        self.assertEqual([{'source':'local_files', 'resource':'web', 'result':'present'}], checks['nss.web']['evidence'])

    def test_leaf_types_never_follow_or_open(self):
        target = self.base/'var/www/example.com'
        for kind, expected in [('symlink','existing_symlink'), ('dangling','existing_symlink'), ('hardlink','existing_hardlink'), ('fifo','existing_special_object'), ('directory','resource_exists')]:
            with self.subTest(kind=kind):
                if kind in ('symlink', 'dangling'):
                    target.symlink_to(self.base/('etc/passwd' if kind == 'symlink' else 'absent'))
                elif kind == 'hardlink':
                    os.link(self.base/'etc/passwd', target)
                elif kind == 'fifo':
                    os.mkfifo(target)
                else:
                    target.mkdir()
                try:
                    tree = self.tree()
                    state, code = tree.vacancy('/var/www/example.com')
                    self.assertEqual(o.State.CONFLICT, state)
                    self.assertEqual(expected, code)
                    tree.validate()
                finally:
                    if target.is_dir() and not target.is_symlink(): target.rmdir()
                    else: target.unlink()
        try:
            with socket.socket(socket.AF_UNIX) as listener:
                listener.bind(str(target))
                self.assertEqual((o.State.CONFLICT, 'existing_socket'), self.tree().vacancy('/var/www/example.com'))
        finally:
            target.unlink(missing_ok=True)

    def test_unsafe_parent_and_symlink_parent(self):
        parent = self.base/'var/www'
        parent.chmod(0o777)
        self.assertEqual('untrusted_metadata', self.collect()['fs.source']['reason_code'])
        parent.chmod(0o755)
        parent.rmdir()
        parent.symlink_to(self.base/'etc')
        self.assertEqual('untrusted_symlink', self.collect()['fs.source']['reason_code'])

    def test_permission_and_acl_unavailable(self):
        tree = self.tree()
        original = os.open
        def denied(name, *args, **kwargs):
            if name == 'www': raise PermissionError(errno.EACCES, 'not echoed')
            return original(name, *args, **kwargs)
        with patch.object(o.os, 'open', side_effect=denied):
            self.assertEqual('permission_denied', self.collect(tree)['fs.source']['reason_code'])
        with patch.object(o.os, 'getxattr', side_effect=OSError(errno.EOPNOTSUPP, 'unsupported')):
            with self.assertRaisesRegex(o.Uncertain, 'acl_unavailable'): self.tree()

    def test_acl_effective_mask_default_and_malformed(self):
        u = 0xffffffff
        masked = acl((1,7,u),(2,7,1234),(4,5,u),(16,5,u),(32,0,u))
        o.check_acl(masked, 0o750)
        writable = acl((1,7,u),(2,7,1234),(4,5,u),(16,7,u),(32,0,u))
        with self.assertRaisesRegex(o.Uncertain, 'acl_untrusted_write'): o.check_acl(writable)
        for raw in [b'', b'\x01\x00\x00\x00', masked + b'x', acl((1,7,u),(4,5,u),(32,0,u),(99,0,u)), acl((1,7,u),(2,5,1),(4,5,u),(32,0,u))]:
            with self.assertRaises(o.Uncertain): o.check_acl(raw)
        # Реальная запись default ACL только на собственный test fixture; production не меняется.
        parent = self.base/'var/www'
        os.setxattr(parent, 'system.posix_acl_default', writable)
        self.assertEqual('acl_untrusted_write', self.collect()['fs.source']['reason_code'])
        os.removexattr(parent, 'system.posix_acl_default')
        os.setxattr(parent, 'system.posix_acl_access', masked)
        self.assertEqual('clear', self.collect()['fs.source']['state'])
        os.removexattr(parent, 'system.posix_acl_access')
        with patch.object(o.os, 'listxattr', return_value=['system.nfs4_acl']):
            with self.assertRaisesRegex(o.Uncertain, 'acl_unsupported'): self.tree()

    def test_legacy_and_unicode_coverage(self):
        directory = self.base/'etc/nginx/sites-available'
        for filename in ('example.com', 'EXAMPLE.COM.conf', 'example.com.conf'):
            (directory/filename).touch()
            self.assertEqual('legacy_alias_exists', self.collect()['legacy.nginx']['reason_code'])
            (directory/filename).unlink()
        (directory/'пример.рф.conf').touch()
        self.assertEqual('legacy_alias_unverified', self.collect()['legacy.nginx']['reason_code'])
        self.assertEqual('unknown', self.collect()['legacy.nginx']['state'])

    def test_snapshot_races(self):
        tree = self.tree()
        self.assertEqual(o.State.CLEAR, tree.vacancy('/var/www/example.com')[0])
        (self.base/'var/www/example.com').mkdir()
        with self.assertRaisesRegex(o.Uncertain, 'snapshot_changed'): tree.validate()
        tree = self.tree()
        tree.read('/etc/passwd')
        self.write('etc/passwd.new', 'different')
        os.replace(self.base/'etc/passwd.new', self.base/'etc/passwd')
        with self.assertRaisesRegex(o.Uncertain, 'snapshot_changed'): tree.validate()
        # Подмена непосредственно между lstat и open.
        tree = self.tree()
        original = os.open
        def swap(name, *args, **kwargs):
            if name == 'www':
                (self.base/'var/www').rename(self.base/'var/old-www')
                (self.base/'var/www').mkdir()
            return original(name, *args, **kwargs)
        with patch.object(o.os, 'open', side_effect=swap):
            with self.assertRaisesRegex(o.Uncertain, 'snapshot_changed'): tree.vacancy('/var/www/absent')
        # Итоговый response отзывает clear при обнаруженной гонке.
        tree = self.tree()
        with patch.object(tree, 'validate', side_effect=o.Uncertain('snapshot_changed')):
            checks = self.collect(tree)
        self.assertTrue(all(row['state'] == 'unknown' for key, row in checks.items() if key.startswith(('fs.', 'legacy.', 'nss.'))))

    def test_parent_replacement_acl_race_and_missing(self):
        tree = self.tree()
        tree.vacancy('/var/www/example.com')
        parent = self.base/'var/www'
        parent.chmod(0o777)
        with self.assertRaisesRegex(o.Uncertain, 'snapshot_changed'): tree.validate()
        parent.chmod(0o755)
        parent.rmdir()
        self.assertEqual('parent_missing', self.collect()['fs.source']['reason_code'])
        with self.assertRaisesRegex(o.Uncertain, 'untrusted_metadata'):
            budget = o.Budget()
            o.DescriptorTree(self.anchor, budget, trusted_uid=os.getuid() + 1, mounts=controlled_mounts(budget))
        # Отказ доступа именно к directory listing, а не к предварительной проверке.
        parent.mkdir()
        tree = self.tree()
        with patch.object(o.os, 'scandir', side_effect=PermissionError(errno.EACCES, 'private')):
            self.assertEqual('permission_denied', self.collect(tree)['legacy.source']['reason_code'])
        # Изменение ACL/metadata между fstat до и после ACL observation.
        tree = self.tree()
        original = os.getxattr
        changed = False
        def change_acl(fd, name):
            nonlocal changed
            if not changed:
                changed = True
                os.fchmod(fd, 0o700)
            return original(fd, name)
        with patch.object(o.os, 'getxattr', side_effect=change_acl):
            with self.assertRaisesRegex(o.Uncertain, 'snapshot_changed'):
                tree.trusted(tree.opened(tree.root, 'var', directory=True), directory=True)

    def test_mount_policy_precedes_acl_absence_and_checks_leaf(self):
        from preflight_mounts import MountPolicy
        budget = o.Budget()
        mounts = MountPolicy(budget, mountinfo=lambda: b'10 1 8:1 / / rw - overlay overlay rw\n',
                             descriptor_id=lambda fd: 10, device=lambda fd: (8,1))
        with patch.object(o.os, 'getxattr', side_effect=OSError(errno.ENODATA, 'no ACL')) as acl_probe:
            with self.assertRaisesRegex(o.Uncertain, 'filesystem_unsupported'):
                o.DescriptorTree(self.anchor, budget, trusted_uid=os.getuid(), mounts=mounts)
            acl_probe.assert_not_called()
        (self.base/'var/www/example.com').mkdir()
        budget = o.Budget()
        identify = lambda fd: 11 if os.readlink('/proc/self/fd/' + str(fd)).endswith('/example.com') else 10
        mounts = MountPolicy(budget,
            mountinfo=lambda: b'10 1 8:1 / / rw - ext4 /dev/test rw\n11 10 8:2 / /var/www/example.com rw - ext4 /dev/other rw\n',
            descriptor_id=identify, device=lambda fd: (8,2) if identify(fd) == 11 else (8,1))
        tree = o.DescriptorTree(self.anchor, budget, trusted_uid=os.getuid(), mounts=mounts)
        self.addCleanup(tree.close)
        checks = self.collect(tree)
        self.assertEqual('mount_transition_unsupported', checks['fs.source']['reason_code'])
        self.assertEqual('unknown', checks['fs.source']['state'])

    def test_existing_leaf_metadata_race(self):
        path = self.base/'var/www/example.com'
        path.touch()
        tree = self.tree()
        self.assertEqual(o.State.CONFLICT, tree.vacancy('/var/www/example.com')[0])
        path.chmod(0o600)
        with self.assertRaisesRegex(o.Uncertain, 'snapshot_changed'): tree.validate()

    def test_limits(self):
        for options, code in [({'max_depth':1},'depth_limit'), ({'max_entries':0},'resource_limit'),
                              ({'max_bytes':32},'resource_limit'), ({'max_fds':2},'resource_limit')]:
            with self.subTest(options=options):
                try:
                    tree = self.tree(**options)
                except o.Uncertain as error:
                    self.assertEqual(code, str(error))
                else:
                    checks = self.collect(tree)
                    self.assertIn(code, {row['reason_code'] for row in checks.values()})
        tree = self.tree(clock=lambda: 0)
        tree.budget.clock = lambda: 10
        checks = self.collect(tree)
        self.assertEqual('deadline_exceeded', checks['fs.source']['reason_code'])

    def test_nss_unsupported_malformed_and_trust(self):
        for policy in ['passwd: files systemd\ngroup: files', 'passwd: files [NOTFOUND=return]\ngroup: files',
                       'passwd: files\npasswd: files\ngroup: files', 'passwd: sss\ngroup: files', 'passwd: files\ngroup: files\ninitgroups: sss', 'group: files', 'passwd: files\u00a0\ngroup: files']:
            self.write('etc/nsswitch.conf', policy)
            self.assertEqual('unsupported_nss_policy', self.collect()['nss.runtime_user']['reason_code'])
        self.write('etc/nsswitch.conf', 'passwd: files\ngroup: files')
        passwd = self.base/'etc/passwd'
        saved = passwd.read_text()
        for suffix in ['invalid\n', 'web:x:2000:1000::/:/bin/sh\n', 'other:x:1000:1000::/:/bin/sh\n']:
            passwd.write_text(saved + suffix)
            self.assertEqual('unknown', self.collect()['nss.runtime_user']['state'])
        passwd.write_text(saved)
        passwd.chmod(0o666)
        self.assertEqual('untrusted_metadata', self.collect()['nss.web']['reason_code'])
        passwd.chmod(0o644)
        passwd.rename(self.base/'etc/real-passwd')
        passwd.symlink_to('real-passwd')
        self.assertEqual('untrusted_symlink', self.collect()['nss.web']['reason_code'])
        passwd.unlink()
        os.link(self.base/'etc/real-passwd', passwd)
        self.assertEqual('untrusted_hardlink', self.collect()['nss.web']['reason_code'])

    def test_identity_collisions_and_missing_required(self):
        identity = self.parameters.identity
        with (self.base/'etc/passwd').open('a') as stream:
            stream.write(f'{identity}:x:1001:1000::/:/usr/sbin/nologin\n')
        with (self.base/'etc/group').open('a') as stream:
            stream.write(f'{identity}:x:1001:{identity}\n')
        checks = self.collect()
        self.assertEqual('conflict', checks['nss.runtime_user']['state'])
        self.assertEqual('conflict', checks['nss.runtime_group']['state'])
        self.assertEqual('conflict', checks['nss.runtime_membership']['state'])
        self.write('etc/group', 'root:x:0:\nweb:x:1000:\nwww-data:x:33:\n')
        self.assertEqual('required_identity_unverified', self.collect()['nss.adm']['reason_code'])

    def test_no_content_leak_and_no_writes(self):
        before = {str(path.relative_to(self.base)): path.read_bytes() for path in self.base.rglob('*') if path.is_file()}
        raw = o.observe(self.parameters, 'a'*32, self.tree())
        self.assertNotIn(b'/bin/bash', raw)
        self.assertNotIn(b'root:x', raw)
        after = {str(path.relative_to(self.base)): path.read_bytes() for path in self.base.rglob('*') if path.is_file()}
        self.assertEqual(before, after)
