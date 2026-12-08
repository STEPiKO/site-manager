<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\{DomainName,SiteConfiguration,ConfigurationRepository,RegistryState,FileReader};
use SiteManager\Application\Provisioning\{SiteParameters,ProvisioningPlanner,OperationType,CheckState};
use SiteManager\Infrastructure\LocalFileReader;
use Symfony\Component\Yaml\Yaml;

final class RegistrySecurityTest extends TestCase
{
    public function testRoundTripAndLegacy(): void
    {
        $site = new SiteParameters('пример.рф', 'php', '8.4', 'web/assets');
        $config = $site->configuration();
        self::assertEquals($config, SiteConfiguration::fromArray(Yaml::parse($config->toYaml()), $site->domain));
        $plan = (new ProvisioningPlanner(new FakeProcesses(), new MemoryFiles()))->plan($site);
        $registry = array_values(array_filter($plan->operations, static fn ($op): bool => $op->type === OperationType::Registry))[0];
        self::assertSame($config->registryData(), $registry->settings);
        self::assertSame('web/assets', $registry->settings['document_root']);
        $legacy = SiteConfiguration::fromArray(['domain' => 'example.com','driver' => 'static','enabled' => true], 'example.com');
        self::assertNull($legacy->documentRoot);
        self::assertArrayNotHasKey('document_root', $legacy->registryData());
        self::assertSame('/var/www/example.com', $legacy->toArray()['path']);
    }
    public function testUnsafeRoots(): void
    {
        foreach (['.','..','/public','public/../config','.git','public/.env','storage','public/storage','bootstrap/cache','vendor','private','web/keys','logs','public//web','public;deny'] as $root) {
            try {
                new SiteParameters('example.com', 'php', '8.4', $root);
                self::fail('Unsafe root accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
    public function testNfcAndBoundaries(): void
    {
        self::assertEquals(new DomainName("café.fr"), new DomainName("cafe\u{0301}.fr"));
        $maximum = str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61);
        self::assertSame(253, strlen((new DomainName($maximum))->ascii));
        foreach ([str_repeat('a', 64).'.com',$maximum.'d'] as $bad) {
            try {
                new DomainName($bad);
                self::fail('Oversize accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
    public function testUnavailableAndInvalidRegistry(): void
    {
        $files = new class () implements FileReader {
            public function entries(string $directory): array
            {
                return ['example.com.yaml'];
            }
            public function read(string $path): ?string
            {
                return null;
            }
            public function files(string $pattern): array
            {
                return [];
            }
        };
        self::assertSame(RegistryState::Unavailable, (new ConfigurationRepository($files))->lookup('example.com')->state);
        $plan = (new ProvisioningPlanner(new FakeProcesses(), $files))->plan(new SiteParameters('example.com', 'static'));
        self::assertSame(CheckState::Unknown, array_column($plan->preconditions, 'state', 'resource')['registration']);
        self::assertFalse($plan->isReady());
        self::assertSame(RegistryState::Absent, (new ConfigurationRepository(new MemoryFiles()))->lookup('example.com')->state);
        self::assertSame(RegistryState::Invalid, (new ConfigurationRepository(new MemoryFiles(['/etc/site-manager/sites/example.com.yaml' => '[broken'])))->lookup('example.com')->state);
    }
    public function testRealUnreadableAndSymlinkEntries(): void
    {
        $directory = realpath(sys_get_temp_dir()).'/sm-registry-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $files = new class ($directory) implements FileReader {
            public function __construct(private string $directory)
            {
            }
            public function entries(string $directory): ?array
            {
                return (new LocalFileReader())->entries($this->directory);
            }
            public function read(string $path): ?string
            {
                return (new LocalFileReader())->read($this->directory.'/'.basename($path));
            }
            public function files(string $pattern): array
            {
                return [];
            }
        };
        $path = $directory.'/example.com.yaml';
        try {
            symlink($directory.'/missing', $path);
            self::assertSame(RegistryState::Unavailable, (new ConfigurationRepository($files))->lookup('example.com')->state);
            unlink($path);
            file_put_contents($directory.'/target', 'domain: example.com');
            symlink($directory.'/target', $path);
            self::assertSame(RegistryState::Unavailable, (new ConfigurationRepository($files))->lookup('example.com')->state);
            unlink($path);
            file_put_contents($path, 'domain: example.com');
            chmod($path, 0000);
            clearstatcache();
            self::assertSame(RegistryState::Unavailable, (new ConfigurationRepository($files))->lookup('example.com')->state);
        } finally {
            chmod($path, 0600);
            unlink($path);
            unlink($directory.'/target');
            rmdir($directory);
        }
    }
}
