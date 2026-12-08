<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\Privilege\PrivilegeRequest;
use SiteManager\Infrastructure\ProcessPrivilegeGateway;
use Symfony\Component\Process\Process;

final class GatewayTest extends TestCase
{
    public function testTransportFailuresAndEnvironment(): void
    {
        putenv('PYTHONPATH=/untrusted');
        try {
            self::assertFalse(ProcessPrivilegeGateway::environment()['PYTHONPATH']);
        } finally {
            putenv('PYTHONPATH');
        }
        foreach ([['echo "bad";','malformed',1.0],['fwrite(STDERR,str_repeat("x",5000)); sleep(10);','malformed',1.0],['exit(1);','unavailable',1.0],['exit(127);','unavailable',1.0],['usleep(500000);','timeout',0.01]] as [$code,$expected,$timeout]) {
            $gateway = new ProcessPrivilegeGateway(static fn (array $env, string $request): Process => new Process([PHP_BINARY,'-r',$code], '/', $env, $request, $timeout));
            self::assertSame($expected, $gateway->request(new PrivilegeRequest('helper.healthcheck'))->status);
        }
    }
}
