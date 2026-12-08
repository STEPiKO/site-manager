<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use SiteManager\Application\Privilege\{PrivilegeGateway,PrivilegeRequest,PrivilegeResponse};

final class FakePrivilegeGateway implements PrivilegeGateway
{
    /** @var list<PrivilegeRequest> */ public array $requests = [];
    public function __construct(private string $status = 'ok')
    {
    }
    public function request(PrivilegeRequest $request): PrivilegeResponse
    {
        $this->requests[] = $request;
        return new PrivilegeResponse($this->status);
    }
}
