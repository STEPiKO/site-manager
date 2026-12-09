"""Dispatch/admission contract, без root, ICU dlopen, sudo и system mutations."""
import json
import pathlib
import sys
import unittest
from contextlib import contextmanager
from unittest.mock import patch

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'helper'))
import provisioning_dispatch as dispatch
from provisioning_authority import Authority, approved
from provisioning_icu import binding
from provisioning_executor import Admission, required_checks
from preflight_protocol import Parameters, decode_response
from preflight_observers import Observation, State, Uncertain, ascii_alias
from provisioning_preflight import collect
from executor_fake import MemoryAdapter
import test_profile as fixtures


class DispatchTests(unittest.TestCase):
    site = Parameters('example.test', 'static', None, 'public')

    def request(self, operation='site.create', **extra):
        from dataclasses import asdict
        return json.dumps({'version': 2, 'operation': operation, 'parameters': asdict(self.site), 'dry_run': False, **extra}).encode()

    def test_strict_schema_and_fixed_allowlist(self):
        for raw in (b'{"version":2,"version":2}', self.request('nginx.reload'), self.request(extra=True),
                    self.request(parameters={'domain_ascii': 'example.test', 'driver': 'static', 'php_version': None, 'document_root': '../x'}),
                    self.request(parameters={'command': 'id'}), self.request(version=True), b'x' * 8193,
                    self.request('site.recover', parameters={'operation_id': '../path'})):
            with self.subTest(raw=raw[:90]):
                with self.assertRaises((ValueError, TypeError)):
                    dispatch.parse(raw)
        self.assertEqual(dispatch.parse(self.request())[0], 'site.create')
        self.assertEqual(dispatch.parse(self.request('site.recover', parameters={'operation_id': 'a' * 32}))[1], 'a' * 32)

    # Закрытый gate моделируется независимо от approvals конкретной VM.
    @patch('provisioning_authority.APPROVED', {'icu': None, 'commands': None, 'execution': None})
    def test_closed_approvals_do_not_open_native_binding_or_executor(self):
        self.assertFalse(approved())
        with patch('builtins.__import__', side_effect=AssertionError('unexpected import')):
            with self.assertRaises(PermissionError):
                binding(Authority())
        with patch('provisioning_system.SystemAdapter.lock', side_effect=AssertionError('unexpected mutation')):
            result = dispatch.execute(self.request(), 'b' * 32)
        self.assertEqual(result['status'], 'blocked')
        self.assertFalse(result['execution_supported'])
        self.assertIsNone(result['operation_id'])

    def test_dispatch_with_fixture_authority_creates_second_site_and_recovers(self):
        adapter = MemoryAdapter()
        with patch('provisioning_authority.approved', return_value=True), patch('provisioning_system.SystemAdapter', return_value=adapter):
            first = dispatch.execute(self.request(), 'a' * 32)
            self.assertEqual(first['status'], 'completed')
            second = dispatch.execute(self.request(parameters={'domain_ascii': 'second.test', 'driver': 'static', 'php_version': None, 'document_root': 'public'}), 'b' * 32)
            self.assertEqual(second['status'], 'completed')
            self.assertEqual(len(adapter.journals), 2)
            recovered = dispatch.execute(self.request('site.recover', parameters={'operation_id': 'a' * 32}), 'c' * 32)
            self.assertEqual(recovered['status'], 'completed')
            self.assertEqual(recovered['correlation_id'], 'c' * 32)
            self.assertEqual(recovered['operation_id'], 'a' * 32)

    def test_readonly_dispatch_blocks_unresolved_journal(self):
        class Fixture(MemoryAdapter):
            @contextmanager
            def lock(self, budget, *, read_only=False):
                self.read_only = read_only
                with super().lock(budget):
                    yield
            def unresolved(self):
                return True
        adapter = Fixture()
        with patch('provisioning_system.SystemAdapter', return_value=adapter):
            response = dispatch.execute(self.request('site.preflight'), 'b' * 32)
        self.assertTrue(adapter.read_only)
        self.assertEqual(response['readiness'], 'blocked')
        decode_response(json.dumps(response).encode())
        self.assertEqual(adapter.objects, {})


class AuthoritativeTests(unittest.TestCase):
    write = fixtures.ManagedProfileTests.write
    tree = fixtures.ManagedProfileTests.tree
    profile84 = fixtures.ManagedProfileTests.profile84
    save = fixtures.ManagedProfileTests.save

    def setUp(self):
        fixtures.ManagedProfileTests.setUp(self)
        # Подготовленный managed host обязан иметь доверенный parent сокетов.
        socket_parent = self.base / 'run/site-manager'
        socket_parent.mkdir()
        socket_parent.chmod(0o755)

    def authority(self):
        class FixtureAuthority:
            document = {'php_masters': ['8.4']}
            def require(self):
                pass
        return FixtureAuthority()

    def test_missing_descendant_has_explicit_dependency_proof(self):
        with patch('provisioning_preflight.binding', return_value=ascii_alias):
            result = collect(self.tree(), self.parameters, self.authority())
        rows = {c.id: c for c in result.checks}
        self.assertEqual(rows['fs.document_root'].state, State.CLEAR)
        self.assertEqual(rows['fs.document_root'].reason_code, 'dependent_on_exclusive_source_create')
        self.assertTrue(result.ready(self.parameters), [(c.id, c.state, c.reason_code) for c in result.checks if c.state != State.CLEAR])

    def test_authoritative_debian_default_vhost_ascii_and_idn(self):
        import hashlib
        path = '/etc/nginx/sites-available/default'
        content = ('server { listen 80 default_server; listen [::]:80 default_server; '
                   'root /var/www/html; index index.html index.htm index.nginx-debian.html; '
                   'server_name _; location / { try_files $uri $uri/ =404; } }')
        self.write(path.lstrip('/'), content)
        self.profile['baseline']['files'][path] = hashlib.sha256(content.encode()).hexdigest()
        self.save()
        for domain in ('executor-first.test', 'xn--e1afmkfd.executor.test'):
            with self.subTest(domain=domain):
                site = Parameters(domain, 'php', '8.4', 'public')
                # Stub уже approved ICU, без dlopen; предмет теста — Nginx observer.
                with patch('provisioning_preflight.binding', return_value=lambda value: value):
                    result = collect(self.tree(), site, self.authority())
                rows = {check.id: check for check in result.checks}
                self.assertEqual(State.CLEAR, rows['nginx.declared_graph'].state)
                self.assertEqual(State.CLEAR, rows['nginx.domain'].state)
                self.assertEqual('nginx_domain_absent', rows['nginx.domain'].reason_code)

    def test_missing_socket_parent_blocks_despite_document_root_dependency(self):
        (self.base / 'run/site-manager').rmdir()
        with patch('provisioning_preflight.binding', return_value=ascii_alias):
            result = collect(self.tree(), self.parameters, self.authority())
        rows = {c.id: c for c in result.checks}
        self.assertEqual(rows['fs.document_root'].state, State.CLEAR)
        self.assertEqual(rows['fs.fpm_socket'].state, State.UNKNOWN)
        self.assertEqual(rows['fs.fpm_socket'].reason_code, 'parent_missing')
        self.assertFalse(result.ready(self.parameters))

    def test_conflict_drift_and_missing_parent_never_become_ready(self):
        (self.base / 'var/www' / self.parameters.domain_ascii).mkdir()
        with patch('provisioning_preflight.binding', return_value=ascii_alias):
            result = collect(self.tree(), self.parameters, self.authority())
        self.assertFalse(result.ready(self.parameters))
        self.assertEqual(next(c for c in result.checks if c.id == 'fs.source').state, State.CONFLICT)
        (self.base / 'var/www' / self.parameters.domain_ascii).rmdir()
        (self.base / 'var/www').rename(self.base / 'var/www-unavailable')
        with patch('provisioning_preflight.binding', return_value=ascii_alias):
            result = collect(self.tree(), self.parameters, self.authority())
        self.assertFalse(result.ready(self.parameters))
        self.assertEqual(next(c for c in result.checks if c.id == 'fs.document_root').state, State.UNKNOWN)

    def test_pending_icu_retains_blocked_and_no_unknown_suppression(self):
        result = collect(self.tree(), self.parameters, Authority())
        self.assertFalse(result.ready(self.parameters))
        self.assertEqual(next(c for c in result.checks if c.id == 'idna').state, State.UNKNOWN)
        self.write('etc/nginx/nginx.conf', 'unsupported_directive on;')
        with patch('provisioning_preflight.binding', return_value=ascii_alias):
            result = collect(self.tree(), self.parameters, self.authority())
        self.assertFalse(result.ready(self.parameters))
        self.assertTrue(any(c.state == State.UNKNOWN and c.id.startswith('nginx.') for c in result.checks))

class EntrypointDeadlineTests(unittest.TestCase):
    def test_full_main_stalled_stdin_and_audit_failure(self):
        import os
        import subprocess
        import tempfile
        import time
        if os.geteuid() == 0:
            self.skipTest('Non-root subprocess fixture only')
        with tempfile.TemporaryDirectory() as temporary:
            for fail_audit in (False, True):
                audit_path = str(pathlib.Path(temporary) / ('failure' if fail_audit else 'events'))
                code = f'''import sys, os, json
sys.path.insert(0, {str(ROOT / 'helper')!r})
import provisioning_dispatch as d
import helper
from unittest.mock import patch
def audit(*args, **kwargs):
    if {fail_audit!r}:
        raise OSError('audit unavailable')
    with open({audit_path!r}, 'a') as log:
        log.write(json.dumps({{'id': args[0], 'status': args[2], 'event': args[5] if len(args) > 5 else 'finish'}}) + '\\n')
d.DEADLINE = .4
d.trusted_sources = lambda: None
helper.audit = audit
with patch('os.geteuid', return_value=0):
    raise SystemExit(d.main())
'''
                started = time.monotonic()
                process = subprocess.Popen([sys.executable, '-I', '-B', '-c', code], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
                try:
                    process.wait(timeout=3)
                    output = process.stdout.read(65537)
                    self.assertLess(time.monotonic() - started, 3)
                    if fail_audit:
                        self.assertNotEqual(process.returncode, 0)
                        self.assertEqual(output, b'')
                    else:
                        self.assertGreaterEqual(time.monotonic() - started, .25)
                        self.assertEqual(json.loads(output)['status'], 'timeout')
                        events = [json.loads(row) for row in pathlib.Path(audit_path).read_text().splitlines()]
                        self.assertEqual([row['event'] for row in events], ['start', 'finish'])
                        self.assertEqual(events[0]['id'], events[1]['id'])
                finally:
                    if process.poll() is None:
                        process.kill()
                    process.wait(timeout=2)
                    process.stdin.close()
                    process.stdout.close()
                    process.stderr.close()

class AuthorityManifestTests(unittest.TestCase):
    def test_pins_do_not_allow_drift_or_managed_directory_recapture(self):
        import hashlib
        import os
        import platform
        import tempfile
        from provisioning_authority import AUTHORITY_PATH
        from preflight_observers import Budget, DescriptorTree
        sys.path.insert(0, str(ROOT / 'tests/fixtures'))
        from mount_environment import controlled_mounts
        architecture = platform.machine()
        if architecture not in ('x86_64', 'aarch64'):
            self.skipTest('Linux ABI fixtures')
        # Fixture моделирует очищенное окружение dispatch, не окружение Laradock.
        environment = patch.dict(os.environ, {}, clear=True)
        environment.start()
        self.addCleanup(environment.stop)
        triplet = 'x86_64-linux-gnu' if architecture == 'x86_64' else 'aarch64-linux-gnu'
        library = '/usr/lib/' + triplet + '/libicuuc.so.76.1'
        names = [library, '/usr/sbin/nginx', '/usr/sbin/useradd', '/usr/sbin/groupadd', '/usr/sbin/userdel',
                 '/usr/sbin/groupdel', '/usr/bin/systemctl', '/usr/bin/python3', '/etc/nginx/nginx.conf',
                 '/etc/nsswitch.conf', '/etc/ld.so.conf', '/etc/php/8.4/fpm/php.ini',
                 '/etc/php/8.4/fpm/php-fpm.conf', '/usr/lib/systemd/system/nginx.service',
                 '/usr/lib/systemd/system/php8.4-fpm.service', '/etc/login.defs',
                 '/etc/default/useradd', '/usr/sbin/php-fpm8.4']
        old_umask = os.umask(0o022)
        self.addCleanup(os.umask, old_umask)
        with tempfile.TemporaryDirectory() as temporary:
            root = pathlib.Path(temporary)
            for path in names + ['/etc/machine-id', AUTHORITY_PATH]:
                file = root / path.lstrip('/')
                file.parent.mkdir(parents=True, exist_ok=True)
                file.write_bytes(b'fixture')
                file.chmod(0o755 if path.startswith('/usr/') and not path.endswith('.service') else 0o644)
            (root / 'run').mkdir()
            (root / 'etc/machine-id').write_text('1' * 32)
            value = {'version': 2, 'policy': 'debian13-admin-v2', 'machine_id': '1' * 32,
                     'architecture': architecture, 'icu_library': library, 'php_masters': ['8.4'],
                     'trusted_files': [path for path in names if path.startswith('/usr/') and not path.endswith('.service')],
                     'files': {path: hashlib.sha256(b'fixture').hexdigest() for path in names if path.startswith('/etc/') or path.endswith('.service')},
                     'directories': {'/etc/default': ['useradd']}, 'links': {}, 'absent': ['/etc/ld.so.preload', '/etc/nginx/modules-enabled', '/etc/ld.so.conf.d',
                                '/etc/shadow-maint', '/etc/pam.d', '/etc/php/8.4/fpm/conf.d',
                                '/etc/systemd/system/nginx.service.d', '/etc/systemd/system/php8.4-fpm.service.d',
                                '/etc/systemd/system/nginx.service', '/etc/systemd/system/php8.4-fpm.service',
                                '/etc/systemd/system/service.d']}
            (root / 'etc/systemd/system').mkdir(parents=True)
            anchor = os.open(root, os.O_RDONLY | os.O_DIRECTORY)
            try:
                def verify():
                    raw = json.dumps(value).encode()
                    (root / AUTHORITY_PATH.lstrip('/')).write_bytes(raw)
                    checksum = hashlib.sha256(raw).hexdigest()
                    budget = Budget()
                    tree = DescriptorTree(anchor, budget, trusted_uid=os.getuid(), mounts=controlled_mounts(budget))
                    try:
                        with patch('provisioning_authority.APPROVED', {'icu': checksum, 'commands': checksum, 'execution': checksum}):
                            return Authority().verify(tree)
                    finally:
                        tree.close()
                self.assertTrue(verify().validated)
                common = '/etc/systemd/system/service.d'
                directory = root / common.lstrip('/')
                dropin_path = common + '/10-managed.conf'
                dropin = root / dropin_path.lstrip('/')
                # Отсутствие coverage не заменяет утверждённое отсутствие.
                value['absent'].remove(common)
                with self.assertRaisesRegex(Uncertain, '^authority_extension_scope_incomplete$'):
                    verify()
                value['absent'].append(common)
                directory.mkdir()
                dropin.write_bytes(b'[Service]\nUMask=0077\n')
                with self.subTest(drift='appearance_after_approved_absence'):
                    with self.assertRaises(Uncertain):
                        verify()
                value['absent'].remove(common)
                value['directories'][common] = ['10-managed.conf']
                with self.assertRaisesRegex(Uncertain, '^authority_service_dropin_content_incomplete$'):
                    verify()
                original = dropin.read_bytes()
                value['files'][dropin_path] = hashlib.sha256(original).hexdigest()
                self.assertTrue(verify().validated)
                # Manifest и approval digest остаются прежними при filesystem drift.
                dropin.write_bytes(b'[Service]\nUMask=0000\n')
                with self.subTest(drift='content_change'):
                    with self.assertRaisesRegex(Uncertain, '^authority_file_drift$'):
                        verify()
                dropin.write_bytes(original)
                extra = directory / '20-extra.conf'
                extra.write_bytes(original)
                with self.subTest(drift='new_member'):
                    with self.assertRaisesRegex(Uncertain, '^authority_membership_drift$'):
                        verify()
                extra.unlink()
                dropin.unlink()
                with self.subTest(drift='removed_member'):
                    with self.assertRaises((Uncertain, FileNotFoundError)):
                        verify()
                directory.rmdir()
                with self.subTest(drift='removed_directory'):
                    with self.assertRaises((Uncertain, FileNotFoundError)):
                        verify()
                del value['files'][dropin_path]
                del value['directories'][common]
                value['absent'].append(common)
                self.assertTrue(verify().validated)
                # Package binary updates разрешены внутри TCB, admin drift — нет.
                (root / 'usr/sbin/nginx').write_bytes(b'package update')
                self.assertTrue(verify().validated)
                (root / 'etc/nginx/nginx.conf').write_bytes(b'drift')
                with self.assertRaises(Uncertain):
                    verify()
                (root / 'etc/nginx/nginx.conf').write_bytes(b'fixture')
                (root / 'usr/sbin/nginx').chmod(0o666)
                with self.assertRaises(Uncertain):
                    verify()
                (root / 'usr/sbin/nginx').chmod(0o755)
                with patch.dict(os.environ, {'LD_PRELOAD': '/tmp/untrusted.so'}):
                    with self.assertRaisesRegex(Uncertain, '^loader_override$'):
                        verify()
                value['version'] = 1
                with self.assertRaises(Uncertain):
                    verify()
                value['version'] = 2
                # usr-merge alias проверяется как link, target — через descriptors.
                (root / 'lib').symlink_to('usr/lib')
                value['links']['/lib'] = 'usr/lib'
                value['directories']['/usr/lib'] = sorted([triplet, 'systemd'])
                self.assertTrue(verify().validated)
                (root / 'lib').unlink()
                (root / 'lib').symlink_to('/tmp')
                with self.assertRaises(Uncertain):
                    verify()
                (root / 'lib').unlink()
                del value['links']['/lib']
                value['directories']['/etc/nginx/sites-enabled'] = []
                with self.assertRaises(Uncertain):
                    verify()
            finally:
                os.close(anchor)
