<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\{ProcessRunner,ServiceProbe,Discovery,Inspector,CliFactory};
use Symfony\Component\Console\Tester\ApplicationTester;

final class MilestoneTest extends TestCase
{
    public function testDisabledServiceAndUnknown(): void
    {
        $runner = new class () implements ProcessRunner {
            public function run(array $arguments): ?string
            {
                return $arguments[1] === 'show' ? "LoadState=loaded\nActiveState=inactive\nUnitFileState=disabled" : null;
            }
        };
        self::assertSame(['status' => 'inactive','startup' => 'disabled'], (new ServiceProbe($runner))->inspect('nginx.service'));
        self::assertSame('unavailable', (new ServiceProbe(new FakeProcesses()))->inspect('nginx.service')['status']);
        self::assertSame('not installed', (new ServiceProbe(new FakeProcesses('LoadState=not-found')))->inspect('missing.service')['status']);
    }
    public function testEnabledLinkAndRuntime(): void
    {
        $files = new MemoryFiles(['/etc/nginx/sites-available/example.test' => 'server { server_name example.test; root /var/www/example.test/public; }','/etc/nginx/sites-enabled/alias' => '','/etc/systemd/system/queue.service' => "WorkingDirectory=/var/www/example.test\nExecStart=/usr/bin/php8.4 artisan queue:work"]);
        $runner = new class () implements ProcessRunner {
            public function run(array $arguments): ?string
            {
                return match($arguments[0]) {
                    'test' => '', 'readlink' => '/etc/nginx/sites-available/example.test', 'systemctl' => $arguments[1] === 'show' ? "LoadState=loaded\nActiveState=active" : 'enabled', default => null
                };
            }
        };
        $data = (new Discovery($files, $runner))->inspect('example.test')->data;
        self::assertSame('enabled', $data['hosts'][0]['enabled']);
        self::assertSame('unavailable', $data['hosts'][0]['activation']);
        self::assertSame('active', $data['units'][0]['runtime']['status']);
        unset($files->contents['/etc/nginx/sites-enabled/alias']);
        self::assertSame('disabled', (new Discovery($files, $runner))->inspect()->data['hosts'][0]['enabled']);
    }
    public function testDoctorAndTables(): void
    {
        $inspector = new Inspector(new FakeProcesses(), new MemoryFiles());
        $data = $inspector->inspect('doctor')->data;
        self::assertContains('SKIP', array_column($data['diagnostics'], 'status'));
        foreach (['services' => 'Service','doctor' => 'Result','php' => 'Version'] as $command => $heading) {
            $app = CliFactory::create('server', $inspector);
            $app->setAutoExit(false);
            $tester = new ApplicationTester($app);
            $args = ['command' => $command,'--no-ansi' => true];
            if ($command === 'php') {
                $args['action'] = 'list';
            }
            $tester->run($args);
            self::assertStringNotContainsString("\033", $tester->getDisplay());
            self::assertStringContainsString($command === 'php' ? 'No available entries.' : $heading, $tester->getDisplay());
        }
    }
    public function testSiteSections(): void
    {
        $app = CliFactory::create('site', new Inspector(new FakeProcesses(), new MemoryFiles()));
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        $tester->run(['command' => 'inspect','domain' => 'example.test','--no-ansi' => true]);
        foreach (['General','Nginx','PHP Runtime','Background Services','Registration'] as $title) {
            self::assertStringContainsString($title,$tester->getDisplay());
        }
    }
}
