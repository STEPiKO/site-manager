<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class Inspector
{
    public function __construct(private ProcessRunner $processes, private FileReader $files, private ?\SiteManager\Application\Privilege\PrivilegeGateway $privileges = null)
    {
    }
    public function inspect(string $topic, ?string $domain = null): InspectionResult
    {
        if ($domain !== null) {
            $domain = (new DomainName($domain))->ascii;
        }
        if (in_array($topic, ['discover', 'inspect'], true)) {
            return (new Discovery($this->files, $this->processes))->inspect($domain);
        }
        $repository = new ConfigurationRepository($this->files);
        if ($topic === 'site-info') {
            $site = $domain === null ? null : $repository->site($domain);
            return new InspectionResult($site === null ? 'unavailable' : 'available', array_merge($site?->toArray() ?? [], ['discovery' => (new Discovery($this->files, $this->processes))->inspect($domain)->data]));
        }
        if ($topic === 'site-list') {
            if (!$repository->configured()) {
                return new InspectionResult('unavailable');
            }
            $entries = $this->files->entries('/etc/site-manager/sites');
            if ($entries === null) {
                return new InspectionResult('unavailable');
            }
            $sites = [];
            foreach ($entries as $entry) {
                if (!str_ends_with($entry, '.yaml') || basename($entry) !== $entry) {
                    continue;
                }
                $path = '/etc/site-manager/sites/'.$entry;
                $site = $repository->site(basename($path, '.yaml'));
                if ($site === null) {
                    return new InspectionResult('unavailable');
                } $sites[] = $site->toArray();
            }
            return new InspectionResult('available', ['sites' => $sites]);
        }
        if ($topic === 'info') {
            $os = $this->files->read('/etc/os-release') ?? $this->files->read('/usr/lib/os-release');
            return new InspectionResult($os === null ? 'unavailable' : 'available', ['os_release' => $os,'cli_version' => PHP_VERSION, 'hostname' => $this->processes->run(['hostname']), 'kernel' => $this->processes->run(['uname','-r']), 'architecture' => $this->processes->run(['uname','-m']), 'uptime' => $this->files->read('/proc/uptime'), 'composer' => $this->processes->run(['/usr/bin/php8.4','/usr/local/bin/composer','--version','--no-ansi']), 'site_manager_version' => '0.4.0']);
        }
        if ($topic === 'status') {
            $memory = $this->files->read('/proc/meminfo');
            $load = $this->files->read('/proc/loadavg');
            $cpu = $this->files->read('/proc/cpuinfo');
            $metrics = [];
            foreach (['MemTotal','MemAvailable','SwapTotal','SwapFree'] as $key) {
                $metrics[$key] = $memory !== null && preg_match('/^'.$key.':\s+(\d+) kB$/m', $memory, $match) ? (int)$match[1] * 1024 : null;
            }
            $disk = $this->processes->run(['df','-Pk','/']);
            $diskMetrics = null;
            if ($disk !== null && preg_match('/\n\S+\s+(\d+)\s+(\d+)\s+(\d+)\s+\d+%\s+\/\s*$/', $disk, $match)) {
                $diskMetrics = ['total_bytes' => (int)$match[1] * 1024,'used_bytes' => (int)$match[2] * 1024,'available_bytes' => (int)$match[3] * 1024];
            }
            $loads = $load !== null && preg_match('/^(\d+\.\d+) (\d+\.\d+) (\d+\.\d+)/', $load, $match) ? array_map('floatval', array_slice($match, 1, 3)) : null;
            $cores = $cpu === null ? null : preg_match_all('/^processor\s*:/m', $cpu);
            return new InspectionResult(in_array(null, $metrics, true) || $loads === null || !$cores || $diskMetrics === null ? 'unavailable' : 'available', ['memory_bytes' => $metrics,'load_average' => $loads,'logical_cpus' => $cores,'disk' => $diskMetrics]);
        }
        if ($topic === 'php') {
            $versions = [];
            $default = $this->processes->run(['php','-r','echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;']);
            foreach ($this->files->files('/etc/php/*') as $path) {
                $version = basename($path);
                if (!preg_match('/^\d+\.\d+$/D', $version)) {
                    continue;
                } $versions[] = ['version' => $version,'fpm' => $this->service('php'.$version.'-fpm.service'), 'cli' => $this->processes->run(['/usr/bin/php'.$version,'-r','echo PHP_VERSION;']), 'fpm_installed' => $this->processes->run(['test','-x','/usr/sbin/php-fpm'.$version]) !== null, 'default_cli' => $default === null ? null : $default === $version];
            }
            return new InspectionResult($versions === [] ? 'unavailable' : 'available', ['versions' => $versions]);
        }
        $services = [];
        $startup = [];
        foreach (['nginx.service','mariadb.service','redis-server.service','redis-server@persistent.service','ssh.service','nftables.service','fail2ban.service','openntpd.service'] as $unit) {
            $probe = (new ServiceProbe($this->processes))->inspect($unit);
            $services[$unit] = $probe['status'];
            $startup[$unit] = $probe['startup'];
        }
        foreach ($this->files->files('/etc/php/*') as $path) {
            $version = basename($path);
            if (!preg_match('/^\d+\.\d+$/D', $version)) {
                continue;
            }
            $unit = 'php'.$version.'-fpm.service';
            $probe = (new ServiceProbe($this->processes))->inspect($unit);
            $services[$unit] = $probe['status'];
            $startup[$unit] = $probe['startup'];
        }
        $diagnostics = [];
        if ($topic === 'doctor') {
            try {
                $services['configuration'] = $repository->configured() ? 'available' : 'unavailable';
            } catch (\InvalidArgumentException) {
                $services['configuration'] = 'invalid';
            }
            $services['os'] = $this->files->read('/usr/lib/os-release') === null ? 'unavailable' : 'available';
        }
        if ($topic === 'doctor') {
            foreach ($services as $name => $state) {
                $diagnostics[] = ['check' => $name,'status' => match($state) {
                    'active','available' => 'PASS', 'failed','invalid' => 'FAIL', 'unavailable' => 'SKIP', default => 'WARN'
                },'detail' => $state];
            }
            foreach (['/usr/bin/php8.4','/usr/local/bin/composer','/usr/bin/git','/usr/bin/systemctl','/usr/sbin/nginx'] as $binary) {
                $ok = $this->processes->run(['test','-x',$binary]) !== null;
                $diagnostics[] = ['check' => $binary,'status' => $ok ? 'PASS' : 'SKIP','detail' => $ok ? 'executable' : 'missing or inaccessible without elevated permissions'];
            }
            foreach (['/opt/site-manager','/etc/site-manager','/var/lib/site-manager','/var/log/site-manager'] as $directory) {
                $ok = $this->processes->run(['test','-r',$directory]) !== null;
                $diagnostics[] = ['check' => $directory,'status' => $ok ? 'PASS' : 'SKIP','detail' => $ok ? 'readable' : 'missing or inaccessible without elevated permissions'];
            }
            $resources = $this->inspect('status');
            $diagnostics[] = ['check' => 'resources','status' => $resources->status === 'available' ? 'PASS' : 'SKIP','detail' => $resources->status];
            $memory = $resources->data['memory_bytes'];
            if (is_int($memory['MemTotal']) && $memory['MemTotal'] > 0 && is_int($memory['MemAvailable']) && $memory['MemAvailable'] / $memory['MemTotal'] < 0.1) {
                $diagnostics[] = ['check' => 'available RAM','status' => 'WARN','detail' => 'below 10%'];
            }
            $disk = $resources->data['disk'];
            if (is_array($disk) && $disk['total_bytes'] > 0 && $disk['available_bytes'] / $disk['total_bytes'] < 0.1) {
                $diagnostics[] = ['check' => 'available disk','status' => 'WARN','detail' => 'below 10%'];
            }
            $diagnostics[] = [
                'check' => 'privileged configuration validation',
                'status' => 'SKIP',
                'detail' => 'Configuration validation is performed during site management operations',
            ];
            foreach ([new Privilege\PrivilegeRequest('helper.healthcheck')] as $request) {
                $response = $this->privileges?->request($request) ?? new Privilege\PrivilegeResponse('unavailable');
                $diagnostics[] = ['check' => $request->operation.($request->phpVersion === null ? '' : ' '.$request->phpVersion),'status' => match($response->status) {
                    'ok' => 'PASS','failed' => 'FAIL',default => 'SKIP'
                },'detail' => $response->status];
            }
        }
        return new InspectionResult(in_array('unavailable', $services, true) ? 'unavailable' : (in_array('failed', $services, true) ? 'degraded' : 'available'), ['checks' => $services, 'startup' => $startup, 'diagnostics' => $diagnostics]);
    }
    private function service(string $unit): string
    {
        return (new ServiceProbe($this->processes))->inspect($unit)['status'];
    }
}
