<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\ProcessRunner;
use SiteManager\Application\Provisioning\{SiteParameters,SiteInfrastructure,ProvisioningPlanner,DriverRegistry,OperationType,CheckState};

final class ProvisioningTest extends TestCase
{
    public function testNormalizationNamingAndLongDomains(): void
    {
        $first = new SiteParameters(' Example.COM. ', 'LARAVEL', ' 8.5 ');
        $second = new SiteParameters('example.com', 'laravel', '8.5');
        self::assertEquals($first, $second);
        self::assertSame('public', $first->documentRoot);
        self::assertSame(27, strlen($first->identity));
        self::assertMatchesRegularExpression('/^sm_[a-f0-9]{24}$/', $first->identity);
        $long = implode('.', array_fill(0, 3, str_repeat('a', 63))).'.test';
        $infra = new SiteInfrastructure(new SiteParameters($long, 'php', '8.4', 'web/assets'));
        self::assertLessThan(108, strlen((string)$infra->socket));
        self::assertSame('/var/www/'.$long.'/web/assets', $infra->publicRoot);
        self::assertNotSame((new SiteParameters('a-b.test', 'static'))->identity, (new SiteParameters('a.b.test', 'static'))->identity);
    }
    public function testMaliciousInputs(): void
    {
        foreach ([['../etc','static',null,null,null],['example.com;id','static',null,null,null],['example.com','wordpress',null,null,null],['example.com','php','8.5;id',null,null],['example.com','static','8.4',null,null],['example.com','php','8.4','../secret',null],['example.com','php','8.4','/var/www',null],['example.com','php','8.4',"public;deny all",null],['example.com','laravel','8.4','web',null],['example.com','static',null,null,'root']] as $arguments) {
            try {
                new SiteParameters(...$arguments);
                self::fail('Unsafe input accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
    public function testDriverDifferencesAndUnknown(): void
    {
        $runner = new FakeProcesses();
        $planner = new ProvisioningPlanner($runner, new MemoryFiles());
        $static = $planner->plan(new SiteParameters('example.com', 'static'));
        self::assertFalse($static->isReady());
        self::assertNull($static->infrastructure->socket);
        self::assertNotContains(OperationType::Fpm, array_column($static->operations, 'type'));
        foreach ($runner->calls as $call) {
            self::assertStringNotContainsString('php', $call[0]);
        }
        $laravel = $planner->plan(new SiteParameters('example.com', 'laravel', '8.5'));
        self::assertContains(OperationType::Fpm, array_column($laravel->operations, 'type'));
        self::assertSame(['storage','bootstrap/cache'], (new DriverRegistry())->get('laravel')->writablePaths());
        self::assertSame('deny-php', (new DriverRegistry())->get('static')->phpPolicy());
        self::assertContains(CheckState::Unknown, array_column($laravel->preconditions, 'state'));
        self::assertEquals($laravel, $planner->plan(new SiteParameters('example.com', 'laravel', '8.5')));
    }
    public function testConflictsAndReadOnlyCommands(): void
    {
        $site = new SiteParameters('sandbox.test', 'laravel', '8.5');
        $runner = new class ($site->identity) implements ProcessRunner {
            /** @var list<list<string>> */ public array $calls = [];
            public function __construct(private string $identity)
            {
            }
            public function run(array $arguments): ?string
            {
                $this->calls[] = $arguments;
                return match ($arguments[0]) {
                    '/usr/bin/stat' => 'directory','/usr/bin/find' => "sandbox.test\0",'/usr/bin/getent' => $this->identity.':x:123:', '/usr/bin/php8.5' => '8.5','/usr/sbin/php-fpm8.5' => 'PHP 8.5.13 (fpm-fcgi)',default => null
                };
            }
        };
        $files = new MemoryFiles(['/etc/site-manager/sites/sandbox.test.yaml' => "domain: sandbox.test\ndriver: laravel\nphp_version: '8.5'\nenabled: true",'/etc/nginx/sites-available/custom' => 'server { server_name sandbox.test; root /var/www/sandbox.test/public; }','/etc/php/8.5/fpm/pool.d/custom.conf' => "[".$site->identity."]\nuser = ".$site->identity]);
        $plan = (new ProvisioningPlanner($runner, $files))->plan($site);
        self::assertGreaterThanOrEqual(6, count($plan->conflicts()));
        self::assertFalse($plan->isReady());
        foreach ($runner->calls as $call) {
            self::assertContains($call[0], ['/usr/bin/stat','/usr/bin/find','/usr/bin/getent','/usr/bin/php8.5','/usr/sbin/php-fpm8.5']);
        }
    }
    public function testSymlinkAncestorAndMissingPhp(): void
    {
        $plan = (new ProvisioningPlanner(new FakeProcesses('symbolic link'), new MemoryFiles()))->plan(new SiteParameters('example.com', 'php', '8.4'));
        self::assertNotEmpty($plan->conflicts());
        $checks = array_column($plan->preconditions, 'state', 'resource');
        self::assertSame(CheckState::Unknown, $checks['PHP CLI 8.4']);
    }
}
