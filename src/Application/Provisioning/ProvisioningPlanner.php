<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

use SiteManager\Application\{ProcessRunner,FileReader,ConfigurationRepository,Discovery};

final readonly class ProvisioningPlanner implements SitePlanner
{
    public function __construct(private ProcessRunner $processes, private FileReader $files, private DriverRegistry $drivers = new DriverRegistry(), private ?\SiteManager\Application\Privilege\PreflightGateway $preflight = null)
    {
    }
    public function plan(SiteParameters $site): ProvisioningPlan
    {
        $driver = $this->drivers->get($site->driver);
        $infra = new SiteInfrastructure($site);
        $checks = [];
        foreach ([$infra->source,$infra->runtime,$infra->logs,$infra->nginx,$infra->enabled,$infra->registry,$infra->pool,$infra->socket] as $path) {
            if ($path !== null) {
                $checks[] = $this->vacant($path);
            }
        }
        // Обнаружение legacy Unicode/case aliases без переименования ресурсов.
        foreach (['/var/www','/var/lib/sites','/var/log/sites','/etc/nginx/sites-available','/etc/nginx/sites-enabled','/etc/site-manager/sites'] as $directory) {
            $inventory = $this->processes->run(['/usr/bin/find',$directory,'-mindepth','1','-maxdepth','1','-printf','%f\0']);
            if ($inventory === null) {
                $checks[] = new PlanCheck('legacy aliases '.$directory, CheckState::Unknown, 'Legacy domain inventory unavailable');
                continue;
            }
            foreach (explode("\0", $inventory) as $entry) {
                $candidates = match ($directory) {
                    '/etc/site-manager/sites' => [preg_replace('/\.yaml$/', '', $entry)],
                    '/etc/nginx/sites-available', '/etc/nginx/sites-enabled' => [$entry,preg_replace('/\.conf$/', '', $entry)],
                    default => [$entry],
                };
                foreach (array_unique($candidates) as $candidate) {
                    try {
                        $alias = new \SiteManager\Application\DomainName((string)$candidate);
                    } catch (\InvalidArgumentException) {
                        continue;
                    }
                    if ($alias->ascii === $site->domain) {
                        $checks[] = new PlanCheck($directory.'/'.$entry, CheckState::Conflict, 'Existing canonical or legacy domain alias; no automatic migration');
                        break;
                    }
                }
            }
        }
        $registration = (new ConfigurationRepository($this->files))->lookup($site->domain);
        $checks[] = new PlanCheck('registration', match($registration->state) {
            \SiteManager\Application\RegistryState::Found, \SiteManager\Application\RegistryState::Invalid => CheckState::Conflict,
            \SiteManager\Application\RegistryState::Absent => CheckState::Clear,
            default => CheckState::Unknown,
        }, 'Registry lookup: '.$registration->state->value);
        foreach (['passwd','group'] as $database) {
            $inventory = $this->processes->run(['/usr/bin/getent',$database]);
            $state = $inventory === null ? CheckState::Unknown : (preg_match('/^'.preg_quote($site->identity, '/').':/m', $inventory) ? CheckState::Conflict : CheckState::Unknown);
            $checks[] = new PlanCheck($database.':'.$site->identity, $state, $state === CheckState::Conflict ? 'Identity exists' : 'NSS enumeration cannot prove absence; requires authoritative recheck');
        }
        $discovery = (new Discovery($this->files))->inspect();
        foreach ($discovery->data['hosts'] as $host) {
            if (in_array($site->domain, $host['canonical_server_names'] ?? $host['server_names'], true) || in_array($infra->publicRoot, $host['document_roots'], true)) {
                $checks[] = new PlanCheck($host['source'], CheckState::Conflict, 'Existing Nginx declaration matches domain or root');
            }
        }
        foreach ($discovery->data['pools'] as $pool) {
            if ($pool['name'] === $site->identity || $pool['user'] === $site->identity || ($infra->socket !== null && $pool['socket'] === $infra->socket)) {
                $checks[] = new PlanCheck($pool['source'], CheckState::Conflict, 'Existing FPM pool, runtime identity or socket');
            }
        }
        $checks[] = new PlanCheck('configuration coverage', CheckState::Unknown, 'Static discovery cannot prove absence across includes, wildcard names or inaccessible configuration');
        if ($driver->usesPhp()) {
            $cli = $this->processes->run(['/usr/bin/php'.$site->phpVersion,'-n','-r','echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;']);
            $checks[] = new PlanCheck('PHP CLI '.$site->phpVersion, $cli === $site->phpVersion ? CheckState::Clear : CheckState::Unknown, 'Installed CLI version must match requested version');
            $fpm = $this->processes->run(['/usr/sbin/php-fpm'.$site->phpVersion,'-n','-v']);
            $checks[] = new PlanCheck('PHP-FPM '.$site->phpVersion, $fpm !== null && preg_match('/PHP '.preg_quote((string)$site->phpVersion, '/').'\.[0-9]+\b/', $fpm) && str_contains($fpm, 'fpm-fcgi') ? CheckState::Clear : CheckState::Unknown, 'Installed FPM binary must report requested version; runtime service not implied');
            $checks[] = new PlanCheck('FPM resource budget', CheckState::Unknown, 'Global process.max=4 per version is a supplied baseline, not an observed available budget');
        }
        $operations = [new PlanOperation(OperationType::Identity, $site->identity, ['group' => $site->identity,'shell' => '/usr/sbin/nologin','system' => true])];
        foreach ([$infra->source => 'web',$infra->publicRoot => 'web',$infra->runtime => $site->identity] as $path => $owner) {
            $operations[] = new PlanOperation(OperationType::Directory, $path, ['owner' => $owner,'group' => $site->identity,'mode' => $owner === 'web' ? '2750' : '0750']);
        }
        $operations[] = new PlanOperation(OperationType::Directory, $infra->logs, ['owner' => 'root','group' => 'adm','mode' => '0750']);
        $operations[] = new PlanOperation(OperationType::Access, $infra->source, ['source_owner' => 'web','runtime_user' => $site->identity,'runtime_read_only' => true,'writable_paths' => array_map(static fn (string $path): string => $infra->source.'/'.$path, $driver->writablePaths()),'nginx_user' => 'www-data','nginx_public_root' => $infra->publicRoot,'deny_private_paths' => ['.git','.env','.env.*','*.key','*.pem']]);
        $operations[] = new PlanOperation(OperationType::Nginx, $infra->nginx, ['domain' => $site->domain,'root' => $infra->publicRoot,'enabled_path' => $infra->enabled,'php_policy' => $driver->phpPolicy(),'validate_before_apply' => true]);
        if ($infra->pool !== null && $infra->socket !== null) {
            $operations[] = new PlanOperation(OperationType::Fpm, $infra->pool, ['name' => $site->identity,'user' => $site->identity,'group' => $site->identity,'socket' => $infra->socket,'socket_group' => 'www-data','socket_mode' => '0660','pm' => 'ondemand','php_version' => (string)$site->phpVersion,
                'max_children' => 4,'idle_timeout' => '30s','max_requests' => 500,'memory_limit' => '256M','required_process_max' => 4]);
        }
        $operations[] = new PlanOperation(OperationType::Registry, $infra->registry, $site->configuration()->registryData());
        $warnings = ['Read-only proposal; privileged execution is disabled and no resource is created.','All observations must be revalidated under a lock before future execution.','No credentials, databases, Redis, DNS, SSL, Git or background services are provisioned.','Deny basename patterns are not a secret scanner: executor must validate paths, symlinks, ACL and isolate source root before publication.'];
        $response = null;
        if ($this->preflight !== null) {
            try {
                $response = $this->preflight->request(new \SiteManager\Application\Privilege\PreflightRequest($site, true));
                if ($response->readiness === 'ready') {
                    $proof = [];
                    foreach ($response->checks as $item) {
                        if ($item->state === CheckState::Clear) {
                            $proof[$item->id] = true;
                        }
                    }
                    $coverage = [$infra->source => 'fs.source',$infra->runtime => 'fs.runtime',$infra->logs => 'fs.logs',
                        $infra->nginx => 'fs.nginx',$infra->enabled => 'fs.nginx_enabled',$infra->registry => 'fs.registry',
                        'registration' => 'fs.registry','passwd:'.$site->identity => 'nss.runtime_user',
                        'group:'.$site->identity => 'nss.runtime_group','configuration coverage' => 'configuration_coverage'];
                    if ($infra->pool !== null && $infra->socket !== null) {
                        $coverage[$infra->pool] = 'fs.fpm_pool';
                        $coverage[$infra->socket] = 'fs.fpm_socket';
                        $coverage['FPM resource budget'] = 'fpm.'.$site->phpVersion.'.process_max';
                    }
                    foreach (['/var/www' => 'source','/var/lib/sites' => 'runtime','/var/log/sites' => 'logs',
                        '/etc/nginx/sites-available' => 'nginx','/etc/nginx/sites-enabled' => 'nginx_enabled','/etc/site-manager/sites' => 'registry'] as $directory => $resource) {
                        $coverage['legacy aliases '.$directory] = 'legacy.'.$resource;
                    }
                    $checks = array_map(static function (PlanCheck $check) use ($coverage, $proof): PlanCheck {
                        $id = $coverage[$check->resource] ?? null;
                        return $check->state === CheckState::Unknown && $id !== null && isset($proof[$id])
                            ? new PlanCheck($check->resource, CheckState::Clear, $check->reason.'; superseded by authoritative '.$id)
                            : $check;
                    }, $checks);
                }
                foreach ($response->checks as $check) {
                    if ($check->category() === 'diagnostic') {
                        $warnings[] = 'Preflight '.$check->id.': '.$check->state->value.' ('.$check->reasonCode.').';
                    } else {
                        $checks[] = new PlanCheck('preflight:'.$check->id, $check->state, ucfirst($check->category()).': '.$check->reasonCode);
                    }
                }
            } catch (\Throwable) {
                $checks[] = new PlanCheck('preflight:transport', CheckState::Unknown, 'Preflight unavailable');
            }
            // Даже чистый/неполный ответ не разрешает исполнение: архитектурный допуск 4.3.5 не открывает privileged execution.
            $checks[] = new PlanCheck('preflight:execution', $response?->readiness === 'ready' ? CheckState::Clear : CheckState::Unknown, 'Execution requires a new authoritative preflight under lock');
        }
        return new ProvisioningPlan($infra, $operations, $checks, $warnings, $response);
    }
    private function vacant(string $path): PlanCheck
    {
        // Проверка каждого предка не следует symlinks. Ошибка не означает отсутствие.
        $parent = dirname($path);
        $ancestors = [];
        for ($cursor = $parent; $cursor !== '/'; $cursor = dirname($cursor)) {
            $ancestors[] = $cursor;
        }
        foreach (array_reverse($ancestors) as $ancestor) {
            $type = $this->processes->run(['/usr/bin/stat','-c','%F','--',$ancestor]);
            if ($type === null) {
                return new PlanCheck($path, CheckState::Unknown, 'Ancestor is missing or inaccessible');
            }
            if ($type !== 'directory') {
                return new PlanCheck($path, CheckState::Conflict, 'Unsafe ancestor type (including symlink)');
            }
        }
        $entries = $this->processes->run(['/usr/bin/find',$parent,'-mindepth','1','-maxdepth','1','-printf','%f\0']);
        if ($entries === null) {
            return new PlanCheck($path, CheckState::Unknown, 'Directory enumeration unavailable');
        }
        return in_array(basename($path), explode("\0", $entries), true) ? new PlanCheck($path, CheckState::Conflict, 'Resource already exists; ownership does not permit replacement') : new PlanCheck($path, CheckState::Clear, 'No matching entry in observed parent directory');
    }
}
