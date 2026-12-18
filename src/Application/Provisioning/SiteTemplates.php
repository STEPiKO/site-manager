<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final class SiteTemplates
{
    public static function nginx(SiteParameters $site, bool $tls = false, bool $acme = false): string
    {
        $p = new SiteInfrastructure($site);
        $lines = ['# Site Manager: '.$site->domain, 'server {', '    listen 80;', '    server_name '.$site->domain.';', '    root '.$p->publicRoot.';',
            '    disable_symlinks on;', '    index '.($site->phpVersion === null ? 'index.html;' : 'index.php index.html;'),
            '    access_log '.$p->logs.'/access.log;', '    error_log '.$p->logs.'/nginx-error.log;',
            '    location ~ /\\.(?!well-known(?:/|$)) { deny all; }', '    location ~* \\.(?:key|pem)$ { deny all; }'];
        if ($tls || $acme) {
            $lines[] = '    location ^~ /.well-known/acme-challenge/ { root /var/lib/site-manager/acme; }';
        }
        if ($tls) {
            $lines[2] = '    listen 443 ssl;';
            $lines[] = '    ssl_certificate /etc/letsencrypt/live/'.$site->domain.'/fullchain.pem;';
            $lines[] = '    ssl_certificate_key /etc/letsencrypt/live/'.$site->domain.'/privkey.pem;';
            $lines[] = '    ssl_protocols TLSv1.2 TLSv1.3;';
        }
        if ($site->driver === 'nuxt') {
            $lines = [...$lines, '    location / {', '        proxy_http_version 1.1;',
                '        proxy_set_header Host $host;', '        proxy_set_header X-Forwarded-Host $host;',
                '        proxy_set_header X-Forwarded-Proto $scheme;', '        proxy_set_header X-Forwarded-For $remote_addr;',
                '        proxy_set_header X-Real-IP $remote_addr;', '        proxy_set_header Connection "";',
                '        proxy_pass http://unix:'.self::nuxtSocket($site).';', '    }'];
        } elseif ($site->driver === 'laravel') {
            $lines = [...$lines, '    location / { try_files $uri $uri/ /index.php?$query_string; }', '    location = /index.php {',
                '        include /etc/nginx/fastcgi_params;', '        fastcgi_param SCRIPT_FILENAME '.$p->publicRoot.'/index.php;', '        fastcgi_pass unix:'.$p->socket.';', '    }'];
        } elseif ($site->driver === 'php') {
            $lines = [...$lines, '    location / { try_files $uri $uri/ =404; }', '    location ~ \\.php$ {', '        try_files $uri =404;',
                '        include /etc/nginx/fastcgi_params;', '        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;', '        fastcgi_pass unix:'.$p->socket.';', '    }'];
        } else {
            $lines[] = '    location / { try_files $uri $uri/ =404; }';
        }
        $config = implode("\n", [...$lines, '    location ~* \\.php(?:/|$) { return 404; }', '}', '']);
        if ($tls) {
            $config .= "server {\n    listen 80;\n    server_name ".$site->domain.";\n"
                ."    location ^~ /.well-known/acme-challenge/ { root /var/lib/site-manager/acme; }\n"
                ."    location / { return 301 https://".$site->domain."\$request_uri; }\n}\n";
        }
        return $config;
    }

    public static function nuxtSocket(SiteParameters $site): string
    {
        return '/run/site-manager-'.$site->identity.'-nuxt/server.sock';
    }

    public static function nuxtUnit(SiteParameters $site): string
    {
        return 'site-manager-'.$site->identity.'-nuxt.service';
    }

    public static function nuxtService(SiteParameters $site, bool $frontend = false, bool $legacy = false): string
    {
        $p = new SiteInfrastructure($site);
        $socket = self::nuxtSocket($site);
        // Сокет появляется после exec. Восстанавливаем маску ACL от runtime UID при каждом старте.
        $post = $legacy ? [] : [
            "ExecStartPost=/usr/bin/timeout 20 /bin/sh -ec 'until test -S ".$socket."; do sleep 0.1; done; exec /usr/bin/setfacl -m u:www-data:rw-,m::rw- ".$socket."'",
        ];
        return implode("\n", ['# Site Manager: '.$site->domain,'[Unit]','Description=Nuxt '.$site->domain,
            'After=network.target','[Service]','Type=exec','User='.$site->identity,'Group='.$site->identity,
            'WorkingDirectory='.$p->source.($frontend ? '/frontend' : ''),'RuntimeDirectory='.basename(dirname($socket)),'RuntimeDirectoryMode=0710',
            'Environment=NODE_ENV=production NITRO_HOST=127.0.0.1 NITRO_UNIX_SOCKET='.$socket,
            'ExecStartPre=/usr/bin/setfacl -m u:www-data:--x,d:u::rwx,d:u:www-data:rw-,d:g::---,d:o::--- '.dirname($socket),
            'ExecStart=/usr/bin/node --env-file='.($frontend ? '../.env' : '.env').' .output/server/index.mjs',
            ...$post,
            'Restart=on-failure','RestartSec=3','NoNewPrivileges=true','PrivateTmp=true','ProtectSystem=strict',
            'ProtectHome=true','ReadWritePaths='.$p->runtime,'UMask=0077','MemoryMax=512M','TasksMax=128',
            'StandardOutput=journal','StandardError=journal','[Install]','WantedBy=multi-user.target','']);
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
