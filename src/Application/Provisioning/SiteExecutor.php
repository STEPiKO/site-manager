<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

interface SiteExecutor
{
    // План не является capability; будущий transport передаёт только параметры.
    public function execute(SiteParameters $site): ExecutionResult;
}
