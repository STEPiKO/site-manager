<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

use SiteManager\Application\Provisioning\CheckState;

final readonly class PreflightCheck
{
    /** @var list<PreflightEvidence> */
    public array $evidence;

    /** @param array<mixed> $evidence */
    public function __construct(public string $id, public CheckState $state, public string $reasonCode, array $evidence = [])
    {
        if (!array_is_list($evidence) || count($evidence) > 4) {
            throw new \InvalidArgumentException('Invalid evidence list');
        }
        foreach ($evidence as $item) {
            if (!$item instanceof PreflightEvidence) {
                throw new \InvalidArgumentException('Invalid evidence type');
            }
        }
        $this->evidence = $evidence;
        foreach ([$id,$reasonCode] as $value) {
            if (!preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $value)) {
                throw new \InvalidArgumentException('Invalid preflight check');
            }
        }
    }
}
