"""Фиксированные шаблоны 4.4. Только offline executor; не загружаются из сайта."""
import json
from preflight_protocol import Parameters
from preflight_configuration import MANAGED_POOL


def nginx(site: Parameters) -> str:
    paths = site.infrastructure()
    root = paths['document_root']
    lines = [
        'server {', '    listen 80;', f'    server_name {site.domain_ascii};',
        f'    root {root};',
        '    index index.html;' if site.driver == 'static' else '    index index.php index.html;',
        f"    access_log {paths['logs']}/access.log;",
        f"    error_log {paths['logs']}/nginx-error.log;",
        # Defense in depth: содержимое public обязан контролировать deploy-пользователь.
        r'    location ~ /\.(?!well-known(?:/|$)) { deny all; }',
        r'    location ~* \.(?:key|pem)$ { deny all; }',
    ]
    if site.driver == 'laravel':
        lines += ['    location / { try_files $uri $uri/ /index.php?$query_string; }',
                  '    location = /index.php {', '        include /etc/nginx/fastcgi_params;',
                  f'        fastcgi_param SCRIPT_FILENAME {root}/index.php;',
                  f"        fastcgi_pass unix:{paths['fpm_socket']};", '    }',
                  r'    location ~* \.php(?:/|$) { return 404; }']
    elif site.driver == 'php':
        lines += ['    location / { try_files $uri $uri/ =404; }',
                  r'    location ~ \.php$ {', '        try_files $uri =404;',
                  '        include /etc/nginx/fastcgi_params;',
                  '        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;',
                  f"        fastcgi_pass unix:{paths['fpm_socket']};", '    }',
                  r'    location ~* \.php(?:/|$) { return 404; }']
    else:
        lines += [r'    location ~* \.php(?:/|$) { return 404; }',
                  '    location / { try_files $uri $uri/ =404; }']
    return '\n'.join(lines + ['}', ''])


def fpm(site: Parameters) -> str:
    if site.php_version is None:
        raise ValueError('PHP not applicable')
    paths = site.infrastructure()
    return '\n'.join([
        f'[{site.identity}]', f'user = {site.identity}', f'group = {site.identity}',
        f"listen = {paths['fpm_socket']}", 'listen.owner = www-data',
        'listen.group = www-data', 'listen.mode = 0660', f'pm = {MANAGED_POOL.pm}',
        f'pm.max_children = {MANAGED_POOL.max_children}', f'pm.process_idle_timeout = {MANAGED_POOL.idle_timeout}', f'pm.max_requests = {MANAGED_POOL.max_requests}',
        'clear_env = yes', 'security.limit_extensions = .php',
        f'php_admin_value[memory_limit] = {MANAGED_POOL.memory_limit}', 'php_admin_flag[log_errors] = on',
        f"php_admin_value[error_log] = {paths['logs']}/php-error.log", ''])


def registry(site: Parameters) -> str:
    # JSON scalars являются YAML scalars; сохраняется существующая schema.
    data = {'domain': site.domain_ascii, 'driver': site.driver,
            'php_version': site.php_version, 'enabled': True,
            'document_root': site.document_root}
    return ''.join(f'{key}: {json.dumps(value)}\n' for key, value in data.items())
