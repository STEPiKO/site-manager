<?php

declare(strict_types=1);

namespace SiteManager\Application\Provisioning;

final readonly class PlanOperation
{
    /** @param array<string,string|int|bool|null|list<string>> $settings */
    public function __construct(public OperationType $type, public string $target, public array $settings)
    {
    }
}
