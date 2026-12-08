import json
import io
import os
import unittest
from contextlib import redirect_stdout
from unittest.mock import patch

import test_configuration as fixtures
from preflight_configuration import configuration
from preflight_profile import PROFILE_PATH
from preflight_observers import filesystem, nss, observe, State


class ManagedProfileTests(unittest.TestCase):
    write = fixtures.ConfigurationTests.write
    tree = fixtures.ConfigurationTests.tree
    profile84 = fixtures.ConfigurationTests.profile84

    def setUp(self):
        fixtures.ConfigurationTests.setUp(self)
        self.profile84()
        tree = self.tree()
        filesystem(tree, self.parameters)
        nss(tree, self.parameters)
        configuration(tree, self.parameters)
        profile = json.loads((self.base/PROFILE_PATH.lstrip('/')).read_text())
        profile.update(version=2, scope='managed_preflight', prerequisites={'fixed_layout': True, 'resource_budget_reviewed': True},
                       baseline={'files': {path: digest for path, digest in tree.read_hashes.items() if path != PROFILE_PATH},
                                 'directories': {tree.paths[fd]: names for fd, names in tree.listings if tree.paths[fd].startswith(('/etc/nginx/', '/etc/php/'))},
                                 'links': dict(tree.read_links)})
        self.profile = profile
        self.save()

    def save(self):
        self.write(PROFILE_PATH.lstrip('/'), json.dumps(self.profile))

    def result(self):
        return {row['id']: row for row in json.loads(observe(self.parameters, 'c'*32, self.tree()))['checks']}

    def test_baseline_positive_and_gates(self):
        rows = self.result()
        self.assertEqual('clear', rows['admission.baseline']['state'], rows['admission.baseline'])
        self.assertEqual('clear', rows['prerequisite.fixed_layout']['state'])
        for name in ('execution_gate', 'idn_trust', 'configtest_reload'):
            self.assertEqual('unknown', rows['admission.' + name]['state'])
        self.assertEqual('blocked', json.loads(observe(self.parameters, 'c'*32, self.tree()))['readiness'])

    def test_file_directory_and_link_drift(self):
        path = self.base/'etc/nginx/nginx.conf'
        original = path.read_text()
        path.write_text(original + '\n# changed\n')
        self.assertEqual('baseline_file_drift', self.result()['admission.baseline']['reason_code'])
        path.write_text(original)
        self.write('etc/nginx/conf.d/new.conf', '# changed')
        self.assertNotEqual('clear', self.result()['admission.baseline']['state'])
        (self.base/'etc/nginx/conf.d/new.conf').unlink()
        link = self.base/'etc/nginx/sites-enabled/default'
        link.unlink(); link.symlink_to('/etc/nginx/sites-available/default')
        self.assertEqual('baseline_link_drift', self.result()['admission.baseline']['reason_code'])

    def test_incomplete_unsafe_and_unapproved_profile(self):
        self.profile['baseline']['files'].pop('/etc/passwd')
        self.save()
        self.assertEqual('baseline_incomplete', self.result()['admission.baseline']['reason_code'])
        self.profile['baseline']['files']['/tmp/arbitrary'] = 'a'*64
        self.save()
        self.assertEqual('managed_profile_invalid', self.result()['admission.baseline']['reason_code'])
        del self.profile['baseline']['files']['/tmp/arbitrary']
        self.profile['prerequisites']['fixed_layout'] = False
        self.save()
        self.assertEqual('unknown', self.result()['prerequisite.fixed_layout']['state'])
        self.profile['execution_enabled'] = True
        self.save()
        self.assertEqual('managed_profile_invalid', self.result()['admission.baseline']['reason_code'])

    def test_profile_race_revokes_all_evidence(self):
        tree = self.tree()
        original = tree.validate
        def changed():
            self.write(PROFILE_PATH.lstrip('/'), '{}')
            original()
        with patch.object(tree, 'validate', side_effect=changed):
            rows = json.loads(observe(self.parameters, 'c'*32, tree))['checks']
        self.assertTrue(all(row['state'] == 'unknown' and not row['evidence'] for row in rows if row['id'].startswith(('admission.', 'prerequisite.'))))

    def test_two_master_baseline_within_existing_budget(self):
        from configuration_environment import configuration_files
        for name in ('default', 'sandbox.test.conf'):
            (self.base/'etc/nginx/sites-enabled'/name).unlink()
        configuration_files(self.base)
        self.profile['php_masters'] = ['8.4', '8.5']
        self.save()
        tree = self.tree()
        filesystem(tree, self.parameters)
        nss(tree, self.parameters)
        configuration(tree, self.parameters)
        self.profile['baseline'] = {
            'files': {path: digest for path, digest in tree.read_hashes.items() if path != PROFILE_PATH},
            'directories': {tree.paths[fd]: names for fd, names in tree.listings if tree.paths[fd].startswith(('/etc/nginx/', '/etc/php/'))},
            'links': dict(tree.read_links)}
        self.save()
        self.assertEqual('baseline_matches', self.result()['admission.baseline']['reason_code'])

    def test_candidate_does_not_approve_or_write_profile(self):
        import configuration_vm
        from mount_environment import controlled_mounts
        original_open = os.open
        original_tree = configuration_vm.DescriptorTree
        before = (self.base/PROFILE_PATH.lstrip('/')).read_bytes()
        output = io.StringIO()
        def opened(path, *args, **kwargs):
            return os.dup(self.anchor) if path == '/' else original_open(path, *args, **kwargs)
        with patch.object(configuration_vm.os, 'open', side_effect=opened), patch.object(configuration_vm, 'DescriptorTree',
                side_effect=lambda fd, budget: original_tree(fd, budget, trusted_uid=os.getuid(), mounts=controlled_mounts(budget))), redirect_stdout(output):
            self.assertEqual(0, configuration_vm.candidate(self.parameters))
        value = json.loads(output.getvalue())
        self.assertEqual('candidate_requires_review', value['status'])
        self.assertFalse(any(value['profile']['prerequisites'].values()))
        self.assertEqual(before, (self.base/PROFILE_PATH.lstrip('/')).read_bytes())

    def test_v1_profile_cannot_admit_and_classification_is_conservative(self):
        from preflight_observers import Observation
        self.profile['version'] = 1
        self.profile['scope'] = 'offline_configuration'
        del self.profile['baseline'], self.profile['prerequisites']
        self.save()
        self.assertEqual('admission_profile_required', self.result()['admission.baseline']['reason_code'])
        self.assertEqual('mandatory', Observation('fs.source', State.UNKNOWN, 'unavailable').category())
        self.assertEqual('diagnostic', Observation('fpm.8.4.ram', State.UNKNOWN, 'ram_capacity_not_proven').category())
        self.assertEqual('mandatory', Observation('fpm.8.4.ram', State.CONFLICT, 'conflict').category())
        for identity, state, code, category in json.loads((fixtures.fixtures.ROOT/'tests/fixtures/preflight_categories.json').read_text()):
            self.assertEqual(category, Observation(identity, State(state), code).category())
