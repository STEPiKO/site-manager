<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use SiteManager\Application\Provisioning\{CheckState,ExecutionResult,PlanCheck,PlanOperation,OperationType,ProvisioningPlan,SiteExecutor,SiteInfrastructure,SiteParameters,SitePlanner,SiteTemplates};
use Symfony\Component\Process\Process;

class SiteManagementGateway implements SitePlanner, SiteExecutor
{
    /** @param null|\Closure(list<string>,string): Process $factory */
    public function __construct(private readonly ?\Closure $factory = null)
    {
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public function request(array $request): array
    {
        $payload = json_encode($request, JSON_THROW_ON_ERROR);
        if (strlen($payload) > 262144) {
            throw new \InvalidArgumentException('Request too large');
        }
        if ($this->factory === null) {
            $this->trustedHelper();
        }
        $argv = ['/usr/bin/sudo','-n','--','/usr/bin/php8.4','/opt/site-manager/current/bin/site-helper'];
        $process = $this->factory === null
            ? new Process($argv, '/', ProcessPrivilegeGateway::environment(), $payload, 7200)
            : ($this->factory)($argv, $payload);
        $output = '';
        $bytes = 0;
        $process->run(static function (string $type, string $chunk) use (&$output, &$bytes, $process): void {
            $process->clearOutput();
            $process->clearErrorOutput();
            $bytes += strlen($chunk);
            if ($bytes > 4194304) {
                $process->stop(0, 9);
                throw new \RuntimeException('Helper output limit exceeded; operation outcome unavailable');
            }
            if ($type === Process::OUT) {
                $output .= $chunk;
            }
        });
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('Helper unavailable. Install the trusted release and authenticate with sudo -v. Operation outcome unavailable.');
        }
        $response = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($response) || !is_string($response['status'] ?? null) || !is_string($response['message'] ?? null)
            || !in_array($response['status'], ['ready','completed','blocked','rolled_back','recovery_required'], true)) {
            throw new \RuntimeException('Invalid helper response; operation outcome unavailable');
        }
        return $response;
    }

    private function trustedHelper(): void
    {
        $base = '/opt/site-manager';
        $link = @lstat($base.'/current');
        $target = @readlink($base.'/current');
        if ($link === false || $link['uid'] !== 0 || !is_string($target) || !preg_match('~^releases/[a-f0-9]{40}$~D', $target)) {
            throw new \RuntimeException('Trusted Site Manager release unavailable');
        }
        foreach (['/','/opt',$base,$base.'/releases',$base.'/'.$target,$base.'/'.$target.'/bin',$base.'/'.$target.'/bin/site-helper'] as $path) {
            $info = @lstat($path);
            $directory = !str_ends_with($path, '/site-helper');
            if ($info === false || $info['uid'] !== 0 || ($info['mode'] & 0022) !== 0
                || ($info['mode'] & 0170000) !== ($directory ? 0040000 : 0100000) || (!$directory && $info['nlink'] !== 1)) {
                throw new \RuntimeException('Untrusted helper path: '.$path);
            }
        }
    }

    public function plan(SiteParameters $site): ProvisioningPlan
    {
        try {
            $response = $this->request($this->parameters($site, 'plan'));
            $check = new PlanCheck('Debian preflight', $response['status'] === 'ready' ? CheckState::Clear : CheckState::Conflict, $response['message']);
        } catch (\Throwable) {
            $check = new PlanCheck('Debian preflight', CheckState::Unknown, 'Helper unavailable. Install trusted release and authenticate with sudo -v.');
        }
        $p = new SiteInfrastructure($site);
        $operations = [new PlanOperation(OperationType::Identity, $site->identity, ['system' => true,'shell' => '/usr/sbin/nologin'])];
        foreach ([$p->source,$p->publicRoot,$p->runtime,$p->logs] as $path) {
            $operations[] = new PlanOperation(OperationType::Directory, $path, []);
        }
        $operations[] = new PlanOperation(OperationType::Access, $p->source, ['owner' => 'web','runtime_read_only' => true,
            'writable_paths' => (new \SiteManager\Application\Provisioning\DriverRegistry())->get($site->driver)->writablePaths()]);
        $operations[] = new PlanOperation(OperationType::Nginx, $p->nginx, ['configtest' => true,'reload' => true,'enabled_path' => $p->enabled]);
        if ($p->pool !== null) {
            $operations[] = new PlanOperation(OperationType::Fpm, $p->pool, ['configtest' => true,'reload' => true,'socket' => $p->socket]);
        }
        if ($site->driver === 'nuxt') {
            $operations[] = new PlanOperation(OperationType::Nuxt, '/etc/systemd/system/'.SiteTemplates::nuxtUnit($site), ['start' => 'deploy']);
        }
        $operations[] = new PlanOperation(OperationType::Registry, $p->registry, $site->configuration()->registryData());
        return new ProvisioningPlan($p, $operations, [$check], ['Execution repeats preflight under flock. No Git, Composer, application code or SSL is executed.']);
    }

    public function execute(SiteParameters $site): ExecutionResult
    {
        try {
            $response = $this->request($this->parameters($site, 'create'));
            $status = $response['status'];
            $id = $response['operation_id'] ?? null;
            return new ExecutionResult('site_'.$status, $status, is_string($id) ? $id : null, true, $response['message']);
        } catch (\Throwable) {
            return new ExecutionResult('execution_outcome_unknown', 'unavailable');
        }
    }

    /** @return array<string,string|null> */
    private function parameters(SiteParameters $site, string $operation): array
    {
        return ['operation' => $operation,'domain' => $site->domain,'driver' => $site->driver,'php' => $site->phpVersion,'document_root' => $site->documentRoot];
    }
}
