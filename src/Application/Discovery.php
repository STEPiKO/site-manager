<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class Discovery
{
    public function __construct(private FileReader $files, private ?ProcessRunner $processes = null)
    {
    }

    public function inspect(?string $domain = null): InspectionResult
    {
        if ($domain !== null) {
            $domain = (new DomainName($domain))->ascii;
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
            preg_match_all('/^\[([^]\r\n]+)]([^\[]*)/m', $text, $sections, PREG_SET_ORDER);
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
                if (preg_match('~^WorkingDirectory=(/var/www/[\p{L}\p{N}.\-]+)(?:/[^\r\n]*)?$~mu', $text, $match)) {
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
                preg_match_all('/\bserver_name\s+([^;{}]+);/', $text, $names);
                $aliases = [];
                foreach ($names[1] as $group) {
                    foreach (preg_split('/\s+/', trim($group)) ?: [] as $name) {
                        $aliases[] = $name;
                    }
                }
                $aliases = array_values(array_unique($aliases));
                $canonicalAliases = [];
                foreach ($aliases as $alias) {
                    try {
                        $canonicalAliases[] = (new DomainName($alias))->ascii;
                    } catch (\InvalidArgumentException) {
                    }
                }
                if ($aliases === [] || ($domain !== null && !in_array($domain, $canonicalAliases, true))) {
                    continue;
                }
                preg_match_all('~\broot\s+(/[\p{L}\p{N}_./\-]+)\s*;~u', $text, $roots);
                preg_match_all('~\bfastcgi_pass\s+unix:(/[\p{L}\p{N}_./\-]+)\s*;~u', $text, $sockets);
                $registered = [];
                foreach ($aliases as $name) {
                    try {
                        $lookup = (new ConfigurationRepository($this->files))->lookup($name);
                        $registered[$name] = match($lookup->state) {
                            RegistryState::Found => 'registered',RegistryState::Absent => 'not-observed',RegistryState::Invalid => 'invalid-or-pattern',RegistryState::Unavailable => 'unavailable'
                        };
                    } catch (\InvalidArgumentException) {
                        $registered[$name] = 'invalid-or-pattern';
                    }
                }
                $matches = array_values(array_filter($pools, static fn (array $pool): bool => in_array($pool['socket'], $sockets[1], true)));
                $filesystem = [];
                foreach ($roots[1] as $root) {
                    if (str_starts_with($root, '/var/www/') && !str_contains($root, '..')) {
                        $filesystem[$root] = $this->files->files($root) === [] ? 'unavailable' : 'observed';
                    }
                }
                $enabled = 'unavailable';
                if ($this->processes !== null && str_starts_with($path, '/etc/nginx/sites-available/') && $this->processes->run(['test','-r','/etc/nginx/sites-enabled']) !== null && $this->processes->run(['test','-x','/etc/nginx/sites-enabled']) !== null) {
                    $enabled = 'disabled';
                    foreach ($this->files->files('/etc/nginx/sites-enabled/*') as $entry) {
                        $target = $this->processes->run(['readlink','-f','--',$entry]);
                        if ($target === $path) {
                            $enabled = 'enabled';
                            break;
                        }
                        if ($target === null) {
                            $enabled = 'unavailable';
                        }
                    }
                }
                $category = str_contains(basename($path), 'template') ? 'template' : ((in_array('_', $aliases, true) || in_array('localhost', $aliases, true) || str_contains($text, 'default_server')) ? 'system' : 'site');
                $hosts[] = ['enabled' => $enabled, 'category' => $category, 'classification' => 'inferred', 'filesystem' => $filesystem, 'source' => $path, 'server_names' => $aliases, 'canonical_server_names' => $canonicalAliases, 'document_roots' => array_values(array_unique($roots[1])), 'fastcgi_sockets' => array_values(array_unique($sockets[1])), 'declarations' => 'confirmed', 'association' => 'inferred', 'activation' => 'unavailable', 'registration' => $registered, 'pools' => $matches];
            }
        }
        foreach ($units as &$unit) {
            $unit['runtime'] = $this->processes === null ? ['status' => 'unavailable','startup' => 'unavailable'] : (new ServiceProbe($this->processes))->inspect($unit['name']);
        }
        unset($unit);
        $relevant = [];
        foreach ($units as $unit) {
            $unitDomain = null;
            if (isset($unit['site_path'])) {
                try {
                    $unitDomain = (new DomainName(basename($unit['site_path'])))->ascii;
                } catch (\InvalidArgumentException) {
                }
            }
            if ($domain === null || $unitDomain === $domain) {
                $relevant[] = $unit['name'];
            }
        }
        foreach ($units as &$unit) {
            $unit['relevant'] = $domain === null || in_array($unit['name'], $relevant, true) || in_array($unit['target'] ?? '', $relevant, true);
        }
        unset($unit);
        return new InspectionResult($hosts === [] ? 'unavailable' : 'available', ['hosts' => $hosts, 'pools' => $domain === null ? $pools : [], 'units' => $units, 'unavailable_sources' => $unavailable, 'filesystem' => 'unavailable', 'scope' => 'static declarations; includes, activation and runtime state are not resolved']);
    }
}
