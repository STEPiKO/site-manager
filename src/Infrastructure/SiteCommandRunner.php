<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use Symfony\Component\Process\Process;

/** Штатные команды Debian; вывод конфигураций не попадает в CLI или audit. */
class SiteCommandRunner
{
    /**
     * @param list<string> $argv
     * @param list<int> $allowed
     */
    public function run(array $argv, array $allowed = [0]): string
    {
        $process = new Process($argv, '/', ProcessPrivilegeGateway::environment(), null, 60);
        $result = '';
        $process->run(static function (string $type, string $chunk) use (&$result, $process): void {
            $process->clearOutput();
            $process->clearErrorOutput();
            $result .= $chunk;
            if (strlen($result) > 4194304) {
                $process->stop(0, 9);
                throw new \RuntimeException('System command output limit exceeded');
            }
        });
        if (!in_array($process->getExitCode(), $allowed, true)) {
            throw new \RuntimeException(basename($argv[0]).' failed (exit '.($process->getExitCode() ?? 'unavailable').'). Run its diagnostic command as administrator.');
        }
        return $result;
    }
}
