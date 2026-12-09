"""Только in-memory adapter: не выполняет OS mutations, NSS, ACL или subprocess."""
import copy
import hashlib
from contextlib import contextmanager
from dataclasses import asdict
import json
from threading import Lock

from provisioning_executor import Admission, Receipt, MutationRejected, resources, required_checks
from preflight_observers import Observation, State


class MemoryAdapter:
    def __init__(self):
        self.objects = {}
        self.journals = {}
        self.backups = {}
        self.baseline = 'initial'
        self.events = []
        self.calls = []
        self.hook = lambda event: None
        self.mutex = Lock()
        self.active = False
        self.approved = True  # Только fixture, не profile / CLI switch.
        self.checks = None
        self.serial = 0
        self.removed = set()
        self._new_id = None

    def hit(self, event):
        self.calls.append(event)
        self.hook(event)

    @contextmanager
    def lock(self, budget):
        budget.tick()
        if not self.mutex.acquire(blocking=False):
            raise RuntimeError('busy')
        self.active = True
        try:
            yield
        finally:
            self.active = False
            self.mutex.release()

    def audit(self, operation_id, event, result):
        self.hit('audit:' + event)
        self.events.append({'operation_id': operation_id, 'event': event, 'result': result})

    def unresolved(self):
        return any(j.status not in ('completed', 'rolled_back') for j in self.journals.values())

    def preflight(self, site, budget):
        assert self.active
        self.hit('preflight')
        checks = list(self.checks) if self.checks is not None else [
            Observation(name, State.CLEAR, 'fixture_confirmed') for name in sorted(required_checks(site))]
        for item in resources(site):
            if (item.kind, item.target) in self.objects:
                checks.append(Observation('target.' + str(len(checks)), State.CONFLICT, 'existing_resource'))
        return Admission(tuple(checks), self.approved, self.approved, self.approved, self.approved)

    def backup_baseline(self, budget):
        self.hit('backup')
        token = 'backup-' + str(len(self.backups))
        self.backups[token] = (self.baseline, copy.deepcopy(self.objects))
        self._new_id = None
        return token

    def save(self, journal):
        self.hit('journal:' + journal.status)
        if self._new_id is None:
            if journal.operation_id in self.journals:
                raise RuntimeError('reused operation ID')
            self._new_id = journal.operation_id
        self.journals[journal.operation_id] = copy.deepcopy(journal)

    def load(self, operation_id):
        self._new_id = operation_id
        return copy.deepcopy(self.journals[operation_id])

    def create(self, operation_id, index, resource, budget):
        assert self.active
        budget.tick()
        self.hit('create:' + str(index))
        key = (resource.kind, resource.target)
        if key in self.objects:
            raise MutationRejected('exists')
        self.serial += 1
        token = str(self.serial)
        self.objects[key] = (operation_id, token, resource)
        self.hit('created:' + str(index))
        return Receipt(index, token)

    def remove_owned(self, operation_id, receipt, resource, budget):
        budget.tick()
        self.hit('remove:' + str(receipt.index))
        key = (resource.kind, resource.target)
        expected = (operation_id, receipt.identity, resource)
        if self.objects.get(key) != expected:
            if key not in self.objects and expected in self.removed:
                return  # Durable tombstone моделирует идемпотентное recovery.
            raise RuntimeError('foreign or changed resource')
        # Вложенный сторонний файл делает removal родителя недопустимым.
        if any(other[1].startswith(resource.target + '/') for other in self.objects if other != key):
            raise RuntimeError('not empty')
        del self.objects[key]
        self.removed.add(expected)

    def finalize(self, journal, actions, budget):
        budget.tick()
        self.hit('finalize')

    def begin_recovery(self, budget):
        pass

    def prepare_rollback(self, journal, actions, budget):
        budget.tick()
        self.hit('freeze')

    def validate(self, site, restoring, budget):
        budget.tick()
        self.hit('validate:restore' if restoring else 'validate')

    def reload(self, site, restoring, budget):
        budget.tick()
        self.hit('reload:restore' if restoring else 'reload')

    def baseline_update(self, journal, actions, budget):
        budget.tick()
        self.hit('baseline:update')
        before, original = self.backups[journal.baseline]
        expected = copy.deepcopy(original)
        for receipt in journal.receipts:
            item = actions[receipt.index]
            expected[(item.kind, item.target)] = (journal.operation_id, receipt.identity, item)
        if self.baseline != before or expected != self.objects:
            raise RuntimeError('baseline drift')
        digest = hashlib.sha256(json.dumps([asdict(item) for item in actions], sort_keys=True).encode()).hexdigest()
        self.baseline = digest
        self.hit('baseline:updated')
        return digest

    def baseline_restore(self, journal, budget):
        budget.tick()
        self.hit('baseline:restore')
        before, original = self.backups[journal.baseline]
        if self.objects != original or self.baseline not in (before, journal.baseline_after):
            raise RuntimeError('baseline changed')
        self.baseline = before
