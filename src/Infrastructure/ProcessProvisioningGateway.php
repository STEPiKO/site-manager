<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use SiteManager\Application\Privilege\{PreflightGateway,PreflightRequest,PreflightResponse,PreflightCodec,PreflightCheck};
use SiteManager\Application\Provisioning\{SiteExecutor,SiteParameters,ExecutionResult,CheckState};
use Symfony\Component\Process\Process;

final class ProcessProvisioningGateway implements PreflightGateway, SiteExecutor
{
    private const string HELPER = '/usr/local/libexec/site-manager/provisioning_dispatch.py';

    /** @param null|\Closure(array<string,string|false>,string): Process $factory */
    public function __construct(private ?\Closure $factory = null)
    {
    }

    private function installed(): bool
    {
        if ($this->factory !== null) {
            return true;
        }
        if (!is_executable('/usr/bin/sudo')) {
            return false;
        }
        $path = self::HELPER;
        $file = true;
        while (true) {
            $info = @lstat($path);
            if ($info === false || $info['uid'] !== 0 || ($info['mode'] & 0022) !== 0
                || ($info['mode'] & 0170000) !== ($file ? 0100000 : 0040000) || ($file && $info['nlink'] !== 1)) {
                return false;
            }
            if ($path === '/') {
                return true;
            }
            $path = dirname($path);
            $file = false;
        }
    }

    public function request(PreflightRequest $request): PreflightResponse
    {
        if (!$this->installed()) {
            return (new ProcessPreflightGateway())->request($request);
        }
        try {
            return PreflightCodec::decodeResponse($this->exchange(PreflightCodec::encodeRequest($request)));
        } catch (\Throwable) {
            // Установленный, но недоступный privileged helper не обходится fallback-ом.
            return new PreflightResponse('unavailable', bin2hex(random_bytes(16)), [new PreflightCheck('transport', CheckState::Unknown, 'privileged_preflight_unavailable')]);
        }
    }

    public function execute(SiteParameters $site): ExecutionResult
    {
        if (!$this->installed()) {
            return new ExecutionResult();
        }
        try {
            $request = json_decode(PreflightCodec::encodeRequest(new PreflightRequest($site, false)), true, 16, JSON_THROW_ON_ERROR);
            $request['operation'] = 'site.create';
            $value = PreflightCodec::load($this->exchange(json_encode($request, JSON_THROW_ON_ERROR)), PreflightCodec::OUTPUT_LIMIT);
            PreflightCodec::fields($value, ['version','status','correlation_id','operation_id','reason','execution_supported']);
            if ($value->version !== 2 || !is_string($value->status) || !is_string($value->reason) || !is_string($value->correlation_id)
                || !preg_match('/^[a-f0-9]{32}$/D', $value->correlation_id) || !is_bool($value->execution_supported)
                || ($value->operation_id !== null && !is_string($value->operation_id))) {
                throw new \InvalidArgumentException('Invalid execution response');
            }
            return new ExecutionResult($value->reason, $value->status, $value->operation_id, $value->execution_supported);
        } catch (\Throwable) {
            // Ответ мог быть потерян после mutations: не утверждаем "No changes".
            return new ExecutionResult('execution_outcome_unknown', 'unavailable');
        }
    }

    private function exchange(string $request): string
    {
        if (strlen($request) > PreflightCodec::INPUT_LIMIT) {
            throw new \InvalidArgumentException('Request limit');
        }
        $environment = ProcessPrivilegeGateway::environment();
        $process = $this->factory !== null ? ($this->factory)($environment, $request)
            : new Process(['/usr/bin/sudo','-n','--','/usr/bin/python3','-I','-B',self::HELPER], '/', $environment, $request, 35);
        $process->setTimeout(35);
        $bytes = 0;
        $output = '';
        $overflow = false;
        $process->run(static function (string $type, string $chunk) use ($process, &$bytes, &$output, &$overflow): void {
            $process->clearOutput();
            $process->clearErrorOutput();
            $bytes += strlen($chunk);
            if ($bytes > PreflightCodec::OUTPUT_LIMIT) {
                $overflow = true;
                $process->stop(0, 9);
            } elseif (!$overflow && $type === Process::OUT) {
                $output .= $chunk;
            }
        });
        if ($overflow || !$process->isSuccessful()) {
            throw new \RuntimeException('Provisioning transport unavailable');
        }
        return $output;
    }
}
