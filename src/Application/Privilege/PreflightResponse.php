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
    public function __construct(public string $status, public string $correlationId, array $checks)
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
        $this->readiness = 'blocked';
        $this->policyVersion = PreflightCodec::POLICY;
        $this->snapshot = null;
    }
}
