<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

use SiteManager\Application\{DomainName,SiteConfiguration};
use SiteManager\Infrastructure\SiteCommandRunner;
use Symfony\Component\Yaml\Yaml;

/** Один административный workflow: lock, backup, configtest, reload, registry. */
final class SiteManager
{
    private const string STATE = '/var/lib/site-manager';
    /** @var array<string,string|null> */
    private array $backups = [];
    /** @var list<string> */
    private array $versions = [];
    private bool $reloadAttempted = false;

    public function __construct(private readonly SiteCommandRunner $commands = new SiteCommandRunner(), private readonly string $prefix = '', private readonly int $owner = 0)
    {
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public function handle(array $request): array
    {
        $operation = $request['operation'] ?? null;
        $application = is_string($operation) && \SiteManager\Application\Deployment\DeploymentRequest::supports($operation);
        if ($application) {
            \SiteManager\Application\Deployment\DeploymentRequest::validate($request);
        }
        if (!$application && (!is_string($operation) || !in_array($operation, ['plan','create','edit','enable','disable','php','logs','remove'], true)
            || array_diff(array_keys($request), ['operation','domain','driver','php','document_root','purge','confirmed','lines','log']) !== []
            || !is_string($request['domain'] ?? null))) {
            throw new \InvalidArgumentException('Invalid site request');
        }
        $fields = match ($operation) {
            'plan','create' => ['driver','php','document_root'],
            'edit' => ['php','document_root'], 'php' => ['php'],
            'remove' => ['purge','confirmed'], 'logs' => ['log','lines'], default => [],
        };
        if (!$application && array_diff(array_keys($request), ['operation','domain', ...$fields]) !== []) {
            throw new \InvalidArgumentException('Unexpected operation parameters');
        }
        if (!is_string($request['domain'] ?? null)) {
            throw new \InvalidArgumentException('Domain is required');
        }
        $domain = new DomainName($request['domain']);
        $domain->assertFilesystemSafe();
        foreach (['driver','php','document_root','log'] as $key) {
            if (isset($request[$key]) && !is_string($request[$key])) {
                throw new \InvalidArgumentException('Invalid '.$key);
            }
        }
        foreach (['purge','confirmed'] as $key) {
            if (isset($request[$key]) && !is_bool($request[$key])) {
                throw new \InvalidArgumentException('Invalid '.$key);
            }
        }
        $this->trusted(self::STATE, true);
        $this->backups = [];
        $this->versions = [];
        $this->reloadAttempted = false;
        $lockPath = self::STATE.'/sites.lock';
        $this->safeOptionalFile($lockPath);
        $lock = fopen($this->path($lockPath), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Site operation is busy');
        }
        try {
            if ($this->exists(self::STATE.'/sites.pending')) {
                throw new \RuntimeException('Interrupted operation: inspect /var/lib/site-manager/sites.pending and its backup before retrying.');
            }
            if (in_array($operation, ['plan','create'], true)) {
                $site = new SiteParameters($domain->ascii, $request['driver'] ?? '', $request['php'] ?? null, $request['document_root'] ?? null);
                $this->preflight($site);
                if ($operation === 'plan') {
                    return ['status' => 'ready', 'message' => 'Preflight completed; execution repeats all checks under lock.'];
                }
                return $this->change($operation, $site, null, true, false);
            }
            $old = $this->registered($domain->ascii);
            $before = new SiteParameters($old->domain, $old->driver, $old->phpVersion, $old->documentRoot);
            if ($application) {
                return (new \SiteManager\Application\Deployment\ApplicationDeployment($this, $this->commands))->handle($before, $request);
            }
            $guardOperation = in_array($operation, ['php','edit'], true) && (!isset($request['php']) || $request['php'] === $before->phpVersion) ? 'inspect' : (string)$operation;
            \SiteManager\Application\Deployment\ApplicationDeployment::guardLifecycle($this, $before, $guardOperation);
            if ($operation === 'logs') {
                return $this->logs($before, $request);
            }
            $this->assertManaged($before, $old->enabled);
            if ($operation === 'remove' && ($request['confirmed'] ?? false) !== true) {
                throw new \InvalidArgumentException('Removal requires explicit confirmation');
            }
            $site = $before;
            if (in_array($operation, ['edit','php'], true)) {
                if ($operation === 'php' && !isset($request['php'])) {
                    return ['status' => 'completed', 'php_version' => $old->phpVersion, 'message' => 'Current PHP version: '.($old->phpVersion ?? 'not applicable')];
                }
                $site = new SiteParameters($domain->ascii, $old->driver, $request['php'] ?? $old->phpVersion, $request['document_root'] ?? $old->documentRoot);
                $this->sourcePath((new SiteInfrastructure($site))->publicRoot);
                $this->commands->run(['/usr/sbin/runuser','-u','www-data','--','/usr/bin/test','-r',(new SiteInfrastructure($site))->publicRoot]);
                $this->commands->run(['/usr/sbin/runuser','-u','www-data','--','/usr/bin/test','-x',(new SiteInfrastructure($site))->publicRoot]);
                $this->runtime($site);
                if ($site->phpVersion !== $before->phpVersion && (new SiteInfrastructure($site))->pool !== null) {
                    $target = new SiteInfrastructure($site);
                    $this->vacant((string)$target->pool);
                    $this->vacant((string)$target->socket);
                    if (str_contains($this->commands->run(['/usr/sbin/php-fpm'.$site->phpVersion,'-tt']), $site->identity)) {
                        throw new \RuntimeException('Runtime identity conflicts with the target FPM master');
                    }
                }
            }
            if (in_array($operation, ['enable','edit','php'], true)) {
                $this->nginxConflicts($site, true);
            }
            $enabled = match ($operation) {
                'enable' => true, 'disable','remove' => false, default => $old->enabled
            };
            return $this->change($operation, $site, $before, $enabled, ($request['purge'] ?? false) === true);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function preflight(SiteParameters $site): void
    {
        $p = new SiteInfrastructure($site);
        foreach ([$p->source,$p->runtime,$p->logs,$p->registry,$p->nginx,$p->enabled,$p->pool,$p->socket] as $path) {
            if ($path !== null) {
                $this->vacant($path);
            }
        }
        if ($site->driver === 'nuxt') {
            $unit = SiteTemplates::nuxtUnit($site);
            $this->vacant('/etc/systemd/system/'.$unit);
            if (trim($this->commands->run(['/usr/bin/systemctl','show','--property=LoadState','--value',$unit], [0,4])) !== 'not-found') {
                throw new \RuntimeException('Nuxt service name is already in use');
            }
            $this->vacant(dirname(SiteTemplates::nuxtSocket($site)));
            foreach (['/usr/bin/node','/usr/bin/npm'] as $binary) {
                $this->commands->run(['/usr/bin/test','-x',$binary]);
            }
            $this->commands->run(['/usr/sbin/runuser','-u','web','--','/usr/bin/node','--env-file=/dev/null','--version']);
        }
        $this->commands->run(['/usr/bin/systemctl','is-active','--quiet','nginx']);
        foreach (['/var/www','/var/lib/sites','/var/log/sites','/etc/site-manager/sites','/etc/nginx/sites-available','/etc/nginx/sites-enabled'] as $directory) {
            $this->trusted($directory, true);
            $entries = scandir($this->path($directory));
            if ($entries === false) {
                throw new \RuntimeException('Directory inventory unavailable');
            }
            foreach ($entries as $entry) {
                $candidate = preg_replace('/\.(?:conf|yaml)$/', '', $entry) ?? $entry;
                try {
                    $alias = new DomainName($candidate);
                } catch (\InvalidArgumentException) {
                    continue;
                }
                if ($alias->ascii === $site->domain) {
                    throw new \RuntimeException('Existing domain alias in '.$directory);
                }
            }
        }
        foreach (['passwd','group'] as $database) {
            if (trim($this->commands->run(['/usr/bin/getent',$database,$site->identity], [0,2])) !== '') {
                throw new \RuntimeException('Runtime identity already exists');
            }
        }
        foreach ([['passwd','web'],['passwd','www-data'],['group','adm']] as [$database,$name]) {
            $this->commands->run(['/usr/bin/getent',$database,$name]);
        }
        $this->runtime($site);
        $this->nginxConflicts($site, false);
        foreach (['8.4','8.5'] as $version) {
            if (!$this->exists('/etc/php/'.$version.'/fpm')) {
                continue;
            }

            $pools = glob(
                $this->path('/etc/php/'.$version.'/fpm/pool.d/*.conf')
            );

            if ($pools === false) {
                throw new \RuntimeException('FPM pool inventory unavailable');
            }

            if ($pools === []) {
                continue;
            }

            $dump = $this->commands->run(['/usr/sbin/php-fpm'.$version,'-tt']);

            if (str_contains($dump, $site->identity)) {
                throw new \RuntimeException('Runtime identity conflicts with an existing FPM pool');
            }
        }
    }

    private function nginxConflicts(SiteParameters $site, bool $managed): void
    {
        $p = new SiteInfrastructure($site);
        // nginx -T раскрывает includes штатным parser. Regex-имена требуют ручного разбора.
        $dump = $this->commands->run(['/usr/sbin/nginx','-T']);
        if ($managed) {
            foreach ([$p->nginx,$p->enabled] as $path) {
                $dump = preg_replace('~^# configuration file '.preg_quote($path, '~').':\n.*?(?=^# configuration file |\z)~ms', '', $dump) ?? $dump;
            }
        }
        foreach (glob($this->path('/etc/nginx/sites-available/*')) ?: [] as $file) {
            if ($managed && $file === $this->path($p->nginx)) {
                continue;
            }
            if (is_file($file) && !is_link($file)) {
                $content = file_get_contents($file, false, null, 0, 1048577);
                if ($content === false || strlen($content) > 1048576) {
                    throw new \RuntimeException('Nginx inventory unavailable');
                }
                $dump .= "\n".$content;
            }
        }
        $dump = preg_replace('/^[ \t]*#.*$/m', '', $dump) ?? $dump;
        if (str_contains($dump, $p->source)) {
            throw new \RuntimeException('Source path is already referenced by Nginx');
        }
        preg_match_all('/\bserver_name\s+([^;]+);/', $dump, $matches);
        foreach ($matches[1] as $names) {
            foreach (preg_split('/\s+/', trim($names)) ?: [] as $name) {
                $name = trim($name, "\"'");
                if (str_starts_with($name, '~') || str_contains($name, '$')) {
                    throw new \RuntimeException('Dynamic Nginx server_name requires manual conflict review');
                }
                if ($name === '_') {
                    continue;
                }
                $plain = ltrim($name, '*.');
                try {
                    $canonical = (new DomainName($plain))->ascii;
                } catch (\InvalidArgumentException) {
                    $canonical = $plain;
                }
                $wildcard = str_contains($name, '*') || str_starts_with($name, '.');
                if ($canonical === $site->domain || ($wildcard && (fnmatch(str_replace($plain, $canonical, $name), $site->domain) || str_ends_with($site->domain, '.'.$canonical)))) {
                    throw new \RuntimeException('Domain conflicts with an existing Nginx server_name');
                }
            }
        }
    }

    private function runtime(SiteParameters $site): void
    {
        if ($site->phpVersion === null) {
            return;
        }
        $this->trusted('/etc/php/'.$site->phpVersion.'/fpm/pool.d', true);
        $this->trusted('/run/site-manager', true);
        $version = trim($this->commands->run(['/usr/bin/php'.$site->phpVersion,'-n','-r','echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;']));
        if ($version !== $site->phpVersion) {
            throw new \RuntimeException('Requested PHP CLI version is unavailable');
        }
        $this->commands->run(['/usr/sbin/php-fpm'.$site->phpVersion,'-t']);
        $this->commands->run(['/usr/bin/systemctl','is-active','--quiet','php'.$site->phpVersion.'-fpm']);
    }

    public function registered(string $domain): SiteConfiguration
    {
        $path = '/etc/site-manager/sites/'.$domain.'.yaml';
        $this->trusted($path);
        try {
            $value = Yaml::parse($this->read($path));
        } catch (\Symfony\Component\Yaml\Exception\ParseException) {
            throw new \RuntimeException('Invalid site registry YAML');
        }
        if (!is_array($value)) {
            throw new \RuntimeException('Invalid registry');
        }
        $site = SiteConfiguration::fromArray($value, $domain);
        if ($site->documentRoot === null) {
            throw new \RuntimeException('Legacy registration requires manual migration');
        }
        return $site;
    }

    public function nuxtFrontend(SiteParameters $site): bool
    {
        $unit = '/etc/systemd/system/'.SiteTemplates::nuxtUnit($site);
        $this->trusted($unit);
        return match ($this->read($unit)) {
            SiteTemplates::nuxtService($site), SiteTemplates::nuxtService($site, false, true) => false,
            SiteTemplates::nuxtService($site, true), SiteTemplates::nuxtService($site, true, true) => true,
            default => throw new \RuntimeException('Foreign or modified Nuxt service'),
        };
    }

    public function assertManaged(SiteParameters $site, bool $enabled): void
    {
        $p = new SiteInfrastructure($site);
        if ($site->driver === 'nuxt') {
            $this->nuxtFrontend($site);
        }
        foreach ([$p->nginx => SiteTemplates::nginx($site, \SiteManager\Application\Deployment\ApplicationDeployment::hasTls($this, $site))] + ($p->pool === null ? [] : [$p->pool => SiteTemplates::fpm($site)]) as $path => $expected) {
            $this->trusted($path);
            if ($this->read($path) !== $expected) {
                throw new \RuntimeException('Configuration differs from Site Manager template: '.$path.'. Preserve and reconcile it manually.');
            }
        }
        $this->trusted(dirname($p->enabled), true);
        if ($enabled ? !is_link($this->path($p->enabled)) || readlink($this->path($p->enabled)) !== $p->nginx : $this->exists($p->enabled)) {
            throw new \RuntimeException('Nginx enabled state differs from registry');
        }
        $this->checkOwner($p->source, 'web');
        $this->checkOwner($p->runtime, $site->identity);
        $this->sourcePath($p->source);
        $this->sourcePath($p->publicRoot);
        foreach ([$p->runtime,$p->logs] as $path) {
            $this->sourcePath($path);
        }
    }

    /** @return array<string,mixed> */
    private function change(string $operation, SiteParameters $site, ?SiteParameters $before, bool $enabled, bool $purge): array
    {
        $p = new SiteInfrastructure($site);
        $old = $before === null ? null : new SiteInfrastructure($before);
        $id = bin2hex(random_bytes(16));
        $directory = self::STATE.'/site-backup-'.$id;
        $this->mkdir($directory, 0700);
        $this->backups = [];
        $this->versions = array_values(array_unique(array_filter([$site->phpVersion,$before?->phpVersion])));
        $this->reloadAttempted = false;
        $unit = $site->driver === 'nuxt' ? SiteTemplates::nuxtUnit($site) : null;
        $unitPath = $unit === null ? null : '/etc/systemd/system/'.$unit;
        $wasEnabled = $unit !== null && $before !== null && trim($this->commands->run(['/usr/bin/systemctl','is-enabled',$unit], [0,1])) === 'enabled';
        foreach (array_unique(array_filter([$p->nginx,$p->pool,$old?->pool,$p->registry,$unitPath])) as $path) {
            $this->safeOptionalFile($path);
            $content = $this->exists($path) ? $this->read($path) : null;
            $this->backups[$path] = $content;
            if ($content !== null) {
                $this->write($directory.'/'.count($this->backups).'.bak', $content, 0600);
            }
        }
        $oldLink = is_link($this->path($p->enabled)) ? readlink($this->path($p->enabled)) : null;
        $manifest = json_encode(['operation' => $operation,'domain' => $site->domain,'runtime_identity' => $site->identity,'php_versions' => $this->versions,'files' => array_map(static fn (string $path, ?string $content): array => ['path' => $path,'existed' => $content !== null], array_keys($this->backups), array_values($this->backups)),'enabled_target' => $oldLink], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $this->write($directory.'/manifest.json', $manifest, 0600);
        $this->write(self::STATE.'/sites.pending', $directory."\n", 0600);
        try {
            if ($before === null) {
                $this->createResources($site);
                if ($unitPath !== null) {
                    $this->write($unitPath, SiteTemplates::nuxtService($site));
                    $this->commands->run(['/usr/bin/systemd-analyze','verify',$unitPath]);
                    $this->commands->run(['/usr/bin/systemctl','daemon-reload']);
                }
            }
            if ($operation === 'remove') {
                $this->unlink($p->enabled);
                $this->unlink($p->nginx);
                if ($p->pool !== null) {
                    $this->unlink($p->pool);
                }
            } else {
                $this->write($p->nginx, SiteTemplates::nginx($site, \SiteManager\Application\Deployment\ApplicationDeployment::hasTls($this, $site)));
                if ($old?->pool !== null && $old->pool !== $p->pool) {
                    $this->unlink($old->pool);
                }
                if ($p->pool !== null) {
                    $this->write($p->pool, SiteTemplates::fpm($site));
                }
                $this->unlink($p->enabled);
                if ($enabled && !symlink($p->nginx, $this->path($p->enabled))) {
                    throw new \RuntimeException('Cannot enable Nginx site');
                }
            }
            $this->configtest();
            if ($unit !== null && $before !== null) {
                if (!$enabled) {
                    $this->commands->run(['/usr/bin/systemctl','disable','--now',$unit]);
                    if ($operation === 'remove') {
                        $this->unlink($unitPath);
                        $this->commands->run(['/usr/bin/systemctl','daemon-reload']);
                    }
                } elseif ($operation === 'enable' && $this->exists($p->source.($this->nuxtFrontend($site) ? '/frontend' : '').'/.output/server/index.mjs')) {
                    $this->commands->run(['/usr/bin/systemctl','enable','--now',$unit]);
                }
            }
            $this->reloadAttempted = true;
            $this->reload();
            if ($operation === 'remove') {
                $this->unlink($p->registry);
            } else {
                $configuration = new SiteConfiguration($site->domain, $site->driver, $site->phpVersion, $enabled, $site->documentRoot);
                $this->write($p->registry, $configuration->toYaml());
            }
        } catch (\Throwable $error) {
            try {
                foreach ($this->backups as $path => $content) {
                    if ($content === null) {
                        $this->unlink($path);
                    } else {
                        $this->write($path, $content);
                    }
                }
                $this->unlink($p->enabled);
                if ($unit !== null) {
                    $this->commands->run(['/usr/bin/systemctl','daemon-reload']);
                    if ($before !== null) {
                        $this->commands->run(['/usr/bin/systemctl',$wasEnabled ? 'enable' : 'disable','--now',$unit]);
                    }
                }
                if (is_string($oldLink) && !symlink($oldLink, $this->path($p->enabled))) {
                    throw new \RuntimeException('Cannot restore enabled link');
                }
                $this->configtest();
                if ($this->reloadAttempted) {
                    $this->reload();
                }
                $this->unlink(self::STATE.'/sites.pending');
            } catch (\Throwable) {
                return ['status' => 'recovery_required','operation_id' => $id,'message' => 'Configuration restore failed; inspect '.$directory.'. Further operations are blocked.'];
            }
            return ['status' => 'rolled_back','operation_id' => $id,'message' => $error->getMessage().' Configurations restored. Newly created accounts/directories, if any, are retained for manual inspection. Backup: '.$directory];
        }
        // Удаление данных необратимо и выполняется только после снятия конфигураций.
        if ($operation === 'remove' && $purge) {
            try {
                $this->purge($site);
            } catch (\Throwable $error) {
                return ['status' => 'recovery_required','operation_id' => $id,'message' => 'Site unregistered; data removal incomplete: '.$error->getMessage().'. Inspect '.$directory.' and sites.pending.'];
            }
        }
        $this->unlink(self::STATE.'/sites.pending');
        return ['status' => 'completed','operation_id' => $id,'message' => 'Site '.$operation.' completed. Backup: '.$directory.($operation === 'remove' && !$purge ? '. Source, runtime, logs and runtime identity retained.' : '')];
    }

    private function createResources(SiteParameters $site): void
    {
        $p = new SiteInfrastructure($site);
        $this->commands->run(['/usr/sbin/groupadd','--system',$site->identity]);
        $this->commands->run(['/usr/sbin/useradd','--system','--gid',$site->identity,'--home-dir',$p->runtime,'--no-create-home','--shell','/usr/sbin/nologin',$site->identity]);
        // Пока дерево root-owned, все metadata/ACL устанавливаются без доступного writer.
        $sourceDirectories = [$p->source];
        $relativePaths = [$site->documentRoot, ...(new DriverRegistry())->get($site->driver)->writablePaths()];
        foreach ($relativePaths as $relative) {
            $path = $p->source;
            foreach (explode('/', $relative) as $part) {
                $path .= '/'.$part;
                $sourceDirectories[] = $path;
            }
        }
        $sourceDirectories = array_values(array_unique($sourceDirectories));
        foreach ($sourceDirectories as $path) {
            $this->mkdir($path, 0750);
        }
        $this->mkdir($p->runtime, 0750);
        $this->mkdir($p->runtime.'/tmp', 0700);
        $this->mkdir($p->runtime.'/sessions', 0700);
        $this->mkdir($p->logs, 0750);
        $this->write($p->logs.'/php-error.log', '', 0600);
        $this->commands->run(['/usr/bin/chgrp','adm',$p->logs]);
        $this->commands->run(['/usr/bin/setfacl','-m','u:'.$site->identity.':--x,u:web:r-x',$p->logs]);
        foreach ($sourceDirectories as $path) {
            $writable = false;
            foreach ((new DriverRegistry())->get($site->driver)->writablePaths() as $relative) {
                $writable = $writable || $path === $p->source.'/'.$relative || str_starts_with($path, $p->source.'/'.$relative.'/');
            }
            $public = $path === $p->publicRoot || str_starts_with($path, $p->publicRoot.'/');
            $acl = 'u:'.$site->identity.':'.($writable ? 'rwx' : 'r-x').',u:www-data:'.($public ? 'r-x' : '--x').',g::---,o::---';
            $this->commands->run(['/usr/bin/setfacl','-m',$acl.',d:u::rwx,d:u:'.$site->identity.':'.($writable ? 'rwx' : 'r-x').',d:u:www-data:'.($public ? 'r-x' : '---').',d:g::---,d:m::rwx,d:o::---',$path]);
        }
        // Дети раньше родителей: web не может подменить путь во время root chown.
        foreach (array_reverse($sourceDirectories) as $path) {
            $this->commands->run(['/usr/bin/chown','web:'.$site->identity,$path]);
        }
        $this->commands->run(['/usr/bin/chown',$site->identity.':'.$site->identity,$p->logs.'/php-error.log']);
        foreach ([$p->runtime.'/tmp',$p->runtime.'/sessions',$p->runtime] as $path) {
            $this->commands->run(['/usr/bin/chown',$site->identity.':'.$site->identity,$path]);
        }
    }

    private function configtest(): void
    {
        foreach ($this->versions as $version) {
            $this->commands->run(['/usr/sbin/php-fpm'.$version,'-t']);
        }
        $result = $this->commands->run(['/usr/sbin/nginx','-t']);
        if (str_contains($result, 'conflicting server name')) {
            throw new \RuntimeException('Nginx reported conflicting server names');
        }
    }

    private function reload(): void
    {
        foreach ($this->versions as $version) {
            $this->commands->run(['/usr/bin/systemctl','reload','php'.$version.'-fpm']);
        }
        $this->commands->run(['/usr/bin/systemctl','reload','nginx']);
    }

    private function purge(SiteParameters $site): void
    {
        $p = new SiteInfrastructure($site);
        $mounts = trim($this->commands->run(['/usr/bin/findmnt','-rn','-o','TARGET']));
        if ($mounts === '') {
            throw new \RuntimeException('Mount inventory unavailable');
        }
        foreach (explode("\n", $mounts) as $mount) {
            foreach ([$p->source,$p->runtime,$p->logs] as $path) {
                if ($mount === $path || str_starts_with($mount, $path.'/')) {
                    throw new \RuntimeException('Refusing to purge a mounted site tree');
                }
            }
        }
        // Очистка mutable trees выполняется их непривилегированным владельцем.
        foreach ([[$p->source,'web'],[$p->runtime,$site->identity]] as [$path,$user]) {
            $this->sourcePath($path);
            $this->commands->run(['/usr/sbin/runuser','-u',$user,'--','/usr/bin/find',$path,'-xdev','-mindepth','1','-delete']);
            if (!rmdir($this->path($path))) {
                throw new \RuntimeException('Cannot remove directory '.$path);
            }
        }
        $this->trusted($p->logs, true);
        $this->commands->run(['/usr/bin/rm','-rf','--one-file-system','--',$p->logs]);
        // UID сохраняется: старые FPM workers могут завершать активные запросы после reload.
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function logs(SiteParameters $site, array $request): array
    {
        $name = $request['log'] ?? 'error';
        $file = match ($name) {
            'access' => 'access.log', 'error' => 'nginx-error.log', 'php' => 'php-error.log', default => throw new \InvalidArgumentException('Unknown log: use access, error or php')
        };
        $lines = $request['lines'] ?? 100;
        if (!is_int($lines) || $lines < 1 || $lines > 1000) {
            throw new \InvalidArgumentException('Log lines must be between 1 and 1000');
        }
        $path = (new SiteInfrastructure($site))->logs.'/'.$file;
        $this->trusted(dirname($path), true);
        $info = @lstat($this->path($path));
        if ($info === false || ($info['mode'] & 0170000) !== 0100000 || $info['nlink'] !== 1) {
            throw new \RuntimeException('Log unavailable or unsafe');
        }
        return ['status' => 'completed','message' => 'Last '.$lines.' lines of '.$file,'log' => $this->commands->run(['/usr/bin/tail','-n',(string)$lines,'--',$path])];
    }

    private function checkOwner(string $path, string $user): void
    {
        $entry = explode(':', trim($this->commands->run(['/usr/bin/getent','passwd',$user])));
        $info = @lstat($this->path($path));
        if (count($entry) !== 7 || !ctype_digit($entry[2]) || $info === false || $info['uid'] !== (int)$entry[2]) {
            throw new \RuntimeException('Unexpected site ownership: '.$path);
        }
    }

    public function path(string $path): string
    {
        return $this->prefix.$path;
    }

    public function exists(string $path): bool
    {
        clearstatcache(true, $this->path($path));
        return @lstat($this->path($path)) !== false;
    }

    public function trusted(string $path, bool $directory = false): void
    {
        if ($path !== '/') {
            $this->trusted(dirname($path), true);
        }
        $info = @lstat($this->path($path));
        if ($info === false || $info['uid'] !== $this->owner || ($info['mode'] & 0022) !== 0
            || ($info['mode'] & 0170000) !== ($directory ? 0040000 : 0100000) || (!$directory && $info['nlink'] !== 1)) {
            throw new \RuntimeException('Unsafe ownership, permissions or type: '.$path);
        }
    }

    public function sourcePath(string $path): void
    {
        $current = '';
        foreach (explode('/', ltrim($path, '/')) as $part) {
            $current .= '/'.$part;
            $info = @lstat($this->path($current));
            if ($info === false || ($info['mode'] & 0170000) !== 0040000 || ($info['mode'] & 0002) !== 0) {
                throw new \RuntimeException('Unsafe or unavailable site directory: '.$current);
            }
        }
    }

    private function vacant(string $path): void
    {
        $this->trusted(dirname($path), true);
        if ($this->exists($path)) {
            throw new \RuntimeException('Resource already exists: '.$path);
        }
    }

    public function safeOptionalFile(string $path): void
    {
        $this->trusted(dirname($path), true);
        if ($this->exists($path)) {
            $this->trusted($path);
        }
    }

    public function mkdir(string $path, int $mode): void
    {
        $this->vacant($path);
        if (!mkdir($this->path($path), 0700)) {
            throw new \RuntimeException('Cannot create '.$path);
        }
        // Унаследованные default ACL не должны открывать дерево до передачи владельцу.
        $this->commands->run(['/usr/bin/setfacl','-b','-k',$path]);
        if (!chmod($this->path($path), $mode)) {
            throw new \RuntimeException('Cannot set directory permissions: '.$path);
        }
    }

    public function read(string $path): string
    {
        $value = file_get_contents($this->path($path), false, null, 0, 1048577);
        if ($value === false || strlen($value) > 1048576) {
            throw new \RuntimeException('File unavailable or too large: '.$path);
        }
        return $value;
    }

    public function write(string $path, string $content, int $mode = 0644): void
    {
        $this->safeOptionalFile($path);
        $temp = $this->path(dirname($path).'/.site-manager-'.bin2hex(random_bytes(8)));
        $stream = fopen($temp, 'x');
        if ($stream === false) {
            throw new \RuntimeException('Cannot stage '.$path);
        }
        try {
            if (!chmod($temp, $mode) || fwrite($stream, $content) !== strlen($content) || !fflush($stream) || !fsync($stream)) {
                throw new \RuntimeException('Cannot persist '.$path);
            }
            if (!rename($temp, $this->path($path))) {
                throw new \RuntimeException('Cannot publish '.$path);
            }
        } finally {
            fclose($stream);
            if (file_exists($temp)) {
                unlink($temp);
            }
        }
    }

    public function unlink(string $path): void
    {
        $this->trusted(dirname($path), true);
        if ($this->exists($path) && !unlink($this->path($path))) {
            throw new \RuntimeException('Cannot remove '.$path);
        }
    }
}
