#!/usr/bin/python3
"""Доверенный helper: фиксированные read-only операции, протокол v1."""
import fcntl
import json
import os
import pathlib
import signal
import stat
import sys
import time
import uuid

LIMIT = 4096
OPERATIONS = {'helper.healthcheck'}
DEADLINE = 5
AUDIT = '/var/log/site-manager/helper-audit.jsonl'
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C', 'LC_ALL': 'C'}


def check_metadata(info, directory=False):
    if stat.S_ISLNK(info.st_mode):
        raise ValueError('symlink')
    if info.st_uid != 0 or info.st_mode & 0o022:
        raise ValueError('unsafe ownership or permissions')
    if directory:
        if not stat.S_ISDIR(info.st_mode):
            raise ValueError('not directory')
    elif not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise ValueError('regular file with one link required')


def trusted(path, directory=False):
    path = pathlib.Path(path)
    if not path.is_absolute() or '..' in path.parts or len(path.parts) > 16:
        raise ValueError('path limit')
    # Фиксированная цепочка, без рекурсивного обхода файловой системы.
    for component in reversed(path.parents):
        check_metadata(component.lstat(), True)
    check_metadata(path.lstat(), directory)


def open_trusted(path, flags):
    trusted(path)
    fd = os.open(path, flags | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        check_metadata(os.fstat(fd))
    except BaseException:
        os.close(fd)
        raise
    return fd


def pairs(items):
    result = {}
    for key, value in items:
        if key in result:
            raise ValueError('duplicate field')
        result[key] = value
    return result


def parse(raw):
    if len(raw) > LIMIT:
        raise ValueError('input limit')
    request = json.loads(raw, object_pairs_hook=pairs)
    if not isinstance(request, dict) or set(request) != {'version', 'operation', 'parameters', 'dry_run'}:
        raise ValueError('invalid fields')
    if type(request['version']) is not int or request['version'] != 1 or type(request['dry_run']) is not bool:
        raise ValueError('invalid protocol')
    operation = request['operation']
    if not isinstance(operation, str) or operation not in OPERATIONS:
        raise ValueError('unknown operation')
    params = request['parameters']
    if not isinstance(params, dict):
        raise ValueError('invalid parameters')
    if params:
        raise ValueError('unknown parameters')
    return request


def response(status):
    return {'version': 1, 'status': status}


def execute(request):
    if request['operation'] not in OPERATIONS:
        raise ValueError('disabled operation')
    return response('dry_run' if request['dry_run'] else 'ok')


def audit(correlation_id, operation, status, started, initiator, event="finish", *, protocol=1, transaction_id=None):
    record = {'correlation_id': correlation_id, 'event': event, 'protocol': protocol, 'operation': operation,
              'status': status, 'duration_ms': round((time.monotonic()-started)*1000),
              'initiator': initiator}
    if transaction_id is not None:
        record['transaction_id'] = transaction_id
    fd = open_trusted(AUDIT, os.O_WRONLY | os.O_APPEND)
    try:
        data = (json.dumps(record, separators=(',', ':')) + '\n').encode()
        if os.write(fd, data) != len(data):
            raise OSError('audit write')
    finally:
        os.close(fd)


def expire(*_):
    raise TimeoutError('request deadline')


def main():
    started = time.monotonic()
    signal.signal(signal.SIGALRM, expire)
    signal.setitimer(signal.ITIMER_REAL, max(0.001, DEADLINE - min(0.25, DEADLINE / 10)))
    operation = 'rejected'
    result = response('invalid')
    correlation_id = uuid.uuid4().hex
    # SUDO_* — только непроверенные hints; uid/euid получены от ОС.
    hint = os.environ.get('SUDO_UID', '')
    initiator = {'uid': os.getuid(), 'euid': os.geteuid(), 'parent_pid': os.getppid(),
                 'sudo_uid_hint': hint if hint.isascii() and hint.isdigit() and len(hint) <= 10 else None,
                 'hint_verified': False}
    try:
        if os.geteuid() != 0 or len(sys.argv) != 1 or not sys.flags.isolated:
            raise ValueError('privilege, arguments or isolation')
        os.environ.clear()
        os.environ.update(ENV)
        os.chdir('/')
        os.umask(0o077)
        try:
            audit(correlation_id, 'pending', 'started', started, initiator, 'start')
        except (ValueError, OSError):
            result = response('unavailable')
            raise
        trusted(pathlib.Path(__file__).absolute())
        request = parse(sys.stdin.buffer.read(LIMIT + 1))
        operation = request['operation']
        fd = open_trusted('/usr/local/libexec/site-manager/operation.lock', os.O_RDONLY)
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            result = execute(request)
        finally:
            os.close(fd)
    except BlockingIOError:
        result = response('busy')
    except TimeoutError:
        result = response('timeout')
    except (ValueError, OSError, RecursionError):
        if result['status'] != 'unavailable':
            result = response('invalid')
    try:
        remaining = DEADLINE - (time.monotonic() - started)
        if remaining <= 0:
            raise TimeoutError()
        # Резерв завершения входит в исходный deadline, не продлевает его.
        signal.setitimer(signal.ITIMER_REAL, remaining)
        audit(correlation_id, operation, result['status'], started, initiator)
        # Не ждём клиента, который не читает stdout/stderr.
        os.set_blocking(sys.stdout.fileno(), False)
        os.write(sys.stdout.fileno(), (json.dumps(result)+'\n').encode())
    except (ValueError, OSError, TimeoutError):
        result = response('timeout' if time.monotonic()-started >= DEADLINE else 'unavailable')
        try:
            os.set_blocking(sys.stderr.fileno(), False)
            os.write(sys.stderr.fileno(), b'helper audit or deadline unavailable\n')
            os.set_blocking(sys.stdout.fileno(), False)
            os.write(sys.stdout.fileno(), (json.dumps(result)+'\n').encode())
        except OSError:
            pass
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
    return 0


if __name__ == '__main__':
    sys.exit(main())
