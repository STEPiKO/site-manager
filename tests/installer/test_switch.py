import pathlib
import subprocess
import tempfile
import unittest

COMMON = pathlib.Path(__file__).parents[2] / 'scripts/common.sh'

class SwitchTests(unittest.TestCase):
    def run_shell(self, body):
        with tempfile.TemporaryDirectory() as tmp:
            return subprocess.run(['bash', '-c', 'source "$1"; base="$2"; '+body, 'test', str(COMMON), tmp], capture_output=True)

    def test_failed_switch_keeps_current(self):
        result = self.run_shell('ln -s releases/old "$base/current"; mv() { return 1; }; if atomic_link current releases/new; then exit 2; fi; [[ $(readlink "$base/current") == releases/old ]]')
        self.assertEqual(0, result.returncode, result.stderr)

    def test_missing_previous(self):
        result = self.run_shell('if link_version previous; then exit 2; fi')
        self.assertEqual(0, result.returncode, result.stderr)

    def test_conflicting_current(self):
        result = self.run_shell('mkdir "$base/current"; if link_version current; then exit 2; fi')
        self.assertEqual(0, result.returncode, result.stderr)

    def test_unknown_object_blocks_cleanup(self):
        result = self.run_shell('mkdir "$base/releases"; touch "$base/.unknown"; if known_releases; then exit 2; fi; [[ -f $base/.unknown ]]')
        self.assertEqual(0, result.returncode, result.stderr)

    def test_subprocess_safety(self):
        text = (COMMON.parent/'install.sh').read_text()
        for line in text.splitlines():
            if 'runuser -u web' in line:
                self.assertIn('9>&-', line)
        self.assertEqual(2, text.count('/bin/bash -euo pipefail'))
        self.assertNotIn('sed -i', text)
        self.assertNotIn('preflight', (COMMON.parent/'update.sh').read_text())

    def test_configuration_not_in_uninstall_targets(self):
        text = (COMMON.parent/'uninstall.sh').read_text()
        self.assertNotIn('/etc/site-manager', text)
        self.assertNotIn('/var/lib/site-manager', text)

if __name__ == '__main__':
    unittest.main()
