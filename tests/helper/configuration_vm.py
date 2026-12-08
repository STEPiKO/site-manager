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
from preflight_observers import preflight, DescriptorTree, Budget, filesystem, nss, Uncertain
from preflight_configuration import configuration
from preflight_profile import read_profile, PROFILE_PATH, baseline_path


def candidate(parameters):
    """Только проект baseline; не записывает profile и не утверждает prerequisites."""
    budget = Budget()
    root = os.open('/', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC)
    tree = None
    try:
        tree = DescriptorTree(root, budget)
        profile = read_profile(tree)
        checks = filesystem(tree, parameters) + nss(tree, parameters) + configuration(tree, parameters)
        by_id = {check.id: check for check in checks}
        required = ['nginx.declared_graph'] + ['fpm.' + version + '.declared_graph' for version in profile['php_masters']]
        if any(by_id[key].state.value != 'clear' for key in required):
            raise Uncertain('candidate_graph_unconfirmed')
        roots = ('/etc/nginx',) + tuple('/etc/php/' + version + '/fpm' for version in profile['php_masters'])
        files = {path: digest for path, digest in tree.read_hashes.items() if path != PROFILE_PATH}
        for path in files: baseline_path(path, profile['php_masters'])
        profile.update(version=2, scope='managed_preflight', prerequisites={'fixed_layout': False, 'resource_budget_reviewed': False},
                       baseline={'files': files, 'directories': {tree.paths[fd]: names for fd, names in tree.listings
                           if any(tree.paths[fd] == base or tree.paths[fd].startswith(base + '/') for base in roots)},
                           'links': dict(tree.read_links)})
        tree.validate()
        if (len(json.dumps(profile).encode()) > 32768 or len(files) > 64
                or len(profile['baseline']['directories']) > 32 or len(profile['baseline']['links']) > 32):
            raise Uncertain('candidate_limit')
        print(json.dumps({'status': 'candidate_requires_review', 'readiness': 'blocked', 'privileged_binding': False, 'profile': profile}))
        return 0
    except (OSError, Uncertain, ValueError):
        print('{"status":"unknown","reason":"candidate_unavailable","readiness":"blocked","privileged_binding":false}')
        return 1
    finally:
        if tree is not None: tree.close()
        os.close(root)


def main():
    parser = argparse.ArgumentParser(description='Offline configuration trust checks on a separate Debian VM')
    parser.add_argument('--domain', default='sandbox.test')
    parser.add_argument('--php', choices=('8.4', '8.5'), default='8.5')
    parser.add_argument('--expect', action='append', default=[], help='check.id=state[:reason_code]')
    parser.add_argument('--profile-candidate', action='store_true', help='Print an unapproved baseline candidate; never write a profile')
    args = parser.parse_args()
    if os.geteuid() == 0:
        print('{"status":"refused","reason":"root_forbidden"}')
        return 2
    try:
        parameters = Parameters(args.domain, 'laravel', args.php, 'public')
        if args.profile_candidate:
            if args.expect: raise ValueError('incompatible arguments')
            return candidate(parameters)
        if not args.expect: raise ValueError('expectation required')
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
