<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\Privilege\{PreflightCheck,PreflightGateway,PreflightRequest,PreflightResponse,PreflightCodec};
use SiteManager\Application\Provisioning\{CheckState,ProvisioningPlanner,SiteParameters};
use SiteManager\Infrastructure\ProcessPreflightGateway;
use SiteManager\Application\{CliFactory,Inspector};
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class PreflightGatewayTest extends TestCase
{
    public function testPlannerAndCliPreserveChecksAndCategories(): void
    {
        $gateway = new class () implements PreflightGateway {
            public function request(PreflightRequest $request): PreflightResponse
            {
                return new PreflightResponse('ok', str_repeat('b', 32), [
                    new PreflightCheck('fs.source', CheckState::Conflict, 'resource_exists'),
                    new PreflightCheck('admission.baseline', CheckState::Unknown, 'baseline_file_drift'),
                    new PreflightCheck('prerequisite.fixed_layout', CheckState::Clear, 'administratively_attested'),
                    new PreflightCheck('fpm.8.4.ram', CheckState::Unknown, 'ram_capacity_not_proven'),
                ]);
            }
        };
        $planner = new ProvisioningPlanner(new FakeProcesses(), new MemoryFiles(), preflight: $gateway);
        $plan = $planner->plan(new SiteParameters('example.com', 'php', '8.4'));
        self::assertFalse($plan->isReady());
        self::assertNotEmpty($plan->conflicts());
        $data = $plan->toArray();
        self::assertSame(['fpm.8.4.ram'], $data['preflight_categories']['diagnostic']);
        self::assertContains('admission.baseline', $data['preflight_categories']['mandatory']);
        self::assertSame('blocked', $data['preflight']['readiness']);
        self::assertNull($data['preflight']['snapshot']);
        $command = new CommandTester(CliFactory::create('site', new Inspector(new FakeProcesses(), new MemoryFiles()), $planner)->find('create'));
        self::assertSame(1, $command->execute(['domain' => 'example.com','--driver' => 'php','--php' => '8.4','--dry-run' => true,'--json' => true,'--no-interaction' => true], ['capture_stderr_separately' => true]));
        $result = json_decode($command->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(2, $result['data']['preflight']['version']);
        self::assertFalse($result['data']['execution_supported']);
        self::assertStringNotContainsString("\033", $command->getDisplay());
        self::assertSame('', $command->getErrorOutput());
        self::assertSame(1, $command->execute(['domain' => 'example.com','--driver' => 'static','--quiet' => true], ['verbosity' => \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_QUIET]));
        self::assertSame('', $command->getDisplay());
    }

    public function testTransportBoundaries(): void
    {
        $valid = PreflightCodec::encodeResponse(new PreflightResponse('ok', str_repeat('a', 32), []));
        foreach ([[$valid, 0, 'ok'], ['not JSON SECRET', 0, 'invalid'], [$valid, 1, 'unavailable'], [str_repeat('x', 65537), 0, 'invalid']] as [$output,$exit,$expected]) {
            $gateway = new ProcessPreflightGateway(static function (array $env, string $input) use ($output, $exit): Process {
                self::assertSame(2, json_decode($input, true)['version']);
                self::assertSame('C', $env['LC_ALL']);
                return new Process(['/usr/bin/python3','-c','import sys; sys.stdout.write(sys.argv[1]); sys.exit(int(sys.argv[2]))',$output,(string)$exit], '/', $env, $input, 2);
            });
            self::assertSame($expected, $gateway->request(new PreflightRequest(new SiteParameters('example.com', 'static'), true))->status);
        }
        $gateway = new ProcessPreflightGateway(static fn (array $env, string $input): Process => new Process(['/usr/bin/python3','-c','import time; time.sleep(2)'], '/', $env, $input, 0.05));
        self::assertSame('timeout', $gateway->request(new PreflightRequest(new SiteParameters('example.com', 'static')))->status);
    }

    public function testSharedCategoryRules(): void
    {
        $vectors = json_decode((string)file_get_contents(__DIR__.'/fixtures/preflight_categories.json'), true, 16, JSON_THROW_ON_ERROR);
        foreach ($vectors as [$id,$state,$code,$category]) {
            self::assertSame($category, (new PreflightCheck($id, CheckState::from($state), $code))->category());
        }
    }
}
