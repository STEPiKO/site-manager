<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\{Inspector, ConfigurationRepository, SiteConfiguration, CliFactory};
use Symfony\Component\Console\Tester\ApplicationTester;

final class CoreTest extends TestCase
{
    public function testValidConfiguration(): void
    {
        $files = new MemoryFiles(['/etc/site-manager/config.yaml' => "schema_version: 1", '/etc/site-manager/sites/example.com.yaml' => "domain: example.com\ndriver: laravel\nphp_version: '8.5'\nenabled: true"]);
        $repository = new ConfigurationRepository($files);
        self::assertTrue($repository->configured());
        self::assertSame('/var/www/example.com', $repository->site('example.com')?->toArray()['path']);
        self::assertSame('available', (new Inspector(new FakeProcesses(), $files))->inspect('site-list')->status);
    }
    public function testSecretsAndUnknownFieldsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SiteConfiguration::fromArray(['domain' => 'example.com','driver' => 'static','enabled' => true,'password' => 'secret'], 'example.com');
    }
    public function testMalformedYaml(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ConfigurationRepository(new MemoryFiles(['/etc/site-manager/config.yaml' => '[broken'])))->configured();
    }
    public function testDomainLabelLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SiteConfiguration::validateDomain(str_repeat('a', 64).'.com');
    }
    public function testMetrics(): void
    {
        $files = new MemoryFiles(['/proc/meminfo' => "MemTotal: 2048 kB\nMemAvailable: 1024 kB\nSwapTotal: 512 kB\nSwapFree: 256 kB",'/proc/loadavg' => '0.10 0.20 0.30 1/1 1','/proc/cpuinfo' => "processor : 0\nprocessor : 1"]);
        $result = (new Inspector(new FakeProcesses("Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/root 100 40 60 40% /"), $files))->inspect('status');
        self::assertSame('available', $result->status);
        self::assertSame(2097152, $result->data['memory_bytes']['MemTotal']);
        self::assertSame(2, $result->data['logical_cpus']);
        self::assertSame(61440, $result->data['disk']['available_bytes']);
    }
    public function testServiceStates(): void
    {
        $process = new FakeProcesses("LoadState=loaded\nActiveState=failed");
        $result = (new Inspector($process, new MemoryFiles()))->inspect('services');
        self::assertSame('degraded', $result->status);
        self::assertSame('failed', $result->data['checks']['nginx.service']);
        self::assertSame('systemctl', $process->calls[0][0]);
    }
    public function testJsonAndNonInteractive(): void
    {
        $app = CliFactory::create('site', new Inspector(new FakeProcesses(), new MemoryFiles()));
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        self::assertSame(1, $tester->run(['command' => 'info','domain' => 'example.com','--json' => true,'--no-interaction' => true]));
        self::assertSame('unavailable', json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR)['status']);
    }
    public function testMissingPhpIsUnavailable(): void
    {
        self::assertSame('unavailable', (new Inspector(new FakeProcesses(), new MemoryFiles()))->inspect('php')->status);
    }
}
