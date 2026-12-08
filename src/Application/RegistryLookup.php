<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class RegistryLookup
{
    public function __construct(public RegistryState $state, public ?SiteConfiguration $configuration = null)
    {
    }
}
