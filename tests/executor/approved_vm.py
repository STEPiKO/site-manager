#!/usr/bin/python3
"""Только independently reviewed root-owned /root/site-manager-executor-vm.py на VM.

Не открывает gates, не monkeypatch-ит authority. Не запускать из working copy от root.
"""
import json
import os
import pathlib
import stat
import subprocess
import sys
import types
import uuid


def trusted_read(path, limit):
    path = pathlib.Path(path)
    for parent in reversed(path.parents):
        info = parent.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('unsafe_parent')
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC | os.O_NONBLOCK)
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022 or info.st_nlink != 1 or info.st_size > limit or os.listxattr(fd):
            raise ValueError('unsafe_file')
        raw = os.read(fd, limit + 1)
        if len(raw) > limit:
            raise ValueError('size_limit')
        return raw
    finally:
        os.close(fd)


def main():
    if os.geteuid() != 0 or not sys.flags.isolated or len(sys.argv) != 1 or pathlib.Path(__file__) != pathlib.Path('/root/site-manager-executor-vm.py'):
        raise ValueError('installed_vm_runner_required')
    trusted_read(__file__, 65536)
    marker = json.loads(trusted_read('/etc/site-manager/disposable-vm.json', 1024))
    if marker != {'purpose': 'site-manager-executor-vm', 'machine_id': trusted_read('/etc/machine-id', 128).decode().strip()}:
        raise ValueError('disposable_vm_marker_required')
    os.environ.clear()
    os.environ.update({'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL': 'C', 'LANG': 'C'})
    os.chdir('/')
    os.umask(0o077)
    path = '/usr/local/libexec/site-manager/provisioning_dispatch.py'
    module = types.ModuleType('installed_dispatch')
    module.__file__ = path
    exec(compile(trusted_read(path, 131072), path, 'exec'), module.__dict__)
    module.trusted_sources()
    from provisioning_authority import approved
    from provisioning_system import SystemAdapter
    from provisioning_executor import Executor
    from preflight_protocol import Parameters
    from preflight_observers import Budget
    if not approved():
        raise PermissionError('approvals_pending')
    site = Parameters('executor-recovery.test', 'static', None, 'public')
    class Failure(SystemAdapter):
        def validate(self, parameters, restoring, budget):
            super().validate(parameters, restoring, budget)
            if not restoring:
                raise RuntimeError('vm_failure_before_reload')
    transaction = uuid.uuid4().hex
    result = Executor(Failure()).execute(site, transaction, budget=Budget(seconds=25, max_bytes=8388608))
    if result.status != 'rolled_back':
        raise RuntimeError('rollback_not_verified:' + result.status)
    recovered = Executor(SystemAdapter()).recover(transaction, Budget(seconds=25, max_bytes=8388608))
    if recovered.status != 'rolled_back':
        raise RuntimeError('terminal_recovery_failed')
    adapter = SystemAdapter()
    with adapter.lock(Budget(seconds=10, max_bytes=8388608)):
        request = {'version': 2, 'operation': 'site.preflight', 'dry_run': True,
                   'parameters': {'domain_ascii': 'executor-busy.test', 'driver': 'static', 'php_version': None, 'document_root': 'public'}}
        child = subprocess.run(['/usr/bin/python3', '-I', '-B', path], input=json.dumps(request).encode(),
                               stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=8, close_fds=True, env=dict(os.environ), cwd='/')
        if child.returncode != 0 or len(child.stdout) > 65536 or json.loads(child.stdout)['status'] != 'busy':
            raise RuntimeError('shared_lock_not_verified')
    print(json.dumps({'rollback': 'pass', 'terminal_recovery': 'pass', 'concurrency': 'pass', 'operation_id': transaction}))


if __name__ == '__main__':
    try:
        main()
    except Exception:
        print('{"status":"failed","reason":"vm_contract_not_verified"}', file=sys.stderr)
        raise SystemExit(1)
