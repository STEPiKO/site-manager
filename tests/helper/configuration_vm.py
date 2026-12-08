#!/usr/bin/env python3
"""Read-only Debian VM probe: реальные descriptors, без subprocess и root execution."""
import argparse
import json
import os
import pathlib
import re
import sys
import uuid

sys.path.insert(0, str(pathlib.Path(__file__).parents[2]/'helper'))
from preflight_protocol import Parameters, decode_response
from preflight_observers import preflight


def main():
    parser = argparse.ArgumentParser(description='Offline configuration trust checks on a separate Debian VM')
    parser.add_argument('--domain', default='sandbox.test')
    parser.add_argument('--php', choices=('8.4', '8.5'), default='8.5')
    parser.add_argument('--expect', action='append', required=True, help='check.id=state[:reason_code]')
    args = parser.parse_args()
    if os.geteuid() == 0:
        print('{"status":"refused","reason":"root_forbidden"}')
        return 2
    try:
        parameters = Parameters(args.domain, 'laravel', args.php, 'public')
        expectations = []
        for value in args.expect:
            match = re.fullmatch(r'([a-z][a-z0-9_.-]{0,63})=(clear|conflict|unknown)(?::([a-z][a-z0-9_.-]{0,63}))?', value)
            if not match: raise ValueError('invalid expectation')
            expectations.append(match.groups())
    except ValueError:
        print('{"status":"invalid","reason":"invalid_arguments"}')
        return 2
    response = decode_response(preflight(parameters, uuid.uuid4().hex))
    checks = {row['id']: row for row in response['checks']}
    matched = all(identity in checks and checks[identity]['state'] == state
                  and (code is None or checks[identity]['reason_code'] == code)
                  for identity, state, code in expectations)
    print(json.dumps({'status': 'pass' if matched else 'fail', 'privileged_binding': False, 'response': response}, separators=(',', ':')))
    return 0 if matched else 1


if __name__ == '__main__':
    raise SystemExit(main())
