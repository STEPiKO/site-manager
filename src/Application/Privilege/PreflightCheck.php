<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

use SiteManager\Application\Provisioning\CheckState;

final readonly class PreflightCheck
{
    public function __construct(public string $id, public CheckState $state, public string $reasonCode)
    {
        foreach ([$id,$reasonCode] as $value) {
            if (!preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $value)) {
                throw new \InvalidArgumentException('Invalid preflight check');
            }
        }
    }
}
