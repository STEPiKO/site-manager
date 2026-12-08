<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

interface SitePlanner
{
    public function plan(SiteParameters $site): ProvisioningPlan;
}
