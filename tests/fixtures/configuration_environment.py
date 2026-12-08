"""Production-like декларации Debian/Sury; не копия секретов sandbox.test."""
from pathlib import Path


def configuration_files(root):
    root = Path(root)
    files = {
        'etc/nginx/nginx.conf': '''user www-data;
worker_processes auto;
include /etc/nginx/modules-enabled/*.conf;
events { worker_connections 768; }
http {
    include mime.types;
    default_type application/octet-stream;
    sendfile on;
    include /etc/nginx/conf.d/*.conf;
    include /etc/nginx/sites-enabled/*;
}
''',
        'etc/nginx/mime.types': 'types { text/html html htm; application/json json; }\n',
        'etc/nginx/sites-available/default': 'server { listen 80 default_server; server_name _; return 444; }\n',
        'etc/nginx/sites-available/sandbox.test.conf': '''server {
    listen 80;
    server_name sandbox.test;
    root /var/www/sandbox.test/public;
    index index.php;
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.5-fpm-sandbox.sock;
    }
    location ~ \\.php$ { return 404; }
}
''',
        'etc/nginx/fastcgi_params': 'fastcgi_param QUERY_STRING $query_string;\nfastcgi_param REQUEST_METHOD $request_method;\n',
    }
    for version in ('8.4', '8.5'):
        prefix = f'etc/php/{version}/fpm/'
        files[prefix + 'php-fpm.conf'] = f'[global]\npid = /run/php/php{version}-fpm.pid\nerror_log = /var/log/php{version}-fpm.log\nprocess.max = 4\ninclude=/etc/php/{version}/fpm/pool.d/*.conf\n'
        files[prefix + 'pool.d/www.conf'] = f'[www]\nuser=www-data\ngroup=www-data\nlisten=/run/php/php{version}-fpm.sock\nlisten.owner=www-data\nlisten.group=www-data\npm=dynamic\npm.max_children=5\npm.start_servers=2\npm.min_spare_servers=1\npm.max_spare_servers=3\n'
    files['etc/php/8.5/fpm/pool.d/sandbox.conf'] = '[sandbox]\nuser=sandbox\ngroup=sandbox\nlisten=/run/php/php8.5-fpm-sandbox.sock\npm=ondemand\npm.max_children=4\npm.process_idle_timeout=30s\npm.max_requests=500\nphp_admin_value[memory_limit]=256M\n'
    for name in ('etc/nginx/modules-enabled', 'etc/nginx/conf.d', 'etc/nginx/sites-enabled'):
        (root/name).mkdir(parents=True, exist_ok=True)
    for name, value in files.items():
        path = root/name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(value)
        path.chmod(0o644)
    # Фиксируем права только test fixture, независимо от ambient umask.
    for path in (root/'etc').rglob('*'):
        if path.is_dir(): path.chmod(0o755)
    (root/'etc').chmod(0o755)
    for name in ('default', 'sandbox.test.conf'):
        (root/'etc/nginx/sites-enabled'/name).symlink_to('../sites-available/' + name)
