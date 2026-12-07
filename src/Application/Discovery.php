<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class Discovery
{
    public function __construct(private FileReader $files)
    {
    }

    public function inspect(?string $domain = null): InspectionResult
    {
        if ($domain !== null) {
            SiteConfiguration::validateDomain($domain);
        }
        $hosts = [];
        $unavailable = [];
        $pools = [];
        foreach ($this->files->files('/etc/php/*/fpm/pool.d/*.conf') as $path) {
            $text = $this->files->read($path);
            if ($text === null) {
                $unavailable[] = $path;
                continue;
            }
            preg_match('~/etc/php/([0-9.]+)/~', $path, $version);
            preg_match_all('/^\[([^\]\r\n]+)\]([^\[]*)/m', $text, $sections, PREG_SET_ORDER);
            foreach ($sections as $section) {
                $values = [];
                foreach (['user', 'listen'] as $key) {
                    if (preg_match('/^\s*'. $key .'\s*=\s*([a-zA-Z0-9_\/.:\-]+)\s*$/m', $section[2], $match)) {
                        $values[$key] = $match[1];
                    }
                }
                $pools[] = ['source' => $path, 'name' => $section[1], 'php_version' => $version[1] ?? null, 'user' => $values['user'] ?? null, 'socket' => $values['listen'] ?? null, 'evidence' => 'confirmed'];
            }
        }
        $units = [];
        foreach (['/etc/systemd/system/*.service', '/etc/systemd/system/*.timer'] as $pattern) {
            foreach ($this->files->files($pattern) as $path) {
                $text = $this->files->read($path);
                if ($text === null) {
                    $unavailable[] = $path;
                    continue;
                }
                if (preg_match('~^WorkingDirectory=(/var/www/[a-z0-9.\-]+)(?:/[^\r\n]*)?$~m', $text, $match)) {
                    $kind = str_contains($text, 'queue:work') ? 'queue-worker' : (str_contains($text, 'schedule:run') ? 'scheduler' : 'unknown');
                    $units[] = ['name' => basename($path), 'site_path' => $match[1], 'kind' => $kind, 'evidence' => 'inferred'];
                }
                if (str_ends_with($path, '.timer')) {
                    preg_match('/^Unit=([a-zA-Z0-9_.@\-]+\.service)$/m', $text, $target);
                    $units[] = ['name' => basename($path), 'target' => $target[1] ?? basename($path, '.timer').'.service', 'evidence' => 'confirmed'];
                }
            }
        }
        foreach (['/etc/nginx/sites-available/*', '/etc/nginx/conf.d/*.conf'] as $pattern) {
            foreach ($this->files->files($pattern) as $path) {
                $text = $this->files->read($path);
                if ($text === null) {
                    $unavailable[] = $path;
                    continue;
                }
                // Ограниченный анализ деклараций: include и наследование не интерпретируются.
                $text = preg_replace('/#[^\r\n]*/', '', $text) ?? '';
                preg_match_all('/\bserver_name\s+([a-zA-Z0-9.*_\-\s]+);/', $text, $names);
                $aliases = [];
                foreach ($names[1] as $group) {
                    foreach (preg_split('/\s+/', trim($group)) ?: [] as $name) {
                        $aliases[] = $name;
                    }
                }
                $aliases = array_values(array_unique($aliases));
                if ($aliases === [] || ($domain !== null && !in_array($domain, $aliases, true))) {
                    continue;
                }
                preg_match_all('~\broot\s+(/[a-zA-Z0-9_./\-]+)\s*;~', $text, $roots);
                preg_match_all('~\bfastcgi_pass\s+unix:(/[a-zA-Z0-9_./\-]+)\s*;~', $text, $sockets);
                $registered = [];
                foreach ($aliases as $name) {
                    try {
                        $registered[$name] = (new ConfigurationRepository($this->files))->site($name) !== null ? 'registered' : 'unavailable';
                    } catch (\InvalidArgumentException) {
                        $registered[$name] = 'invalid-or-pattern';
                    }
                    if ($registered[$name] === 'unavailable' && $this->files->files('/etc/site-manager/sites/'.$name.'.yaml') === []) {
                        $registered[$name] = 'not-observed';
                    }
                }
                $matches = array_values(array_filter($pools, static fn (array $pool): bool => in_array($pool['socket'], $sockets[1], true)));
                $filesystem = [];
                foreach ($roots[1] as $root) {
                    if (str_starts_with($root, '/var/www/') && !str_contains($root, '..')) {
                        $filesystem[$root] = $this->files->files($root) === [] ? 'unavailable' : 'observed';
                    }
                }
                $hosts[] = ['filesystem' => $filesystem, 'source' => $path, 'server_names' => $aliases, 'document_roots' => array_values(array_unique($roots[1])), 'fastcgi_sockets' => array_values(array_unique($sockets[1])), 'declarations' => 'confirmed', 'association' => 'inferred', 'activation' => 'unavailable', 'registration' => $registered, 'pools' => $matches];
            }
        }
        return new InspectionResult($hosts === [] ? 'unavailable' : 'available', ['hosts' => $hosts, 'pools' => $domain === null ? $pools : [], 'units' => $units, 'unavailable_sources' => $unavailable, 'filesystem' => 'unavailable', 'scope' => 'static declarations; includes, activation and runtime state are not resolved']);
    }
}
