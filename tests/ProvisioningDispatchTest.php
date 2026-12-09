<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\Inspector;
use SiteManager\Application\Privilege\{PreflightCheck,PreflightResponse,PreflightRequest,PreflightCodec};
use SiteManager\Application\Provisioning\{CheckState,SiteParameters};
use SiteManager\Infrastructure\ProcessProvisioningGateway;
use SiteManager\Console\SiteCreateCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class ProvisioningDispatchTest extends TestCase
{
    /** @param list<PreflightCheck> $extra */
    private function ready(array $extra = []): PreflightResponse
    {
        $checks = array_map(static fn (string $id): PreflightCheck => new PreflightCheck($id, CheckState::Clear, 'fixture_verified'), [
            'authoritative_preflight','idna','admission.idn_trust','admission.configtest_reload','admission.execution_gate','admission.baseline','managed_profile','configuration_coverage',
        ]);
        return new PreflightResponse('ok', str_repeat('a', 32), [...$checks,...$extra], 'ready');
    }

    public function testReadySchemaAndMandatoryUnknown(): void
    {
        $ready = $this->ready([new PreflightCheck('nginx.loaded_state', CheckState::Unknown, 'runtime_state_not_observed')]);
        self::assertSame('ready', PreflightCodec::decodeResponse(PreflightCodec::encodeResponse($ready))->readiness);
        $payload = json_decode(PreflightCodec::encodeResponse($ready), true, 32, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('snapshot', $payload);
        self::assertNull($payload['snapshot']);
        $this->expectException(\InvalidArgumentException::class);
        $this->ready([new PreflightCheck('fs.source', CheckState::Unknown, 'parent_missing')]);
    }

    public function testBoundedGatewayRequestsAndExecutionRendering(): void
    {
        $seen = [];
        $gateway = new ProcessProvisioningGateway(function (array $environment, string $request) use (&$seen): Process {
            $decoded = json_decode($request, true, 16, JSON_THROW_ON_ERROR);
            $seen[] = $decoded;
            $reply = $decoded['operation'] === 'site.preflight' ? PreflightCodec::encodeResponse($this->ready()) : json_encode([
                'version' => 2,'status' => 'completed','reason' => 'operation_completed','correlation_id' => str_repeat('b', 32),
                'operation_id' => str_repeat('b', 32),'execution_supported' => true,
            ], JSON_THROW_ON_ERROR);
            return new Process([PHP_BINARY,'-r','echo getenv("REPLY");'], '/', array_replace($environment, ['REPLY' => $reply]), $request);
        });
        $site = new SiteParameters('пример.рф', 'static');
        self::assertSame('ready', $gateway->request(new PreflightRequest($site))->readiness);
        $tester = new CommandTester(new SiteCreateCommand(new FakeSitePlanner(CheckState::Clear), new Inspector(new FakeProcesses(), new MemoryFiles()), executor: $gateway));
        self::assertSame(0, $tester->execute(['domain' => 'пример.рф','--driver' => 'static','--json' => true]));
        $data = json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR)['data'];
        self::assertFalse($data['read_only']);
        self::assertSame('completed', $data['execution']['status']);
        self::assertSame('execution', $data['mode']);
        self::assertSame('site.create', $seen[1]['operation']);
        self::assertSame('xn--e1afmkfd.xn--p1ai', $seen[1]['parameters']['domain_ascii']);
        self::assertSame(['domain_ascii','driver','php_version','document_root'], array_keys($seen[1]['parameters']));
        self::assertSame(0, $tester->execute(['domain' => 'example.test','--driver' => 'static','--dry-run' => true]));
        self::assertCount(2, $seen);
    }

    public function testUncertainTransportNeverClaimsNoChanges(): void
    {
        foreach (['{}',str_repeat('x', 65537),'not JSON'] as $reply) {
            $gateway = new ProcessProvisioningGateway(static fn (array $env, string $request): Process => new Process([PHP_BINARY,'-r','echo getenv("REPLY");'], '/', array_replace($env, ['REPLY' => $reply]), $request));
            $tester = new CommandTester(new SiteCreateCommand(new FakeSitePlanner(CheckState::Clear), new Inspector(new FakeProcesses(), new MemoryFiles()), executor: $gateway));
            self::assertSame(1, $tester->execute(['domain' => 'example.test','--driver' => 'static']));
            self::assertStringNotContainsString('No changes were made', $tester->getDisplay());
            self::assertStringContainsString('unavailable', $tester->getDisplay());
        }
    }
}
