"""Реальные file syscalls только в TemporaryDirectory; системные команды не вызываются."""
import json
import os
import pathlib
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'helper'))
sys.path.insert(0, str(ROOT / 'tests/fixtures'))
from mount_environment import controlled_mounts
from preflight_observers import Budget, DescriptorTree, Uncertain
from preflight_protocol import Parameters
from provisioning_executor import Journal, Kind, Resource, MutationRejected, resources, plan_digest
from provisioning_storage import DurableStore, digest, journal_from, journal_value, encode
from provisioning_filesystem import FilesystemMutations
from provisioning_system import SystemAdapter
from provisioning_process import FixedProcess, command, diagnostic_stderr, STDERR_LIMIT
from provisioning_accounts import Accounts
from provisioning_baseline import Baseline


class SystemExecutorTests(unittest.TestCase):
    def setUp(self):
        self.addCleanup(os.umask, os.umask(0o022))
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = pathlib.Path(self.temp.name)
        for path in ('var/www', 'etc/site-manager', 'store'):
            (self.root / path).mkdir(parents=True, exist_ok=True)
        (self.root / 'store').chmod(0o700)
        self.fd = os.open(self.root, os.O_RDONLY | os.O_DIRECTORY)
        self.addCleanup(os.close, self.fd)
        self.files = FilesystemMutations(self.tree, lambda kind, name: os.getuid() if kind == 'u' else os.getgid(), uid=os.getuid())
        self.site = Parameters('example.test', 'static', None, 'public')
        self.identifier = 'a' * 32

    def tree(self, budget):
        return DescriptorTree(self.fd, budget, trusted_uid=os.getuid(), mounts=controlled_mounts(budget))

    def store(self):
        fd = os.open(self.root / 'store', os.O_RDONLY | os.O_DIRECTORY)
        try:
            result = DurableStore(fd, uid=os.getuid())
        finally:
            os.close(fd)
        self.addCleanup(result.close)
        return result

    def test_process_diagnostic_uses_protected_existing_audit(self):
        audit = self.root / 'var/log/site-manager/helper-audit.jsonl'
        audit.parent.mkdir(parents=True)
        audit.write_text('')
        audit.chmod(0o600)
        adapter = SystemAdapter()
        adapter.tree = self.tree
        adapter.store = object()
        adapter.operation_id = self.identifier
        adapter.started = time.monotonic()
        adapter.budget = Budget(seconds=-1)
        diagnostic = {'action': 'user_create', 'status': 'failed', 'exit_code': 3,
                      'stderr': '[redacted stderr]'}
        adapter.process_diagnostic(diagnostic)
        record = json.loads(audit.read_text())
        self.assertEqual(record['correlation_id'], self.identifier)
        self.assertEqual(record['event'], 'process')
        self.assertEqual(record['diagnostic'], diagnostic)
        before = audit.read_bytes()
        audit.chmod(0o644)
        with self.assertRaisesRegex(ValueError, '^unsafe_audit$'):
            adapter.process_diagnostic(diagnostic)
        self.assertEqual(audit.read_bytes(), before)
        audit.chmod(0o600)
        alias = audit.with_name('alias')
        os.link(audit, alias)
        with self.assertRaises(Uncertain):
            adapter.process_diagnostic(diagnostic)
        alias.unlink()
        audit.unlink()
        audit.symlink_to('alias')
        with self.assertRaises(OSError):
            adapter.process_diagnostic(diagnostic)

    def test_journal_reopen_cas_and_strict_schema(self):
        journal = Journal(self.identifier, self.site, self.identifier, plan_digest(resources(self.site)))
        store = self.store()
        name = self.identifier + '.journal.json'
        checksum = store.put(name, journal_value(journal), Budget())
        reopened = self.store()
        self.assertEqual(journal_from(reopened.read(name, Budget())), journal)
        with self.assertRaises(ValueError):
            reopened.put(name, journal_value(journal), Budget(), expected='0' * 64)
        with self.assertRaises(FileExistsError):
            reopened.put(name, {}, Budget())
        journal.pending = 0
        reopened.put(name, journal_value(journal), Budget(), expected=checksum)
        self.assertEqual(journal_from(store.read(name, Budget())).pending, 0)
        for raw in (b'{"version":1,"version":1}', encode({**journal_value(journal), 'extra': True}),
                    encode({**journal_value(journal), 'pending': True})):
            with self.assertRaises(ValueError):
                journal_from(raw)

    def test_store_rejects_links_permissions_unknown_objects_and_limits(self):
        store = self.store()
        name = self.identifier + '.state.json'
        store.put(name, {}, Budget())
        target = self.root / 'store' / name
        os.link(target, self.root / 'hardlink')
        with self.assertRaises(ValueError):
            store.read(name, Budget())
        (self.root / 'hardlink').unlink()
        target.chmod(0o644)
        with self.assertRaises(ValueError):
            store.read(name, Budget())
        target.unlink()
        target.symlink_to(self.root / 'absent')
        with self.assertRaises(OSError):
            store.read(name, Budget())
        (self.root / 'store' / '.pending-crash').write_text('preserve')
        with self.assertRaises(ValueError):
            store.names(Budget())
        self.assertTrue((self.root / 'store' / '.pending-crash').exists())
        with self.assertRaises(Uncertain):
            store.read(name, Budget(seconds=0))

    def test_fsync_failure_before_and_after_publication(self):
        store = self.store()
        name = self.identifier + '.state.json'
        original = os.fsync
        for failed_call in (1, 2):
            count = [0]
            def fail(fd):
                count[0] += 1
                if count[0] == failed_call:
                    raise OSError('injected durability failure')
                original(fd)
            with patch('provisioning_storage.os.fsync', side_effect=fail):
                with self.assertRaises(OSError):
                    store.put(name, {'version': 1}, Budget())
            if failed_call == 1:
                self.assertFalse((self.root / 'store' / name).exists())
            else:
                self.assertEqual(json.loads(store.read(name, Budget())), {'version': 1})

    def test_staged_tree_metadata_and_nonrecursive_rollback(self):
        directory = Resource(Kind.DIRECTORY, '/var/www/example.test', mode=0o750)
        file = Resource(Kind.FILE, directory.target + '/index.html', mode=0o640, content='safe')
        records = {}
        records[directory.target] = {'signature': self.files.create(directory, records, Budget())}
        self.assertEqual((self.root / directory.target.lstrip('/')).stat().st_mode & 0o777, 0o700)
        records[file.target] = {'signature': self.files.create(file, records, Budget())}
        for item in (file, directory):
            records[item.target]['signature'] = self.files.finish_metadata(item, records[item.target], records, Budget())
        self.files.verify(file, records[file.target], records, Budget())
        records[directory.target]['signature'] = self.files.freeze(directory, records[directory.target], records, Budget())
        self.files.remove(file, records[file.target], records, Budget())
        (self.root / directory.target.lstrip('/') / 'foreign').write_text('retain')
        with self.assertRaises(OSError):
            self.files.remove(directory, records[directory.target], records, Budget())
        self.assertTrue((self.root / directory.target.lstrip('/') / 'foreign').exists())

    def test_dangling_symlink_hardlink_and_changed_contents_are_not_deleted(self):
        item = Resource(Kind.FILE, '/var/www/file', content='original')
        target = self.root / 'var/www/file'
        target.symlink_to(self.root / 'missing')
        with self.assertRaises(MutationRejected):
            self.files.create(item, {}, Budget())
        target.unlink()
        record = {'signature': self.files.create(item, {}, Budget())}
        os.link(target, self.root / 'second')
        with self.assertRaises(ValueError):
            self.files.remove(item, record, {}, Budget())
        (self.root / 'second').unlink()
        target.write_text('external change')
        with self.assertRaises(ValueError):
            self.files.remove(item, record, {}, Budget())
        self.assertEqual(target.read_text(), 'external change')

    def test_unsafe_parent_and_rebound_directory(self):
        item = Resource(Kind.DIRECTORY, '/var/www/site')
        (self.root / 'var/www').chmod(0o777)
        with self.assertRaises(Uncertain):
            self.files.create(item, {}, Budget())
        (self.root / 'var/www').chmod(0o755)
        record = {'signature': self.files.create(item, {}, Budget())}
        (self.root / 'var/www/site').rename(self.root / 'var/www/moved')
        (self.root / 'var/www/site').mkdir(mode=0o700)
        with self.assertRaises(ValueError):
            self.files.create(Resource(Kind.FILE, '/var/www/site/file'), {item.target: record}, Budget())

    def test_default_and_effective_acl(self):
        acl = ('u::rwx', 'g::r-x', 'm::r-x', 'o::---')
        item = Resource(Kind.DIRECTORY, '/var/www/site', mode=0o2750, access_acl=acl, default_acl=acl)
        record = {'signature': self.files.create(item, {}, Budget())}
        record['signature'] = self.files.finish_metadata(item, record, {}, Budget())
        self.assertIn('system.posix_acl_default', record['signature']['xattrs'])
        self.assertEqual(record['signature']['mode'], 0o2750)
        record['signature'] = self.files.freeze(item, record, {}, Budget())
        self.assertEqual(record['signature']['xattrs'], {})
        self.assertEqual(record['signature']['mode'], 0o700)

    def test_profile_compare_replace_rejects_drift(self):
        path = self.root / 'etc/site-manager/managed-profile.json'
        path.write_bytes(b'old')
        path.chmod(0o600)
        baseline = Baseline(self.tree, None)
        with self.assertRaises(ValueError):
            baseline.replace(b'wrong', b'new', Budget())
        self.assertEqual(path.read_bytes(), b'old')
        baseline.replace(b'old', b'new', Budget())
        self.assertEqual(path.read_bytes(), b'new')
        self.assertEqual(path.stat().st_nlink, 1)
        self.assertEqual(path.stat().st_mode & 0o777, 0o600)

    def test_real_adapter_and_commands_have_no_runtime_gate_bypass(self):
        adapter = SystemAdapter()
        with patch('provisioning_system.os.open', side_effect=AssertionError('unexpected syscall')):
            with self.assertRaises(PermissionError):
                with adapter.lock(Budget()):
                    self.fail('gate opened')
            with self.assertRaises(PermissionError):
                adapter.backup_baseline(Budget())
            with self.assertRaises(PermissionError):
                adapter.reload(self.site, False, Budget())
        with self.assertRaises(ValueError):
            command('arbitrary_shell', self.site)
        argv = command('user_create', self.site)
        self.assertEqual(argv[0], '/usr/sbin/useradd')
        self.assertIn('/usr/sbin/nologin', argv)
        self.assertNotIn('--force', argv)


class ProcessAdapterTests(unittest.TestCase):
    def test_useradd_debian_4174_argv(self):
        site = Parameters('example.test', 'static', None, 'public')
        self.assertEqual(command('user_create', site), (
            '/usr/sbin/useradd', '--system', '--no-create-home', '--no-user-group',
            '--no-log-init', '--gid', site.identity, '--home-dir', '/var/lib/sites/example.test',
            '--shell', '/usr/sbin/nologin', '--password', '!',
            '-K', 'SUB_UID_COUNT=0', '-K', 'SUB_GID_COUNT=0', site.identity))

    def test_stderr_allowlist_rejects_secrets_and_log_injection(self):
        known = "configuration error - unknown item 'CREATE_MAIL_SPOOL' (notify administrator)"
        raw = (known + '\npassword=SECRET\nAuthorization: Bearer SECRET\n'
               'root:$y$SECRET:1:0:99999:7:::\n\x1b[31m' + known + '\n' + known + ' SECRET').encode()
        result = diagnostic_stderr(raw)
        self.assertEqual(result, known + '\n[redacted stderr]')

    def test_failed_process_records_bounded_safe_stderr_and_exit(self):
        if os.geteuid() == 0:
            self.skipTest('Non-root subprocess fixtures only')
        site = Parameters('example.test', 'static', None, 'public')
        known = "configuration error - unknown item 'CREATE_MAIL_SPOOL' (notify administrator)"
        payload = known + '\n' + 'SECRET' * 1000
        code = 'import sys; sys.stderr.write(' + repr(payload) + '); sys.exit(3)'
        reports = []
        with patch('provisioning_process.command', return_value=(sys.executable, '-I', '-c', code)):
            with self.assertRaisesRegex(ValueError, '^system_operation_failed$'):
                FixedProcess(reports.append).run('user_create', site, Budget(seconds=3))
        self.assertEqual(len(reports), 1)
        report = reports[0]
        self.assertEqual(report['exit_code'], 3)
        self.assertEqual(report['action'], 'user_create')
        self.assertEqual(report['stderr_bytes'], len(payload.encode()))
        self.assertTrue(report['stderr_truncated'])
        self.assertLessEqual(len(report['stderr']), STDERR_LIMIT)
        self.assertNotIn('SECRET', json.dumps(report))
        self.assertIn(known, report['stderr'])

    def test_spawn_and_diagnostic_write_failures_are_not_success(self):
        site = Parameters('example.test', 'static', None, 'public')
        reports = []
        with patch('provisioning_process.subprocess.Popen', side_effect=OSError(13, 'SECRET')):
            with self.assertRaises(OSError):
                FixedProcess(reports.append).run('user_create', site, Budget())
        self.assertEqual(reports[0]['errno'], 13)
        self.assertNotIn('SECRET', json.dumps(reports))
        def warning(argv, budget, stderr, report):
            stderr.extend(b'SECRET')
            report['stderr_bytes'] = 6
        def unavailable(report):
            raise OSError('audit unavailable')
        with patch('provisioning_process.FixedProcess._run', side_effect=warning):
            with self.assertRaisesRegex(OSError, 'audit unavailable'):
                FixedProcess(unavailable).run('user_create', site, Budget())

    def test_bounded_output_timeout_and_nonzero_exit(self):
        if os.geteuid() == 0:
            self.skipTest('Non-root subprocess fixtures only')
        site = Parameters('example.test', 'static', None, 'public')
        for code, seconds in [('print("x" * 70000)', 3), ('import time; time.sleep(10)', .1), ('raise SystemExit(7)', 3)]:
            with self.subTest(code=code):
                with patch('provisioning_process.command', return_value=(sys.executable, '-I', '-c', code)):
                    with self.assertRaises((ValueError, Uncertain)):
                        reports = []
                        FixedProcess(reports.append).run('nginx_validate', site, Budget(seconds=seconds))
                    self.assertEqual(len(reports), 1)
                    self.assertEqual(reports[0]['status'], 'failed')

    def test_clean_environment_and_success(self):
        if os.geteuid() == 0:
            self.skipTest('Non-root subprocess fixtures only')
        site = Parameters('example.test', 'static', None, 'public')
        code = 'import os; assert "INJECTED" not in os.environ; assert os.getcwd() == "/"'
        with patch.dict(os.environ, {'INJECTED': 'untrusted'}):
            with patch('provisioning_process.command', return_value=(sys.executable, '-I', '-c', code)):
                FixedProcess().run('nginx_validate', site, Budget(seconds=3))

class AccountBaselineTests(unittest.TestCase):
    setUp = SystemExecutorTests.setUp
    tree = SystemExecutorTests.tree

    def configuration(self):
        from provisioning_accounts import rows, without
        directories = ('etc/nginx/sites-available', 'etc/nginx/sites-enabled', 'etc/php/8.4/fpm/pool.d')
        for path in directories:
            (self.root / path).mkdir(parents=True, exist_ok=True)
        content = {
            '/etc/machine-id': '1' * 32 + '\n',
            '/etc/nsswitch.conf': 'passwd: files\ngroup: files\n',
            '/etc/passwd': 'root:x:0:0:root:/root:/bin/sh\nweb:x:1000:1000::/var/www/web:/bin/bash\n',
            '/etc/group': 'root:x:0:\nweb:x:1000:\n',
            '/etc/shadow': 'root:!:20000:0:99999:7:::\nweb:!:20000:0:99999:7:::\n',
            '/etc/gshadow': 'root:!::\nweb:!::\n',
        }
        for path, raw in content.items():
            (self.root / path.lstrip('/')).write_text(raw)
            (self.root / path.lstrip('/')).chmod(0o600)
        profile = {'version': 2, 'policy': 'debian13-managed-v1', 'scope': 'managed_preflight',
                   'machine_id': '1' * 32, 'php_masters': ['8.4'],
                   'prerequisites': {'fixed_layout': True, 'resource_budget_reviewed': True},
                   'baseline': {'files': {p: digest(content[p].encode()) for p in
                                ('/etc/machine-id', '/etc/nsswitch.conf', '/etc/passwd', '/etc/group')},
                                'directories': {'/' + p: [] for p in directories}, 'links': {}}}
        profile_file = self.root / 'etc/site-manager/managed-profile.json'
        profile_file.write_bytes(encode(profile))
        profile_file.chmod(0o600)
        test = self
        class FixtureProcess:
            def run(self, action, site, budget):
                values = {
                    'group_create': {'/etc/group': f'{site.identity}:x:500:\n', '/etc/gshadow': f'{site.identity}:!::\n'},
                    'user_create': {'/etc/passwd': f'{site.identity}:x:501:500::/var/lib/sites/{site.domain_ascii}:/usr/sbin/nologin\n',
                                    '/etc/shadow': f'{site.identity}:!:20000:0:99999:7:::\n'},
                }
                if action.endswith('_create'):
                    for path, row in values[action].items():
                        target = test.root / path.lstrip('/')
                        target.write_bytes(target.read_bytes() + row.encode())
                else:
                    for path in values[action.replace('_remove', '_create')]:
                        target = test.root / path.lstrip('/')
                        target.write_bytes(without(target.read_bytes(), site.identity))
        accounts = Accounts(self.tree, FixtureProcess())
        return accounts, Baseline(self.tree, accounts), profile_file

    def provision_fixture(self):
        accounts, baseline, profile = self.configuration()
        original = profile.read_bytes()
        backup = baseline.backup(Budget())
        actions = resources(self.site)
        records = {}
        for index in (0, 1):
            records[str(index)] = {'account': accounts.create(actions[index], self.site, Budget())}
        for item in actions:
            if item.target.startswith('/etc/nginx/'):
                target = self.root / item.target.lstrip('/')
                if item.kind == Kind.SYMLINK:
                    target.symlink_to(item.content)
                else:
                    target.write_text(item.content)
                    target.chmod(0o600)
        return accounts, baseline, profile, original, backup, actions, records

    def test_exact_delta_cas_and_inverse_rollback(self):
        accounts, baseline, profile, original, backup, actions, records = self.provision_fixture()
        checksum = baseline.update(backup, self.site, actions, records, Budget())
        self.assertEqual(digest(profile.read_bytes()), checksum)
        self.assertNotEqual(profile.read_bytes(), original)
        for item in reversed(actions):
            if item.target.startswith('/etc/nginx/'):
                (self.root / item.target.lstrip('/')).unlink()
        accounts.remove(actions[1], records['1']['account'], self.site, Budget())
        accounts.remove(actions[0], records['0']['account'], self.site, Budget())
        baseline.restore(backup, checksum, Budget())
        self.assertEqual(profile.read_bytes(), original)

    def test_foreign_account_and_include_drift_not_adopted(self):
        accounts, baseline, profile, original, backup, actions, records = self.provision_fixture()
        foreign = self.root / 'etc/nginx/sites-available/foreign.conf'
        foreign.write_text('external')
        with self.assertRaises(ValueError):
            baseline.update(backup, self.site, actions, records, Budget())
        self.assertEqual(profile.read_bytes(), original)
        foreign.unlink()
        passwd = self.root / 'etc/passwd'
        passwd.write_bytes(passwd.read_bytes().replace(b'root:/root', b'changed:/root'))
        with self.assertRaises(ValueError):
            baseline.update(backup, self.site, actions, records, Budget())
        self.assertEqual(profile.read_bytes(), original)

    def test_changed_identity_is_not_removed(self):
        accounts, baseline, profile, original, backup, actions, records = self.provision_fixture()
        passwd = self.root / 'etc/passwd'
        passwd.write_bytes(passwd.read_bytes().replace(b'/usr/sbin/nologin', b'/bin/sh'))
        with self.assertRaises(ValueError):
            accounts.remove(actions[1], records['1']['account'], self.site, Budget())
        self.assertIn(b'/bin/sh', passwd.read_bytes())
