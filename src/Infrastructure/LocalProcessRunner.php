<?php

declare(strict_types=1);

namespace SiteManager\Infrastructure;

use SiteManager\Application\ProcessRunner;
use Symfony\Component\Process\Process;

final class LocalProcessRunner implements ProcessRunner
{
    public function run(array $arguments): ?string
    {
        try {
            $process = new Process($arguments, null, ['LC_ALL' => 'C']);
            $process->setTimeout(5);
            $process->run();
            return $process->isSuccessful() ? trim($process->getOutput()) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
