<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use SiteManager\Application\Privilege\{PreflightGateway,PreflightRequest,PreflightResponse,PreflightCodec,PreflightCheck};
use SiteManager\Application\Provisioning\CheckState;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

final class ProcessPreflightGateway implements PreflightGateway
{
    /** @param null|\Closure(array<string,string|false>,string): Process $factory */
    public function __construct(private ?\Closure $factory = null)
    {
    }

    public function request(PreflightRequest $request): PreflightResponse
    {
        $worker = dirname(__DIR__, 2).'/helper/preflight_cli.py';
        if ($this->factory === null && (!is_file($worker) || !is_executable('/usr/bin/python3'))) {
            return $this->failure('unavailable');
        }
        try {
            // Без sudo: worker всегда запускается от пользователя PHP CLI и запрещает root.
            $process = $this->factory !== null ? ($this->factory)(ProcessPrivilegeGateway::environment(), PreflightCodec::encodeRequest($request))
                : new Process(['/usr/bin/python3','-I','-B',$worker], '/', ProcessPrivilegeGateway::environment(), PreflightCodec::encodeRequest($request), 12);
            $output = '';
            $bytes = 0;
            $overflow = false;
            $process->run(static function (string $type, string $chunk) use (&$output, &$bytes, &$overflow, $process): void {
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
                return $this->failure($overflow ? 'invalid' : 'unavailable');
            }
            return PreflightCodec::decodeResponse($output);
        } catch (ProcessTimedOutException) {
            return $this->failure('timeout');
        } catch (\InvalidArgumentException) {
            return $this->failure('invalid');
        } catch (\Throwable) {
            return $this->failure('unavailable');
        }
    }

    private function failure(string $status): PreflightResponse
    {
        return new PreflightResponse($status, bin2hex(random_bytes(16)), [new PreflightCheck('transport', CheckState::Unknown, 'preflight_'.$status)]);
    }
}
