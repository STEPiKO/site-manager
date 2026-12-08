import importlib.util
import os
import pathlib
import tempfile
import time
import unittest
from unittest.mock import patch

ROOT = pathlib.Path(__file__).parents[2]
spec = importlib.util.spec_from_file_location('helper', ROOT/'helper/helper.py')
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)

class RotationTests(unittest.TestCase):
    def test_policy_matches_installer(self):
        policy = (ROOT/'helper/logrotate.conf').read_text()
        self.assertIn(policy, (ROOT/'helper/install-helper.sh').read_text())
        for directive in ['daily','rotate 14','maxsize 10M','compress','delaycompress','missingok','notifempty','create 0600 root root']:
            self.assertIn('    '+directive+'\n', policy)
        self.assertNotIn('copytruncate', policy)
        self.assertNotIn('postrotate', policy)

    def test_concurrent_append_to_rotated_inode(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=pathlib.Path(tmp); active=root/'audit'; rotated=root/'audit.1'
            active.touch(mode=0o600)
            def opened(path, flags):
                fd=os.open(active,flags)
                active.rename(rotated)
                active.touch(mode=0o600)
                return fd
            with patch.object(h,'open_trusted',side_effect=opened):
                h.audit('correlation','pending','started',time.monotonic(),{},'start')
            self.assertIn('"event":"start"',rotated.read_text())
            with patch.object(h,'open_trusted',side_effect=lambda path,flags: os.open(active,flags)):
                h.audit('correlation','helper.healthcheck','ok',time.monotonic(),{})
            self.assertIn('"event":"finish"',active.read_text())
            active.unlink()
            with patch.object(h,'open_trusted',side_effect=lambda path,flags: os.open(active,flags)):
                with self.assertRaises(FileNotFoundError):
                    h.audit('correlation','pending','started',time.monotonic(),{})
