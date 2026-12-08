<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

final readonly class PreflightEvidence
{
    public function __construct(public string $source, public string $resource, public string $result)
    {
        if (!in_array($source, ['filesystem','local_files','nginx_configuration','fpm_configuration'], true)
            || !preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $resource)
            || !in_array($result, ['present','absent'], true)) {
            throw new \InvalidArgumentException('Invalid preflight evidence');
        }
    }
}
