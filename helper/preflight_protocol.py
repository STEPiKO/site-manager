"""Offline v2: не импортируется рабочим helper и не выполняет probes."""
import hashlib
import json
import re
from dataclasses import dataclass

POLICY = 'debian13-managed-v1'
INPUT_LIMIT = 8192
OUTPUT_LIMIT = 65536
CHECK_LIMIT = 128
LOG_METADATA = {'owner': 'root', 'group': 'adm', 'mode': '0750'}
PRIVATE = {'app', 'bootstrap', 'config', 'database', 'routes', 'storage', 'vendor',
           'node_modules', 'tests', 'private', 'secrets', 'keys', 'runtime', 'logs'}


def pairs(items):
    result = {}
    for key, value in items:
        if key in result:
            raise ValueError('duplicate key')
        result[key] = value
    return result


def fields(value, expected):
    if type(value) is not dict or set(value) != set(expected):
        raise ValueError('invalid fields')


def load(raw, limit):
    if type(raw) is not bytes or len(raw) > limit:
        raise ValueError('size or type')
    try:
        value = json.loads(raw.decode('utf-8'), object_pairs_hook=pairs,
                           parse_constant=lambda _: (_ for _ in ()).throw(ValueError('constant')))
    except (UnicodeError, RecursionError, json.JSONDecodeError) as error:
        raise ValueError('invalid JSON') from error
    def depth(item, level=0):
        if level > 16:
            raise ValueError('depth')
        if isinstance(item, dict):
            for child in item.values():
                depth(child, level + 1)
        elif isinstance(item, list):
            for child in item:
                depth(child, level + 1)
    depth(value)
    return value


@dataclass(frozen=True)
class Parameters:
    domain_ascii: str
    driver: str
    php_version: str | None
    document_root: str

    def __post_init__(self):
        domain = self.domain_ascii
        if (type(domain) is not str or len(domain) > 250 or '.' not in domain
                or re.fullmatch(r'[0-9.]+', domain)
                or any(not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label)
                       for label in domain.split('.'))):
            raise ValueError('invalid canonical domain')
        if any(label[2:4] == '--' and not label.startswith('xn--') for label in domain.split('.')):
            raise ValueError('reserved hyphens')
        if type(self.driver) is not str or self.driver not in ('laravel', 'php', 'static'):
            raise ValueError('invalid driver')
        if self.driver == 'static':
            if self.php_version is not None:
                raise ValueError('static PHP')
        elif type(self.php_version) is not str or self.php_version not in ('8.4', '8.5'):
            raise ValueError('invalid PHP')
        root = self.document_root
        if (type(root) is not str or len(root) > 120
                or not re.fullmatch(r'[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*', root)
                or PRIVATE.intersection(root.lower().split('/'))
                or (self.driver == 'laravel' and root != 'public')):
            raise ValueError('invalid document root')

    @property
    def identity(self):
        return 'sm_' + hashlib.sha256(self.domain_ascii.encode('ascii')).hexdigest()[:24]

    def infrastructure(self):
        domain, identity = self.domain_ascii, self.identity
        socket = None if self.php_version is None else f'/run/site-manager/php{self.php_version}-fpm-{identity}.sock'
        if socket is not None and len(socket.encode()) >= 108:
            raise ValueError('socket length')
        return {'source': f'/var/www/{domain}', 'document_root': f'/var/www/{domain}/{self.document_root}',
                'runtime': f'/var/lib/sites/{domain}', 'logs': f'/var/log/sites/{domain}',
                'nginx': f'/etc/nginx/sites-available/{domain}.conf',
                'nginx_enabled': f'/etc/nginx/sites-enabled/{domain}.conf',
                'registry': f'/etc/site-manager/sites/{domain}.yaml',
                'fpm_pool': None if self.php_version is None else f'/etc/php/{self.php_version}/fpm/pool.d/{identity}.conf',
                'fpm_socket': socket}

    def idna_state(self):
        # Лексически правильный A-label ещё не является проверенным IDN.
        return 'unknown' if any(label.startswith('xn--') for label in self.domain_ascii.split('.')) else 'clear'


def decode_request(raw):
    value = load(raw, INPUT_LIMIT)
    fields(value, ('version', 'operation', 'parameters', 'dry_run'))
    if type(value['version']) is not int or value['version'] != 2 or value['operation'] != 'site.preflight' or type(value['dry_run']) is not bool:
        raise ValueError('invalid protocol')
    fields(value['parameters'], ('domain_ascii', 'driver', 'php_version', 'document_root'))
    return Parameters(**value['parameters']), value['dry_run']


def decode_response(raw):
    value = load(raw, OUTPUT_LIMIT)
    fields(value, ('version', 'status', 'correlation_id', 'policy_version', 'readiness', 'checks', 'snapshot'))
    if (type(value['version']) is not int or value['version'] != 2
            or type(value['status']) is not str or value['status'] not in ('ok', 'failed', 'timeout', 'unavailable', 'invalid', 'busy', 'dry_run')
            or type(value['correlation_id']) is not str or not re.fullmatch('[a-f0-9]{32}', value['correlation_id'])
            or value['policy_version'] != POLICY or value['readiness'] not in ('ready', 'blocked') or value['snapshot'] is not None
            or type(value['checks']) is not list or len(value['checks']) > CHECK_LIMIT):
        raise ValueError('invalid response')
    seen = set()
    for check in value['checks']:
        fields(check, ('id', 'state', 'reason_code', 'evidence'))
        for name in ('id', 'reason_code'):
            if type(check[name]) is not str or not re.fullmatch('[a-z][a-z0-9_.-]{0,63}', check[name]):
                raise ValueError('invalid check identifier')
        if type(check['state']) is not str or check['state'] not in ('clear', 'conflict', 'unknown') or type(check['evidence']) is not list or len(check['evidence']) > 4 or check['id'] in seen:
            raise ValueError('invalid check')
        for evidence in check['evidence']:
            fields(evidence, ('source', 'resource', 'result'))
            if (type(evidence['source']) is not str or evidence['source'] not in ('filesystem', 'local_files', 'nginx_configuration', 'fpm_configuration')
                    or type(evidence['resource']) is not str or not re.fullmatch('[a-z][a-z0-9_.-]{0,63}', evidence['resource'])
                    or type(evidence['result']) is not str or evidence['result'] not in ('present', 'absent')):
                raise ValueError('invalid evidence')
        seen.add(check['id'])
    if value['readiness'] == 'ready':
        from preflight_observers import Observation, State
        if (value['status'] != 'ok' or not value['checks']
                or not {'authoritative_preflight', 'idna', 'admission.idn_trust', 'admission.configtest_reload', 'admission.execution_gate', 'admission.baseline', 'managed_profile', 'configuration_coverage'}.issubset({c['id'] for c in value['checks'] if c['state'] == 'clear'})
                or any(c['state'] != 'clear' and Observation(c['id'], State(c['state']), c['reason_code']).category() != 'diagnostic' for c in value['checks'])):
            raise ValueError('invalid ready response')
    return value


def offline_response(parameters, correlation_id):
    value = {'version': 2, 'status': 'ok', 'correlation_id': correlation_id,
             'policy_version': POLICY, 'readiness': 'blocked', 'snapshot': None,
             'checks': [
                 {'id': 'idna', 'state': parameters.idna_state(),
                  'reason_code': 'icu_validation_pending' if parameters.idna_state() == 'unknown' else 'ascii_syntax_valid', 'evidence': []},
                 {'id': 'authoritative_preflight', 'state': 'unknown', 'reason_code': 'not_implemented', 'evidence': []}]}
    raw = json.dumps(value, separators=(',', ':')).encode()
    decode_response(raw)
    return raw
