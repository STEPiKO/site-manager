<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\{CliFactory,Inspector,ProcessRunner};
use SiteManager\Application\Provisioning\{CheckState,ProvisioningPlanner,SitePlanner};
use SiteManager\Console\SiteCreateCommand;
use SiteManager\Presentation\ResultRenderer;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\{ApplicationTester,CommandCompletionTester,CommandTester};

final class SiteCreateCommandTest extends TestCase
{
    private function tester(SitePlanner $planner, ?Inspector $inventory = null, int $width = 80): CommandTester
    {
        $command = new SiteCreateCommand($planner, $inventory ?? new Inspector(new FakeProcesses(), new MemoryFiles()), new ResultRenderer($width, false));
        $app = new Application('site');
        $app->add($command);
        return new CommandTester($command);
    }

    private function inventory(): Inspector
    {
        $processes = new class () implements ProcessRunner {
            public function run(array $arguments): ?string
            {
                return match ($arguments[0]) {
                    '/usr/bin/php8.4' => '8.4.28', '/usr/bin/php8.5' => '8.5.13',
                    'test' => '', 'php' => '8.4', default => null,
                };
            }
        };
        return new Inspector($processes, new MemoryFiles(['/etc/php/8.5' => '', '/etc/php/8.4' => '', '/etc/php/8.6' => '']));
    }

    public function testJsonContractAndReadinessExitCodes(): void
    {
        foreach ([CheckState::Clear, CheckState::Conflict, CheckState::Unknown] as $state) {
            $planner = new FakeSitePlanner($state);
            $tester = $this->tester($planner);
            $code = $tester->execute(['domain' => 'пример.рф', '--driver' => 'static', '--json' => true, '--dry-run' => true], ['interactive' => true, 'decorated' => true, 'capture_stderr_separately' => true]);
            self::assertSame($state === CheckState::Clear ? 0 : 1, $code);
            $result = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($state === CheckState::Clear ? 'ready' : 'blocked', $result['status']);
            self::assertSame(['schema_version','mode','read_only','execution_supported','dry_run_requested','readiness','site','infrastructure','operations','preconditions','conflicts','unknown','warnings','errors','preflight','preflight_categories','execution'], array_keys($result['data']));
            self::assertTrue($result['data']['read_only']);
            self::assertFalse($result['data']['execution_supported']);
            self::assertSame('xn--e1afmkfd.xn--p1ai', $result['data']['site']['domain_ascii']);
            self::assertSame('пример.рф', $result['data']['site']['domain_unicode']);
            self::assertNull($result['data']['site']['php_version']);
            self::assertNull($result['data']['infrastructure']['fpm_socket']);
            self::assertSame(1, $result['data']['operations'][0]['sequence']);
            self::assertSame('public', $result['data']['operations'][0]['settings']['document_root']);
            self::assertCount($state === CheckState::Conflict ? 1 : 0, $result['data']['conflicts']);
            self::assertCount($state === CheckState::Unknown ? 1 : 0, $result['data']['unknown']);
            self::assertStringNotContainsString("\033", $tester->getDisplay());
            self::assertSame('', $tester->getErrorOutput());
        }
    }

    public function testMissingAndInvalidOptionsNeverPlan(): void
    {
        $cases = [[], ['domain' => 'example.com'], ['domain' => 'example.com','--driver' => 'laravel'],
            ['domain' => 'example.com','--driver' => 'nuxt','--php' => '8.5'], ['domain' => 'example.com','--driver' => 'wordpress'], ['domain' => 'example.com','--driver' => 'static','--php' => '8.4'],
            ['domain' => 'example.com','--driver' => 'php','--php' => '8.6'], ['domain' => 'example.com','--driver' => 'laravel','--php' => '8.5','--document-root' => 'web'],
            ['domain' => 'example.com','--driver' => 'static','--document-root' => '.'], ['domain' => 'example.com','--driver' => 'php','--php' => '8.4','--document-root' => '../secret'],
            ['domain' => 'example.com;id','--driver' => 'static']];
        foreach ($cases as $input) {
            $planner = new FakeSitePlanner();
            $tester = $this->tester($planner);
            self::assertSame(2, $tester->execute($input + ['--json' => true], ['interactive' => true]));
            $json = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('invalid', $json['status']);
            self::assertNull($json['data']['readiness']);
            self::assertNull($json['data']['site']);
            self::assertSame([], $json['data']['operations']);
            self::assertSame('invalid_input', $json['data']['errors'][0]['code']);
            self::assertSame([], $planner->requests);
        }
    }

    public function testOptionSyntaxAndJsonBeforeParsing(): void
    {
        foreach ([['--unknown' => true],['--php' => null],['domain' => ['example.com']]] as $invalid) {
            $planner = new FakeSitePlanner();
            $tester = $this->tester($planner);
            self::assertSame(2, $tester->execute($invalid + ['--json' => true]));
            $json = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('invalid', $json['status']);
            self::assertSame([], $planner->requests);
        }
    }

    public function testInteractiveWizardAndDriverDefaults(): void
    {
        foreach (['laravel','php','static','nuxt'] as $driver) {
            $planner = new FakeSitePlanner();
            $tester = $this->tester($planner, $this->inventory());
            $tester->setInputs(in_array($driver, ['static','nuxt'], true) ? ['пример.рф',$driver] : ['пример.рф',$driver,'8.5']);
            self::assertSame(1, $tester->execute([], ['interactive' => true,'decorated' => false]));
            self::assertCount(1, $planner->requests);
            self::assertSame($driver, $planner->requests[0]->driver);
            self::assertSame(in_array($driver, ['static','nuxt'], true) ? null : '8.5', $planner->requests[0]->phpVersion);
            self::assertSame('public', $planner->requests[0]->documentRoot);
            self::assertStringContainsString('BLOCKED', $tester->getDisplay());
            self::assertStringContainsString('Read-only plan. No changes were made.', $tester->getDisplay());
            if (in_array($driver, ['static','nuxt'], true)) {
                self::assertStringNotContainsString('PHP version (installed', $tester->getDisplay());
            }
        }
    }

    public function testNonInteractiveAndQuietNeverPrompt(): void
    {
        $planner = new FakeSitePlanner();
        $app = CliFactory::create('site', new Inspector(new FakeProcesses(), new MemoryFiles()), $planner);
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        self::assertSame(2, $tester->run(['command' => 'create','--no-interaction' => true,'--no-ansi' => true]));
        self::assertStringContainsString('Domain is required', $tester->getDisplay());
        self::assertSame(2, $tester->run(['command' => 'create','--quiet' => true]));
        self::assertSame('', $tester->getDisplay());
        self::assertSame([], $planner->requests);
        self::assertSame(1, $tester->run(['command' => 'create','domain' => 'example.com','--driver' => 'static','--quiet' => true]));
        self::assertSame('', $tester->getDisplay());
    }

    public function testNonTtyProcessDoesNotPrompt(): void
    {
        $process = new \Symfony\Component\Process\Process([PHP_BINARY,dirname(__DIR__).'/bin/site','create']);
        $process->setTimeout(3);
        $process->run();
        self::assertSame(2, $process->getExitCode());
        self::assertStringContainsString('Domain is required', $process->getOutput());
        self::assertStringNotContainsString('Domain (Unicode or Punycode)', $process->getOutput());
        self::assertSame('', $process->getErrorOutput());
    }

    public function testDomainInputInRealCli(): void
    {
        foreach (['термоосина.рф' => 'xn--80ajjpgeanme.xn--p1ai', 'termoosina.ru' => 'termoosina.ru'] as $domain => $ascii) {
            // Настоящий entrypoint со stdin pipe: параметры обязательны, prompts запрещены.
            $process = new \Symfony\Component\Process\Process([PHP_BINARY,dirname(__DIR__).'/bin/site','create',$domain,'--driver=static','--json','-n']);
            $process->setInput($domain."\n");
            $process->setTimeout(10);
            $process->run();
            self::assertSame(1, $process->getExitCode());
            $json = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($ascii, $json['data']['site']['domain_ascii']);
            self::assertSame('blocked', $json['status']);
            self::assertSame('', $process->getErrorOutput());

            foreach ([$domain, "\033[200~".$domain."\033[201~"] as $answer) {
                // PTY запускает реальный wizard, без CommandTester и подмены planner.
                $input = new \Symfony\Component\Process\InputStream();
                $process = new \Symfony\Component\Process\Process([PHP_BINARY,dirname(__DIR__).'/bin/site','create','--no-ansi']);
                $process->setPty(true);
                $process->setInput($input);
                $process->setTimeout(10);
                $sent = false;
                $output = '';
                $process->run(static function (string $type, string $buffer) use ($input, $answer, &$sent, &$output): void {
                    $output .= $buffer;
                    if (!$sent && str_contains($output, ' > ')) {
                        $sent = true;
                        $input->write($answer."\n\033]0;INJECTED_DRIVER\007\n2\n");
                    }
                });
                $input->close();
                self::assertTrue($sent);
                self::assertSame(1, $process->getExitCode(), $output);
                self::assertStringContainsString($ascii, $output);
                self::assertStringContainsString('BLOCKED', $output);
                self::assertStringNotContainsString('Invalid domain', $output);
                // Kernel echo может показывать ^[; само приложение не выводит OSC.
                self::assertStringNotContainsString("\033]0;INJECTED_DRIVER", $output);
                self::assertStringContainsString('Invalid choice. Select a listed index or value.', $output);
            }
        }
    }

    public function testPasteNormalizationDoesNotBypassDomainValidation(): void
    {
        foreach (["\033[200~termoosina.ru", "termoosina.ru\033[201~", "\033[200~termo\033[31mosina.ru\033[201~", "\033[200~../termoosina.ru\033[201~"] as $invalid) {
            $planner = new FakeSitePlanner();
            $tester = $this->tester($planner);
            $tester->setInputs([$invalid, 'termoosina.ru']);
            $tester->execute(['--driver' => 'static'], ['interactive' => true]);
            self::assertStringContainsString('Invalid domain', $tester->getDisplay());
            if (str_contains($invalid, "\033") && !str_contains($invalid, '../')) {
                self::assertStringContainsString('control bytes 0x1B', $tester->getDisplay());
            }
            self::assertCount(1, $planner->requests);
            // Аргументы CLI не являются терминальным протоколом: маркеры запрещены.
            $tester = $this->tester(new FakeSitePlanner());
            self::assertSame(2, $tester->execute(['domain' => $invalid,'--driver' => 'static','--json' => true]));
        }
        $tester = $this->tester(new FakeSitePlanner());
        self::assertSame(2, $tester->execute(['domain' => "\033[200~termoosina.ru\033[201~",'--driver' => 'static','--json' => true]));
    }

    public function testOperationalFailureAndUnavailableInteractiveInventory(): void
    {
        $tester = $this->tester(new FakeSitePlanner(fail:true));
        self::assertSame(1, $tester->execute(['domain' => 'example.com','--driver' => 'static','--json' => true]));
        self::assertStringNotContainsString('SECRET', $tester->getDisplay());
        self::assertSame('planning_failed', json_decode($tester->getDisplay(), true)['data']['errors'][0]['code']);
        $planner = new FakeSitePlanner();
        $tester = $this->tester($planner);
        $tester->setInputs(['example.com','php']);
        self::assertSame(1, $tester->execute([], ['interactive' => true]));
        self::assertSame([], $planner->requests);
        self::assertStringContainsString('php_inventory_unavailable', $tester->getDisplay());
    }

    public function testEquivalenceCustomRootDryRunAndWidth(): void
    {
        $planner = new FakeSitePlanner(CheckState::Clear);
        foreach ([60,80,120] as $width) {
            $tester = $this->tester($planner, null, $width);
            self::assertSame(0, $tester->execute(['domain' => 'пример.рф','--driver' => 'php','--php' => '8.4','--document-root' => 'web/assets','--dry-run' => true], ['interactive' => false]));
            self::assertStringContainsString('READY', $tester->getDisplay());
            self::assertStringContainsString('/var/www/xn--e1afmkfd.xn--p1ai/web/assets', $tester->getDisplay());
            self::assertStringNotContainsString("\033", $tester->getDisplay());
        }
        $tester = $this->tester($planner);
        $tester->execute(['domain' => 'XN--E1AFMKFD.XN--P1AI.','--driver' => 'php','--php' => '8.4','--document-root' => 'web/assets','--json' => true]);
        self::assertEquals($planner->requests[0], $planner->requests[3]);
        self::assertFalse(json_decode($tester->getDisplay(), true)['data']['dry_run_requested']);
        $tester->execute(['domain' => 'пример.рф','--driver' => 'static','--dry-run' => true,'--json' => true]);
        self::assertTrue(json_decode($tester->getDisplay(), true)['data']['dry_run_requested']);
    }

    public function testCompactPlanAndVerboseDetails(): void
    {
        $domain = str_repeat('a', 50).'.example.com';
        foreach ([60,80,120] as $width) {
            $tester = $this->tester(new ProvisioningPlanner(new FakeProcesses(), new MemoryFiles()), width: $width);
            $args = ['domain' => $domain,'--driver' => 'static'];
            self::assertSame(1, $tester->execute($args, ['decorated' => false]));
            $compact = $tester->getDisplay();
            self::assertStringNotContainsString('Unknown observations', $compact);
            self::assertStringNotContainsString('Preconditions', $compact);
            self::assertStringContainsString('Clear:', $compact);
            self::assertStringContainsString('Conflict:', $compact);
            self::assertStringContainsString('Unknown:', $compact);
            self::assertStringContainsString('[BLOCKED]', $compact);
            self::assertStringNotContainsString('source_owner', $compact);
            self::assertStringNotContainsString('Read-only proposal;', $compact);
            self::assertSame(1, substr_count($compact, 'Static discovery cannot prove absence'));
            self::assertLessThanOrEqual(1, preg_match_all('/Step +Operation +Target/', $compact));
            self::assertStringNotContainsString("\033", $compact);
            $pathSection = explode('Ordered operations', explode('Infrastructure paths', $compact)[1])[0];
            foreach (explode("\n", $pathSection) as $line) {
                self::assertLessThanOrEqual($width, mb_strlen($line));
            }
            $tester->execute($args, ['verbosity' => OutputInterface::VERBOSITY_VERBOSE, 'decorated' => false]);
            $verbose = $tester->getDisplay();
            self::assertStringContainsString('source_owner', $verbose);
            self::assertStringContainsString('/var/www/'.$domain.'/public', $verbose);
            self::assertStringContainsString('not applicable', $verbose);
            self::assertDoesNotMatchRegularExpression('/(?:PHP|php_version)\s+unavailable/', $verbose);
            self::assertStringContainsString('Preconditions', $verbose);
            $tester->execute($args + ['--json' => true]);
            $normalJson = $tester->getDisplay();
            $tester->execute($args + ['--json' => true], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
            self::assertSame($normalJson, $tester->getDisplay());
            self::assertNull(json_decode($normalJson, true)['data']['site']['php_version']);
        }
    }

    public function testSafeDriverAndPhpChoices(): void
    {
        $invalid = ["\033", "\033]0;INJECTED_TITLE\007", "\033[31mINJECTED_CSI", '<error>INJECTED_MARKUP</error>', "\xFF\xFE", 'invalid-choice'];
        foreach ([false,true] as $decorated) {
            foreach ($invalid as $answer) {
                $planner = new FakeSitePlanner();
                $tester = $this->tester($planner, $this->inventory());
                $tester->setInputs([$answer,'1',$answer,'8.4']);
                self::assertSame(1, $tester->execute(['domain' => 'example.com'], ['interactive' => true,'decorated' => $decorated,'capture_stderr_separately' => true]));
                self::assertSame('php', $planner->requests[0]->driver);
                self::assertSame('8.4', $planner->requests[0]->phpVersion);
                $display = $tester->getDisplay().$tester->getErrorOutput();
                self::assertSame(2, substr_count($display, 'Invalid choice. Select a listed index or value.'));
                foreach (['INJECTED_TITLE','INJECTED_CSI','INJECTED_MARKUP','invalid-choice',"\xFF", "\033]0;"] as $injected) {
                    self::assertStringNotContainsString($injected, $display);
                }
                if (!$decorated) {
                    self::assertStringNotContainsString("\033", $display);
                }
            }
        }
    }

    public function testSafeChoiceDefaultsAndMissingDefault(): void
    {
        $command = new \Symfony\Component\Console\Command\Command('choices');
        $command->setCode(static function ($input, $output): int {
            $io = new \Symfony\Component\Console\Style\SymfonyStyle($input, $output);
            $output->writeln(\SiteManager\Console\SafeChoice::ask($io, 'Driver', ['laravel','php','static'], 'php'));
            $output->writeln(\SiteManager\Console\SafeChoice::ask($io, 'PHP', ['8.4','8.5'], 0));
            $output->writeln(\SiteManager\Console\SafeChoice::ask($io, 'No default', ['static']));
            return 0;
        });
        $tester = new CommandTester($command);
        $tester->setInputs(['','','','static']);
        self::assertSame(0, $tester->execute([], ['interactive' => true]));
        self::assertStringContainsString("php\n", $tester->getDisplay());
        self::assertStringContainsString("8.4\n", $tester->getDisplay());
        self::assertSame(1, substr_count($tester->getDisplay(), 'Invalid choice. Select a listed index or value.'));
    }

    public function testSafeChoiceRealPty(): void
    {
        $input = new \Symfony\Component\Process\InputStream();
        // Отключаем echo драйвера TTY: проверяем вывод приложения, а не эхо терминала.
        $process = new \Symfony\Component\Process\Process(['/bin/bash','-c','stty -echo; exec "$@"','choice-test',PHP_BINARY,__DIR__.'/fixtures/safe_choice.php']);
        $process->setPty(true);
        $process->setInput($input);
        $process->setTimeout(10);
        $output = '';
        $sent = false;
        $invalid = "\033\n\033]0;INJECTED_TITLE\007\n\033[31mINJECTED_CSI\n<error>INJECTED_MARKUP</error>\n\xFF\xFE\ninvalid-choice\n";
        $process->run(static function (string $type, string $buffer) use (&$output, &$sent, $input, $invalid): void {
            $output .= $buffer;
            if (!$sent && str_contains($output, ' > ')) {
                $sent = true;
                $input->write($invalid."1\n".$invalid."8.4\n");
            }
        });
        $input->close();
        self::assertSame(0, $process->getExitCode(), $output);
        self::assertSame(12, substr_count($output, 'Invalid choice. Select a listed index or value.'));
        self::assertStringContainsString('Selected: php 8.4', $output);
        foreach (["\033", "\007", "\xFF", 'INJECTED', 'invalid-choice'] as $injected) {
            self::assertStringNotContainsString($injected, $output);
        }
    }

    public function testCompletionUsesInstalledInventory(): void
    {
        $command = new SiteCreateCommand(new FakeSitePlanner(), $this->inventory());
        $tester = new CommandCompletionTester($command);
        self::assertSame(['laravel','php','static','nuxt'], $tester->complete(['--driver','']));
        self::assertSame(['8.4','8.5'], $tester->complete(['--driver','php','--php','']));
        self::assertSame([], $tester->complete(['--driver','static','--php','']));
        self::assertSame(['public'], $tester->complete(['--document-root','']));
    }

    public function testRealPlannerRemainsReadOnlyAndNeverCallsHelper(): void
    {
        $runner = new FakeProcesses();
        $files = new MemoryFiles();
        $helper = new FakePrivilegeGateway();
        $before = $files->contents;
        $tester = $this->tester(new ProvisioningPlanner($runner, $files), new Inspector($runner, $files, $helper));
        self::assertSame(1, $tester->execute(['domain' => 'example.com','--driver' => 'static','--json' => true], ['interactive' => false,'verbosity' => OutputInterface::VERBOSITY_DEBUG,'capture_stderr_separately' => true]));
        self::assertSame([], $helper->requests);
        self::assertSame($before, $files->contents);
        self::assertSame('', $tester->getErrorOutput());
        foreach ($runner->calls as $argv) {
            self::assertContains($argv[0], ['/usr/bin/stat','/usr/bin/find','/usr/bin/getent']);
        }
        $result = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('blocked', $result['status']);
        self::assertNotEmpty($result['data']['unknown']);
    }
}
