#!/usr/bin/env python3
"""Непривилегированный transport v2 для CLI dry-run. Не импортировать в helper.py."""
import json
import os
import pathlib
import signal
import sys
import uuid

# Isolated Python: импорт только локального каталога после запрета root.
if os.geteuid() == 0:
    raise SystemExit(2)
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from preflight_protocol import INPUT_LIMIT, POLICY, decode_request, decode_response
from preflight_observers import preflight


def expired(signum, frame):
    raise TimeoutError('deadline')


def main():
    correlation = uuid.uuid4().hex
    signal.signal(signal.SIGALRM, expired)
    signal.setitimer(signal.ITIMER_REAL, 8)
    try:
        parameters, _ = decode_request(sys.stdin.buffer.read(INPUT_LIMIT + 1))
        raw = preflight(parameters, correlation)
    except Exception as error:
        status = 'timeout' if isinstance(error, TimeoutError) else 'invalid' if isinstance(error, ValueError) else 'unavailable'
        raw = json.dumps({'version': 2, 'status': status, 'correlation_id': correlation,
                          'policy_version': POLICY, 'readiness': 'blocked', 'snapshot': None,
                          'checks': [{'id': 'transport', 'state': 'unknown', 'reason_code': 'preflight_' + status, 'evidence': []}]}).encode()
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
    decode_response(raw)
    sys.stdout.buffer.write(raw + b'\n')
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
