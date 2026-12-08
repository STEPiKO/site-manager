<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\Privilege\{PrivilegeRequest,PrivilegeResponse};
use SiteManager\Application\Inspector;

final class PrivilegeTest extends TestCase
{
    public function testProtocolAndErrors(): void
    {
        $request = new PrivilegeRequest('helper.healthcheck', null, true);
        self::assertSame(['version' => 1,'operation' => 'helper.healthcheck','parameters' => [],'dry_run' => true], json_decode($request->json(), true));
        self::assertSame('ok', PrivilegeResponse::decode('{"version":1,"status":"ok"}', 0)->status);
        self::assertSame('unavailable', PrivilegeResponse::decode('', 127)->status);
        foreach (['bad','{"version":2,"status":"ok"}','{"version":1,"status":"ok","secret":"hidden"}',str_repeat('x', 4097)] as $json) {
            self::assertSame('malformed', PrivilegeResponse::decode($json, 0)->status);
        }
    }
    public function testInjectionRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PrivilegeRequest('php.fpm.configtest', '8.4;id');
    }
    public function testDoctorUsesFake(): void
    {
        $fake = new FakePrivilegeGateway('timeout');
        $data = (new Inspector(new FakeProcesses(), new MemoryFiles(), $fake))->inspect('doctor')->data;
        self::assertCount(1, $fake->requests);
        self::assertContains('timeout', array_column($data['diagnostics'], 'detail'));
    }
}
