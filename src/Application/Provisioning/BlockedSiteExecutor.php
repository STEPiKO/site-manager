<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class BlockedSiteExecutor implements SiteExecutor
{
    public function execute(SiteParameters $site): ExecutionResult
    {
        // Никакого subprocess/sudo: simulation executor не является production adapter.
        return new ExecutionResult();
    }
}
