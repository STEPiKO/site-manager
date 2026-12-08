"""Ограниченный offline Configuration Trust. Не выполняет конфигурационный код."""
import fnmatch
import ipaddress
import os
import re
import stat
from dataclasses import dataclass

from preflight_observers import Evidence, Observation, State, Uncertain, ascii_alias, reason, stamp
from preflight_protocol import POLICY, fields, load


@dataclass(frozen=True)
class ManagedPoolPolicy:
    process_max: int = 4
    pm: str = 'ondemand'
    max_children: int = 4
    idle_timeout: str = '30s'
    max_requests: int = 500
    memory_limit: str = '256M'


MANAGED_POOL = ManagedPoolPolicy()


class IncludeGraph:
    """Только фиксированные configuration roots; ссылки разрешены в одном месте."""
    def __init__(self, tree, root):
        self.tree, self.root = tree, root
        self.active, self.seen, self.globs = [], set(), set()
        self.count = 0

    def path(self, value):
        if not value.startswith('/'):
            value = self.root + '/' + value
        if (not value.startswith(self.root + '/') or len(value) > 4096
                or any(not re.fullmatch(r'[A-Za-z0-9_-][A-Za-z0-9_.-]*', part) for part in value.split('/')[1:])):
            raise Uncertain('config_include_path_unsupported')
        self.tree.parts(value)
        return value

    def expand(self, value):
        self.tree.budget.tick()
        if any(char in value for char in '$?[]{}\\'):
            raise Uncertain('config_include_pattern_unsupported')
        if '*' not in value:
            return [self.path(value)]
        directory, _, pattern = value.rpartition('/')
        if pattern not in ('*', '*.conf') or '*' in directory:
            raise Uncertain('config_include_pattern_unsupported')
        directory = self.path(directory) if directory else self.root
        self.globs.add(directory + '/' + pattern)
        names = self.tree.entries(directory)
        # Скрытые/нестандартные имена не игнорируются как доказанно безопасные.
        for name in names:
            self.path(directory + '/' + name)
        return [directory + '/' + name for name in names if fnmatch.fnmatchcase(name, pattern)]

    def resolve(self, path):
        parent, name = self.tree.parent(path)
        before = os.stat(name, dir_fd=parent, follow_symlinks=False)
        if not stat.S_ISLNK(before.st_mode):
            return path
        if self.root != '/etc/nginx' or os.path.dirname(path) != '/etc/nginx/sites-enabled':
            raise Uncertain('config_symlink_unsupported')
        if before.st_uid != self.tree.trusted_uid or before.st_nlink != 1:
            raise Uncertain('config_symlink_untrusted')
        # O_PATH фиксирует link inode и mount identity без перехода по ссылке.
        self.tree.vacancy(path)
        target = os.readlink(name, dir_fd=parent)
        self.tree.budget.tick(size=len(os.fsencode(target)))
        if stamp(before) != stamp(os.stat(name, dir_fd=parent, follow_symlinks=False)):
            raise Uncertain('snapshot_changed')
        prefix = '../sites-available/'
        if target.startswith(prefix):
            target = '/etc/nginx/sites-available/' + target[len(prefix):]
        if os.path.dirname(target) != '/etc/nginx/sites-available':
            raise Uncertain('config_symlink_escape')
        return self.path(target)

    def enter(self, path):
        self.tree.budget.tick()
        path = self.resolve(self.path(path))
        if path in self.active:
            raise Uncertain('config_include_cycle')
        if path in self.seen:
            raise Uncertain('config_duplicate_include')
        if len(self.active) >= min(16, self.tree.budget.max_depth):
            raise Uncertain('config_depth_limit')
        self.count += 1
        if self.count > 64:
            raise Uncertain('config_file_limit')
        self.seen.add(path)
        self.active.append(path)
        try:
            raw = self.tree.read(path)
            text = raw.decode('utf-8')
            if re.search(r'[\x00-\x08\x0b-\x1f\x7f]', text):
                raise Uncertain('config_syntax_unsupported')
            return text
        except UnicodeError as error:
            raise Uncertain('config_syntax_unsupported') from error

    def leave(self):
        self.active.pop()


def nginx_tokens(text, budget):
    tokens, i = [], 0
    while i < len(text):
        budget.tick()
        char = text[i]
        if char in ' \t\n':
            i += 1
            continue
        if char == '#':
            end = text.find('\n', i)
            i = len(text) if end < 0 else end + 1
            continue
        if char in ';{}':
            tokens.append((char, char))
            i += 1
        else:
            quote = char if char in '\"\'' else None
            if quote: i += 1
            value, closed = [], not quote
            while i < len(text):
                budget.tick()
                char = text[i]
                if quote and char == quote:
                    i += 1
                    closed = True
                    if i < len(text) and text[i] not in ' \t\n;{}':
                        raise Uncertain('nginx_syntax_unsupported')
                    break
                if not quote and char in ' \t\n;{}': break
                if char == '\\':
                    i += 1
                    if i < len(text) and text[i] in '. #;{}':
                        value.append('\\')
                        char = text[i]
                    elif i == len(text) or text[i] not in '\\"\'':
                        raise Uncertain('nginx_escape_unsupported')
                    else:
                        char = text[i]
                elif char in '\n' or (not quote and char in '\"\'#'):
                    raise Uncertain('nginx_syntax_unsupported')
                value.append(char)
                i += 1
                if len(value) > 4096: raise Uncertain('config_token_limit')
            if not closed: raise Uncertain('nginx_syntax_unsupported')
            tokens.append(('word', ''.join(value)))
        budget.tick(entries=1)
    return tokens


# Контексты и arity намеренно ограничены; неизвестный directive не пропускается.
NGINX_DIRECTIVES = {
    'main': {'user': (1,2), 'worker_processes': (1,1), 'pid': (1,1), 'error_log': (1,2), 'worker_rlimit_nofile': (1,1), 'worker_cpu_affinity': (1,1)},
    'events': {'worker_connections': (1,1), 'multi_accept': (1,1), 'use': (1,1)},
    'http': {'sendfile': (1,1), 'tcp_nopush': (1,1), 'tcp_nodelay': (1,1), 'keepalive_timeout': (1,2),
             'types_hash_max_size': (1,1), 'server_tokens': (1,1), 'default_type': (1,1), 'access_log': (1,3),
             'error_log': (1,2), 'gzip': (1,1), 'ssl_protocols': (1,8), 'ssl_prefer_server_ciphers': (1,1),
             'client_max_body_size': (1,1)},
    'server': {'listen': (1,4), 'server_name': (1,64), 'root': (1,1), 'index': (1,8), 'return': (1,2),
               'access_log': (1,3), 'error_log': (1,2), 'client_max_body_size': (1,1),
               'ssl_certificate': (1,1), 'ssl_certificate_key': (1,1)},
    'location': {'root': (1,1), 'index': (1,8), 'try_files': (1,16), 'fastcgi_pass': (1,1),
                 'fastcgi_param': (2,3), 'fastcgi_index': (1,1), 'fastcgi_split_path_info': (1,1),
                 'fastcgi_read_timeout': (1,1), 'fastcgi_intercept_errors': (1,1), 'return': (1,2),
                 'deny': (1,1), 'allow': (1,1), 'access_log': (1,3), 'log_not_found': (1,1)}
}


def nginx_listen(args):
    flags = args[1:]
    if len(set(flags)) != len(flags) or any(flag not in ('default_server', 'ssl', 'http2', 'ipv6only=on') for flag in flags):
        raise Uncertain('nginx_listen_unsupported')
    address, separator, port = args[0].rpartition(':')
    if not separator: address, port = '*', args[0]
    if not re.fullmatch(r'[1-9][0-9]{0,4}', port) or int(port) > 65535:
        raise Uncertain('nginx_listen_unsupported')
    if address not in ('*', '[::]'):
        try: address = str(ipaddress.IPv4Address(address))
        except ipaddress.AddressValueError as error: raise Uncertain('nginx_listen_unsupported') from error
    return address + ':' + port, 'default_server' in flags


class Nginx:
    def __init__(self, tree, parameters):
        self.tree, self.parameters = tree, parameters
        self.graph = IncludeGraph(tree, '/etc/nginx')
        self.servers, self.http_count, self.events_count = [], 0, 0
        self.sites_coverage = False

    def file(self, path, context='main', server=None, depth=0):
        text = self.graph.enter(path)
        try:
            tokens = nginx_tokens(text, self.tree.budget)
            index = self.block(tokens, 0, context, server, depth, False)
            if index != len(tokens): raise Uncertain('nginx_syntax_unsupported')
        finally:
            self.graph.leave()

    def block(self, tokens, i, context, server, depth, nested):
        if depth > min(16, self.tree.budget.max_depth): raise Uncertain('config_depth_limit')
        while i < len(tokens):
            self.tree.budget.tick()
            if tokens[i][0] == '}':
                if not nested: raise Uncertain('nginx_syntax_unsupported')
                return i + 1
            words = []
            while i < len(tokens) and tokens[i][0] == 'word':
                words.append(tokens[i][1]); i += 1
            if not words or i == len(tokens): raise Uncertain('nginx_syntax_unsupported')
            name, args = words[0], words[1:]
            end = tokens[i][0]; i += 1
            if end == '{':
                child = None
                if context == 'main' and name in ('events', 'http') and not args:
                    child = name
                    if name == 'http': self.http_count += 1
                    else: self.events_count += 1
                    if self.http_count > 1 or self.events_count > 1: raise Uncertain('nginx_ambiguous_context')
                elif context == 'http' and name == 'server' and not args:
                    child = 'server'
                    server = {}
                    self.servers.append(server)
                elif context == 'http' and name == 'types' and not args:
                    child = 'types'
                elif context == 'server' and name == 'location' and (len(args) == 1 or (len(args) == 2 and args[0] in ('=', '~', '~*', '^~'))):
                    child = 'location'
                if child is None: raise Uncertain('nginx_directive_unsupported')
                i = self.block(tokens, i, child, server, depth + 1, True)
            elif end == ';':
                if name == 'include':
                    if len(args) != 1: raise Uncertain('nginx_syntax_unsupported')
                    if depth >= self.tree.budget.max_depth: raise Uncertain('config_depth_limit')
                    paths = self.graph.expand(args[0])
                    if context == 'http' and args[0] in ('sites-enabled/*', '/etc/nginx/sites-enabled/*'):
                        self.sites_coverage = True
                    for path in paths: self.file(path, context, server, depth + 1)
                elif name == 'load_module':
                    raise Uncertain('nginx_dynamic_module_unsupported')
                elif context == 'types':
                    if not re.fullmatch(r'[a-zA-Z0-9.+-]+/[a-zA-Z0-9.+-]+', name) or not args or any(not re.fullmatch(r'[A-Za-z0-9_-]+', arg) for arg in args):
                        raise Uncertain('nginx_syntax_unsupported')
                else:
                    if name == 'worker_cpu_affinity' and args != ['auto']:
                        raise Uncertain('nginx_directive_unsupported')
                    bounds = NGINX_DIRECTIVES.get(context, {}).get(name)
                    if bounds is None or not bounds[0] <= len(args) <= bounds[1]: raise Uncertain('nginx_directive_unsupported')
                    if name in ('server_name', 'listen', 'root', 'ssl_certificate', 'ssl_certificate_key') and any('$' in arg for arg in args):
                        raise Uncertain('nginx_dynamic_value_unsupported')
                    if context == 'server' and name in ('server_name', 'root', 'return'):
                        if name in server: raise Uncertain('nginx_ambiguous_vhost')
                        server[name] = args
                    if context == 'server' and name == 'listen':
                        listen = nginx_listen(args)
                        if listen in server.setdefault('listen', []): raise Uncertain('nginx_ambiguous_vhost')
                        server['listen'].append(listen)
            else:
                raise Uncertain('nginx_syntax_unsupported')
        if nested: raise Uncertain('nginx_syntax_unsupported')
        return i

    def inspect(self):
        self.file('/etc/nginx/nginx.conf')
        if self.http_count != 1 or not self.sites_coverage:
            raise Uncertain('nginx_coverage_unconfirmed')
        conflict, uncertain, names, defaults = False, False, set(), set()
        for server in self.servers:
            if not server.get('listen'): uncertain = True
            for endpoint, default in server.get('listen', []):
                if default:
                    if endpoint in defaults: uncertain = True
                    defaults.add(endpoint)
            declared = server.get('server_name', [])
            if not declared or declared == ['_'] or declared == ['']:
                if server.get('return') != ['444']: uncertain = True
                continue
            for name in declared:
                self.tree.budget.tick()
                normalized = name.lower().removesuffix('.')
                if normalized in names: uncertain = True
                names.add(normalized)
                if name.startswith('~'):
                    uncertain = True
                    continue
                if name.lower().removesuffix('.') == self.parameters.domain_ascii:
                    conflict = True
                    continue
                try:
                    if name.startswith('*.') or name.startswith('.'):
                        base = ascii_alias(name.removeprefix('*.').removeprefix('.'))
                        conflict |= self.parameters.domain_ascii.endswith('.' + base) or (name.startswith('.') and self.parameters.domain_ascii == base)
                    elif name.endswith('.*'):
                        prefix = name[:-2].lower()
                        ascii_alias(prefix + '.invalid')
                        conflict |= self.parameters.domain_ascii.startswith(prefix + '.')
                    else:
                        conflict |= ascii_alias(name) == self.parameters.domain_ascii
                except Uncertain:
                    uncertain = True
        return [Observation('nginx.declared_graph', State.CLEAR, 'declared_graph_supported', (Evidence('nginx_configuration', 'declared_graph', 'present'),)),
                Observation('nginx.domain', State.CONFLICT if conflict else State.UNKNOWN if uncertain else State.CLEAR,
                            'nginx_domain_conflict' if conflict else 'nginx_names_unverified' if uncertain else 'nginx_domain_absent',
                            () if uncertain and not conflict else (Evidence('nginx_configuration', 'domain', 'present' if conflict else 'absent'),)),
                Observation('nginx.loaded_state', State.UNKNOWN, 'runtime_state_not_observed')]


FPM_GLOBAL = {'pid', 'error_log', 'syslog.facility', 'syslog.ident', 'log_level', 'log_limit', 'log_buffering',
              'emergency_restart_threshold', 'emergency_restart_interval', 'process_control_timeout', 'process.max',
              'process.priority', 'daemonize', 'rlimit_files', 'rlimit_core', 'systemd_interval'}
FPM_POOL = {'user', 'group', 'listen', 'listen.owner', 'listen.group', 'listen.mode', 'listen.backlog',
            'listen.allowed_clients', 'pm', 'pm.max_children', 'pm.start_servers', 'pm.min_spare_servers',
            'pm.max_spare_servers', 'pm.process_idle_timeout', 'pm.max_requests', 'pm.status_path',
            'ping.path', 'ping.response', 'access.log', 'access.format', 'slowlog', 'request_slowlog_timeout',
            'request_terminate_timeout', 'catch_workers_output', 'decorate_workers_output', 'clear_env',
            'security.limit_extensions', 'chdir', 'rlimit_files', 'rlimit_core', 'php_admin_value[memory_limit]',
            'php_admin_value[error_log]', 'php_admin_flag[log_errors]'}


def fpm_value(value):
    # INI substitutions, escape sequences и concatenated quotes не эмулируются.
    if value.startswith(('"', "'")):
        quote = value[0]
        end = value.find(quote, 1)
        if end < 0 or value[end + 1:].strip(' \t').split(';', 1)[0]: raise Uncertain('fpm_syntax_unsupported')
        value = value[1:end]
    else:
        value = value.partition(';')[0].strip(' \t')
        if '"' in value or "'" in value: raise Uncertain('fpm_syntax_unsupported')
    if not value or any(char in value for char in '\\{}'):
        raise Uncertain('fpm_value_unsupported')
    return value


def fpm_parameter(key, value):
    """Проверяем только поддержанный literal subset, без INI expressions/constants."""
    if not value.isascii(): raise Uncertain('fpm_value_unsupported')
    integers = {'process.max', 'log_limit', 'emergency_restart_threshold', 'rlimit_files',
                'pm.max_children', 'pm.max_requests', 'pm.start_servers', 'pm.min_spare_servers', 'pm.max_spare_servers'}
    times = {'emergency_restart_interval', 'process_control_timeout', 'systemd_interval',
             'pm.process_idle_timeout', 'request_slowlog_timeout', 'request_terminate_timeout'}
    booleans = {'log_buffering', 'daemonize', 'catch_workers_output', 'decorate_workers_output',
                'clear_env', 'php_admin_flag[log_errors]'}
    identities = {'user', 'group', 'listen.owner', 'listen.group'}
    paths = {'pid', 'error_log', 'access.log', 'slowlog', 'chdir', 'php_admin_value[error_log]'}
    valid = True
    if key in integers: valid = bool(re.fullmatch(r'0|[1-9][0-9]{0,5}', value))
    elif key in times: valid = bool(re.fullmatch(r'(?:0|[1-9][0-9]{0,5})[smhd]?', value))
    elif key in booleans: valid = value.lower() in ('yes', 'no', 'on', 'off', 'true', 'false', '1', '0')
    elif key in identities: valid = bool(re.fullmatch(r'[a-z_][a-z0-9_-]{0,31}', value))
    elif key in paths:
        valid = value.startswith('/') and (value == '/' or all(re.fullmatch(r'[A-Za-z0-9_-][A-Za-z0-9_.-]*', part) for part in value.split('/')[1:]))
    elif key == 'listen.mode': valid = bool(re.fullmatch(r'0[0-7]{3}', value))
    elif key == 'process.priority': valid = bool(re.fullmatch(r'-?(?:0|[1-9][0-9]?)', value)) and -19 <= int(value) <= 20
    elif key == 'listen.backlog': valid = bool(re.fullmatch(r'-1|0|[1-9][0-9]{0,5}', value))
    elif key == 'rlimit_core': valid = bool(re.fullmatch(r'unlimited|0|[1-9][0-9]{0,9}', value))
    elif key == 'log_level': valid = value in ('alert', 'error', 'warning', 'notice', 'debug')
    elif key == 'php_admin_value[memory_limit]': valid = bool(re.fullmatch(r'-1|[1-9][0-9]{0,5}[KMG]?', value))
    if not valid: raise Uncertain('fpm_parameter_unverified')


class Fpm:
    def __init__(self, tree, parameters, version):
        self.tree, self.parameters, self.version = tree, parameters, version
        self.root = '/etc/php/' + version + '/fpm'
        self.graph = IncludeGraph(tree, self.root)
        self.global_values, self.pools = {}, {}
        self.section = self.global_values
        self.sockets = set()

    def file(self, path, *, glob_pool=False):
        text = self.graph.enter(path)
        first = True
        try:
            for row in text.split('\n'):
                self.tree.budget.tick(entries=1)
                if len(row) > 4096: raise Uncertain('config_token_limit')
                row = row.strip(' \t')
                if not row or row.startswith(';'): continue
                match = re.fullmatch(r'\[([a-zA-Z0-9_-]+)\][ \t]*(?:;.*)?', row)
                if glob_pool and first and not match: raise Uncertain('fpm_glob_context_unverified')
                first = False
                if match:
                    name = match[1]
                    if name.lower() == 'global':
                        if glob_pool: raise Uncertain('fpm_glob_order_unverified')
                        self.section = self.global_values
                    else:
                        if name.lower() in self.pools: raise Uncertain('fpm_duplicate_pool')
                        if name != name.lower(): raise Uncertain('fpm_pool_name_unverified')
                        self.section = {}
                        self.pools[name] = self.section
                    continue
                if '=' not in row: raise Uncertain('fpm_syntax_unsupported')
                key, value = row.split('=', 1)
                key, value = key.strip(' \t'), fpm_value(value.strip(' \t'))
                if key == 'include':
                    if self.section is not self.global_values or not value.startswith('/'):
                        raise Uncertain('fpm_include_context_unsupported')
                    for included in self.graph.expand(value): self.file(included, glob_pool='*' in value)
                else:
                    if key not in (FPM_GLOBAL if self.section is self.global_values else FPM_POOL):
                        raise Uncertain('fpm_directive_unsupported')
                    if '$' in value and (key != 'listen' or value.count('$') != value.count('$pool') or '${' in value):
                        raise Uncertain('fpm_value_unsupported')
                    fpm_parameter(key, value)
                    self.section[key] = value
        finally:
            self.graph.leave()

    def inspect(self):
        self.file(self.root + '/php-fpm.conf')
        if self.root + '/pool.d/*.conf' not in self.graph.globs:
            raise Uncertain('fpm_coverage_unconfirmed')
        if not self.pools: raise Uncertain('fpm_pool_incomplete')
        sockets, conflict = set(), False
        for name, pool in self.pools.items():
            self.tree.budget.tick()
            if any(key not in pool for key in ('listen', 'user', 'group', 'pm', 'pm.max_children')):
                raise Uncertain('fpm_pool_incomplete')
            if any(not re.fullmatch(r'[a-z_][a-z0-9_-]{0,31}', pool[key]) for key in ('user', 'group')):
                raise Uncertain('fpm_identity_unverified')
            listen = pool['listen'].replace('$pool', name)
            if not re.fullmatch(r'/run/(?:php|site-manager)/[A-Za-z0-9_.-]+\.sock', listen) or len(listen.encode()) >= 108:
                raise Uncertain('fpm_listen_unsupported')
            if listen in sockets: raise Uncertain('fpm_duplicate_socket')
            sockets.add(listen)
            if pool['pm'] not in ('ondemand', 'static', 'dynamic'):
                raise Uncertain('fpm_pm_unsupported')
            numeric = ('pm.max_children', 'pm.max_requests', 'pm.start_servers', 'pm.min_spare_servers', 'pm.max_spare_servers')
            for key in numeric:
                if key in pool and not re.fullmatch(r'0|[1-9][0-9]{0,5}', pool[key]): raise Uncertain('fpm_limits_unverified')
            if int(pool['pm.max_children']) == 0: raise Uncertain('fpm_limits_unverified')
            if pool['pm'] == 'dynamic':
                if any(key not in pool for key in numeric[2:]): raise Uncertain('fpm_limits_unverified')
                low, start, high, maximum = (int(pool[key]) for key in ('pm.min_spare_servers', 'pm.start_servers', 'pm.max_spare_servers', 'pm.max_children'))
                if not 0 < low <= start <= high <= maximum: raise Uncertain('fpm_limits_unverified')
            if 'pm.process_idle_timeout' in pool and not re.fullmatch(r'[1-9][0-9]{0,5}s?', pool['pm.process_idle_timeout']):
                raise Uncertain('fpm_limits_unverified')
            conflict |= (name == self.parameters.identity or self.parameters.identity in (pool['user'], pool['group'])
                         or listen == self.parameters.infrastructure()['fpm_socket'])
        maximum = self.global_values.get('process.max')
        self.sockets = sockets
        cap = maximum == str(MANAGED_POOL.process_max)
        prefix = 'fpm.' + self.version
        return [Observation(prefix + '.declared_graph', State.CLEAR, 'declared_graph_supported', (Evidence('fpm_configuration', 'declared_graph', 'present'),)),
                Observation(prefix + '.identity', State.CONFLICT if conflict else State.CLEAR,
                            'fpm_resource_conflict' if conflict else 'fpm_resource_absent',
                            (Evidence('fpm_configuration', 'runtime', 'present' if conflict else 'absent'),)),
                Observation(prefix + '.process_max', State.CLEAR if cap else State.UNKNOWN,
                            'fpm_process_max_four' if cap else 'fpm_process_max_unverified'),
                Observation(prefix + '.ram', State.UNKNOWN, 'ram_capacity_not_proven'),
                Observation(prefix + '.loaded_state', State.UNKNOWN, 'runtime_state_not_observed')]


def managed_versions(tree):
    """Узкая административная область offline smoke, не executor admission profile."""
    try:
        value = load(tree.read('/etc/site-manager/managed-profile.json'), 4096)
        fields(value, ('version', 'policy', 'scope', 'machine_id', 'php_masters'))
        if (type(value['version']) is not int or value['version'] != 1 or value['policy'] != POLICY
                or value['scope'] != 'offline_configuration' or type(value['machine_id']) is not str
                or not re.fullmatch('[a-f0-9]{32}', value['machine_id'])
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
        return tuple(value['php_masters'])
    except ValueError as error:
        raise Uncertain('managed_profile_invalid') from error


def configuration(tree, parameters):
    checks = []
    masters = []
    versions = ('8.4', '8.5')
    profiled = False
    try:
        versions = managed_versions(tree)
        profiled = True
        checks.append(Observation('managed_profile', State.CLEAR, 'administrative_scope_validated'))
        for version in ('8.4', '8.5'):
            if version not in versions:
                checks.append(Observation('fpm.' + version + '.declared_graph', State.UNKNOWN, 'administratively_out_of_scope'))
        if parameters.php_version is not None and parameters.php_version not in versions:
            checks.append(Observation('managed_profile.request', State.UNKNOWN, 'requested_master_out_of_scope'))
    except (OSError, Uncertain) as error:
        checks.append(Observation('managed_profile', State.UNKNOWN, reason(error)))
    observers = [(Nginx(tree, parameters), 'nginx')] + [(Fpm(tree, parameters, version), 'fpm.' + version) for version in versions]
    for observer, prefix in observers:
        try:
            checks.extend(observer.inspect())
            if isinstance(observer, Fpm): masters.append(observer)
        except (OSError, Uncertain) as error:
            checks.append(Observation(prefix + '.declared_graph', State.UNKNOWN, reason(error)))
    if len(masters) != len(versions):
        checks.append(Observation('fpm.socket_coverage', State.UNKNOWN, 'fpm_cross_master_coverage_unverified'))
    else:
        collision = len(masters) == 2 and bool(masters[0].sockets & masters[1].sockets)
        checks.append(Observation('fpm.socket_coverage', State.CONFLICT if collision else State.CLEAR,
                                  'fpm_cross_master_socket_conflict' if collision else 'managed_scope_sockets_distinct' if profiled else 'fpm_distinct_master_sockets'))
    checks.append(Observation('configuration_coverage', State.UNKNOWN, 'runtime_and_binary_trust_pending'))
    return checks
