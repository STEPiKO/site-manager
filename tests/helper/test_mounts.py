import json
import pathlib
import sys
import unittest
ROOT = pathlib.Path(__file__).parents[2]
sys.path.insert(0, str(ROOT/'helper'))
from preflight_observers import Budget, ascii_alias, legacy_alias_state, State
from preflight_mounts import MountPolicy, Uncertain, parse_mountinfo

BASE = b'10 1 8:1 / / rw,relatime - ext4 /dev/vda1 rw\n'
RUN = b'11 10 0:9 / /run rw,nosuid,nodev - tmpfs tmpfs rw\n'


class MountTests(unittest.TestCase):
    def policy(self, raw=BASE, identities=None, devices=None):
        return MountPolicy(Budget(), mountinfo=lambda: raw,
                           descriptor_id=lambda fd: (identities or {1:10}).get(fd),
                           device=lambda fd: (devices or {1:(8,1)}).get(fd))

    def test_persistent_and_runtime_mounts(self):
        policy = self.policy(BASE + RUN, {1:10, 2:11, 3:11}, {1:(8,1),2:(0,9),3:(0,9)})
        policy.check(1, '/')
        policy.check(2, '/run', '/')
        policy.check(3, '/run/php', '/run')
        policy.validate()
        for filesystem in (b'overlay', b'nfs', b'xfs', b'tmpfs'):
            with self.subTest(filesystem=filesystem), self.assertRaises(Uncertain):
                self.policy(BASE.replace(b'ext4', filesystem)).check(1, '/')

    def test_bind_mounts_and_transitions(self):
        for extra in [b'11 10 8:1 /var/www /var/www rw - ext4 /dev/vda1 rw\n',
                      b'11 10 8:1 / /var/www rw - ext4 /dev/vda1 rw\n',
                      b'11 10 8:2 / /var/www rw - ext4 /dev/vdb1 rw\n',
                      b'11 10 0:9 / /var/lib/sites rw - tmpfs tmpfs rw\n']:
            policy = self.policy(BASE + extra, {1:11}, {1:(0,9) if b'tmpfs' in extra else (8,2) if b'8:2' in extra else (8,1)})
            with self.assertRaises(Uncertain): policy.check(1, '/var/www' if b'/var/www' in extra else '/var/lib/sites', '/var')
        policy = self.policy(BASE + RUN.replace(b'11 10', b'11 99'), {1:11}, {1:(0,9)})
        with self.assertRaisesRegex(Uncertain, 'mount_transition_unsupported'): policy.check(1, '/run', '/')

    def test_descriptor_identity_and_namespace_races(self):
        with self.assertRaisesRegex(Uncertain, 'mount_unconfirmed'):
            self.policy(identities={1:999}).check(1, '/')
        with self.assertRaisesRegex(Uncertain, 'mount_unconfirmed'):
            self.policy(devices={1:(8,2)}).check(1, '/')
        policy = self.policy()
        policy.check(1, '/')
        policy.read_mountinfo = lambda: BASE + RUN
        with self.assertRaisesRegex(Uncertain, 'mount_snapshot_changed'): policy.validate()
        policy = self.policy()
        policy.check(1, '/')
        policy.descriptor_id = lambda fd: 99
        with self.assertRaisesRegex(Uncertain, 'mount_snapshot_changed'): policy.validate()
        policy = self.policy(BASE + b'11 10 8:2 / / rw - ext4 /dev/vdb1 rw\n')
        with self.assertRaisesRegex(Uncertain, 'mount_ambiguous'): policy.check(1, '/')

    def test_malformed_and_limits(self):
        for raw in [b'', b'invalid', BASE+BASE, BASE.replace(b'8:1', b'wrong'),
                    BASE.replace(b'/ /', b'/../ /'), BASE.replace(b'/ /', b'/\\777 /'),
                    BASE.replace(b'10 1', b'10 10'), BASE.replace(b' - ', b' broken:thing - '), b'x'*262145]:
            with self.subTest(raw=raw[:40]), self.assertRaises(Uncertain): parse_mountinfo(raw, Budget())
        with self.assertRaisesRegex(Uncertain, 'resource_limit'): parse_mountinfo(BASE, Budget(max_entries=0))
        with self.assertRaisesRegex(Uncertain, 'mount_options_unsupported'):
            self.policy(BASE.replace(b'rw,relatime', b'rw,noacl')).check(1, '/')
        policy = self.policy()
        for raw in [b'pos: 0\n', b'mnt_id: 10\nmnt_id: 10\n', b'mnt_id: bad\n']:
            policy.read_proc = lambda path, limit, value=raw: value
            with self.assertRaisesRegex(Uncertain, 'mount_identity_unavailable'): policy.read_descriptor_id(1)

    def test_shared_alias_vectors(self):
        corpus = json.loads((ROOT/'tests/fixtures/legacy_alias_vectors.json').read_text())
        for vector in corpus['domains']:
            if vector['canonical'] is None:
                with self.assertRaises(Uncertain): ascii_alias(vector['input'])
            else:
                self.assertEqual(vector['canonical'], ascii_alias(vector['input']))
        for vector in corpus['files']:
            self.assertEqual(vector['state'], legacy_alias_state(vector['name'], vector['resource'], 'example.com').value, vector)
