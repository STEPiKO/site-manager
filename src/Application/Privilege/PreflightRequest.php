<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

use SiteManager\Application\Provisioning\SiteParameters;

final readonly class PreflightRequest
{
    public function __construct(public SiteParameters $site, public bool $dryRun = false)
    {
    }
}
