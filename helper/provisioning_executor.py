"""4.4: orchestration с injected adapters. Рабочий privileged dispatch не подключён.

Adapter обязан обеспечивать descriptor-based проверки и write-ahead persistence.
Реализации системных mutations в этом модуле нет; fake находится только в tests.
"""
import json
import hashlib
import re
from dataclasses import dataclass, field, asdict
from enum import Enum
from typing import Protocol, ContextManager

from preflight_protocol import Parameters
from preflight_observers import Budget, Observation, State
import provisioning_templates as templates


class MutationRejected(Exception):
    """Adapter доказал отсутствие side effect; прочие ошибки считаются uncertain."""


class Kind(str, Enum):
    GROUP = 'group'
    USER = 'user'
    DIRECTORY = 'directory'
    FILE = 'file'
    SYMLINK = 'symlink'


@dataclass(frozen=True)
class Resource:
    kind: Kind
    target: str
    owner: str = 'root'
    group: str = 'root'
    mode: int = 0o644
    content: str = ''
    access_acl: tuple[str, ...] = ()
    default_acl: tuple[str, ...] = ()


@dataclass(frozen=True)
class Admission:
    checks: tuple[Observation, ...]
    # Не принимаются от CLI: только результат нового authoritative adapter под lock.
    authoritative: bool = False
    icu_approved: bool = False
    configtest_approved: bool = False
    execution_approved: bool = False

    def ready(self, site):
        required = required_checks(site)
        ids = [check.id for check in self.checks]
        return (self.authoritative and self.icu_approved and self.configtest_approved
                and self.execution_approved and len(ids) == len(set(ids))
                and required.issubset(ids)
                and all(check.state == State.CLEAR or (check.category() == 'diagnostic'
                        and check.state != State.CONFLICT) for check in self.checks))


def required_checks(site):
    required = {'idna', 'managed_profile', 'admission.baseline', 'authoritative_preflight',
                'admission.idn_trust', 'admission.configtest_reload', 'admission.execution_gate',
                'prerequisite.fixed_layout', 'prerequisite.resource_budget_reviewed',
                'nginx.declared_graph', 'nginx.domain', 'configuration_coverage'}
    required.update('fs.' + name for name, path in site.infrastructure().items() if path is not None)
    required.update('legacy.' + name for name in ('source', 'runtime', 'logs', 'nginx', 'nginx_enabled', 'registry'))
    required.update('nss.' + name for name in ('runtime_user', 'runtime_group', 'web', 'www_data_user',
                                              'www_data_group', 'adm', 'runtime_membership'))
    if site.php_version:
        required.update('fpm.' + site.php_version + '.' + name for name in ('declared_graph', 'identity', 'process_max'))
        required.add('fpm.socket_coverage')
    return required


@dataclass(frozen=True)
class Receipt:
    index: int
    identity: str  # Неподделываемая adapter identity / версия, не только path.


@dataclass
class Journal:
    operation_id: str
    site: Parameters
    baseline: str
    plan_digest: str
    status: str = 'active'
    pending: int | None = None
    receipts: list[Receipt] = field(default_factory=list)
    reload_attempted: bool = False
    metadata_pending: bool = False
    baseline_pending: bool = False
    baseline_after: str | None = None


@dataclass(frozen=True)
class Result:
    status: str
    reason: str
    operation_id: str


class Adapter(Protocol):
    """Все вызовы bounded; общий lock тот же, что у helper. Audit fail-closed.

    create() — exclusive, без принятия чужих объектов; recheck targets/parents/ACL
    и inode bindings непосредственно перед каждой записью. Если receipt потерян,
    recover() не угадывает ownership. save() — atomic durable journal replace.
    baseline_update() — CAS + точный delta собственных changes, не recapture.
    """
    def lock(self, budget: Budget) -> ContextManager[None]: ...
    def audit(self, operation_id: str, event: str, result: str) -> None: ...
    def unresolved(self) -> bool: ...
    def preflight(self, site: Parameters, budget: Budget) -> Admission: ...
    def backup_baseline(self, budget: Budget) -> str: ...
    def save(self, journal: Journal) -> None: ...
    def load(self, operation_id: str) -> Journal: ...
    def create(self, operation_id: str, index: int, resource: Resource, budget: Budget) -> Receipt: ...
    def remove_owned(self, operation_id: str, receipt: Receipt, resource: Resource, budget: Budget) -> None: ...
    def finalize(self, journal: Journal, resources: tuple[Resource, ...], budget: Budget) -> None: ...
    def begin_recovery(self, budget: Budget) -> None: ...
    def prepare_rollback(self, journal: Journal, resources: tuple[Resource, ...], budget: Budget) -> None: ...
    def validate(self, site: Parameters, restoring: bool, budget: Budget) -> None: ...
    def reload(self, site: Parameters, restoring: bool, budget: Budget) -> None: ...
    def baseline_update(self, journal: Journal, resources: tuple[Resource, ...], budget: Budget) -> str: ...
    def baseline_restore(self, journal: Journal, budget: Budget) -> None: ...


def resources(site: Parameters) -> tuple[Resource, ...]:
    """Порядок и пути вычисляются независимо; PHP не передаёт operations/templates."""
    # Повторная schema validation даже при передаче Python DTO.
    site = Parameters(**asdict(site))
    paths, identity = site.infrastructure(), site.identity
    result = [Resource(Kind.GROUP, identity),
              Resource(Kind.USER, identity, group=identity,
                       content=json.dumps({'system': True, 'shell': '/usr/sbin/nologin',
                                           'home': paths['runtime'], 'create_home': False}, sort_keys=True))]
    private_acl = ('u::rwx', 'g::r-x', 'm::r-x', 'o::---')
    traverse_acl = ('u::rwx', 'u:www-data:--x', 'g::r-x', 'm::r-x', 'o::---')
    public_acl = ('u::rwx', 'u:www-data:r-x', 'g::r-x', 'm::r-x', 'o::---')
    result.append(Resource(Kind.DIRECTORY, paths['source'], 'web', identity, 0o2750,
                           access_acl=traverse_acl, default_acl=private_acl))
    current = paths['source']
    for component in site.document_root.split('/'):
        current += '/' + component
        public = current == paths['document_root']
        result.append(Resource(Kind.DIRECTORY, current, 'web', identity, 0o2750,
                               access_acl=public_acl if public else traverse_acl,
                               default_acl=public_acl if public else private_acl))
    result += [Resource(Kind.DIRECTORY, paths['runtime'], identity, identity, 0o750),
               Resource(Kind.DIRECTORY, paths['logs'], 'root', 'adm', 0o750,
                        access_acl=('u::rwx', f'u:{identity}:--x', 'g::r-x', 'm::r-x', 'o::---'))]
    if site.driver == 'laravel':
        writable = ('storage', 'storage/app', 'storage/framework', 'storage/framework/cache',
                    'storage/framework/cache/data', 'storage/framework/sessions',
                    'storage/framework/views', 'storage/logs', 'bootstrap', 'bootstrap/cache')
        for path in writable:
            writable_path = path != 'bootstrap'
            acl = ('u::rwx', 'g::rwx', 'm::rwx', 'o::---') if writable_path else private_acl
            result.append(Resource(Kind.DIRECTORY, paths['source'] + '/' + path, 'web', identity,
                                   0o2770 if writable_path else 0o2750, access_acl=acl, default_acl=acl))
    for name in ('access.log', 'nginx-error.log'):
        result.append(Resource(Kind.FILE, paths['logs'] + '/' + name, 'root', 'adm', 0o640))
    if site.php_version is not None:
        result += [Resource(Kind.FILE, paths['logs'] + '/php-error.log', identity, 'adm', 0o640),
                   Resource(Kind.FILE, paths['fpm_pool'], content=templates.fpm(site))]
    result += [Resource(Kind.FILE, paths['nginx'], content=templates.nginx(site)),
               Resource(Kind.SYMLINK, paths['nginx_enabled'], content=paths['nginx']),
               Resource(Kind.FILE, paths['registry'], content=templates.registry(site))]
    if len(result) > 64 or len({(r.kind, r.target) for r in result}) != len(result):
        raise ValueError('resource limit or duplicate')
    return tuple(result)


def plan_digest(actions):
    return hashlib.sha256(json.dumps([asdict(item) for item in actions], sort_keys=True,
                                     separators=(',', ':')).encode()).hexdigest()


class Executor:
    def __init__(self, adapter: Adapter):
        self.adapter = adapter

    def execute(self, site: Parameters, operation_id: str, *, dry_run=False, budget=None) -> Result:
        if type(operation_id) is not str or not re.fullmatch('[a-f0-9]{32}', operation_id):
            raise ValueError('invalid operation ID')
        actions = resources(site)
        budget = budget or Budget()
        journal = None
        try:
            with self.adapter.lock(budget):
                self.adapter.audit(operation_id, 'start', 'pending')
                budget.tick()
                if self.adapter.unresolved():
                    return self._finish(operation_id, 'blocked', 'recovery_required')
                admission = self.adapter.preflight(site, budget)
                if not admission.ready(site):
                    return self._finish(operation_id, 'blocked', 'admission_blocked')
                if dry_run:
                    return self._finish(operation_id, 'dry_run', 'no_changes')
                journal = Journal(operation_id, site, self.adapter.backup_baseline(budget), plan_digest(actions))
                # Adapter запрещает повторное использование operation_id, даже completed.
                self.adapter.save(journal)
                try:
                    for index, resource in enumerate(actions):
                        budget.tick(entries=1, size=len(resource.content.encode()))
                        journal.pending = index
                        self.adapter.save(journal)
                        try:
                            receipt = self.adapter.create(operation_id, index, resource, budget)
                        except MutationRejected:
                            journal.pending = None
                            self.adapter.save(journal)
                            raise
                        if not isinstance(receipt, Receipt) or receipt.index != index or not receipt.identity:
                            raise ValueError('invalid receipt')
                        journal.receipts.append(receipt)
                        journal.pending = None
                        self.adapter.save(journal)
                    journal.metadata_pending = True
                    self.adapter.save(journal)
                    self.adapter.finalize(journal, actions, budget)
                    journal.metadata_pending = False
                    self.adapter.save(journal)
                    self.adapter.validate(site, False, budget)
                    journal.reload_attempted = True
                    self.adapter.save(journal)
                    self.adapter.reload(site, False, budget)
                    journal.baseline_pending = True
                    self.adapter.save(journal)
                    journal.baseline_after = self.adapter.baseline_update(journal, actions, budget)
                    journal.baseline_pending = False
                    self.adapter.save(journal)
                    budget.tick()
                    self.adapter.audit(operation_id, 'commit_ready', 'pending')
                    journal.status = 'committed'
                    self.adapter.save(journal)
                    self.adapter.audit(operation_id, 'finish', 'completed')
                    journal.status = 'completed'
                    self.adapter.save(journal)
                    return Result('completed', 'simulation_or_adapter_completed', operation_id)
                except Exception:
                    # Перечитываем durable journal: in-memory receipt не доказывает persistence.
                    return self._recover_locked(operation_id)
        except BlockingIOError:
            return Result('blocked', 'operation_busy', operation_id)
        except Exception:
            # Ни raw exception, ни templates/configuration не попадают в ответ.
            return Result('recovery_required' if journal else 'blocked', 'adapter_unavailable', operation_id)

    def _finish(self, operation_id, status, reason):
        self.adapter.audit(operation_id, 'finish', status)
        return Result(status, reason, operation_id)

    def recover(self, operation_id: str, budget=None) -> Result:
        if type(operation_id) is not str or not re.fullmatch('[a-f0-9]{32}', operation_id):
            raise ValueError('invalid operation ID')
        try:
            with self.adapter.lock(budget or Budget()):
                self.adapter.audit(operation_id, 'recovery_start', 'pending')
                return self._recover_locked(operation_id)
        except Exception:
            return Result('recovery_required', 'recovery_unavailable', operation_id)

    def _recover_locked(self, operation_id):
        budget = Budget()
        self.adapter.begin_recovery(budget)
        journal = self.adapter.load(operation_id)
        if journal.operation_id != operation_id or [r.index for r in journal.receipts] != list(range(len(journal.receipts))):
            return self._finish(operation_id, 'recovery_required', 'invalid_journal')
        if journal.status == 'committed':
            self.adapter.audit(operation_id, 'finish', 'completed')
            journal.status = 'completed'
            self.adapter.save(journal)
            return Result('completed', 'journal_terminal', operation_id)
        if journal.status in ('completed', 'rolled_back'):
            return self._finish(operation_id, journal.status, 'journal_terminal')
        # Незавершённый syscall / CAS может иметь side effect без durable receipt.
        if journal.pending is not None or journal.baseline_pending or journal.metadata_pending:
            return self._finish(operation_id, 'recovery_required', 'uncertain_mutation')
        actions = resources(journal.site)
        if plan_digest(actions) != journal.plan_digest:
            return self._finish(operation_id, 'recovery_required', 'plan_changed')
        try:
            journal.metadata_pending = True
            self.adapter.save(journal)
            self.adapter.prepare_rollback(journal, actions, budget)
            journal.metadata_pending = False
            self.adapter.save(journal)
            while journal.receipts:
                # Конфигурации снимаются первыми; останавливаем новый pool до удаления UID.
                if journal.reload_attempted and not any(actions[r.index].target.startswith(('/etc/nginx/', '/etc/php/')) for r in journal.receipts):
                    self.adapter.validate(journal.site, True, budget)
                    self.adapter.reload(journal.site, True, budget)
                    journal.reload_attempted = False
                    self.adapter.save(journal)
                budget.tick(entries=1)
                receipt = journal.receipts[-1]
                self.adapter.remove_owned(operation_id, receipt, actions[receipt.index], budget)
                journal.receipts.pop()
                self.adapter.save(journal)
            if journal.reload_attempted:
                self.adapter.validate(journal.site, True, budget)
                self.adapter.reload(journal.site, True, budget)
            self.adapter.baseline_restore(journal, budget)
            self.adapter.audit(operation_id, 'finish', 'rolled_back')
            journal.status = 'rolled_back'
            self.adapter.save(journal)
            return Result('rolled_back', 'operation_failed', operation_id)
        except Exception:
            return Result('recovery_required', 'rollback_incomplete', operation_id)
