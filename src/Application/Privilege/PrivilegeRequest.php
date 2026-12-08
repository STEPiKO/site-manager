<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

final readonly class PrivilegeRequest
{
    public function __construct(public string $operation, public ?string $phpVersion = null, public bool $dryRun = false)
    {
        if ($operation !== 'helper.healthcheck' || $phpVersion !== null) {
            throw new \InvalidArgumentException('Invalid helper request');
        }
    }
    public function json(): string
    {
        return json_encode(['version' => 1,'operation' => $this->operation,'parameters' => $this->phpVersion === null ? new \stdClass() : ['php_version' => $this->phpVersion],'dry_run' => $this->dryRun], JSON_THROW_ON_ERROR);
    }
}
