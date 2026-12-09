"""Реальный system adapter. Нет entrypoint, dispatch или runtime bypass закрытого gate."""
import fcntl
import json
import os
import re
import stat
import sys
import time
from contextlib import contextmanager

from preflight_protocol import Parameters, fields, load
from preflight_observers import DescriptorTree, Uncertain, stamp, Budget
from provisioning_executor import Admission, Kind, Receipt, resources
from provisioning_storage import DurableStore, digest, encode, journal_from, journal_value
from provisioning_filesystem import FilesystemMutations
from provisioning_accounts import Accounts
from provisioning_baseline import Baseline
from provisioning_process import FixedProcess
from provisioning_authority import Authority, approved
from provisioning_preflight import collect

STORE = '/var/lib/site-manager/operations'
LOCK = '/usr/local/libexec/site-manager/operation.lock'
AUDIT = '/var/log/site-manager/helper-audit.jsonl'


def require_execution_approval():
    # Меняется только отдельным reviewed change после approvals. Ни ENV, ни profile
    # boolean, ни параметр PHP не могут открыть execution или recovery mutations.
    if not approved():
        raise PermissionError('privileged_execution_not_approved')


class SystemAdapter:
    def __init__(self):
        self.authority = Authority()
        self.read_only = True
        self.store = None
        self.operation_id = None
        self.site = None
        self.budget = None
        self.state = None
        self.state_hash = None
        self.journal_hash = None
        self.started = None
        self.process = FixedProcess(self.process_diagnostic)
        self.accounts = Accounts(self.tree, self.process)
        self.files = FilesystemMutations(self.tree, self.identity)
        self.baseline = Baseline(self.tree, self.accounts)

    def tree(self, budget):
        fd = os.open('/', os.O_RDONLY | os.O_DIRECTORY | os.O_CLOEXEC)
        try:
            return DescriptorTree(fd, budget)
        finally:
            os.close(fd)

    def identity(self, kind, name):
        return self.accounts.identity(kind, name, self.budget)

    @contextmanager
    def lock(self, budget, *, read_only=False):
        if not read_only:
            require_execution_approval()
        self.read_only = read_only
        if os.geteuid() != 0 or not sys.flags.isolated:
            raise PermissionError('root_isolated_required')
        self.budget = budget
        self.operation_id = self.site = self.state = None
        self.state_hash = self.journal_hash = None
        self.started = time.monotonic()
        tree = self.tree(budget)
        lock_fd = None
        try:
            parent, name = tree.parent(LOCK)
            lock_fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK, dir_fd=parent)
            tree.trusted(lock_fd, directory=False, path=LOCK, parent_path='/usr/local/libexec/site-manager')
            if stat.S_IMODE(os.fstat(lock_fd).st_mode) != 0o600:
                raise ValueError('unsafe_lock')
            fcntl.flock(lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if stamp(os.fstat(lock_fd)) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
                raise ValueError('lock_rebound')
            parent, name = tree.parent(STORE)
            directory = tree.opened(parent, name, directory=True)
            tree.validate()
            self.store = DurableStore(directory)
            yield
        finally:
            if self.store:
                self.store.close()
                self.store = None
            tree.close()
            if lock_fd is not None:
                os.close(lock_fd)

    def process_diagnostic(self, diagnostic):
        # В тот же root-only audit, после cleanup процесса; не в CLI response/journal.
        self.audit(self.operation_id, 'process', diagnostic['status'], diagnostic=diagnostic)

    def audit(self, operation_id, event, result, *, diagnostic=None):
        if self.store is None:
            raise ValueError('lock_required')
        if not re.fullmatch('[a-f0-9]{32}', operation_id) or event not in ('start', 'finish', 'commit_ready', 'recovery_start', 'process'):
            raise ValueError('invalid_audit')
        self.operation_id = operation_id
        # Сохранить диагностику и при исчерпанном process budget; не продлевать mutation.
        audit_budget = Budget(seconds=1) if diagnostic is not None else self.budget
        audit_budget.tick()
        record = {'correlation_id': operation_id, 'protocol': 2, 'scope': 'transaction', 'operation': 'site.create', 'event': event,
                  'status': result, 'duration_ms': round((time.monotonic() - self.started) * 1000),
                  'initiator': {'uid': os.getuid(), 'euid': os.geteuid(), 'parent_pid': os.getppid()}}
        if diagnostic is not None:
            record['diagnostic'] = diagnostic
        tree = self.tree(audit_budget)
        fd = None
        try:
            parent, name = tree.parent(AUDIT)
            fd = os.open(name, os.O_WRONLY | os.O_APPEND | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC, dir_fd=parent)
            tree.trusted(fd, directory=False, path=AUDIT, parent_path='/var/log/site-manager')
            if stat.S_IMODE(os.fstat(fd).st_mode) != 0o600:
                raise ValueError('unsafe_audit')
            tree.validate()
            if stamp(os.fstat(fd)) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
                raise ValueError('audit_rebound')
            raw = encode(record) + b'\n'
            if os.write(fd, raw) != len(raw):
                raise OSError('audit_short_write')
            os.fsync(fd)
        finally:
            if fd is not None:
                os.close(fd)
            tree.close()

    def unresolved(self):
        names = self.store.names(self.budget)
        # Все объекты storage проверяются, включая terminal backup/state.
        for name in names:
            self.store.read(name, self.budget)
        ids = {name.split('.')[0] for name in names}
        for identifier in ids:
            if identifier + '.journal.json' not in names:
                return True  # Crash после backup/state, до initial journal.
            journal = journal_from(self.store.read(identifier + '.journal.json', self.budget))
            if journal.operation_id != identifier or journal.status not in ('completed', 'rolled_back'):
                return True
            if identifier + '.backup.json' not in names or identifier + '.state.json' not in names:
                return True
        return False

    def preflight(self, site, budget):
        self.site = Parameters(site.domain_ascii, site.driver, site.php_version, site.document_root)
        try:
            self.refresh_authority()
        except (ValueError, OSError, Uncertain, PermissionError):
            pass
        tree = self.tree(budget)
        try:
            return collect(tree, self.site, self.authority)
        finally:
            tree.close()

    def refresh_authority(self):
        tree = self.tree(self.budget)
        try:
            self.authority.verify(tree)
        finally:
            tree.close()

    def require_mutation(self):
        require_execution_approval()
        if self.read_only or self.store is None:
            raise PermissionError('mutation_context_required')
        self.authority.require()

    def backup_baseline(self, budget):
        self.require_mutation()
        backup = self.baseline.backup(budget)
        self.store.put(self.operation_id + '.backup.json', backup, budget)
        self.state = {'version': 1, 'records': {}}
        self.state_hash = self.store.put(self.operation_id + '.state.json', self.state, budget)
        return self.operation_id

    def save(self, journal):
        self.require_mutation()
        if journal.operation_id != self.operation_id:
            raise ValueError('operation_mismatch')
        raw = journal_value(journal)
        journal_from(encode(raw))
        self.journal_hash = self.store.put(journal.operation_id + '.journal.json', raw, self.budget, expected=self.journal_hash)

    def load(self, operation_id):
        if self.operation_id != operation_id:
            raise ValueError('operation_mismatch')
        raw = self.store.read(operation_id + '.journal.json', self.budget)
        journal = journal_from(raw)
        if journal.operation_id != operation_id:
            raise ValueError('journal_mismatch')
        self.site = journal.site
        self.journal_hash = digest(raw)
        state_raw = self.store.read(operation_id + '.state.json', self.budget)
        self.state = load(state_raw, 1048576)
        fields(self.state, ('version', 'records'))
        if type(self.state['version']) is not int or self.state['version'] != 1 or type(self.state['records']) is not dict or len(self.state['records']) > 64:
            raise ValueError('invalid_state')
        actions = resources(self.site)
        for index, record in self.state['records'].items():
            if not re.fullmatch(r'0|[1-9][0-9]?', index) or int(index) >= len(actions):
                raise ValueError('invalid_record_index')
            item = actions[int(index)]
            fields(record, ('kind', 'target', 'token', 'removed', 'account' if item.kind in (Kind.USER, Kind.GROUP) else 'signature'))
            if record['kind'] != item.kind.value or record['target'] != item.target or type(record['removed']) is not bool or not re.fullmatch('[a-f0-9]{64}', record['token']):
                raise ValueError('invalid_record')
        self.state_hash = digest(state_raw)
        self.backup(journal)
        self.refresh_authority()
        return journal

    def persist_state(self):
        self.state_hash = self.store.put(self.operation_id + '.state.json', self.state, self.budget, expected=self.state_hash)

    def owned(self):
        return {r['target']: r for r in self.state['records'].values() if 'signature' in r and not r['removed']}

    def create(self, operation_id, index, resource, budget):
        self.require_mutation()
        if operation_id != self.operation_id or resource != resources(self.site)[index] or str(index) in self.state['records']:
            raise ValueError('resource_mismatch')
        record = {'kind': resource.kind.value, 'target': resource.target, 'removed': False}
        if resource.kind in (Kind.USER, Kind.GROUP):
            record['account'] = self.accounts.create(resource, self.site, budget)
        else:
            record['signature'] = self.files.create(resource, self.owned(), budget)
        record['token'] = digest(encode({'operation_id': operation_id, 'index': index, 'record': record}))
        self.state['records'][str(index)] = record
        self.persist_state()
        return Receipt(index, record['token'])

    def finalize(self, journal, actions, budget):
        self.require_mutation()
        # Сначала дети, source/runtime owner — последним; root stage не публикуется рано.
        for index in reversed(range(len(actions))):
            resource = actions[index]
            if resource.kind in (Kind.USER, Kind.GROUP):
                continue
            record = self.state['records'][str(index)]
            record['signature'] = self.files.finish_metadata(resource, record, self.owned(), budget)
            self.persist_state()

    def begin_recovery(self, budget):
        self.budget = budget

    def prepare_rollback(self, journal, actions, budget):
        self.require_mutation()
        # Freeze ancestors до unlink: непривилегированный владелец не может менять names.
        for index, resource in enumerate(actions):
            record = self.state['records'].get(str(index))
            if resource.kind != Kind.DIRECTORY or not record or record['removed']:
                continue
            record['signature'] = self.files.freeze(resource, record, self.owned(), budget)
            self.persist_state()

    def remove_owned(self, operation_id, receipt, resource, budget):
        self.require_mutation()
        record = self.state['records'][str(receipt.index)]
        if operation_id != self.operation_id or record['token'] != receipt.identity or resource != resources(self.site)[receipt.index]:
            raise ValueError('receipt_mismatch')
        if record['removed']:
            self.assert_absent(resource, budget)
            return
        if resource.kind in (Kind.USER, Kind.GROUP):
            self.accounts.remove(resource, record['account'], self.site, budget)
        else:
            self.files.remove(resource, record, self.owned(), budget)
        record['removed'] = True
        self.persist_state()

    def assert_absent(self, resource, budget):
        if resource.kind in (Kind.USER, Kind.GROUP):
            from provisioning_accounts import rows
            path = '/etc/passwd' if resource.kind == Kind.USER else '/etc/group'
            if resource.target in rows(self.accounts.snapshot(budget)[path]):
                raise ValueError('identity_reappeared')
        else:
            with self.files.parent(resource.target, self.owned(), budget) as (_, parent, name):
                try:
                    os.stat(name, dir_fd=parent, follow_symlinks=False)
                except FileNotFoundError:
                    return
                raise ValueError('resource_reappeared')

    def validate(self, site, restoring, budget):
        self.require_mutation()
        if not restoring:
            for index, resource in enumerate(resources(site)):
                record = self.state['records'][str(index)]
                if 'account' in record:
                    self.accounts.verify(record['account'], site, budget)
                else:
                    self.files.verify(resource, record, self.owned(), budget)
        self.refresh_authority()
        self.process.run('nginx_validate', site, budget)
        if site.php_version:
            self.process.run('fpm_validate', site, budget)

    def reload(self, site, restoring, budget):
        self.require_mutation()
        self.refresh_authority()
        if site.php_version:
            self.process.run('fpm_reload', site, budget)
            self.process.run('fpm_active', site, budget)
        self.process.run('nginx_reload', site, budget)
        self.process.run('nginx_active', site, budget)
        # is-active не доказывает loaded config; это отдельный activation gate.

    def backup(self, journal):
        value = load(self.store.read(journal.baseline + '.backup.json', self.budget), 1048576)
        fields(value, ('profile', 'accounts'))
        from provisioning_accounts import ACCOUNT_PATHS
        fields(value['accounts'], ACCOUNT_PATHS)
        profile = load(bytes.fromhex(value['profile']), 32768)
        fields(profile, ('version', 'policy', 'scope', 'machine_id', 'php_masters', 'prerequisites', 'baseline'))
        if profile['version'] != 2 or profile['policy'] != 'debian13-managed-v1' or profile['scope'] != 'managed_preflight':
            raise ValueError('invalid_backup_profile')
        from provisioning_accounts import rows
        for raw in value['accounts'].values():
            rows(bytes.fromhex(raw))
        return value

    def baseline_update(self, journal, actions, budget):
        self.require_mutation()
        return self.baseline.update(self.backup(journal), self.site, actions, self.state['records'], budget)

    def baseline_restore(self, journal, budget):
        self.require_mutation()
        self.baseline.restore(self.backup(journal), journal.baseline_after, budget)
