"""Failure injection не обращается к системным каталогам и службам."""
import json
import pathlib
import sys
import threading
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[2] / 'helper'))
from provisioning_executor import Executor, Kind, MutationRejected, resources, required_checks
from preflight_protocol import Parameters
from preflight_observers import Observation, State, Budget
from executor_fake import MemoryAdapter


class ExecutorTests(unittest.TestCase):
    def setUp(self):
        self.site = Parameters('example.test', 'laravel', '8.4', 'public')
        self.adapter = MemoryAdapter()
        self.executor = Executor(self.adapter)
        self.identifier = 'a' * 32

    def fail_once(self, target, exception=RuntimeError):
        fired = False
        def hook(event):
            nonlocal fired
            if event == target and not fired:
                fired = True
                raise exception('private secret must not escape')
        self.adapter.hook = hook

    def test_driver_resources_and_templates(self):
        for driver, php, root in [('laravel', '8.4', 'public'), ('php', '8.5', 'htdocs/public'), ('static', None, 'web')]:
            with self.subTest(driver=driver):
                site = Parameters('xn--e1afmkfd.xn--p1ai', driver, php, root)
                actions = resources(site)
                self.assertEqual(actions, resources(site))
                paths = site.infrastructure()
                keyed = {item.target: item for item in actions}
                self.assertEqual(keyed[paths['logs']].owner, 'root')
                self.assertEqual(keyed[paths['logs']].group, 'adm')
                self.assertEqual(keyed[paths['logs']].mode, 0o750)
                self.assertIn('u:www-data:--x', keyed[paths['source']].access_acl)
                self.assertNotIn('u:www-data:r-x', keyed[paths['source']].default_acl)
                self.assertIn('u:www-data:r-x', keyed[paths['document_root']].default_acl)
                registry = dict((line.split(': ', 1)[0], json.loads(line.split(': ', 1)[1]))
                                for line in keyed[paths['registry']].content.splitlines())
                self.assertEqual(registry['document_root'], root)
                self.assertEqual(registry['domain'], site.domain_ascii)
                self.assertEqual(paths['fpm_pool'] in keyed, php is not None)
                self.assertIn('return 404', keyed[paths['nginx']].content)
                if driver == 'laravel':
                    self.assertIn('location = /index.php', keyed[paths['nginx']].content)
                    self.assertEqual(keyed[paths['source'] + '/bootstrap/cache'].mode, 0o2770)
                if php:
                    pool = keyed[paths['fpm_pool']].content
                    for value in ('pm = ondemand', 'pm.max_children = 4', '30s', '500', '256M', '/run/site-manager/'):
                        self.assertIn(value, pool)

    def test_success_and_dry_run(self):
        result = self.executor.execute(self.site, self.identifier, dry_run=True)
        self.assertEqual(result.status, 'dry_run')
        self.assertEqual((self.adapter.objects, self.adapter.journals, self.adapter.backups), ({}, {}, {}))
        result = self.executor.execute(self.site, self.identifier)
        self.assertEqual(result.status, 'completed')
        self.assertEqual(self.adapter.journals[self.identifier].status, 'completed')
        self.assertEqual(len(self.adapter.objects), len(resources(self.site)))
        self.assertLess(self.adapter.calls.index('validate'), self.adapter.calls.index('reload'))
        self.assertLess(self.adapter.calls.index('reload'), self.adapter.calls.index('baseline:update'))
        baseline = self.adapter.baseline
        self.assertEqual(self.executor.execute(self.site, 'b' * 32).status, 'blocked')
        self.assertEqual(self.adapter.baseline, baseline)
        self.assertEqual(self.executor.recover(self.identifier).status, 'completed')

    def test_mandatory_unknown_conflict_missing_authority_and_audit(self):
        for check in [Observation('path', State.UNKNOWN, 'parent_missing'),
                      Observation('nginx.loaded_state', State.CONFLICT, 'conflict')]:
            self.adapter.checks = tuple(Observation(name, State.CLEAR, 'fixture') for name in sorted(required_checks(self.site))) + (check,)
            self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'blocked')
            self.adapter.checks = None
        self.adapter.approved = False
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'blocked')
        self.adapter.approved = True
        self.adapter.checks = ()
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'blocked')
        self.fail_once('audit:start')
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'blocked')
        self.assertEqual(self.adapter.objects, {})

    def test_rejected_create_at_every_step_rolls_back_own_changes(self):
        for index in range(len(resources(self.site))):
            with self.subTest(index=index):
                self.adapter = MemoryAdapter()
                self.executor = Executor(self.adapter)
                self.fail_once('create:' + str(index), MutationRejected)
                result = self.executor.execute(self.site, self.identifier)
                self.assertEqual(result.status, 'rolled_back')
                self.assertEqual(self.adapter.objects, {})
                self.assertEqual(self.adapter.baseline, 'initial')

    def test_lost_receipt_requires_recovery_not_guessing(self):
        self.fail_once('created:2')
        result = self.executor.execute(self.site, self.identifier)
        self.assertEqual(result.status, 'recovery_required')
        self.assertEqual(len(self.adapter.objects), 3)
        self.assertEqual(self.executor.recover(self.identifier).status, 'recovery_required')
        self.assertEqual(self.executor.execute(self.site, 'b' * 32).reason, 'recovery_required')

    def test_validation_reload_and_audit_failure(self):
        for event in ('validate', 'reload', 'audit:commit_ready'):
            with self.subTest(event=event):
                self.adapter = MemoryAdapter()
                self.executor = Executor(self.adapter)
                self.fail_once(event)
                self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'rolled_back')
                self.assertEqual(self.adapter.objects, {})
                self.assertEqual(self.adapter.baseline, 'initial')
                if event == 'validate':
                    self.assertNotIn('reload', self.adapter.calls)
                else:
                    self.assertIn('reload:restore', self.adapter.calls)

    def test_baseline_uncertain_cas_never_recaptured(self):
        self.fail_once('baseline:updated')
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'recovery_required')
        self.assertNotEqual(self.adapter.baseline, 'initial')
        self.assertEqual(self.executor.recover(self.identifier).status, 'recovery_required')

    def test_external_drift_not_deleted_or_adopted(self):
        def drift(event):
            if event == 'validate':
                key = next(iter(self.adapter.objects))
                self.adapter.objects[key] = ('foreign', 'changed', self.adapter.objects[key][2])
                raise RuntimeError('failure')
        self.adapter.hook = drift
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'recovery_required')
        self.assertTrue(any(value[0] == 'foreign' for value in self.adapter.objects.values()))
        self.assertEqual(self.adapter.baseline, 'initial')

    def test_recovery_retries_after_rollback_failure(self):
        def fail(event):
            if event in ('validate', 'remove:1'):
                raise RuntimeError('failure')
        self.adapter.hook = fail
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'recovery_required')
        self.adapter.hook = lambda event: None
        self.assertEqual(Executor(self.adapter).recover(self.identifier).status, 'rolled_back')
        self.assertEqual(self.adapter.objects, {})

    def test_deadline_and_concurrent_operation(self):
        self.assertEqual(self.executor.execute(self.site, self.identifier, budget=Budget(seconds=0)).status, 'blocked')
        entered, release = threading.Event(), threading.Event()
        def pause(event):
            if event == 'preflight':
                entered.set()
                if not release.wait(2):
                    raise RuntimeError('test timeout')
        self.adapter.hook = pause
        results = []
        thread = threading.Thread(target=lambda: results.append(self.executor.execute(self.site, self.identifier)))
        thread.start()
        try:
            self.assertTrue(entered.wait(2))
            self.assertEqual(self.executor.execute(self.site, 'b' * 32).status, 'blocked')
        finally:
            release.set()
            thread.join(3)
        self.assertFalse(thread.is_alive())
        self.assertEqual(results[0].status, 'completed')

    def test_secret_free_audit_and_result(self):
        self.fail_once('validate')
        result = self.executor.execute(self.site, self.identifier)
        rendered = repr(result) + repr(self.adapter.events)
        self.assertNotIn('secret', rendered)
        self.assertNotIn('example.test', rendered)
        self.assertTrue(all(set(event) == {'operation_id', 'event', 'result'} for event in self.adapter.events))

    def test_deadline_after_mutation_rolls_back_with_separate_budget(self):
        clock = [0.0]
        budget = Budget(seconds=1, clock=lambda: clock[0])
        def expire(event):
            if event == 'created:3':
                clock[0] = 2.0
        self.adapter.hook = expire
        self.assertEqual(self.executor.execute(self.site, self.identifier, budget=budget).status, 'rolled_back')
        self.assertEqual(self.adapter.objects, {})

    def test_unrelated_objects_survive_rollback(self):
        item = resources(Parameters('sandbox.test', 'static', None, 'public'))[2]
        key = (item.kind, item.target)
        self.adapter.objects[key] = ('existing', 'sandbox', item)
        self.fail_once('validate')
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'rolled_back')
        self.assertEqual(list(self.adapter.objects), [key])

    def test_journal_failure_after_create_requires_manual_reconciliation(self):
        count = [0]
        def fail(event):
            if event == 'journal:active':
                count[0] += 1
                if count[0] == 3:
                    raise RuntimeError('durability failure')
        self.adapter.hook = fail
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'recovery_required')
        self.assertEqual(len(self.adapter.objects), 1)

    def test_baseline_rejects_unrelated_drift(self):
        def drift(event):
            if event == 'baseline:update':
                self.adapter.baseline = 'foreign-baseline'
        self.adapter.hook = drift
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'recovery_required')
        self.assertEqual(self.adapter.baseline, 'foreign-baseline')

    def test_missing_required_evidence_and_offline_response_never_authorize(self):
        for missing in required_checks(self.site):
            self.adapter.checks = tuple(Observation(name, State.CLEAR, 'fixture')
                                        for name in sorted(required_checks(self.site)) if name != missing)
            self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'blocked')
        self.assertEqual(self.adapter.objects, {})

    def test_unavailable_terminal_audit_never_returns_success(self):
        def fail(event):
            if event == 'audit:finish':
                raise RuntimeError('audit unavailable')
        self.adapter.hook = fail
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'recovery_required')
        self.assertEqual(self.adapter.journals[self.identifier].status, 'committed')
        self.adapter.hook = lambda event: None
        self.assertEqual(self.executor.recover(self.identifier).status, 'completed')

    def test_crash_and_changed_template_require_manual_recovery(self):
        self.fail_once('created:0', SystemExit)
        with self.assertRaises(SystemExit):
            self.executor.execute(self.site, self.identifier)
        self.assertEqual(Executor(self.adapter).recover(self.identifier).status, 'recovery_required')
        self.assertEqual(len(self.adapter.objects), 1)

    def test_changed_plan_digest_blocks_rollback(self):
        def fail(event):
            if event in ('validate', 'remove:1'):
                raise RuntimeError('failure')
        self.adapter.hook = fail
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'recovery_required')
        self.adapter.journals[self.identifier].plan_digest = 'changed'
        self.adapter.hook = lambda event: None
        self.assertEqual(self.executor.recover(self.identifier).reason, 'plan_changed')
        self.assertNotEqual(self.adapter.objects, {})

    def test_metadata_and_freeze_uncertainty_remain_blocked(self):
        for event in ('finalize', 'freeze'):
            self.adapter = MemoryAdapter()
            self.executor = Executor(self.adapter)
            def fail(current):
                if current == event or (event == 'freeze' and current == 'validate'):
                    raise RuntimeError('interrupted metadata')
            self.adapter.hook = fail
            self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'recovery_required')
            self.adapter.hook = lambda _: None
            self.assertEqual(self.executor.recover(self.identifier).status, 'recovery_required')
            self.assertTrue(self.adapter.journals[self.identifier].metadata_pending)

    def test_restore_reload_precedes_identity_removal(self):
        self.fail_once('audit:commit_ready')
        self.assertEqual(self.executor.execute(self.site, self.identifier).status, 'rolled_back')
        self.assertLess(self.adapter.calls.index('reload:restore'), self.adapter.calls.index('remove:1'))
