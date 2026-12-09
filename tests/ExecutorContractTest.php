<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\{Inspector,SiteConfiguration};
use SiteManager\Application\Provisioning\{CheckState,ExecutionResult,SiteExecutor,SiteInfrastructure,SiteParameters};
use SiteManager\Console\SiteCreateCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

final class ExecutorContractTest extends TestCase
{
    public function testPythonExecutorSimulationPathsAndRegistryRoundTrip(): void
    {
        $worker = new Process(['/usr/bin/python3', '-I', '-B', __DIR__.'/executor/smoke.py']);
        $worker->setTimeout(15);
        $worker->mustRun();
        $rows = json_decode($worker->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            $site = new SiteParameters('пример.рф', $row['driver'], $row['php_version'], $row['document_root']);
            $paths = new SiteInfrastructure($site);
            self::assertTrue($row['simulation']);
            self::assertSame($site->identity, $row['identity']);
            self::assertSame($paths->source, $row['paths']['source']);
            self::assertSame($paths->publicRoot, $row['paths']['document_root']);
            self::assertSame($paths->socket, $row['paths']['fpm_socket']);
            self::assertSame($paths->pool, $row['paths']['fpm_pool']);
            self::assertSame($paths->nginx, $row['paths']['nginx']);
            $configuration = SiteConfiguration::fromArray(Yaml::parse($row['registry']), $site->domain);
            self::assertSame($site->configuration()->registryData(), $configuration->registryData());
            self::assertSame($configuration->registryData(), Yaml::parse($configuration->toYaml()));
        }
    }

    public function testCliGateDoesNotExecuteDryRunOrBlockedPlan(): void
    {
        foreach ([CheckState::Clear, CheckState::Unknown, CheckState::Conflict] as $state) {
            foreach ([true, false] as $dryRun) {
                $executor = new class () implements SiteExecutor {
                    public int $calls = 0;
                    public function execute(SiteParameters $site): ExecutionResult
                    {
                        ++$this->calls;
                        return new ExecutionResult();
                    }
                };
                $tester = new CommandTester(new SiteCreateCommand(new FakeSitePlanner($state), new Inspector(new FakeProcesses(), new MemoryFiles()), executor: $executor));
                $code = $tester->execute(['domain' => 'пример.рф', '--driver' => 'static', '--json' => true, '--dry-run' => $dryRun], ['decorated' => true]);
                $data = json_decode($tester->getDisplay(), true, 32, JSON_THROW_ON_ERROR)['data'];
                self::assertSame(!$dryRun && $state === CheckState::Clear ? 1 : 0, $executor->calls);
                self::assertSame($dryRun && $state === CheckState::Clear ? 0 : 1, $code);
                self::assertSame($dryRun ? null : 'blocked', $data['execution']['status'] ?? null);
                self::assertFalse($data['execution_supported']);
                self::assertTrue($data['read_only']);
                self::assertStringNotContainsString("\033", $tester->getDisplay());
            }
        }
    }

    public function testExecutorFailureIsSanitizedAndQuiet(): void
    {
        $executor = new class () implements SiteExecutor {
            public function execute(SiteParameters $site): ExecutionResult
            {
                throw new \RuntimeException("SECRET\033[31m");
            }
        };
        $tester = new CommandTester(new SiteCreateCommand(new FakeSitePlanner(CheckState::Clear), new Inspector(new FakeProcesses(), new MemoryFiles()), executor: $executor));
        $input = ['domain' => 'example.test', '--driver' => 'static', '--json' => true];
        self::assertSame(1, $tester->execute($input));
        self::assertStringNotContainsString('SECRET', $tester->getDisplay());
        self::assertStringContainsString('execution_outcome_unknown', $tester->getDisplay());
        self::assertSame(1, $tester->execute($input, ['verbosity' => \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_QUIET]));
        self::assertSame('', $tester->getDisplay());
    }
}
