<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use SiteManager\Application\Privilege\{PrivilegeGateway,PrivilegeRequest,PrivilegeResponse};
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

final class ProcessPrivilegeGateway implements PrivilegeGateway
{
    /** @param null|\Closure(array<string,string|false>,string): Process $factory */
    public function __construct(private ?\Closure $factory = null)
    {
    }
    /** @return array<string,string|false> */
    public static function environment(): array
    {
        $environment = [];
        foreach (array_keys(array_merge(getenv(), $_ENV, $_SERVER)) as $key) {
            if (is_string($key)) {
                $environment[$key] = false;
            }
        }
        return array_replace($environment, ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin','LC_ALL' => 'C','LANG' => 'C']);
    }
    public function request(PrivilegeRequest $request): PrivilegeResponse
    {
        $helper = '/usr/local/libexec/site-manager/helper.py';
        if ($this->factory === null && (!is_file($helper) || !is_executable('/usr/bin/sudo'))) {
            return new PrivilegeResponse('unavailable');
        }
        try {
            $process = $this->factory !== null ? ($this->factory)(self::environment(), $request->json()) : new Process(['/usr/bin/sudo','-n','--','/usr/bin/python3','-I',$helper], '/', self::environment(), $request->json(), 20);
            $output = '';
            $overflow = false;
            $bytes = 0;
            $process->run(static function (string $type, string $chunk) use (&$output, &$overflow, &$bytes, $process): void {
                $process->clearOutput();
                $process->clearErrorOutput();
                $bytes += strlen($chunk);
                if ($bytes > 4096) {
                    $overflow = true;
                    $process->stop(0, 9);
                    return;
                }
                if ($type === Process::OUT) {
                    if (strlen($output) + strlen($chunk) > 4096) {
                        $overflow = true;
                    } elseif (!$overflow) {
                        $output .= $chunk;
                    }
                }
            });
            return $overflow ? new PrivilegeResponse('malformed') : PrivilegeResponse::decode($output, $process->getExitCode() ?? -1);
        } catch (ProcessTimedOutException) {
            return new PrivilegeResponse('timeout');
        } catch (\Throwable) {
            return new PrivilegeResponse('unavailable');
        }
    }
}
