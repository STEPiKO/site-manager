<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use Symfony\Component\Process\Process;

/** Штатные команды Debian; вывод конфигураций не попадает в CLI или audit. */
class SiteCommandRunner
{
    private ?string $failure = null;

    public function failure(): ?string
    {
        return $this->failure;
    }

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
    /**
     * @param list<string> $argv
     * @param array<string,string> $environment
     * @param list<int> $allowed
     */
    public function execute(array $argv, string $input = '', array $environment = [], ?string $cwd = null, int $timeout = 300, array $allowed = [0]): string
    {
        $this->failure = null;
        $process = new Process($argv, $cwd ?? '/', array_replace(ProcessPrivilegeGateway::environment(), $environment), $input, $timeout);
        $output = '';
        $process->run(static function (string $type, string $chunk) use (&$output, $process): void {
            $process->clearOutput();
            $process->clearErrorOutput();
            // stderr приложения может содержать секреты; не возвращаем его вызывающему коду.
            if ($type === Process::OUT) {
                $output .= $chunk;
                if (strlen($output) > 4194304) {
                    $process->stop(0, 9);
                    throw new \RuntimeException('Application command output limit exceeded');
                }
            }
        });
        if (!in_array($process->getExitCode(), $allowed, true)) {
            $executable = $argv[0] === '/usr/sbin/runuser' ? ($argv[4] ?? $argv[0]) : $argv[0];
            $this->failure = basename($executable).' failed (exit '.($process->getExitCode() ?? 'unavailable').'); output withheld.';
            throw new \RuntimeException($this->failure);
        }
        return $output;
    }
}
