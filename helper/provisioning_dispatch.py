#!/usr/bin/python3
"""Отдельный bounded v2 entrypoint. Независимая root-owned установка; v1 не меняется."""
import importlib.abc
import importlib.util
import json
import os
import pathlib
import re
import signal
import stat
import sys
import time
import uuid

BASE = pathlib.Path('/usr/local/libexec/site-manager')
MODULES = ('helper', 'preflight_protocol', 'preflight_mounts', 'preflight_observers',
           'preflight_profile', 'preflight_configuration', 'provisioning_executor',
           'provisioning_templates', 'provisioning_storage', 'provisioning_filesystem',
           'provisioning_accounts', 'provisioning_process', 'provisioning_baseline',
           'provisioning_system', 'provisioning_authority', 'provisioning_icu', 'provisioning_preflight')
LIMIT = 8192
OUTPUT_LIMIT = 65536
DEADLINE = 30


def trusted_sources():
    if pathlib.Path(__file__).absolute() != BASE / 'provisioning_dispatch.py':
        raise ValueError('installation_path')
    for path in (pathlib.Path('/'), *reversed(BASE.parents[:-1]), BASE):
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('untrusted_installation')
    sources = {}
    for name in (*MODULES, 'provisioning_dispatch'):
        path = BASE / (name + '.py')
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK)
        try:
            before = os.fstat(fd)
            if not stat.S_ISREG(before.st_mode) or before.st_uid != 0 or before.st_mode & 0o022 or before.st_nlink != 1 or before.st_size > 131072 or os.listxattr(fd):
                raise ValueError('untrusted_module')
            raw = bytearray()
            while len(raw) <= 131072:
                chunk = os.read(fd, 4096)
                if not chunk:
                    break
                raw.extend(chunk)
            after = os.fstat(fd)
            fingerprint = lambda info: (info.st_dev, info.st_ino, info.st_mode, info.st_uid, info.st_gid, info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns)
            if len(raw) > 131072 or fingerprint(before) != fingerprint(after) or fingerprint(path.lstat()) != fingerprint(after):
                raise ValueError('module_race')
            sources[name] = bytes(raw)
        finally:
            os.close(fd)
    class Sources(importlib.abc.MetaPathFinder, importlib.abc.Loader):
        def find_spec(self, fullname, path=None, target=None):
            return importlib.util.spec_from_loader(fullname, self) if fullname in sources else None
        def create_module(self, spec):
            return None
        def exec_module(self, module):
            module.__file__ = str(BASE / (module.__name__ + '.py'))
            exec(compile(sources[module.__name__], module.__file__, 'exec'), module.__dict__)
    sys.meta_path.insert(0, Sources())  # Только проверенные source bytes, без __pycache__.


def parse(raw):
    from preflight_protocol import load, fields, Parameters
    value = load(raw, LIMIT)
    fields(value, ('version', 'operation', 'parameters', 'dry_run'))
    if type(value['version']) is not int or value['version'] != 2 or type(value['dry_run']) is not bool:
        raise ValueError('invalid_protocol')
    operation = value['operation']
    if operation in ('site.preflight', 'site.create'):
        fields(value['parameters'], ('domain_ascii', 'driver', 'php_version', 'document_root'))
        return operation, Parameters(**value['parameters']), value['dry_run']
    if operation == 'site.recover':
        fields(value['parameters'], ('operation_id',))
        identifier = value['parameters']['operation_id']
        if value['dry_run'] or type(identifier) is not str or not re.fullmatch('[a-f0-9]{32}', identifier):
            raise ValueError('invalid_recovery')
        return operation, identifier, False
    raise ValueError('unsupported_operation')


def execute(raw, correlation, deadline=None):
    from provisioning_system import SystemAdapter
    from provisioning_executor import Executor
    from provisioning_authority import approved
    from preflight_protocol import POLICY
    from preflight_observers import Budget
    operation, parameters, dry_run = parse(raw)
    adapter = SystemAdapter()
    budget = Budget(seconds=25 if deadline is None else max(0, deadline - time.monotonic()), max_bytes=8388608)
    if operation == 'site.preflight' or (operation == 'site.create' and dry_run):
        with adapter.lock(budget, read_only=True):
            adapter.audit(correlation, 'start', 'pending')
            admission = adapter.preflight(parameters, budget)
            checks = list(admission.checks)
            if adapter.unresolved():
                from preflight_observers import Observation, State
                checks.append(Observation('operation_journal', State.UNKNOWN, 'recovery_required'))
            ready = admission.ready(parameters) and not any(c.id == 'operation_journal' for c in checks)
            adapter.audit(correlation, 'finish', 'ready' if ready else 'blocked')
            return {'version': 2, 'status': 'ok', 'correlation_id': correlation, 'policy_version': POLICY,
                    'readiness': 'ready' if ready else 'blocked', 'checks': [c.as_dict() for c in checks], 'snapshot': None}
    if not approved():
        return {'version': 2, 'status': 'blocked', 'correlation_id': correlation, 'operation_id': None,
                'reason': 'privileged_execution_not_approved', 'execution_supported': False}
    executor = Executor(adapter)
    result = executor.recover(parameters, budget) if operation == 'site.recover' else executor.execute(parameters, correlation, budget=budget)
    return {'version': 2, 'status': result.status, 'correlation_id': correlation, 'operation_id': result.operation_id,
            'reason': result.reason, 'execution_supported': True}


def main():
    started, correlation = time.monotonic(), uuid.uuid4().hex
    def expired(*_):
        raise TimeoutError('request_deadline')
    signal.signal(signal.SIGALRM, expired)
    signal.setitimer(signal.ITIMER_REAL, DEADLINE - min(1, DEADLINE / 5))
    audit = None
    operation = 'rejected'
    transaction = None
    hint = os.environ.get('SUDO_UID', '')
    initiator = {'uid': os.getuid(), 'euid': os.geteuid(), 'parent_pid': os.getppid(),
                 'sudo_uid_hint': hint if hint.isascii() and hint.isdigit() and len(hint) <= 10 else None, 'hint_verified': False}
    result = {'version': 2, 'status': 'unavailable', 'correlation_id': correlation, 'operation_id': None,
              'reason': 'execution_unavailable', 'execution_supported': False}
    try:
        if os.geteuid() != 0 or not sys.flags.isolated or len(sys.argv) != 1:
            raise ValueError('root_isolated_required')
        os.environ.clear()
        os.environ.update({'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C', 'LC_ALL': 'C'})
        os.chdir('/')
        os.umask(0o077)
        trusted_sources()
        from helper import audit
        audit(correlation, 'pending', 'started', started, initiator, 'start', protocol=2)
        raw = sys.stdin.buffer.read(LIMIT + 1)
        operation, _, _ = parse(raw)
        result = execute(raw, correlation, started + DEADLINE - 5)
        transaction = result.get('operation_id')
    except BlockingIOError:
        result.update(status='busy', reason='operation_busy')
    except TimeoutError:
        result.update(status='timeout', reason='request_deadline')
    except ValueError:
        result.update(status='invalid', reason='invalid_request')
    except Exception:
        # Нет raw output/payload; malformed preflight также не может стать READY.
        pass
    try:
        remaining = DEADLINE - (time.monotonic() - started)
        if audit is None or remaining <= 0:
            return 1
        signal.setitimer(signal.ITIMER_REAL, remaining)
        audit(correlation, operation, result['status'], started, initiator, protocol=2, transaction_id=transaction)
        raw = json.dumps(result, separators=(',', ':')).encode() + b'\n'
        if len(raw) > OUTPUT_LIMIT:
            return 1
        os.set_blocking(sys.stdout.fileno(), False)
        return 0 if os.write(sys.stdout.fileno(), raw) == len(raw) else 1
    except Exception:
        return 1
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)


if __name__ == '__main__':
    raise SystemExit(main())
