<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use SiteManager\Application\Provisioning\{CheckState,OperationType,PlanCheck,PlanOperation,ProvisioningPlan,SiteInfrastructure,SiteParameters,SitePlanner};

final class FakeSitePlanner implements SitePlanner
{
    /** @var list<SiteParameters> */
    public array $requests = [];

    public function __construct(private CheckState $state = CheckState::Unknown, private bool $fail = false)
    {
    }

    public function plan(SiteParameters $site): ProvisioningPlan
    {
        $this->requests[] = $site;
        if ($this->fail) {
            throw new \RuntimeException('SECRET INTERNAL ERROR');
        }
        $paths = new SiteInfrastructure($site);
        return new ProvisioningPlan(
            $paths,
            [new PlanOperation(OperationType::Registry, $paths->registry, $site->configuration()->registryData())],
            [new PlanCheck('fixture', $this->state, 'Fixture observation')],
            ['Fixture warning']
        );
    }
}
