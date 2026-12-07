<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class Inspector
{
    public function __construct(private ProcessRunner $processes, private FileReader $files)
    {
    }
    public function inspect(string $topic, ?string $domain = null): InspectionResult
    {
        if ($domain !== null) {
            SiteConfiguration::validateDomain($domain);
        }
        if (in_array($topic, ['discover', 'inspect'], true)) {
            return (new Discovery($this->files))->inspect($domain);
        }
        $repository = new ConfigurationRepository($this->files);
        if ($topic === 'site-info') {
            $site = $domain === null ? null : $repository->site($domain);
            return new InspectionResult($site === null ? 'unavailable' : 'available', $site?->toArray() ?? []);
        }
        if ($topic === 'site-list') {
            if (!$repository->configured()) {
                return new InspectionResult('unavailable');
            }
            $sites = [];
            foreach ($this->files->files('/etc/site-manager/sites/*.yaml') as $path) {
                $site = $repository->site(basename($path, '.yaml'));
                if ($site === null) {
                    return new InspectionResult('unavailable');
                } $sites[] = $site->toArray();
            }
            return new InspectionResult('available', ['sites' => $sites]);
        }
        if ($topic === 'info') {
            $os = $this->files->read('/etc/os-release') ?? $this->files->read('/usr/lib/os-release');
            return new InspectionResult($os === null ? 'unavailable' : 'available', ['os_release' => $os,'cli_version' => PHP_VERSION]);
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
            foreach ($this->files->files('/etc/php/*') as $path) {
                $version = basename($path);
                if (!preg_match('/^\d+\.\d+$/D', $version)) {
                    continue;
                } $versions[] = ['version' => $version,'fpm' => $this->service('php'.$version.'-fpm.service')];
            }
            return new InspectionResult($versions === [] ? 'unavailable' : 'available', ['versions' => $versions]);
        }
        $services = [];
        foreach (['nginx.service','mariadb.service','redis-server.service','redis-server@persistent.service'] as $unit) {
            $services[$unit] = $this->service($unit);
        }
        if ($topic === 'doctor') {
            $services['configuration'] = $repository->configured() ? 'available' : 'unavailable';
            $services['os'] = $this->files->read('/usr/lib/os-release') === null ? 'unavailable' : 'available';
        }
        return new InspectionResult(in_array('unavailable', $services, true) ? 'unavailable' : (in_array('failed', $services, true) ? 'degraded' : 'available'), ['checks' => $services]);
    }
    private function service(string $unit): string
    {
        $result = $this->processes->run(['systemctl','show',$unit,'--property=LoadState,ActiveState','--no-pager']);
        if ($result === null || !str_contains($result, 'LoadState=loaded')) {
            return 'unavailable';
        }
        return preg_match('/^ActiveState=(active|inactive|failed|activating|deactivating)$/m', $result, $match) ? $match[1] : 'unavailable';
    }
}
