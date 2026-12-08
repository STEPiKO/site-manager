"""Проверки изоляции non-root fixtures от umask и ошибок наблюдателя."""
import os
import json
import stat
import subprocess
import sys
import unittest
from unittest.mock import patch

import test_observers as fixtures


class FixtureEnvironmentTests(unittest.TestCase):
    def test_php_bridge_under_different_umasks(self):
        request = json.dumps({'version': 2, 'operation': 'site.preflight', 'dry_run': True,
                              'parameters': {'domain_ascii': 'example.com', 'driver': 'static',
                                             'php_version': None, 'document_root': 'public'}})
        for mask in (0o002, 0o022, 0o027, 0o077):
            with self.subTest(umask=oct(mask)):
                result = subprocess.run([sys.executable, str(fixtures.ROOT/'tests/fixtures/preflight_observation.py')],
                                        input=request, text=True, capture_output=True, timeout=5, umask=mask)
                self.assertEqual(0, result.returncode, result.stderr)
                response = json.loads(result.stdout)
                self.assertEqual('blocked', response['readiness'])
                source = next(row for row in response['checks'] if row['id'] == 'fs.source')
                self.assertEqual('clear', source['state'])

    def test_observers_under_different_umasks(self):
        original = os.umask(0o022)
        try:
            for mask in (0o000, 0o002, 0o022, 0o027, 0o077):
                with self.subTest(umask=oct(mask)):
                    os.umask(mask)
                    suite = unittest.defaultTestLoader.loadTestsFromTestCase(fixtures.ObserverTests)
                    result = unittest.TestResult()
                    suite.run(result)
                    self.assertTrue(result.wasSuccessful(), result.errors + result.failures)
                    self.assertEqual(mask, os.umask(mask))
        finally:
            os.umask(original)

    def test_fixture_metadata_and_setup_failure_cleanup(self):
        original = os.umask(0o002)
        try:
            case = fixtures.ObserverTests('test_trusted_absence_and_local_lookup')
            try:
                case.setUp()
                for relative, mode in (('', 0o700), ('var', 0o755), ('var/www', 0o755), ('etc/passwd', 0o644)):
                    info = (case.base/relative).stat()
                    self.assertEqual(os.getuid(), info.st_uid)
                    self.assertEqual(stat.S_IMODE(info.st_mode), mode)
                # GID не является условием fixture trust: реальный владелец
                # проверяется через getuid(), NSS IDs — только синтетические данные.
            finally:
                case.doCleanups()
            self.assertFalse(case.base.exists())
            self.assertEqual(0o002, os.umask(0o002))
            broken = fixtures.ObserverTests('test_trusted_absence_and_local_lookup')
            try:
                with patch.object(broken, 'write', side_effect=RuntimeError('setup failure')):
                    with self.assertRaisesRegex(RuntimeError, 'setup failure'):
                        broken.setUp()
            finally:
                broken.doCleanups()
            self.assertFalse(broken.base.exists())
            self.assertEqual(0o002, os.umask(0o002))
        finally:
            os.umask(original)

    def test_leaf_cleanup_after_observation_failure(self):
        case = fixtures.ObserverTests('test_leaf_types_never_follow_or_open')
        result = unittest.TestResult()
        with patch.object(fixtures.o.DescriptorTree, 'vacancy', side_effect=RuntimeError('injected observation failure')):
            case.run(result)
        self.assertEqual(6, len(result.errors))
        self.assertFalse(result.failures)
        for _, error in result.errors:
            self.assertIn('RuntimeError: injected observation failure', error)
            self.assertNotIn('FileExistsError', error)
            self.assertNotIn('Address already in use', error)
        self.assertFalse(case.base.exists())
