<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

interface PrivilegeGateway
{
    public function request(PrivilegeRequest $request): PrivilegeResponse;
}
