import importlib.util
import json
import pathlib
import stat
import tempfile
import unittest
import os
import signal
import time
import fcntl
from types import SimpleNamespace
from unittest.mock import patch
spec = importlib.util.spec_from_file_location('helper', pathlib.Path(__file__).parents[2]/'helper/helper.py')
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)

class HelperTests(unittest.TestCase):
    def request(self):
        return {'version': 1, 'operation': 'helper.healthcheck', 'parameters': {}, 'dry_run': False}

    def test_strict_requests(self):
        good = self.request()
        self.assertEqual('ok', h.execute(h.parse(json.dumps(good)))['status'])
        self.assertEqual('dry_run', h.execute(good | {'dry_run': True})['status'])
        for change in [{'version': 2}, {'version': True}, {'operation': 'nginx.configtest'}, {'operation': 'php.fpm.configtest'}, {'operation': 'id;whoami'}, {'parameters': {'path': '../../etc/shadow'}}, {'extra': 'secret'}, {'dry_run': 1}]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                h.parse(json.dumps(good | change))
        for raw in ['x' * 4097, '{"version":1,"version":1}', '[]']:
            with self.assertRaises(ValueError):
                h.parse(raw)

    def test_links_reach_target(self):
        # Родители подменены доверенными метаданными, проверяется именно последний объект.
        directory = SimpleNamespace(st_mode=stat.S_IFDIR | 0o755, st_uid=0, st_nlink=2)
        for mode, links, message in [(stat.S_IFLNK | 0o777, 1, 'symlink'), (stat.S_IFREG | 0o644, 2, 'one link')]:
            target = SimpleNamespace(st_mode=mode, st_uid=0, st_nlink=links)
            with patch.object(pathlib.Path, 'lstat', side_effect=[directory, directory, target]) as mocked:
                with self.assertRaisesRegex(ValueError, message):
                    h.trusted('/trusted/file')
                self.assertEqual(3, mocked.call_count)

    def test_stalled_stdin_deadline(self):
        read, write = os.pipe()
        previous = signal.signal(signal.SIGALRM, h.expire)
        try:
            signal.setitimer(signal.ITIMER_REAL, 0.02)
            with self.assertRaises(TimeoutError):
                os.read(read, 4097)
        finally:
            signal.setitimer(signal.ITIMER_REAL, 0)
            signal.signal(signal.SIGALRM, previous)
            os.close(read)
            os.close(write)

    def test_deadline_and_concurrency(self):
        with self.assertRaises(TimeoutError):
            h.expire()
        with tempfile.NamedTemporaryFile() as first:
            second = os.open(first.name, os.O_RDONLY)
            try:
                fcntl.flock(first, fcntl.LOCK_EX | fcntl.LOCK_NB)
                with self.assertRaises(BlockingIOError):
                    fcntl.flock(second, fcntl.LOCK_EX | fcntl.LOCK_NB)
            finally:
                os.close(second)

    def test_audit_no_payload(self):
        with patch.object(h, 'open_trusted', return_value=99), patch.object(os, 'close'), patch.object(os, 'write', side_effect=lambda fd, data: len(data)) as write:
            h.audit('abc', 'rejected', 'invalid', time.monotonic(), {'uid': 0})
            record = json.loads(write.call_args.args[1])
            self.assertEqual({'correlation_id','event','protocol','operation','status','duration_ms','initiator'},set(record))
