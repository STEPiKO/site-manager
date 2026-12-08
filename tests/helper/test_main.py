import json
import pathlib
import subprocess
import sys
import tempfile
import time
import unittest

HARNESS = pathlib.Path(__file__).with_name('main_harness.py')
REQUEST = b'{"version":1,"operation":"helper.healthcheck","parameters":{},"dry_run":false}'

class MainTests(unittest.TestCase):
    def start(self, root, mode='normal'):
        return subprocess.Popen([sys.executable, '-I', str(HARNESS), str(root), mode], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE)

    def events(self, root):
        return [json.loads(line) for line in (root/'audit').read_text().splitlines()]

    def test_stalled_main_and_audit(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root/'lock').touch()
            started = time.monotonic(); process = self.start(root)
            try:
                until = time.monotonic()+0.3
                while not (root/'audit').exists() and time.monotonic()<until:
                    time.sleep(0.005)
                self.assertEqual('start', self.events(root)[0]['event'])
                self.assertIsNone(process.poll())
                process.wait(timeout=2)  # stdin остаётся открытым, EOF не отправлен.
                elapsed = time.monotonic()-started
                self.assertGreater(elapsed, 0.4); self.assertLess(elapsed, 1.5)
                self.assertEqual('timeout', json.loads(process.stdout.read())['status'])
                events = self.events(root)
                self.assertEqual(['start','finish'], [e['event'] for e in events])
                self.assertEqual(events[0]['correlation_id'], events[1]['correlation_id'])
                self.assertEqual('timeout',events[1]['status'])
            finally:
                process.kill() if process.poll() is None else None
                process.communicate()

    def test_errors_audit_and_unsafe_install(self):
        for mode, payload, expected in [('normal',b'{"secret":"DO_NOT_LOG"}','invalid'),('unsafe',REQUEST,'invalid'),('audit-failure',REQUEST,'unavailable')]:
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as tmp:
                root = pathlib.Path(tmp); (root/'lock').touch()
                process=self.start(root,mode); stdout, stderr=process.communicate(payload,timeout=2)
                self.assertEqual(expected,json.loads(stdout)['status'])
                self.assertNotIn(b'DO_NOT_LOG',stdout+stderr)
                if mode != 'audit-failure':
                    events=self.events(root)
                    self.assertEqual(expected,events[-1]['status'])
                    self.assertNotIn('DO_NOT_LOG',(root/'audit').read_text())

    def test_concurrent_main(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=pathlib.Path(tmp); (root/'lock').touch()
            first=self.start(root,'slow')
            try:
                first.stdin.write(REQUEST); first.stdin.close(); first.stdin=None
                until=time.monotonic()+1
                while not (root/'locked').exists() and time.monotonic()<until:
                    time.sleep(0.005)
                self.assertTrue((root/'locked').exists())
                second=self.start(root)
                stdout,_=second.communicate(REQUEST,timeout=2)
                self.assertEqual('busy',json.loads(stdout)['status'])
                stdout,_=first.communicate(timeout=2)
                self.assertEqual('ok',json.loads(stdout)['status'])
                events=self.events(root)
                self.assertEqual(2,len({e['correlation_id'] for e in events}))
            finally:
                if first.poll() is None: first.kill()
                first.communicate()
