<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

final readonly class PreflightResponse
{
    public string $readiness;
    public string $policyVersion;
    public null $snapshot;

    /** @var list<PreflightCheck> */
    public array $checks;

    /** @param array<mixed> $checks */
    public function __construct(public string $status, public string $correlationId, array $checks, string $readiness = 'blocked')
    {
        if (!in_array($status, ['ok','failed','timeout','unavailable','invalid','busy','dry_run'], true)
            || !preg_match('/^[a-f0-9]{32}$/D', $correlationId) || !array_is_list($checks) || count($checks) > 128) {
            throw new \InvalidArgumentException('Invalid preflight response');
        }
        $ids = [];
        foreach ($checks as $check) {
            if (!$check instanceof PreflightCheck || isset($ids[$check->id])) {
                throw new \InvalidArgumentException('Invalid preflight checks');
            }
            $ids[$check->id] = true;
        }
        $this->checks = $checks;
        if (!in_array($readiness, ['ready','blocked'], true)) {
            throw new \InvalidArgumentException('Invalid readiness');
        }
        if ($readiness === 'ready') {
            $clear = [];
            foreach ($checks as $check) {
                if ($check->state === \SiteManager\Application\Provisioning\CheckState::Clear) {
                    $clear[] = $check->id;
                } elseif ($check->category() !== 'diagnostic') {
                    throw new \InvalidArgumentException('Unproven readiness');
                }
            }
            if ($status !== 'ok' || array_diff(['authoritative_preflight','idna','admission.idn_trust','admission.configtest_reload','admission.execution_gate','admission.baseline','managed_profile','configuration_coverage'], $clear) !== []) {
                throw new \InvalidArgumentException('Missing admission evidence');
            }
        }
        $this->readiness = $readiness;
        $this->policyVersion = PreflightCodec::POLICY;
        $this->snapshot = null;
    }
}
