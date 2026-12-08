<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

interface PreflightGateway
{
    public function request(PreflightRequest $request): PreflightResponse;
}
