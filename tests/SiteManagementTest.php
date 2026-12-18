<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\Provisioning\{SiteInfrastructure,SiteManager,SiteParameters,SiteTemplates};
use SiteManager\Console\SiteManageCommand;
use SiteManager\Infrastructure\{SiteCommandRunner,SiteManagementGateway};
use Symfony\Component\Console\Tester\CommandTester;

final class SiteManagementTest extends TestCase
{
    private string $root;
    private SiteManager $manager;
    private LifecycleCommands $commands;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/site-manager-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        foreach (['/var/www','/var/lib/sites','/var/lib/site-manager','/var/log/sites','/etc/site-manager/sites','/etc/nginx/sites-available','/etc/nginx/sites-enabled','/etc/php/8.4/fpm/pool.d','/etc/php/8.5/fpm/pool.d','/run/site-manager'] as $directory) {
            if (!is_dir($this->root.$directory)) {
                mkdir($this->root.$directory, 0755, true);
            }
        }
        $this->commands = new LifecycleCommands();
        $this->manager = new SiteManager($this->commands, $this->root, posix_geteuid());
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    public function testStaticLifecycleAndDataRetention(): void
    {
        $request = ['operation' => 'plan','domain' => 'пример.рф','driver' => 'static'];
        self::assertSame('ready', $this->manager->handle($request)['status']);
        self::assertDirectoryDoesNotExist($this->root.'/var/www/xn--e1afmkfd.xn--p1ai');
        $request['operation'] = 'create';
        self::assertSame('completed', $this->manager->handle($request)['status']);
        $site = new SiteParameters('пример.рф', 'static');
        $p = new SiteInfrastructure($site);
        self::assertSame(SiteTemplates::nginx($site), file_get_contents($this->root.$p->nginx));
        self::assertSame($p->nginx, readlink($this->root.$p->enabled));
        self::assertSame('completed', $this->manager->handle(['operation' => 'disable','domain' => $site->domain])['status']);
        self::assertFalse(is_link($this->root.$p->enabled));
        self::assertStringContainsString('enabled: false', (string)file_get_contents($this->root.$p->registry));
        self::assertSame('completed', $this->manager->handle(['operation' => 'enable','domain' => $site->domain])['status']);
        self::assertSame('completed', $this->manager->handle(['operation' => 'remove','domain' => $site->domain,'confirmed' => true])['status']);
        self::assertFileDoesNotExist($this->root.$p->registry);
        self::assertDirectoryExists($this->root.$p->source);
        self::assertDirectoryExists($this->root.$p->runtime);
        self::assertDirectoryExists($this->root.$p->logs);
        self::assertFileDoesNotExist($this->root.'/var/lib/site-manager/sites.pending');
    }

    public function testNuxtServiceLifecycleAndProxy(): void
    {
        mkdir($this->root.'/etc/systemd/system', 0755, true);
        $site = new SiteParameters('nuxt.test', 'nuxt');
        $unit = SiteTemplates::nuxtUnit($site);
        $path = $this->root.'/etc/systemd/system/'.$unit;
        $request = ['domain' => $site->domain];
        self::assertSame('completed', $this->manager->handle($request + ['operation' => 'create','driver' => 'nuxt'])['status']);
        self::assertNull($this->manager->registered($site->domain)->phpVersion);
        $service = (string)file_get_contents($path);
        self::assertStringContainsString('User='.$site->identity, $service);
        self::assertStringContainsString('NITRO_UNIX_SOCKET='.SiteTemplates::nuxtSocket($site), $service);
        self::assertStringContainsString('ExecStart=/usr/bin/node --env-file=.env .output/server/index.mjs', $service);
        foreach ([false,true] as $tls) {
            $config = SiteTemplates::nginx($site, $tls);
            self::assertStringContainsString('proxy_pass http://unix:'.SiteTemplates::nuxtSocket($site).';', $config);
            self::assertStringNotContainsString('fastcgi_pass', $config);
        }
        self::assertSame('completed', $this->manager->handle($request + ['operation' => 'disable'])['status']);
        self::assertContains(['/usr/bin/systemctl','disable','--now',$unit], $this->commands->calls);
        mkdir($this->root.'/var/www/nuxt.test/.output/server', 0755, true);
        touch($this->root.'/var/www/nuxt.test/.output/server/index.mjs');
        self::assertSame('completed', $this->manager->handle($request + ['operation' => 'enable'])['status']);
        self::assertContains(['/usr/bin/systemctl','enable','--now',$unit], $this->commands->calls);
        self::assertSame('completed', $this->manager->handle($request + ['operation' => 'remove','confirmed' => true])['status']);
        self::assertFileDoesNotExist($path);
    }

    public function testNuxtConfigFailureRemovesNewUnitBeforeDeployment(): void
    {
        mkdir($this->root.'/etc/systemd/system', 0755, true);
        $site = new SiteParameters('broken.test', 'nuxt');
        $this->commands->fail = ['/usr/sbin/nginx','-t'];
        $result = $this->manager->handle(['operation' => 'create','domain' => $site->domain,'driver' => 'nuxt']);
        self::assertSame('rolled_back', $result['status']);
        self::assertFileDoesNotExist($this->root.'/etc/systemd/system/'.SiteTemplates::nuxtUnit($site));
        self::assertFileDoesNotExist($this->root.'/etc/site-manager/sites/broken.test.yaml');
        self::assertNotContains(['/usr/bin/systemctl','enable','--now',SiteTemplates::nuxtUnit($site)], $this->commands->calls);
    }

    public function testSecondSiteDoesNotNeedHostApprovalOrBaselineRefresh(): void
    {
        self::assertSame('completed', $this->manager->handle(['operation' => 'create','domain' => 'first.test','driver' => 'static'])['status']);
        self::assertSame('completed', $this->manager->handle(['operation' => 'create','domain' => 'second.test','driver' => 'static'])['status']);
        self::assertFileExists($this->root.'/etc/site-manager/sites/first.test.yaml');
        self::assertFileExists($this->root.'/etc/site-manager/sites/second.test.yaml');
    }

    public function testLaravelIsolationAndPhpSwitch(): void
    {
        self::assertSame('completed', $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'laravel','php' => '8.4'])['status']);
        $site = new SiteParameters('example.test', 'laravel', '8.4');
        $p = new SiteInfrastructure($site);
        self::assertDirectoryExists($this->root.$p->source.'/storage');
        self::assertDirectoryExists($this->root.$p->source.'/bootstrap/cache');
        $acls = array_values(array_filter($this->commands->calls, static fn (array $argv): bool => $argv[0] === '/usr/bin/setfacl' && $argv[1] === '-m'));
        $source = array_values(array_filter($acls, static fn (array $argv): bool => end($argv) === $p->source));
        self::assertStringContainsString('u:'.$site->identity.':r-x', $source[0][2]);
        $storage = array_values(array_filter($acls, static fn (array $argv): bool => end($argv) === $p->source.'/storage'));
        self::assertStringContainsString('u:'.$site->identity.':rwx', $storage[0][2]);
        self::assertSame('completed', $this->manager->handle(['operation' => 'php','domain' => $site->domain,'php' => '8.5'])['status']);
        self::assertFileDoesNotExist($this->root.(string)$p->pool);
        self::assertFileExists($this->root.'/etc/php/8.5/fpm/pool.d/'.$site->identity.'.conf');
        self::assertSame('8.5', $this->manager->handle(['operation' => 'php','domain' => $site->domain])['php_version']);
        self::assertStringContainsString('/run/site-manager/php8.5-fpm-', (string)file_get_contents($this->root.$p->nginx));
    }

    public function testConfigtestFailureRestoresConfigurationWithoutReload(): void
    {
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'static']);
        $p = new SiteInfrastructure(new SiteParameters('example.test', 'static'));
        $registry = file_get_contents($this->root.$p->registry);
        $this->commands->resetCalls();
        $this->commands->fail = ['/usr/sbin/nginx','-t'];
        $result = $this->manager->handle(['operation' => 'disable','domain' => 'example.test']);
        self::assertSame('rolled_back', $result['status']);
        self::assertSame($registry, file_get_contents($this->root.$p->registry));
        self::assertSame($p->nginx, readlink($this->root.$p->enabled));
        self::assertNotContains(['/usr/bin/systemctl','reload','nginx'], $this->commands->calls);
        self::assertFileDoesNotExist($this->root.'/var/lib/site-manager/sites.pending');
    }

    public function testReloadFailureRestoresAndReloadsOldConfiguration(): void
    {
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'php','php' => '8.4']);
        $this->commands->resetCalls();
        $this->commands->fail = ['/usr/bin/systemctl','reload','nginx'];
        $result = $this->manager->handle(['operation' => 'php','domain' => 'example.test','php' => '8.5']);
        self::assertSame('rolled_back', $result['status']);
        self::assertSame('8.4', $this->manager->handle(['operation' => 'php','domain' => 'example.test'])['php_version']);
        $reloads = array_filter($this->commands->calls, static fn (array $argv): bool => $argv === ['/usr/bin/systemctl','reload','nginx']);
        self::assertCount(2, $reloads);
    }

    public function testRestoreFailureKeepsRecoveryMarker(): void
    {
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'static']);
        $this->commands->alwaysFail = ['/usr/sbin/nginx','-t'];
        $result = $this->manager->handle(['operation' => 'disable','domain' => 'example.test']);
        self::assertSame('recovery_required', $result['status']);
        self::assertFileExists($this->root.'/var/lib/site-manager/sites.pending');
    }

    public function testEditExistingPublicRootAndReadLogs(): void
    {
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'static']);
        mkdir($this->root.'/var/www/example.test/web', 0750);
        self::assertSame('completed', $this->manager->handle(['operation' => 'edit','domain' => 'example.test','document_root' => 'web'])['status']);
        self::assertStringContainsString('root /var/www/example.test/web;', (string)file_get_contents($this->root.'/etc/nginx/sites-available/example.test.conf'));
        file_put_contents($this->root.'/var/log/sites/example.test/access.log', 'access');
        self::assertSame('completed', $this->manager->handle(['operation' => 'logs','domain' => 'example.test','log' => 'access','lines' => 25])['status']);
        self::assertContains(['/usr/bin/tail','-n','25','--','/var/log/sites/example.test/access.log'], $this->commands->calls);
    }

    public function testInterruptedOperationBlocksFurtherWrites(): void
    {
        file_put_contents($this->root.'/var/lib/site-manager/sites.pending', 'manual recovery required');
        $this->expectExceptionMessage('Interrupted operation');
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'static']);
    }

    public function testSymlinkConflictIsNotOverwritten(): void
    {
        symlink('/tmp/foreign', $this->root.'/etc/nginx/sites-available/example.test.conf');
        $this->expectExceptionMessage('Resource already exists');
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'static']);
    }

    public function testManualConfigChangesArePreserved(): void
    {
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'static']);
        file_put_contents($this->root.'/etc/nginx/sites-available/example.test.conf', '# manual configuration');
        $this->expectExceptionMessage('Configuration differs');
        $this->manager->handle(['operation' => 'disable','domain' => 'example.test']);
    }

    public function testNginxWildcardConflictPreventsAccountCreation(): void
    {
        $this->commands->nginx = 'server { server_name *.example.test; }';
        try {
            $this->manager->handle(['operation' => 'create','domain' => 'app.example.test','driver' => 'static']);
            self::fail('Conflict accepted');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('conflicts', $error->getMessage());
        }
        self::assertSame([], array_values(array_filter($this->commands->calls, static fn (array $argv): bool => $argv[0] === '/usr/sbin/groupadd')));
    }

    public function testPurgeRefusesMountedDataAndRetainsRecoveryMarker(): void
    {
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'static']);
        $this->commands->mounts = "/\n/var/www/example.test/public";
        $result = $this->manager->handle(['operation' => 'remove','domain' => 'example.test','confirmed' => true,'purge' => true]);
        self::assertSame('recovery_required', $result['status']);
        self::assertDirectoryExists($this->root.'/var/www/example.test/public');
        self::assertFileDoesNotExist($this->root.'/etc/site-manager/sites/example.test.yaml');
        self::assertFileExists($this->root.'/var/lib/site-manager/sites.pending');
        self::assertStringContainsString('mounted site tree', $result['message']);
    }

    public function testGatewayUsesFixedArgvAndJsonInput(): void
    {
        $gateway = new SiteManagementGateway(static function (array $argv, string $payload): \Symfony\Component\Process\Process {
            self::assertSame(['/usr/bin/sudo','-n','--','/usr/bin/php8.4','/opt/site-manager/current/bin/site-helper'], $argv);
            self::assertSame(['operation' => 'enable','domain' => 'example.test'], json_decode($payload, true, 16, JSON_THROW_ON_ERROR));
            return new \Symfony\Component\Process\Process([PHP_BINARY,'-r','echo json_encode(["status" => "completed", "message" => "Enabled"]);']);
        });
        self::assertSame('completed', $gateway->request(['operation' => 'enable','domain' => 'example.test'])['status']);
    }

    public function testLostGatewayResponseDoesNotClaimSuccess(): void
    {
        $gateway = new SiteManagementGateway(static fn (array $argv, string $payload): \Symfony\Component\Process\Process => new \Symfony\Component\Process\Process([PHP_BINARY,'-r','echo "invalid json";']));
        $result = $gateway->execute(new SiteParameters('example.test', 'static'));
        self::assertSame('unavailable', $result->status);
        self::assertSame('execution_outcome_unknown', $result->reason);
    }

    public function testRemovalRequiresExplicitConfirmationBeforeGateway(): void
    {
        $gateway = new class () extends SiteManagementGateway {
            public int $calls = 0;
            public function request(array $request): array
            {
                ++$this->calls;
                return ['status' => 'completed','message' => 'Removed'];
            }
        };
        $tester = new CommandTester(new SiteManageCommand('remove', $gateway));
        self::assertSame(1, $tester->execute(['domain' => 'example.test','--purge' => true,'--json' => true], ['interactive' => false]));
        self::assertSame(0, $gateway->calls);
        self::assertSame(0, $tester->execute(['domain' => 'example.test','--purge' => true,'--confirm' => 'example.test','--json' => true], ['interactive' => false]));
        self::assertSame(1, $gateway->calls);
    }

    public function testLogSymlinkIsRefused(): void
    {
        $this->manager->handle(['operation' => 'create','domain' => 'example.test','driver' => 'static']);
        symlink('/etc/shadow', $this->root.'/var/log/sites/example.test/access.log');
        $this->expectExceptionMessage('Log unavailable or unsafe');
        $this->manager->handle(['operation' => 'logs','domain' => 'example.test','log' => 'access']);
    }
}

/** Штатные команды заменены записью argv; никаких privileged subprocess в unit tests. */
final class LifecycleCommands extends SiteCommandRunner
{
    /** @var list<list<string>> */
    public array $calls = [];
    /** @var list<string>|null */
    public ?array $fail = null;
    /** @var list<string>|null */
    public ?array $alwaysFail = null;
    public string $mounts = '/';
    public string $nginx = 'server { server_name _; }';
    /** @var list<string> */
    private array $identities = [];

    public function resetCalls(): void
    {
        $this->calls = [];
    }

    public function run(array $argv, array $allowed = [0]): string
    {
        $this->calls[] = $argv;
        if ($argv === $this->alwaysFail) {
            throw new \RuntimeException('Persistent injected system command failure');
        }
        if ($argv === $this->fail) {
            $this->fail = null;
            throw new \RuntimeException('Injected system command failure');
        }
        if ($argv[0] === '/usr/bin/systemctl' && in_array('--property=LoadState', $argv, true)) {
            return 'not-found';
        }
        if ($argv[0] === '/usr/sbin/useradd') {
            $this->identities[] = $argv[array_key_last($argv)];
        }
        if ($argv[0] === '/usr/bin/getent') {
            if (str_starts_with($argv[2], 'sm_') && !in_array($argv[2], $this->identities, true)) {
                return '';
            }
            return $argv[2].':x:'.posix_geteuid().':'.posix_getegid().':User:/tmp:/usr/sbin/nologin';
        }
        if (str_starts_with($argv[0], '/usr/bin/php')) {
            return substr($argv[0], -3);
        }
        return match ($argv) {
            ['/usr/sbin/nginx','-T'] => $this->nginx,
            ['/usr/bin/findmnt','-rn','-o','TARGET'] => $this->mounts,
            default => '',
        };
    }
}
