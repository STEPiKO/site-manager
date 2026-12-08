import json
import os
import pathlib
import subprocess
import time
import unittest

ROOT = pathlib.Path(__file__).parents[2]
WORKER = ['/usr/bin/python3', '-I', '-B', str(ROOT/'helper/preflight_cli.py')]


class OfflineTransportTests(unittest.TestCase):
    def test_isolated_invalid_requests_and_limits(self):
        for raw in ('{}', '{"version":2,"version":2}', 'x'*8193):
            result = subprocess.run(WORKER, input=raw, text=True, capture_output=True, timeout=12, cwd='/',
                                    env={'PATH': '/usr/bin:/bin', 'PYTHONPATH': '/tmp/untrusted', 'PYTHONINSPECT': '1'})
            self.assertEqual(0, result.returncode)
            self.assertEqual('', result.stderr)
            value = json.loads(result.stdout)
            self.assertEqual('invalid', value['status'])
            self.assertEqual('blocked', value['readiness'])
            self.assertIsNone(value['snapshot'])

    def test_stalled_stdin_deadline(self):
        start = time.monotonic()
        process = subprocess.Popen(WORKER, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, cwd='/')
        try:
            process.wait(timeout=12)
            elapsed = time.monotonic() - start
            self.assertGreaterEqual(elapsed, 7)
            self.assertLess(elapsed, 12)
            self.assertEqual(0, process.returncode)
            self.assertEqual('timeout', json.loads(process.stdout.read())['status'])
            self.assertEqual(b'', process.stderr.read())
        finally:
            if process.poll() is None: process.kill()
            process.wait()
            for stream in (process.stdin, process.stdout, process.stderr): stream.close()
