"""Минимальные admission prerequisites. Только offline, не разрешение записи."""
import re

from preflight_protocol import POLICY, fields, load
from preflight_observers import Observation, State, Uncertain, reason

PROFILE_PATH = '/etc/site-manager/managed-profile.json'
LOCAL_FILES = {'/etc/machine-id', '/etc/nsswitch.conf', '/etc/passwd', '/etc/group'}


def baseline_path(path, versions):
    if type(path) is not str or len(path) > 1024:
        raise ValueError('invalid baseline path')
    if path in LOCAL_FILES: return path
    prefixes = ('/etc/nginx/',) + tuple('/etc/php/' + version + '/fpm/' for version in versions)
    if path in tuple(prefix.rstrip('/') for prefix in prefixes): return path
    if not path.startswith(prefixes) or any(not re.fullmatch(r'[A-Za-z0-9_-][A-Za-z0-9_.-]*', part) for part in path.split('/')[1:]):
        raise ValueError('invalid baseline path')
    return path


def read_profile(tree):
    try:
        value = load(tree.read(PROFILE_PATH), 32768)
        version = value.get('version') if type(value) is dict else None
        if type(version) is not int or version not in (1, 2): raise ValueError('invalid profile version')
        fields(value, ('version', 'policy', 'scope', 'machine_id', 'php_masters') + (('prerequisites', 'baseline') if version == 2 else ()))
        if (value['policy'] != POLICY or value['scope'] != ('offline_configuration' if version == 1 else 'managed_preflight')
                or type(value['machine_id']) is not str or not re.fullmatch('[a-f0-9]{32}', value['machine_id'])
                or type(value['php_masters']) is not list or not value['php_masters']
                or any(type(v) is not str or v not in ('8.4', '8.5') for v in value['php_masters'])
                or value['php_masters'] != sorted(set(value['php_masters']))):
            raise ValueError('invalid profile')
        if tree.read('/etc/machine-id').strip() != value['machine_id'].encode():
            raise Uncertain('managed_profile_host_mismatch')
        for version in ('8.4', '8.5'):
            if version not in value['php_masters']:
                state, _ = tree.vacancy('/etc/php/' + version)
                if state != State.CLEAR: raise Uncertain('managed_profile_drift')
        if value['version'] == 2:
            fields(value['prerequisites'], ('fixed_layout', 'resource_budget_reviewed'))
            if any(type(flag) is not bool for flag in value['prerequisites'].values()): raise ValueError('invalid prerequisite')
            baseline = value['baseline']
            fields(baseline, ('files', 'directories', 'links'))
            for key, maximum in (('files', 64), ('directories', 32), ('links', 32)):
                if type(baseline[key]) is not dict or len(baseline[key]) > maximum: raise ValueError('baseline limit')
                for path, expected in baseline[key].items():
                    baseline_path(path, value['php_masters'])
                    if key == 'files' and (type(expected) is not str or not re.fullmatch('[a-f0-9]{64}', expected)):
                        raise ValueError('invalid digest')
                    if key == 'directories':
                        if (type(expected) is not list or len(expected) > 1024
                                or any(type(name) is not str or len(name) > 255 or not re.fullmatch('[A-Za-z0-9_-][A-Za-z0-9_.-]*', name) for name in expected)
                                or expected != sorted(set(expected))): raise ValueError('invalid listing')
                    if key == 'links':
                        if not path.startswith('/etc/nginx/sites-enabled/') or path.count('/') != 4 or type(expected) is not str:
                            raise ValueError('invalid link')
                        target = expected.removeprefix('../sites-available/') if expected.startswith('../sites-available/') else expected.removeprefix('/etc/nginx/sites-available/')
                        if target == expected or not re.fullmatch('[A-Za-z0-9_-][A-Za-z0-9_.-]*', target): raise ValueError('invalid target')
        return value
    except ValueError as error:
        raise Uncertain('managed_profile_invalid') from error


def admission(tree, parameters):
    checks = []
    try:
        profile = read_profile(tree)
        if profile['version'] != 2: raise Uncertain('admission_profile_required')
        for key, flag in profile['prerequisites'].items():
            checks.append(Observation('prerequisite.' + key, State.CLEAR if flag else State.UNKNOWN,
                                      'administratively_attested' if flag else 'administrative_prerequisite_missing'))
        baseline = profile['baseline']
        required_files = {path for path in tree.read_hashes if path != PROFILE_PATH}
        roots = ('/etc/nginx',) + tuple('/etc/php/' + version + '/fpm' for version in profile['php_masters'])
        required_dirs = {tree.paths[fd] for fd, _ in tree.listings if any(tree.paths[fd] == root or tree.paths[fd].startswith(root + '/') for root in roots)}
        if not required_files.issubset(baseline['files']) or not required_dirs.issubset(baseline['directories']) or set(tree.read_links) != set(baseline['links']):
            raise Uncertain('baseline_incomplete')
        for path, digest in baseline['files'].items():
            tree.budget.tick(entries=1)
            if path not in tree.read_hashes: tree.read(path)
            if tree.read_hashes[path] != digest: raise Uncertain('baseline_file_drift')
        for path, expected in baseline['directories'].items():
            tree.budget.tick(entries=1)
            if tree.entries(path) != expected: raise Uncertain('baseline_directory_drift')
        if tree.read_links != baseline['links']: raise Uncertain('baseline_link_drift')
        checks.append(Observation('admission.baseline', State.CLEAR, 'baseline_matches'))
    except (OSError, Uncertain) as error:
        checks.append(Observation('admission.baseline', State.UNKNOWN, reason(error)))
    checks.extend([
        Observation('admission.idn_trust', State.UNKNOWN, 'amd64_icu_trust_approval_pending'),
        Observation('admission.configtest_reload', State.UNKNOWN, 'security_approval_pending'),
        Observation('admission.execution_gate', State.UNKNOWN, 'stage_4_3_5_required')])
    return checks
