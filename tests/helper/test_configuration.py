import json
import os
import stat
import shutil
import unittest
from unittest.mock import patch

import test_observers as fixtures
from preflight_configuration import Nginx, Fpm, IncludeGraph, MANAGED_POOL, configuration
from preflight_observers import State, Uncertain, observe
from preflight_protocol import Parameters, decode_response
from configuration_environment import configuration_files


class ConfigurationTests(unittest.TestCase):
    write = fixtures.ObserverTests.write
    tree = fixtures.ObserverTests.tree

    def setUp(self):
        fixtures.ObserverTests.setUp(self)
        configuration_files(self.base)

    def nginx(self):
        return {check.id: check for check in Nginx(self.tree(), self.parameters).inspect()}

    def fpm(self, version='8.5'):
        return {check.id: check for check in Fpm(self.tree(), self.parameters, version).inspect()}

    def expect_nginx(self, code):
        with self.assertRaisesRegex(Uncertain, '^' + code + '$'): self.nginx()

    def test_supported_layout_evidence_and_offline(self):
        before = {str(path): path.read_bytes() for path in self.base.rglob('*') if path.is_file() and not path.is_symlink()}
        checks = self.nginx()
        self.assertEqual(State.CLEAR, checks['nginx.domain'].state)
        self.assertEqual(State.UNKNOWN, checks['nginx.loaded_state'].state)
        self.assertEqual(State.CLEAR, self.fpm()['fpm.8.5.process_max'].state)
        self.assertEqual(State.UNKNOWN, self.fpm()['fpm.8.5.ram'].state)
        raw = observe(self.parameters, 'b'*32, self.tree())
        result = decode_response(raw)
        self.assertEqual('blocked', result['readiness'])
        self.assertIsNone(result['snapshot'])
        rows = {row['id']: row for row in result['checks']}
        self.assertEqual('clear', rows['nginx.declared_graph']['state'])
        self.assertEqual('clear', rows['fpm.8.4.process_max']['state'])
        self.assertEqual('clear', rows['fpm.8.5.process_max']['state'])
        self.assertNotIn(b'sandbox', raw)
        self.assertNotIn(b'/etc/', raw)
        self.assertEqual(before, {str(path): path.read_bytes() for path in self.base.rglob('*') if path.is_file() and not path.is_symlink()})

    def test_include_cycles_duplicates_and_missing(self):
        path = 'etc/nginx/conf.d/test.conf'
        for value, code in [('include conf.d/test.conf;', 'config_include_cycle'),
                            ('include mime.types;', 'config_duplicate_include')]:
            with self.subTest(code=code):
                self.write(path, value)
                self.expect_nginx(code)
        self.write(path, 'include absent.conf;')
        checks = configuration(self.tree(), self.parameters)
        self.assertIn('required_file_missing', [check.reason_code for check in checks])

    def test_globs_and_dynamic_patterns(self):
        self.write('etc/nginx/conf.d/ignored.txt', 'unsupported directive;')
        self.assertEqual(State.CLEAR, self.nginx()['nginx.domain'].state)
        for value in ('conf.d/?.conf', 'conf.d/[a].conf', '$prefix/*.conf', 'conf*/x.conf', '../other.conf'):
            with self.subTest(value=value):
                self.write('etc/nginx/conf.d/include.conf', 'include ' + value + ';')
                with self.assertRaises(Uncertain): self.nginx()
        (self.base/'etc/nginx/conf.d/include.conf').unlink()
        self.write('etc/nginx/conf.d/.hidden', 'ignored')
        self.expect_nginx('config_include_path_unsupported')

    def test_symlink_escape_chain_and_target_trust(self):
        path = self.base/'etc/nginx/sites-enabled/sandbox.test.conf'
        for target in ('/tmp/site.conf', '../../passwd', '../sites-available/../nginx.conf'):
            path.unlink(); path.symlink_to(target)
            with self.subTest(target=target):
                with self.assertRaises(Uncertain): self.nginx()
        path.unlink(); path.symlink_to('/etc/nginx/sites-available/sandbox.test.conf')
        self.assertEqual(State.CLEAR, self.nginx()['nginx.domain'].state)
        target = self.base/'etc/nginx/sites-available/sandbox.test.conf'
        target.chmod(0o666)
        self.expect_nginx('untrusted_metadata')
        target.chmod(0o644)
        target.rename(target.with_name('real.conf'))
        target.symlink_to('real.conf')
        self.expect_nginx('untrusted_symlink')
        target.unlink(); os.link(target.with_name('real.conf'), target)
        self.expect_nginx('untrusted_hardlink')

    def test_syntax_comments_quotes_and_unsupported(self):
        path = 'etc/nginx/conf.d/test.conf'
        self.write(path, '# comment\nserver { listen 80; server_name "other.test"; return 200 "text; # { }"; }')
        self.assertEqual(State.CLEAR, self.nginx()['nginx.domain'].state)
        for value in ('server {', 'server_name example.com', 'server { server_name "bad; }',
                      'map $x $y { default x; }', 'server { strange directive; }',
                      'server { root $variable; }', 'server { server_name a.test; server_name b.test; }'):
            with self.subTest(value=value):
                self.write(path, value)
                with self.assertRaises(Uncertain): self.nginx()
        self.write(path, 'load_module /usr/lib/nginx/modules/ngx_http_perl_module.so;')
        self.expect_nginx('nginx_dynamic_module_unsupported')

    def test_names_wildcards_regex_and_ambiguity(self):
        path = 'etc/nginx/conf.d/test.conf'
        for name, state in [('EXAMPLE.COM.', State.CONFLICT), ('example.*', State.CONFLICT),
                            ('.example.com', State.CONFLICT), ('*.example.com', State.CLEAR),
                            ('~^example', State.UNKNOWN), ('пример.рф', State.UNKNOWN),
                            ('xn--e1afmkfd.xn--p1ai', State.UNKNOWN)]:
            with self.subTest(name=name):
                self.write(path, f'server {{ listen 80; server_name {name}; }}')
                self.assertEqual(state, self.nginx()['nginx.domain'].state)
        self.parameters = Parameters('sub.example.com', 'php', '8.4', 'public')
        self.write(path, 'server { listen 80; server_name *.example.com; }')
        self.assertEqual(State.CONFLICT, self.nginx()['nginx.domain'].state)
        self.write(path, 'server { server_name sandbox.test; }')
        self.assertEqual(State.UNKNOWN, self.nginx()['nginx.domain'].state)
        self.write(path, 'server { listen 80 default_server; }')
        self.assertEqual(State.UNKNOWN, self.nginx()['nginx.domain'].state)

    def test_debian_default_vhost_names_ascii_and_idn(self):
        default = ('server { listen 80 default_server; listen [::]:80 default_server; '
                   'root /var/www/html; index index.html index.htm index.nginx-debian.html; '
                   'server_name _; location / { try_files $uri $uri/ =404; } }')
        self.write('etc/nginx/sites-available/default', default)
        for domain in ('executor-first.test', 'xn--e1afmkfd.executor.test'):
            with self.subTest(domain=domain):
                self.parameters = Parameters(domain, 'php', '8.4', 'public')
                checks = self.nginx()
                self.assertEqual(State.CLEAR, checks['nginx.declared_graph'].state)
                self.assertEqual(State.CLEAR, checks['nginx.domain'].state)
                self.assertEqual('nginx_domain_absent', checks['nginx.domain'].reason_code)
                for name, expected in ((domain, State.CONFLICT), ('*.test', State.UNKNOWN),
                                       ('*.executor.test', State.CONFLICT if '.executor.' in domain else State.CLEAR),
                                       ('~^executor', State.UNKNOWN)):
                    self.write('etc/nginx/conf.d/test.conf',
                               f'server {{ listen 80; server_name {name}; }}')
                    self.assertEqual(expected, self.nginx()['nginx.domain'].state)
                (self.base / 'etc/nginx/conf.d/test.conf').unlink()
        self.write('etc/nginx/conf.d/test.conf',
                   'server { listen 80 default_server; server_name _; }')
        self.assertEqual(State.UNKNOWN, self.nginx()['nginx.domain'].state)
        self.write('etc/nginx/sites-available/default', default.replace('server_name _;', 'strange directive;'))
        self.expect_nginx('nginx_directive_unsupported')

    def test_graph_and_symlink_races(self):
        for change in ('file', 'glob', 'symlink'):
            with self.subTest(change=change):
                tree = self.tree()
                Nginx(tree, self.parameters).inspect()
                if change == 'file':
                    with (self.base/'etc/nginx/nginx.conf').open('a') as stream: stream.write('\n# changed\n')
                elif change == 'glob': self.write('etc/nginx/conf.d/new.conf', '# changed')
                else:
                    path = self.base/'etc/nginx/sites-enabled/default'
                    path.unlink(); path.symlink_to('../sites-available/sandbox.test.conf')
                with self.assertRaises(Uncertain): tree.validate()
        tree = self.tree()
        with patch.object(tree, 'validate', side_effect=Uncertain('snapshot_changed')):
            result = json.loads(observe(self.parameters, 'a'*32, tree))
        for row in result['checks']:
            if row['id'].startswith(('nginx.', 'fpm.')):
                self.assertEqual('unknown', row['state'])
                self.assertEqual([], row['evidence'])

    def test_pool_duplicates_sockets_identity_and_unsupported(self):
        path = 'etc/php/8.5/fpm/pool.d/zzz.conf'
        original = (self.base/'etc/php/8.5/fpm/pool.d/sandbox.conf').read_text()
        for content, code in [(original, 'fpm_duplicate_pool'), (original.replace('[sandbox]', '[other]'), 'fpm_duplicate_socket'),
                              ('[other]\nunknown=value\n', 'fpm_directive_unsupported')]:
            with self.subTest(code=code):
                self.write(path, content)
                with self.assertRaisesRegex(Uncertain, code): self.fpm()
        self.write(path, original.replace('sandbox', self.parameters.identity).replace('php8.5-fpm-', 'php8.4-fpm-'))
        self.assertEqual(State.CONFLICT, self.fpm()['fpm.8.5.identity'].state)

    def test_effective_global_overrides_and_resource_policy(self):
        main = 'etc/php/8.5/fpm/php-fpm.conf'
        self.write(main, '[global]\nprocess.max=2\ninclude=/etc/php/8.5/fpm/limits.conf\ninclude=/etc/php/8.5/fpm/pool.d/*.conf\n')
        self.write('etc/php/8.5/fpm/limits.conf', '[global]\nprocess.max=8\nprocess.max="4" ; override\n')
        self.assertEqual(State.CLEAR, self.fpm()['fpm.8.5.process_max'].state)
        # Сумма 5+4 превышает 4, но global cap ограничивает master.
        self.assertEqual(4, MANAGED_POOL.process_max)
        self.assertEqual(('ondemand', 4, '30s', 500, '256M'), (MANAGED_POOL.pm, MANAGED_POOL.max_children, MANAGED_POOL.idle_timeout, MANAGED_POOL.max_requests, MANAGED_POOL.memory_limit))
        for value in ('', 'process.max=0', 'process.max=8'):
            self.write('etc/php/8.5/fpm/limits.conf', '[global]\n' + value)
            self.assertEqual(State.UNKNOWN, self.fpm()['fpm.8.5.process_max'].state)
        self.write('etc/php/8.5/fpm/limits.conf', '[global]\nprocess.max=invalid\n')
        with self.assertRaisesRegex(Uncertain, 'fpm_parameter_unverified'): self.fpm()
        self.write('etc/php/8.5/fpm/limits.conf', '[global]\nprocess.max=4\n')
        with (self.base/main).open('a') as stream: stream.write('process.max=4\n')
        with self.assertRaisesRegex(Uncertain, 'fpm_directive_unsupported'): self.fpm()

    def test_fpm_cycles_coverage_syntax_and_limits(self):
        main = 'etc/php/8.5/fpm/php-fpm.conf'
        self.write(main, '[global]\ninclude=/etc/php/8.5/fpm/php-fpm.conf\n')
        with self.assertRaisesRegex(Uncertain, 'config_include_cycle'): self.fpm()
        self.write(main, '[global]\nprocess.max=4\n')
        with self.assertRaisesRegex(Uncertain, 'fpm_coverage_unconfirmed'): self.fpm()
        for value in ('[global', 'unknown=1', 'process.max=${LIMIT}', 'include=pool.d/*.conf', 'process.max="4" garbage'):
            self.write(main, '[global]\n' + value)
            with self.assertRaises(Uncertain): self.fpm()
        for options in ({'max_entries': 20}, {'max_bytes': 100}, {'max_depth': 2}, {'max_fds': 10}):
            with self.subTest(options=options):
                with self.assertRaises(Uncertain): Nginx(self.tree(**options), self.parameters).inspect()
        graph = IncludeGraph(self.tree(), '/etc/nginx')
        graph.count = 64
        with self.assertRaisesRegex(Uncertain, 'config_file_limit'): graph.enter('/etc/nginx/nginx.conf')

    def test_fpm_overrides_glob_order_and_parameter_validation(self):
        pool = 'etc/php/8.5/fpm/pool.d/sandbox.conf'
        original = (self.base/pool).read_text()
        self.write(pool, original + 'pm.max_children=2\npm.max_children=4\n')
        self.assertEqual(State.CLEAR, self.fpm()['fpm.8.5.declared_graph'].state)
        for extra in ('listen=127.0.0.1:9000', 'pm=invalid', 'pm.max_children=0',
                      'pm.max_children=4|8', 'pm.process_idle_timeout=bad',
                      'php_admin_value[memory_limit]=secret', 'user=${USER}', 'listen.acl_users=www-data'):
            with self.subTest(extra=extra):
                self.write(pool, original + extra + '\n')
                with self.assertRaises(Uncertain): self.fpm()
        self.write(pool, original.replace('php8.5-fpm-sandbox', 'php8.5-fpm-$pool'))
        self.assertEqual(State.CLEAR, self.fpm()['fpm.8.5.identity'].state)
        self.write('etc/php/8.5/fpm/pool.d/zzz.conf', '[global]\nprocess.max=4\n')
        with self.assertRaisesRegex(Uncertain, 'fpm_glob_order_unverified'): self.fpm()
        self.write('etc/php/8.5/fpm/pool.d/zzz.conf', '[SANDBOX]\n')
        with self.assertRaisesRegex(Uncertain, 'fpm_duplicate_pool'): self.fpm()

    def test_cross_master_socket_collision(self):
        path = 'etc/php/8.4/fpm/pool.d/www.conf'
        self.write(path, (self.base/path).read_text().replace('php8.4-fpm.sock', 'php8.5-fpm.sock'))
        rows = {check.id: check for check in configuration(self.tree(), self.parameters)}
        self.assertEqual(State.CONFLICT, rows['fpm.socket_coverage'].state)
        self.assertEqual('fpm_cross_master_socket_conflict', rows['fpm.socket_coverage'].reason_code)
        self.assertEqual(State.UNKNOWN, rows['fpm.8.4.loaded_state'].state)

    def test_fpm_graph_duplicate_symlink_and_race(self):
        main = 'etc/php/8.5/fpm/php-fpm.conf'
        original = (self.base/main).read_text()
        self.write(main, '[global]\ninclude=/etc/php/8.5/fpm/limits.conf\ninclude=/etc/php/8.5/fpm/limits.conf\n')
        self.write('etc/php/8.5/fpm/limits.conf', '[global]\nprocess.max=4\n')
        with self.assertRaisesRegex(Uncertain, 'config_duplicate_include'): self.fpm()
        self.write(main, original)
        pool = self.base/'etc/php/8.5/fpm/pool.d/www.conf'
        pool.rename(pool.with_name('www.other'))
        pool.symlink_to('www.other')
        with self.assertRaisesRegex(Uncertain, 'config_symlink_unsupported'): self.fpm()
        pool.unlink(); pool.with_name('www.other').rename(pool)
        original_stamp = fixtures.o.stamp
        # Listing должен обнаружить гонку независимо от directory timestamps/size.
        with patch.object(fixtures.o, 'stamp', side_effect=lambda info: original_stamp(info)[:6] if stat.S_ISDIR(info.st_mode) else original_stamp(info)):
            tree = self.tree()
            Fpm(tree, self.parameters, '8.5').inspect()
            self.write('etc/php/8.5/fpm/pool.d/zzz.conf', '[extra]\n')
            with self.assertRaisesRegex(Uncertain, 'snapshot_changed'): tree.validate()

    def test_graph_depth_files_deadline_and_permission(self):
        tree = self.tree(clock=lambda: 0)
        tree.budget.clock = lambda: 10
        with self.assertRaisesRegex(Uncertain, 'deadline_exceeded'): Nginx(tree, self.parameters).inspect()
        for index in range(18):
            self.write(f'etc/nginx/depth{index}.conf', f'include depth{index + 1}.conf;')
        self.write('etc/nginx/conf.d/test.conf', 'include depth0.conf;')
        with self.assertRaisesRegex(Uncertain, 'config_depth_limit'): self.nginx()
        self.write('etc/nginx/conf.d/test.conf', '# harmless')
        for index in range(65): self.write(f'etc/nginx/conf.d/file{index}.conf', '# harmless')
        with self.assertRaisesRegex(Uncertain, 'config_file_limit'):
            Nginx(self.tree(max_fds=1024), self.parameters).inspect()
        for index in range(65): (self.base/f'etc/nginx/conf.d/file{index}.conf').unlink()
        original = os.open
        def denied(name, *args, **kwargs):
            if name == 'nginx.conf': raise PermissionError('SECRET must never be returned')
            return original(name, *args, **kwargs)
        with patch.object(os, 'open', side_effect=denied):
            checks = configuration(self.tree(), self.parameters)
        self.assertEqual('permission_denied', next(check for check in checks if check.id == 'nginx.declared_graph').reason_code)
        self.assertNotIn('SECRET', repr(checks))

    def test_worker_cpu_affinity_auto_only(self):
        path = 'etc/nginx/nginx.conf'
        original = (self.base/path).read_text()
        self.write(path, 'worker_cpu_affinity auto;\n' + original)
        self.assertEqual(State.CLEAR, self.nginx()['nginx.declared_graph'].state)
        for value in ('0101', 'auto 0101', '$variable'):
            self.write(path, 'worker_cpu_affinity ' + value + ';\n' + original)
            self.expect_nginx('nginx_directive_unsupported')

    def profile84(self):
        self.write('etc/machine-id', 'a'*32 + '\n')
        self.write('etc/site-manager/managed-profile.json', json.dumps({'version': 1, 'policy': 'debian13-managed-v1',
            'scope': 'offline_configuration', 'machine_id': 'a'*32, 'php_masters': ['8.4']}))
        shutil.rmtree(self.base/'etc/php/8.5')

    def test_managed_php84_scope_and_drift(self):
        self.profile84()
        checks = {row.id: row for row in configuration(self.tree(), self.parameters)}
        self.assertEqual('administrative_scope_validated', checks['managed_profile'].reason_code)
        self.assertEqual('administratively_out_of_scope', checks['fpm.8.5.declared_graph'].reason_code)
        self.assertEqual(State.UNKNOWN, checks['fpm.8.5.declared_graph'].state)
        self.assertEqual('managed_scope_sockets_distinct', checks['fpm.socket_coverage'].reason_code)
        # Подготовленная VM: PHP 8.4 без process.max, stock names и новый socket parent.
        main = self.base/'etc/php/8.4/fpm/php-fpm.conf'
        main.write_text(main.read_text().replace('process.max = 4\n', ''))
        nginx = self.base/'etc/nginx/nginx.conf'
        nginx.write_text('worker_cpu_affinity auto;\n' + nginx.read_text())
        (self.base/'run/site-manager').mkdir(mode=0o755)
        for name in ('web', 'html'): (self.base/'var/www'/name).mkdir()
        response = json.loads(observe(self.parameters, 'b'*32, self.tree()))
        self.assertEqual('blocked', response['readiness'])
        rows = {row['id']: row for row in response['checks']}
        for name in ('nginx.declared_graph', 'fpm.8.4.declared_graph', 'fs.fpm_socket', 'legacy.source', 'legacy.nginx', 'legacy.nginx_enabled'):
            self.assertEqual('clear', rows[name]['state'], rows[name])
        self.assertEqual('unknown', rows['fpm.8.4.process_max']['state'])
        tree = self.tree()
        configuration(tree, self.parameters)
        (self.base/'etc/php/8.5').mkdir()
        with self.assertRaises(Uncertain): tree.validate()
        checks = {row.id: row for row in configuration(self.tree(), self.parameters)}
        self.assertEqual('managed_profile_drift', checks['managed_profile'].reason_code)

    def test_profile_is_trusted_data_not_client_override(self):
        self.profile84()
        path = self.base/'etc/site-manager/managed-profile.json'
        original = path.read_text()
        for raw in (original.replace('"version": 1', '"version": true'), original[:-1] + ', "extra": true}',
                    original[:-1] + ', "version": 1}', original.replace('a'*32, 'b'*32)):
            path.write_text(raw)
            self.assertEqual(State.UNKNOWN, next(row for row in configuration(self.tree(), self.parameters) if row.id == 'managed_profile').state)
        path.write_text(original)
        path.chmod(0o666)
        self.assertEqual('untrusted_metadata', next(row for row in configuration(self.tree(), self.parameters) if row.id == 'managed_profile').reason_code)
        path.chmod(0o644)
        saved = path.with_name('saved.json')
        path.rename(saved); path.symlink_to(saved.name)
        self.assertEqual('untrusted_symlink', next(row for row in configuration(self.tree(), self.parameters) if row.id == 'managed_profile').reason_code)
        path.unlink(); os.link(saved, path)
        self.assertEqual('untrusted_hardlink', next(row for row in configuration(self.tree(), self.parameters) if row.id == 'managed_profile').reason_code)

    def test_managed_socket_parent_remains_mandatory(self):
        path = self.parameters.infrastructure()['fpm_socket']
        self.assertTrue(path.startswith('/run/site-manager/'))
        self.assertLess(len(path.encode()), 108)
        with self.assertRaisesRegex(Uncertain, 'parent_missing'): self.tree().vacancy(path)
        directory = self.base/'run/site-manager'
        directory.mkdir(mode=0o755)
        self.assertEqual(State.CLEAR, self.tree().vacancy(path)[0])
        directory.chmod(0o775)
        with self.assertRaisesRegex(Uncertain, 'untrusted_metadata'): self.tree().vacancy(path)
