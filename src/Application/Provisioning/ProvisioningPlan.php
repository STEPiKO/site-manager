<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class ProvisioningPlan
{
    /**
     * @param list<PlanOperation> $operations
     * @param list<PlanCheck> $preconditions
     * @param list<string> $warnings
     */
    public function __construct(public SiteInfrastructure $infrastructure, public array $operations, public array $preconditions, public array $warnings)
    {
    }
    /** @return list<PlanCheck> */ public function conflicts(): array
    {
        return array_values(array_filter($this->preconditions, static fn (PlanCheck $check): bool => $check->state === CheckState::Conflict));
    }
    public function isReady(): bool
    {
        foreach ($this->preconditions as $check) {
            if ($check->state !== CheckState::Clear) {
                return false;
            }
        } return true;
    }
}
