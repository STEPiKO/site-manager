<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

use SiteManager\Application\Provisioning\CheckState;

final readonly class PreflightCheck
{
    public function category(): string
    {
        if ($this->state !== CheckState::Conflict && (preg_match('/^(nginx|fpm\.8\.[45])\.loaded_state$|^fpm\.8\.[45]\.ram$/D', $this->id)
            || (in_array($this->id, ['fpm.8.4.declared_graph','fpm.8.5.declared_graph'], true) && $this->reasonCode === 'administratively_out_of_scope'))) {
            return 'diagnostic';
        }
        if ($this->id === 'managed_profile' || str_starts_with($this->id, 'prerequisite.') || $this->id === 'admission.configtest_reload') {
            return 'administrative';
        }
        return 'mandatory';
    }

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
