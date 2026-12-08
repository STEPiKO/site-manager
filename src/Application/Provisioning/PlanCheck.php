<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class PlanCheck
{
    public function __construct(public string $resource, public CheckState $state, public string $reason)
    {
    }
}
