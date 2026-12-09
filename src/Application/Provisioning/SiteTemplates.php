<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final class SiteTemplates
{
    public static function nginx(SiteParameters $site): string
    {
        $p = new SiteInfrastructure($site);
        $lines = ['# Site Manager: '.$site->domain, 'server {', '    listen 80;', '    server_name '.$site->domain.';', '    root '.$p->publicRoot.';',
            '    disable_symlinks on;', '    index '.($site->driver === 'static' ? 'index.html;' : 'index.php index.html;'),
            '    access_log '.$p->logs.'/access.log;', '    error_log '.$p->logs.'/nginx-error.log;',
            '    location ~ /\\.(?!well-known(?:/|$)) { deny all; }', '    location ~* \\.(?:key|pem)$ { deny all; }'];
        if ($site->driver === 'laravel') {
            $lines = [...$lines, '    location / { try_files $uri $uri/ /index.php?$query_string; }', '    location = /index.php {',
                '        include /etc/nginx/fastcgi_params;', '        fastcgi_param SCRIPT_FILENAME '.$p->publicRoot.'/index.php;', '        fastcgi_pass unix:'.$p->socket.';', '    }'];
        } elseif ($site->driver === 'php') {
            $lines = [...$lines, '    location / { try_files $uri $uri/ =404; }', '    location ~ \\.php$ {', '        try_files $uri =404;',
                '        include /etc/nginx/fastcgi_params;', '        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;', '        fastcgi_pass unix:'.$p->socket.';', '    }'];
        } else {
            $lines[] = '    location / { try_files $uri $uri/ =404; }';
        }
        return implode("\n", [...$lines, '    location ~* \\.php(?:/|$) { return 404; }', '}', '']);
    }

    public static function fpm(SiteParameters $site): string
    {
        $p = new SiteInfrastructure($site);
        return implode("\n", ['; Site Manager: '.$site->domain, '['.$site->identity.']', 'user = '.$site->identity, 'group = '.$site->identity,
            'listen = '.$p->socket, 'listen.owner = www-data', 'listen.group = www-data', 'listen.mode = 0660', 'pm = ondemand',
            'pm.max_children = 4', 'pm.process_idle_timeout = 30s', 'pm.max_requests = 500', 'clear_env = yes', 'security.limit_extensions = .php',
            'php_admin_value[memory_limit] = 256M', 'php_admin_flag[log_errors] = on', 'php_admin_value[error_log] = '.$p->logs.'/php-error.log',
            'php_admin_value[upload_tmp_dir] = '.$p->runtime.'/tmp', 'php_admin_value[session.save_path] = '.$p->runtime.'/sessions', '']);
    }
}
