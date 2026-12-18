<?php

declare(strict_types=1);

namespace SiteManager\Tests;

use PHPUnit\Framework\TestCase;
use SiteManager\Application\Deployment\{ApplicationDeployment,DeploymentRequest};
use SiteManager\Application\Provisioning\{SiteManager,SiteParameters,SiteTemplates};
use SiteManager\Console\ApplicationCommand;
use SiteManager\Infrastructure\{SiteCommandRunner,SiteManagementGateway};
use Symfony\Component\Console\Tester\CommandTester;

final class ApplicationDeploymentTest extends TestCase
{
    private string $root;
    private SiteParameters $site;
    private SiteManager $manager;
    private ApplicationCommands $commands;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/site-app-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->site = new SiteParameters('example.test', 'laravel', '8.4');
        foreach (['/var/lib/site-manager','/etc/ssh','/var/www/example.test/storage','/var/www/example.test/bootstrap/cache','/var/www/example.test/public','/var/lib/sites/example.test','/etc/site-manager/sites',
            '/var/log/sites/example.test','/etc/nginx/sites-available','/etc/nginx/sites-enabled','/etc/systemd/system','/etc/letsencrypt/renewal-hooks/deploy'] as $directory) {
            if (!is_dir($this->root.$directory)) {
                mkdir($this->root.$directory, 0755, true);
            }
        }
        file_put_contents($this->root.'/etc/ssh/ssh_known_hosts', 'verified fixture host key');
        file_put_contents($this->root.'/etc/site-manager/sites/example.test.yaml', $this->site->configuration()->toYaml());
        file_put_contents($this->root.'/etc/nginx/sites-available/example.test.conf', SiteTemplates::nginx($this->site));
        symlink('/etc/nginx/sites-available/example.test.conf', $this->root.'/etc/nginx/sites-enabled/example.test.conf');
        $this->commands = new ApplicationCommands();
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

    public function testAllContractActionsDryRunWithoutApplicationCommands(): void
    {
        $operations = ['deploy'];
        foreach (DeploymentRequest::ACTIONS as $group => $actions) {
            foreach ($actions as $action) {
                $operations[] = $group.'.'.$action;
            }
        }
        foreach ($operations as $operation) {
            $result = $this->manager->handle(['operation' => $operation,'domain' => 'example.test','dry_run' => true]);
            self::assertSame('completed', $result['status']);
            self::assertTrue($result['data']['dry_run']);
        }
        self::assertSame([], $this->commands->calls());
        self::assertDirectoryDoesNotExist($this->root.'/var/lib/site-manager/apps');
    }

    public function testMigrationsRequireConfirmationBeforeAnyMutation(): void
    {
        $this->expectExceptionMessage('Deployment migrations require');
        try {
            $this->manager->handle(['operation' => 'deploy','domain' => 'example.test']);
        } finally {
            self::assertFileDoesNotExist($this->root.'/var/lib/site-manager/sites.pending');
            self::assertSame([], $this->commands->calls());
        }
    }

    public function testDatabasePasswordOnlyInProtectedFilesAndStdin(): void
    {
        $result = $this->manager->handle(['operation' => 'db.create','domain' => 'example.test']);
        self::assertSame('completed', $result['status']);
        $secretFile = $this->root.'/var/lib/site-manager/apps/example.test/secrets.json';
        $secret = json_decode((string)file_get_contents($secretFile), true, 16, JSON_THROW_ON_ERROR)['db'];
        self::assertSame(0600, fileperms($secretFile) & 0777);
        self::assertStringNotContainsString($secret, json_encode($result, JSON_THROW_ON_ERROR));
        foreach ($this->commands->calls() as $call) {
            self::assertStringNotContainsString($secret, implode(' ', $call['argv']));
        }
        $sql = implode("\n", array_column($this->commands->calls(), 'input'));
        self::assertStringContainsString('CREATE DATABASE `'.$this->site->identity.'`', $sql);
        self::assertStringContainsString("'@'127.0.0.1'", $sql);
        self::assertStringNotContainsString('GRANT ALL', $sql);
        self::assertStringContainsString('DB_PASSWORD=', $this->commands->environment);
        self::assertFileDoesNotExist($this->root.'/var/lib/site-manager/sites.pending');
    }

    public function testDatabaseConflictDoesNotCreatePendingMarker(): void
    {
        $this->commands->databaseExists = true;
        $this->expectExceptionMessage('already exists');
        try {
            $this->manager->handle(['operation' => 'db.create','domain' => 'example.test']);
        } finally {
            self::assertFileDoesNotExist($this->root.'/var/lib/site-manager/sites.pending');
        }
    }

    public function testDatabaseTransferDropsPrivilegesAndDoesNotPutPasswordInArgv(): void
    {
        $this->manager->handle(['operation' => 'db.create','domain' => 'example.test']);
        $result = $this->manager->handle(['operation' => 'db.export','domain' => 'example.test']);
        self::assertSame('completed', $result['status']);
        $calls = array_values(array_filter($this->commands->calls(), static fn (array $call): bool => str_contains(implode(' ', $call['argv']), '/bin/site-data')));
        self::assertCount(1, $calls);
        self::assertSame(['/usr/sbin/runuser','-u',$this->site->identity,'--','/usr/bin/php8.4'], array_slice($calls[0]['argv'], 0, 5));
        $input = json_decode($calls[0]['input'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('export', $input['action']);
        self::assertStringNotContainsString($input['password'], implode(' ', $calls[0]['argv']));
    }

    public function testRedisAclUsesBothInstancesAndDeniesGlobalOperations(): void
    {
        self::assertSame('completed', $this->manager->handle(['operation' => 'redis.create','domain' => 'example.test'])['status']);
        $calls = array_filter($this->commands->calls(), static fn (array $call): bool => str_contains($call['input'], 'SETUSER'));
        self::assertCount(2, $calls);
        foreach ($calls as $call) {
            self::assertContains('--pipe', $call['argv']);
            self::assertStringContainsString('~'.$this->site->identity.':*', $call['input']);
            self::assertStringContainsString('&'.$this->site->identity.':*', $call['input']);
            foreach (['-flushdb','-flushall','-scan','-keys','-@admin'] as $denied) {
                self::assertStringContainsString($denied, $call['input']);
            }
        }
        self::assertStringContainsString('REDIS_PORT="6380"', $this->commands->environment);
        self::assertStringContainsString('REDIS_CACHE_PORT="6379"', $this->commands->environment);
    }

    public function testRedisClearNeverDeletesForeignKeys(): void
    {
        $this->manager->handle(['operation' => 'redis.create','domain' => 'example.test']);
        $this->commands->scanKeys = [$this->site->identity.':own','foreign:secret'];
        $result = $this->manager->handle(['operation' => 'redis.clear','domain' => 'example.test','confirmed' => true]);
        self::assertSame('recovery_required', $result['status']);
        foreach ($this->commands->calls() as $call) {
            if (str_contains($call['input'], 'UNLINK')) {
                self::assertStringNotContainsString('foreign:secret', $call['input']);
            }
        }
        self::assertFileExists($this->root.'/var/lib/site-manager/sites.pending');
    }

    public function testSecretBearingErrorsAreNotExposed(): void
    {
        $this->commands->failMutations = true;
        $result = $this->manager->handle(['operation' => 'db.create','domain' => 'example.test']);
        self::assertSame('recovery_required', $result['status']);
        self::assertStringNotContainsString('SECRET_FROM_DRIVER', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testDeploymentRunsGitComposerNpmAsWebAndArtisanAsRuntime(): void
    {
        $setup = $this->manager->handle(['operation' => 'git.setup','domain' => 'example.test','repository' => 'git@example.org:owner/project.git','branch' => 'main']);
        self::assertSame('completed', $setup['status']);
        $result = $this->manager->handle(['operation' => 'deploy','domain' => 'example.test','frontend' => true,'confirmed' => true]);
        self::assertSame('completed', $result['status']);
        $composer = false;
        $artisan = false;
        foreach ($this->commands->calls() as $call) {
            $argv = $call['argv'];
            if ($argv[0] === '/usr/bin/test') {
                continue;
            }
            if (in_array('/usr/bin/git', $argv, true) || in_array('/usr/local/bin/composer', $argv, true) || in_array('/usr/bin/npm', $argv, true)) {
                self::assertSame(['/usr/sbin/runuser','-u','web','--'], array_slice($argv, 0, 4));
            }
            if (in_array('/usr/local/bin/composer', $argv, true)) {
                $composer = true;
                self::assertContains('/usr/bin/php8.4', $argv);
                self::assertContains('install', $argv);
                self::assertStringContainsString('/php-bin/8.4:', $call['environment']['PATH']);
            }
            if (in_array('artisan', $argv, true)) {
                $artisan = true;
                self::assertSame($this->site->identity, $argv[2]);
                self::assertNotContains('cache:clear', $argv);
                self::assertNotContains('optimize:clear', $argv);
            }
        }
        self::assertTrue($composer);
        self::assertTrue($artisan);
    }

    private function prepareNuxt(): SiteParameters
    {
        $site = new SiteParameters('example.test', 'nuxt');
        $unit = SiteTemplates::nuxtUnit($site);
        $file = $this->root.'/etc/systemd/system/'.$unit;
        file_put_contents($file, SiteTemplates::nuxtService($site));
        file_put_contents($this->root.'/etc/site-manager/sites/example.test.yaml', $site->configuration()->toYaml());
        file_put_contents($this->root.'/etc/nginx/sites-available/example.test.conf', SiteTemplates::nginx($site));
        $request = ['domain' => $site->domain];
        self::assertSame('completed', $this->manager->handle($request + ['operation' => 'git.setup','repository' => 'git@host:project.git'])['status']);
        return $site;
    }

    public function testNuxtFrontendUsesRootEnvironmentAndUpdatesExistingServiceOnce(): void
    {
        $site = $this->prepareNuxt();
        $request = ['domain' => $site->domain];
        $dir = '/var/www/example.test/frontend';
        mkdir($this->root.$dir.'/.output/server', 0755, true);
        touch($this->root.$dir.'/package.json');
        touch($this->root.$dir.'/package-lock.json');
        foreach (['deploy','env.check','deploy'] as $operation) {
            self::assertSame('completed', $this->manager->handle($request + ['operation' => $operation])['status']);
        }
        $service = $this->manager->read('/etc/systemd/system/'.SiteTemplates::nuxtUnit($site));
        self::assertStringContainsString('ExecStartPost=/usr/bin/timeout 20 ', $service);
        self::assertStringContainsString('setfacl -m u:www-data:rw-,m::rw- '.SiteTemplates::nuxtSocket($site), $service);
        self::assertStringContainsString('WorkingDirectory='.$dir."\n", $service);
        self::assertStringContainsString('--env-file=../.env .output/server/index.mjs', $service);
        $calls = $this->commands->calls();
        foreach ($calls as $call) {
            if ($call['argv'][0] === '/usr/sbin/runuser' && in_array($call['argv'][4] ?? null, ['/usr/bin/npm','/usr/bin/node'], true)) {
                self::assertSame($dir, $call['cwd']);
            }
        }
        $argv = array_column($calls, 'argv');
        self::assertContains(['/usr/sbin/runuser','-u','web','--','/usr/bin/npm','run','build','--','--dotenv','../.env'], $argv);
        self::assertContains(['/usr/sbin/runuser','-u',$site->identity,'--','/usr/bin/node','--env-file=../.env','--check','.output/server/index.mjs'], $argv);
        self::assertCount(1, array_keys($argv, ['/usr/bin/systemctl','daemon-reload'], true));
    }

    public function testNuxtRejectsLinkedFrontendBeforeStoppingService(): void
    {
        $site = $this->prepareNuxt();
        symlink('public', $this->root.'/var/www/example.test/frontend');
        $result = $this->manager->handle(['domain' => $site->domain,'operation' => 'deploy']);
        self::assertSame('recovery_required', $result['status']);
        self::assertNotContains(['/usr/bin/systemctl','stop',SiteTemplates::nuxtUnit($site)], array_column($this->commands->calls(), 'argv'));
    }

    public function testNuxtDeployBuildsAsWebAndRunsAsSiteUser(): void
    {
        $site = $this->prepareNuxt();
        $unit = SiteTemplates::nuxtUnit($site);
        $file = $this->root.'/etc/systemd/system/'.$unit;
        $request = ['domain' => $site->domain];
        file_put_contents($file, SiteTemplates::nuxtService($site, false, true));
        touch($this->root.'/var/www/example.test/package.json');
        mkdir($this->root.'/var/www/example.test/.output/server', 0755, true);
        foreach ([1,2] as $attempt) {
            self::assertSame('completed', $this->manager->handle($request + ['operation' => 'deploy'])['status']);
            $calls = array_column($this->commands->calls(), 'argv');
            self::assertCount($attempt, array_keys($calls, ['/usr/bin/systemctl','enable','--now',$unit], true));
        }
        self::assertSame(SiteTemplates::nuxtService($site), file_get_contents($file));
        self::assertCount(1, array_keys($calls, ['/usr/bin/systemctl','daemon-reload'], true));
        self::assertContains(['/usr/sbin/runuser','-u','web','--','/usr/bin/npm','ci','--no-audit','--no-fund'], $calls);
        self::assertContains(['/usr/sbin/runuser','-u','web','--','/usr/bin/npm','run','build'], $calls);
        self::assertContains(['/usr/sbin/runuser','-u',$site->identity,'--','/usr/bin/node','--env-file=.env','--check','.output/server/index.mjs'], $calls);
        foreach ($calls as $argv) {
            self::assertNotContains('artisan', $argv);
            self::assertNotContains('/usr/local/bin/composer', $argv);
        }
        file_put_contents($file, 'foreign unit');
        $this->expectExceptionMessage('Foreign or modified Nuxt service');
        $this->manager->handle($request + ['operation' => 'deploy']);
    }

    public function testRepositoryTrackingSecretsIsRejectedBeforeCheckout(): void
    {
        $this->manager->handle(['operation' => 'git.setup','domain' => 'example.test','repository' => 'git@example.org:owner/project.git']);
        $this->commands->tracked = ".env\npublic/index.php";
        self::assertSame('recovery_required', $this->manager->handle(['operation' => 'git.pull','domain' => 'example.test'])['status']);
        foreach ($this->commands->calls() as $call) {
            self::assertNotContains('checkout', $call['argv']);
        }
    }

    public function testQueueAndSchedulerUseRuntimeUidAndSelectedPhp(): void
    {
        foreach (['queue','scheduler'] as $kind) {
            self::assertSame('completed', $this->manager->handle(['operation' => $kind.'.enable','domain' => 'example.test'])['status']);
            $file = $this->root.'/etc/systemd/system/site-manager-'.$this->site->identity.'-'.$kind.'.service';
            $content = (string)file_get_contents($file);
            self::assertStringContainsString('User='.$this->site->identity, $content);
            self::assertStringContainsString('ExecStart=/usr/bin/php8.4 ', $content);
            self::assertStringContainsString('ProtectSystem=strict', $content);
            self::assertStringContainsString('MemoryMax=256M', $content);
            self::assertSame('completed', $this->manager->handle(['operation' => $kind.'.disable','domain' => 'example.test'])['status']);
            self::assertFileDoesNotExist($file);
        }
    }

    public function testTlsIssuancePreservesAcmeAndRemovesCertificateAfterHttpRestore(): void
    {
        self::assertSame('completed', $this->manager->handle(['operation' => 'ssl.issue','domain' => 'example.test','email' => 'admin@example.test'])['status']);
        $content = (string)file_get_contents($this->root.'/etc/nginx/sites-available/example.test.conf');
        self::assertStringContainsString('listen 443 ssl;', $content);
        self::assertStringContainsString('location ^~ /.well-known/acme-challenge/', $content);
        self::assertStringContainsString('https://example.test$request_uri', $content);
        self::assertTrue(ApplicationDeployment::hasTls($this->manager, $this->site));
        self::assertSame('completed', $this->manager->handle(['operation' => 'ssl.remove','domain' => 'example.test','confirmed' => true])['status']);
        self::assertSame(SiteTemplates::nginx($this->site), file_get_contents($this->root.'/etc/nginx/sites-available/example.test.conf'));
    }

    public function testCliConfirmationAndEditorProtocolNeverLeakContent(): void
    {
        $gateway = new class () extends SiteManagementGateway {
            public function request(array $request): array
            {
                return ['status' => 'completed','message' => 'Done','data' => ['content' => 'SUPER_SECRET']];
            }
        };
        $tester = new CommandTester(new ApplicationCommand('db', $gateway));
        self::assertSame(1, $tester->execute(['action' => 'remove','domain' => 'example.test','--json' => true], ['interactive' => false]));
        self::assertSame(0, $tester->execute(['action' => 'remove','domain' => 'example.test','--confirm' => 'example.test','--json' => true], ['interactive' => false]));
        self::assertStringNotContainsString('SUPER_SECRET', $tester->getDisplay());
    }

    public function testProcessAdapterWithholdsStderrAndUsesSafeFailureMessage(): void
    {
        $runner = new SiteCommandRunner();
        self::assertSame('ok', $runner->execute([PHP_BINARY,'-r','fwrite(STDERR,"FIXTURE_SECRET"); echo "ok";']));
        try {
            $runner->execute([PHP_BINARY,'-r','fwrite(STDERR,"FIXTURE_SECRET"); exit(7);']);
            self::fail('Nonzero exit accepted');
        } catch (\RuntimeException $error) {
            self::assertStringNotContainsString('FIXTURE_SECRET', $error->getMessage());
            self::assertStringContainsString('exit 7', $error->getMessage());
        }
    }

    public function testSqlTransferRejectsInvalidInputWithoutEchoingCredentials(): void
    {
        $process = new \Symfony\Component\Process\Process([PHP_BINARY,dirname(__DIR__).'/bin/site-data']);
        $process->setInput('{"action":"invalid","password":"FIXTURE_SECRET"}');
        $process->run();
        self::assertSame(1, $process->getExitCode());
        self::assertStringNotContainsString('FIXTURE_SECRET', $process->getOutput().$process->getErrorOutput());
    }

    public function testRequestAllowlistRejectsShellInputAndWrongActions(): void
    {
        foreach ([['operation' => 'queue.exec'],['operation' => 'git.setup','repository' => 'git@host:repo.git;id'],
            ['operation' => 'deploy','health_path' => '/;id'],['operation' => 'env.check','content' => 'secret']] as $request) {
            try {
                DeploymentRequest::validate($request + ['domain' => 'example.test']);
                self::fail('Unsafe request accepted');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        self::assertSame('`a``b`', ApplicationDeployment::identifier('a`b'));
        self::assertSame("*2\r\n$3\r\nGET\r\n$3\r\na\nb\r\n", ApplicationDeployment::resp(['GET',"a\nb"]));
    }
}

final class ApplicationCommands extends SiteCommandRunner
{
    /** @var list<array{argv:list<string>,input:string,cwd:?string,environment:array<string,string>}> */
    private array $recorded = [];
    public string $environment = '';
    public string $tracked = 'public/index.php';
    public bool $databaseExists = false;
    public bool $failMutations = false;
    /** @var list<string> */
    public array $scanKeys = [];

    /** @return list<array{argv:list<string>,input:string,cwd:?string,environment:array<string,string>}> */
    public function calls(): array
    {
        return $this->recorded;
    }

    public function run(array $argv, array $allowed = [0]): string
    {
        if ($argv[0] === '/usr/bin/getent') {
            return $argv[2].':x:'.posix_geteuid().':'.posix_getegid().':User:/tmp:/usr/sbin/nologin';
        }
        return '';
    }

    public function execute(array $argv, string $input = '', array $environment = [], ?string $cwd = null, int $timeout = 300, array $allowed = [0]): string
    {
        $this->recorded[] = ['argv' => $argv,'input' => $input,'cwd' => $cwd,'environment' => $environment];
        if ($argv[0] === '/usr/bin/mariadb') {
            if (str_contains($input, 'CREATE DATABASE')) {
                if ($this->failMutations) {
                    throw new \RuntimeException('SECRET_FROM_DRIVER');
                }
                $this->databaseExists = true;
                return '';
            }
            return $this->databaseExists ? 'sm_'.substr(hash('sha256', 'example.test'), 0, 24) : '';
        }
        if ($argv[0] === '/usr/bin/redis-cli') {
            if (in_array('--pipe', $argv, true)) {
                return 'errors: 0, replies: 1';
            }
            if (in_array('SCAN', $argv, true)) {
                return json_encode(['0',$this->scanKeys], JSON_THROW_ON_ERROR);
            }
            return 'null';
        }
        if ($argv[0] === '/usr/bin/dig') {
            return in_array('A', $argv, true) ? '203.0.113.10' : '';
        }
        if ($argv[0] === '/usr/sbin/ip') {
            return '[{"addr_info":[{"local":"203.0.113.10"}]}]';
        }
        if ($argv[0] === '/usr/sbin/runuser' && in_array('/usr/bin/cat', $argv, true)) {
            return 'ssh-ed25519 AAAATEST fixture';
        }
        if ($argv[0] === '/usr/sbin/runuser' && in_array('ls-tree', $argv, true)) {
            return $this->tracked;
        }
        if ($argv[0] === '/usr/sbin/runuser' && in_array('-r', $argv, true)) {
            $code = $argv[array_key_last($argv)];
            if (str_contains($code, 'echo file_get_contents')) {
                return $this->environment;
            }
            if (str_contains($code, 'rename($t,$p)')) {
                $this->environment = $input;
            }
        }
        return '';
    }
}
