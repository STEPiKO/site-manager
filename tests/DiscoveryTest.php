<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\Discovery;

final class DiscoveryTest extends TestCase
{
    public function testUnregisteredSiteAndSecretFiltering(): void
    {
        $files = new MemoryFiles([
         '/etc/nginx/sites-available/sandbox.test' => "server { server_name sandbox.test www.sandbox.test; root /var/www/sandbox.test/public; fastcgi_pass unix:/run/php/site.sock; set $"."secret TOP_SECRET; }",
         '/etc/php/8.5/fpm/pool.d/site.conf' => "[sandbox]\nuser = sandbox\nlisten = /run/php/site.sock\nenv[SECRET] = TOP_SECRET",
         '/etc/systemd/system/queue.service' => "WorkingDirectory=/var/www/sandbox.test\nExecStart=/usr/bin/php8.5 artisan queue:work\nEnvironment=SECRET=TOP_SECRET",
         '/etc/systemd/system/scheduler.timer' => "[Timer]\nUnit=scheduler.service",
        ]);
        $result = (new Discovery($files))->inspect('sandbox.test');
        self::assertSame('available', $result->status);
        self::assertSame(['sandbox.test','www.sandbox.test'], $result->data['hosts'][0]['server_names']);
        self::assertSame('sandbox', $result->data['hosts'][0]['pools'][0]['user']);
        self::assertSame('8.5', $result->data['hosts'][0]['pools'][0]['php_version']);
        self::assertSame('not-observed', $result->data['hosts'][0]['registration']['sandbox.test']);
        self::assertStringNotContainsString('TOP_SECRET', json_encode($result->toArray(), JSON_THROW_ON_ERROR));
        self::assertSame('unavailable', (new Discovery($files))->inspect('other.test')->status);
    }
    public function testMissingSources(): void
    {
        self::assertSame('unavailable', (new Discovery(new MemoryFiles()))->inspect()->status);
    }
    public function testTraversalRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Discovery(new MemoryFiles()))->inspect('../secret');
    }
}
