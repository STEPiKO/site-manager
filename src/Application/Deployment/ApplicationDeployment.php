<?php

declare(strict_types=1);

namespace SiteManager\Application\Deployment;

use SiteManager\Application\Provisioning\{SiteManager,SiteParameters,SiteInfrastructure,SiteTemplates};
use SiteManager\Infrastructure\SiteCommandRunner;

/** Стандартные инструменты приложения под существующим sites.lock. */
final class ApplicationDeployment
{
    private SiteParameters $site;
    private SiteInfrastructure $paths;
    private string $directory;
    /** @var array<string,mixed> */
    private array $state = [];
    private string $backup = '';

    public function __construct(private readonly SiteManager $files, private readonly SiteCommandRunner $commands)
    {
    }

    public static function hasTls(SiteManager $files, SiteParameters $site): bool
    {
        $path = '/var/lib/site-manager/apps/'.$site->domain.'/state.json';
        if (!$files->exists($path)) {
            return false;
        }
        $files->trusted($path);
        $state = json_decode($files->read($path), true, 16, JSON_THROW_ON_ERROR);
        return is_array($state) && ($state['ssl'] ?? false) === true;
    }

    public static function guardLifecycle(SiteManager $files, SiteParameters $site, string $operation): void
    {
        $path = '/var/lib/site-manager/apps/'.$site->domain.'/state.json';
        if (!$files->exists($path)) {
            return;
        }
        $files->trusted($path);
        $state = json_decode($files->read($path), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($state)) {
            throw new \RuntimeException('Application state unavailable');
        }
        if (in_array($operation, ['php','edit'], true) && (($state['queue'] ?? false) || ($state['scheduler'] ?? false))) {
            throw new \RuntimeException('Disable queue and scheduler before changing PHP; enable them afterwards.');
        }
        if ($operation === 'remove' && array_filter(array_intersect_key($state, array_flip(['db','redis','ssl','queue','scheduler']))) !== []) {
            throw new \RuntimeException('Remove database, Redis credentials and SSL; disable queue/scheduler before removing the site.');
        }
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public function handle(SiteParameters $site, array $request): array
    {
        DeploymentRequest::validate($request);
        $this->site = $site;
        $this->paths = new SiteInfrastructure($site);
        $this->directory = '/var/lib/site-manager/apps/'.$site->domain;
        if ($this->files->exists($this->directory.'/state.json')) {
            $this->state = $this->load('state');
        }
        $operation = (string)$request['operation'];
        if (($request['dry_run'] ?? false) === true) {
            return $this->result('Dry run: '.$operation.' for '.$site->domain.'. No mutations or application commands executed.', ['operation' => $operation,'domain' => $site->domain,'php' => $site->phpVersion,'driver' => $site->driver,'dry_run' => true]);
        }
        if ($site->driver === 'nuxt' && !str_ends_with($operation, '.info')) {
            $enabled = $this->files->registered($site->domain)->enabled;
            $this->files->assertManaged($site, $enabled);
            if ($operation === 'deploy' && !$enabled) {
                throw new \RuntimeException('Enable the Nuxt site before deployment');
            }
        }
        $readOnly = str_ends_with($operation, '.info') || str_ends_with($operation, '.status') || str_ends_with($operation, '.logs')
            || in_array($operation, ['dns.check','env.check'], true) || ($operation === 'env.edit' && !isset($request['content']));
        if (!$readOnly) {
            $this->preflight($operation, $request);
            $this->prepare();
            $id = bin2hex(random_bytes(16));
            $this->backup = $this->directory.'/backup-'.$id;
            $this->files->mkdir($this->backup, 0700);
            foreach (['state','secrets'] as $name) {
                if ($this->files->exists($this->directory.'/'.$name.'.json')) {
                    $this->files->write($this->backup.'/'.$name.'.json', $this->files->read($this->directory.'/'.$name.'.json'), 0600);
                }
            }
            $this->files->write($this->backup.'/operation.json', json_encode(['operation' => $operation,'domain' => $site->domain], JSON_THROW_ON_ERROR), 0600);
            $this->files->write('/var/lib/site-manager/sites.pending', $this->backup."\n", 0600);
        }
        try {
            $parts = explode('.', $operation);
            $action = $parts[1] ?? '';
            $result = match ($parts[0]) {
                'db' => $this->database($action, $request), 'redis' => $this->redis($action),
                'git' => $this->git($action, $request), 'deploy' => $this->deploy($request),
                'env' => $this->environment($action, $request), 'dns' => $this->dns($request),
                'ssl' => $this->ssl($action, $request), 'queue','scheduler' => $this->units($parts[0], $action),
                default => throw new \InvalidArgumentException('Unknown application operation'),
            };
            if (!$readOnly) {
                $this->save('state', $this->state);
                $this->files->unlink('/var/lib/site-manager/sites.pending');
            }
            return $result;
        } catch (\Throwable) {
            // Системный stderr, SQL, env и вывод приложения не раскрываются.
            if (!$readOnly) {
                return ['status' => 'recovery_required','message' => 'Application operation failed. '.($this->commands->failure() ?? 'Detailed output withheld.').' Changes may be partial; inspect '.$this->backup.' and reconcile sites.pending before retrying. No database or Git rollback was attempted.'];
            }
            return ['status' => 'blocked','message' => 'Application inspection unavailable; check service availability, credentials and application configuration.'];
        }
    }

    /** @param array<string,mixed> $request */
    private function preflight(string $operation, array $request): void
    {
        $this->files->sourcePath($this->paths->source);
        $this->files->sourcePath($this->paths->publicRoot);
        if ($operation === 'deploy' && $this->site->driver === 'laravel' && !($request['skip_migrations'] ?? false) && !($request['confirmed'] ?? false)) {
            throw new \RuntimeException('Deployment migrations require --confirm=DOMAIN or --skip-migrations; review pending migrations before confirming.');
        }
        $binaries = match (explode('.', $operation)[0]) {
            'db' => ['/usr/bin/mariadb','/usr/bin/mariadb-dump'],
            'redis' => ['/usr/bin/redis-cli'], 'git' => ['/usr/bin/git','/usr/bin/ssh','/usr/bin/ssh-keygen'],
            'ssl' => ['/usr/bin/certbot','/usr/sbin/nginx'],
            'deploy' => ['/usr/bin/git','/usr/bin/curl'], default => [],
        };
        if ($operation === 'deploy' && $this->site->phpVersion !== null) {
            $this->commands->execute(['/usr/bin/test','-f','/usr/local/bin/composer']);
            $binaries[] = '/usr/bin/php'.$this->site->phpVersion;
        }
        if ($operation === 'deploy' && $this->site->driver === 'nuxt') {
            $binaries[] = '/usr/bin/node';
            $binaries[] = '/usr/bin/npm';
        } elseif ($operation === 'deploy' && ($request['frontend'] ?? false)) {
            $binaries[] = '/usr/bin/npm';
        }
        foreach ($binaries as $binary) {
            $this->commands->execute(['/usr/bin/test','-x',$binary]);
        }
        if (in_array($operation, ['git.pull','deploy'], true) && (!is_string($this->state['repository'] ?? null) || !is_string($this->state['branch'] ?? null))) {
            throw new \RuntimeException('Run site git setup with --repository first');
        }
        if ($operation === 'git.setup' && !isset($request['repository']) && !isset($this->state['repository'])) {
            throw new \InvalidArgumentException('Use --repository=git@host:owner/project.git');
        }
        if (in_array($operation, ['db.import','db.remove','redis.clear','redis.remove'], true)
            && (($this->state['queue'] ?? false) || ($this->state['scheduler'] ?? false))) {
            throw new \RuntimeException('Disable queue and scheduler before destructive data operations; stop HTTP producers separately.');
        }
        if (in_array($operation, ['git.pull','deploy'], true)) {
            $this->files->trusted('/etc/ssh/ssh_known_hosts');
        }
        if ($operation === 'db.import' && !isset($request['file'])) {
            throw new \InvalidArgumentException('SQL filename required');
        }
        if ($operation === 'db.import') {
            $this->asUser($this->site->identity, ['/usr/bin/test','-r',(string)$request['file']]);
            $this->asUser($this->site->identity, ['/usr/bin/test','-f',(string)$request['file']]);
        }
        if ($operation === 'db.create') {
            $name = $this->site->identity;
            if (($this->state['db'] ?? false) || trim($this->sql("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '$name'; SELECT User FROM mysql.user WHERE User = '$name';")) !== '') {
                throw new \RuntimeException('Database or account already exists; refusing overwrite');
            }
        }
        foreach (['db','redis'] as $group) {
            if (str_starts_with($operation, $group.'.') && $operation !== $group.'.create' && !($this->state[$group] ?? false)) {
                throw new \RuntimeException('Create managed '.$group.' resources first');
            }
        }
        if ($operation === 'redis.create') {
            if (($this->state['redis'] ?? false) === true) {
                throw new \RuntimeException('Redis credentials already managed');
            }
            foreach ([6379,6380] as $port) {
                if (trim($this->redisCommand($port, ['ACL','GETUSER',$this->site->identity])) !== 'null') {
                    throw new \RuntimeException('Redis user already exists; refusing overwrite');
                }
            }
        }
        if (in_array($operation, ['ssl.renew','ssl.remove'], true) && !($this->state['ssl'] ?? false)) {
            throw new \RuntimeException('No managed certificate');
        }
        if ($operation === 'ssl.issue') {
            if (($this->state['ssl'] ?? false) || $this->files->exists('/etc/letsencrypt/live/'.$this->site->domain)) {
                throw new \RuntimeException('Certificate already exists; use renew');
            }
            if (!isset($request['email']) || !$this->files->registered($this->site->domain)->enabled) {
                throw new \RuntimeException('Use --email and enable the HTTP site before SSL issuance');
            }
            if ($this->dns($request)['status'] !== 'completed') {
                throw new \RuntimeException('DNS mismatch; configure DNS and supply --address behind NAT');
            }
        }
        if (str_starts_with($operation, 'queue.') || str_starts_with($operation, 'scheduler.')) {
            if ($this->site->driver !== 'laravel') {
                throw new \RuntimeException('Queue and scheduler require Laravel');
            }
        }
    }

    private function prepare(): void
    {
        if ($this->site->phpVersion !== null) {
            foreach (['/var/lib/site-manager/php-bin','/var/lib/site-manager/php-bin/'.$this->site->phpVersion] as $path) {
                if (!$this->files->exists($path)) {
                    $this->files->mkdir($path, 0755);
                }
                $this->files->trusted($path, true);
            }
            $link = '/var/lib/site-manager/php-bin/'.$this->site->phpVersion.'/php';
            $target = '/usr/bin/php'.$this->site->phpVersion;
            if ($this->files->exists($link)) {
                if (!is_link($this->files->path($link)) || readlink($this->files->path($link)) !== $target) {
                    throw new \RuntimeException('Foreign PHP executable alias');
                }
            } elseif (!symlink($target, $this->files->path($link))) {
                throw new \RuntimeException('Cannot create PHP executable alias');
            }
        }
        foreach (['/var/lib/site-manager/apps',$this->directory] as $path) {
            if (!$this->files->exists($path)) {
                $this->files->mkdir($path, 0700);
            }
            $this->files->trusted($path, true);
        }
    }

    /** @return array<string,mixed> */
    private function load(string $name): array
    {
        $path = $this->directory.'/'.$name.'.json';
        $this->files->trusted($path);
        $data = json_decode($this->files->read($path), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid protected application data');
        }
        return $data;
    }

    /** @param array<array-key,mixed> $data */
    private function save(string $name, array $data): void
    {
        $this->files->write($this->directory.'/'.$name.'.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), 0600);
    }

    /** @return array<string,mixed> */
    private function secrets(): array
    {
        return $this->files->exists($this->directory.'/secrets.json') ? $this->load('secrets') : [];
    }

    /**
     * @param array<array-key,mixed> $data
     * @return array<string,mixed>
     */
    private function result(string $message, array $data = []): array
    {
        return ['status' => 'completed','message' => $message,'data' => $data];
    }

    /**
     * @param list<string> $argv
     * @param array<string,string> $environment
     */
    private function asUser(string $user, array $argv, string $input = '', array $environment = [], int $timeout = 300, bool $frontend = false): string
    {
        $cwd = $this->paths->source.($frontend ? '/frontend' : '');
        $this->files->sourcePath($cwd);
        return $this->commands->execute(
            ['/usr/sbin/runuser','-u',$user,'--', ...$argv],
            $input,
            array_replace(['HOME' => $user === 'web' ? '/var/www/web' : $this->paths->runtime,'PATH' => ($this->site->phpVersion === null ? '' : '/var/lib/site-manager/php-bin/'.$this->site->phpVersion.':').'/usr/local/bin:/usr/bin:/bin'], $environment),
            $cwd,
            $timeout
        );
    }

    /** @param list<string> $arguments */
    private function artisan(array $arguments): string
    {
        if ($this->site->driver !== 'laravel' || $this->site->phpVersion === null) {
            throw new \RuntimeException('Laravel is required');
        }
        return $this->asUser($this->site->identity, ['/usr/bin/php'.$this->site->phpVersion,'artisan', ...$arguments,'--no-interaction'], timeout: 900);
    }

    public static function identifier(string $value): string
    {
        return '`'.str_replace('`', '``', $value).'`';
    }

    private function sql(string $query): string
    {
        return $this->commands->execute(['/usr/bin/mariadb','--protocol=socket','--user=root','--batch','--skip-column-names'], $query."\n");
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function database(string $action, array $request): array
    {
        $name = $this->site->identity;
        $identifier = self::identifier($name);
        $account = "'".$name."'@'127.0.0.1'";
        $secrets = $this->secrets();
        if ($action === 'info') {
            $present = trim($this->sql("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '".$name."';")) === $name;
            return $this->result('Database inspection completed.', ['managed' => ($this->state['db'] ?? false) === true,'present' => $present,'host' => '127.0.0.1','database' => $name,'user' => $name]);
        }
        if ($action === 'create') {
            if (($this->state['db'] ?? false) || trim($this->sql("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '$name'; SELECT User FROM mysql.user WHERE User = '$name';")) !== '') {
                throw new \RuntimeException('Database or account already exists');
            }
            $secrets['db'] = bin2hex(random_bytes(24));
            $this->save('secrets', $secrets);
            $this->sql("CREATE DATABASE $identifier CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER $account IDENTIFIED BY '".$secrets['db']."'; GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, CREATE TEMPORARY TABLES, LOCK TABLES, CREATE VIEW, SHOW VIEW, TRIGGER ON $identifier.* TO $account;");
            $this->state['db'] = true;
            $this->save('state', $this->state);
            $this->syncEnvironment();
        } else {
            if (!($this->state['db'] ?? false) || !is_string($secrets['db'] ?? null)) {
                throw new \RuntimeException('No managed database');
            }
            if ($action === 'password') {
                $password = bin2hex(random_bytes(24));
                // Новый пароль сохраняется до ALTER, старый остаётся в root-only backup.
                $secrets['db'] = $password;
                $this->save('secrets', $secrets);
                $this->sql("ALTER USER $account IDENTIFIED BY '$password';");
                $this->syncEnvironment();
                $this->refreshConfiguration();
            } elseif ($action === 'remove') {
                $this->sql("DROP DATABASE $identifier; DROP USER $account;");
                unset($secrets['db']);
                $this->state['db'] = false;
                $this->save('secrets', $secrets);
                $this->patchEnvironment(['DB_PASSWORD' => '', 'DB_DATABASE' => '', 'DB_USERNAME' => '']);
                $this->refreshConfiguration();
            } elseif (in_array($action, ['import','export'], true)) {
                $file = $action === 'import' ? ($request['file'] ?? '') : $this->paths->runtime.'/database-export-'.bin2hex(random_bytes(8)).'.sql';
                if (!is_string($file) || $file === '') {
                    throw new \InvalidArgumentException('SQL filename required');
                }
                $this->asUser($this->site->identity, ['/usr/bin/php8.4',dirname(__DIR__, 3).'/bin/site-data'], json_encode(['action' => $action,'database' => $name,'password' => $secrets['db'],'file' => $file], JSON_THROW_ON_ERROR), timeout: 1900);
                return $this->result('Database '.$action.' completed.', ['file' => $file,'owner' => $this->site->identity]);
            }
        }
        return $this->result('Database '.$action.' completed; secrets are not displayed.');
    }

    /** @return array<string,string> */
    private function redisAuth(int $port): array
    {
        $path = '/etc/site-manager/redis-admin.json';
        if (!$this->files->exists($path)) {
            return [];
        }
        $this->files->trusted($path);
        $info = lstat($this->files->path($path));
        if ($info === false || ($info['mode'] & 0077) !== 0) {
            throw new \RuntimeException('Redis administrator file must have mode 0600');
        }
        $value = json_decode($this->files->read($path), true, 16, JSON_THROW_ON_ERROR);
        $account = $value[(string)$port] ?? null;
        if (!is_array($account) || !is_string($account['password'] ?? null) || !is_string($account['username'] ?? null)) {
            throw new \RuntimeException('Redis administrator credentials unavailable');
        }
        return ['REDISCLI_AUTH' => $account['password'],'SM_REDIS_USER' => $account['username']];
    }

    /** @param list<string> $arguments */
    private function redisCommand(int $port, array $arguments, bool $write = false): string
    {
        $environment = $this->redisAuth($port);
        $user = $environment['SM_REDIS_USER'] ?? 'default';
        unset($environment['SM_REDIS_USER']);
        $argv = ['/usr/bin/redis-cli','-h','127.0.0.1','-p',(string)$port,'--user',$user];
        if (!$write) {
            $output = $this->commands->execute([...$argv,'--json', ...$arguments], environment: $environment);
            // redis-cli может вернуть exit 0 при Redis error; JSON должен быть данными.
            json_decode($output, true, 64, JSON_THROW_ON_ERROR);
            return $output;
        }
        $response = $this->commands->execute([...$argv,'--pipe'], self::resp($arguments), $environment);
        if (!preg_match('/errors: 0, replies: 1\b/', $response)) {
            throw new \RuntimeException('Redis operation failed');
        }
        return $response;
    }

    /** @param list<string> $arguments */
    public static function resp(array $arguments): string
    {
        $value = '*'.count($arguments)."\r\n";
        foreach ($arguments as $argument) {
            $value .= '$'.strlen($argument)."\r\n".$argument."\r\n";
        }
        return $value;
    }

    /** @return list<string> */
    public static function redisRules(string $identity, string $password): array
    {
        return ['ACL','SETUSER',$identity,'reset','resetkeys','resetchannels','on','#'.hash('sha256', $password),'~'.$identity.':*','&'.$identity.':*',
            '+@read','+@write','+@connection','+@transaction','+@scripting','+@pubsub','-@admin','-@dangerous',
            '-flushdb','-flushall','-keys','-scan','-randomkey','-dbsize','-migrate','-move','-swapdb','-pubsub','-client','+client|setname','+client|getname','+client|id','+client|setinfo'];
    }

    /** @return array<string,mixed> */
    private function redis(string $action): array
    {
        $name = $this->site->identity;
        $secrets = $this->secrets();
        if ($action === 'info') {
            $instances = [];
            foreach ([6379,6380] as $port) {
                $user = json_decode($this->redisCommand($port, ['ACL','GETUSER',$name]), true, 64, JSON_THROW_ON_ERROR);
                $instances[(string)$port] = ['present' => is_array($user),'username' => $name,'prefix' => $name.':'];
            }
            return $this->result('Redis inspection completed.', $instances);
        }
        if ($action === 'create') {
            foreach ([6379,6380] as $port) {
                if (trim($this->redisCommand($port, ['ACL','GETUSER',$name])) !== 'null') {
                    throw new \RuntimeException('Redis user already exists');
                }
            }
        } elseif (!($this->state['redis'] ?? false)) {
            throw new \RuntimeException('No managed Redis credentials');
        }
        if (in_array($action, ['create','password'], true)) {
            $secrets['redis_cache'] = bin2hex(random_bytes(24));
            $secrets['redis_persistent'] = bin2hex(random_bytes(24));
            $this->save('secrets', $secrets);
            foreach ([6379 => 'redis_cache',6380 => 'redis_persistent'] as $port => $key) {
                $this->redisCommand($port, self::redisRules($name, $secrets[$key]), true);
                $this->redisCommand($port, ['ACL','SAVE'], true);
                if ($action === 'password') {
                    $this->redisCommand($port, ['CLIENT','KILL','USER',$name,'SKIPME','yes'], true);
                }
            }
            $this->state['redis'] = true;
            $this->save('state', $this->state);
            $this->syncEnvironment();
            if ($action === 'password') {
                $this->refreshConfiguration();
            }
        } elseif ($action === 'clear') {
            foreach ([6379,6380] as $port) {
                $cursor = '0';
                $iterations = 0;
                do {
                    $scan = json_decode($this->redisCommand($port, ['SCAN',$cursor,'MATCH',$name.':*','COUNT','500']), true, 64, JSON_THROW_ON_ERROR);
                    if (!is_array($scan) || count($scan) !== 2 || !is_array($scan[1]) || ++$iterations > 10000) {
                        throw new \RuntimeException('Invalid or excessive Redis scan');
                    }
                    $cursor = (string)$scan[0];
                    foreach ($scan[1] as $key) {
                        if (!is_string($key) || !str_starts_with($key, $name.':')) {
                            throw new \RuntimeException('Foreign Redis key');
                        }
                        $this->redisCommand($port, ['UNLINK',$key], true);
                    }
                } while ($cursor !== '0');
            }
        } elseif ($action === 'remove') {
            foreach ([6379,6380] as $port) {
                $this->redisCommand($port, ['ACL','DELUSER',$name], true);
                $this->redisCommand($port, ['ACL','SAVE'], true);
            }
            unset($secrets['redis_cache'], $secrets['redis_persistent']);
            $this->state['redis'] = false;
            $this->save('secrets', $secrets);
            $this->patchEnvironment(['REDIS_USERNAME' => '', 'REDIS_PASSWORD' => '', 'REDIS_CACHE_USERNAME' => '', 'REDIS_CACHE_PASSWORD' => '']);
            $this->refreshConfiguration();
        }
        return $this->result('Redis '.$action.' completed.'.($action === 'clear' ? ' Concurrent producers must be stopped for a complete clear.' : ($action === 'remove' ? ' Keys retained; clear them before removing credentials if required.' : '')));
    }

    private function readEnvironment(): string
    {
        return $this->asUser('web', ['/usr/bin/php8.4','-r', '$p=".env"; if (is_link($p)) exit(2); if (!file_exists($p)) exit(0); $s=lstat($p); if (!$s || ($s["mode"] & 0170000)!==0100000 || $s["nlink"]!==1 || filesize($p)>65536) exit(2); echo file_get_contents($p);']);
    }

    private function writeEnvironment(string $content): void
    {
        if (strlen($content) > 65536 || str_contains($content, "\0")) {
            throw new \RuntimeException('Environment file too large');
        }
        if ($this->backup !== '' && !$this->files->exists($this->backup.'/environment')) {
            $this->files->write($this->backup.'/environment', $this->readEnvironment(), 0600);
        }
        $this->asUser('web', ['/usr/bin/php8.4','-r', '$p=".env"; if (is_link($p) || (file_exists($p) && (!is_file($p) || lstat($p)["nlink"]!==1))) exit(2); $t=tempnam(is_dir(".git") && !is_link(".git") ? ".git" : ".",".env.sm-"); if ($t===false) exit(2); chmod($t,0600); if(file_put_contents($t,stream_get_contents(STDIN))===false || !rename($t,$p)) exit(2);'], $content);
        $this->asUser('web', ['/usr/bin/setfacl','-m','u:'.$this->site->identity.':r--,u:www-data:---,g::---,o::---','.env']);
        // Локальное исключение не изменяет tracked .gitignore и не коммитится.
        $this->asUser('web', ['/usr/bin/php8.4','-r', 'if(is_dir(".git") && !is_link(".git")) { $p=".git/info/exclude"; if(is_link($p)) exit(2); $s=file_exists($p)?file_get_contents($p):""; foreach(["/.env","/.env.*","!/.env.example"] as $v) if(!in_array($v,explode("\n",$s),true)) $s.="\n".$v; if(file_put_contents($p,$s)===false) exit(2); }']);
    }

    /** @param array<string,string> $values */
    private function patchEnvironment(array $values): void
    {
        $content = $this->readEnvironment();
        foreach ($values as $key => $value) {
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/D', $key) || preg_match('/[\r\n\x00]/', $value)) {
                throw new \RuntimeException('Invalid environment value');
            }
            $content = preg_replace('/^(?:export\s+)?'.preg_quote($key, '/').'\s*=.*(?:\r?\n|$)/m', '', $content) ?? $content;
            $content = rtrim($content, "\r\n")."\n".$key.'="'.str_replace(['\\','"','$'], ['\\\\','\\"','\\$'], $value)."\"\n";
        }
        $this->writeEnvironment($content);
    }

    private function syncEnvironment(): void
    {
        $secrets = $this->secrets();
        $values = [];
        if (($this->state['db'] ?? false) && is_string($secrets['db'] ?? null)) {
            $values += ['DB_CONNECTION' => 'mysql','DB_HOST' => '127.0.0.1','DB_PORT' => '3306',
                'DB_DATABASE' => $this->site->identity,'DB_USERNAME' => $this->site->identity,'DB_PASSWORD' => $secrets['db']];
        }
        if (($this->state['redis'] ?? false) && is_string($secrets['redis_cache'] ?? null) && is_string($secrets['redis_persistent'] ?? null)) {
            $values += ['REDIS_HOST' => '127.0.0.1','REDIS_PORT' => '6380','REDIS_USERNAME' => $this->site->identity,'REDIS_PASSWORD' => $secrets['redis_persistent'],
                'REDIS_DB' => '0','REDIS_CACHE_DB' => '0','REDIS_PREFIX' => $this->site->identity.':',
                'REDIS_CACHE_HOST' => '127.0.0.1','REDIS_CACHE_PORT' => '6379','REDIS_CACHE_USERNAME' => $this->site->identity,'REDIS_CACHE_PASSWORD' => $secrets['redis_cache'],
                'CACHE_STORE' => 'redis','CACHE_DRIVER' => 'redis','CACHE_PREFIX' => $this->site->identity.':cache:',
                'QUEUE_CONNECTION' => 'redis','SESSION_DRIVER' => 'redis','SESSION_CONNECTION' => 'default'];
        }
        $this->patchEnvironment($values);
    }

    private function refreshConfiguration(): void
    {
        if ($this->site->driver === 'nuxt') {
            $this->commands->execute(['/usr/bin/systemctl','try-restart',SiteTemplates::nuxtUnit($this->site)]);
        }
        if ($this->site->driver === 'laravel' && $this->files->exists($this->paths->source.'/vendor/autoload.php')) {
            $this->artisan(['config:cache']);
            $this->commands->execute(['/usr/bin/systemctl','reload','php'.$this->site->phpVersion.'-fpm']);
            if (($this->state['queue'] ?? false) === true) {
                $this->commands->execute(['/usr/bin/systemctl','restart',$this->unitName('queue')]);
            }
        }
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function environment(string $action, array $request): array
    {
        if ($action === 'edit') {
            if (!isset($request['content'])) {
                // Только Console editor protocol; общий renderer этого поля не выводит.
                return $this->result('Environment loaded for explicit editing.', ['content' => $this->readEnvironment()]);
            }
            $this->writeEnvironment((string)$request['content']);
            $this->refreshConfiguration();
            return $this->result('Environment saved; contents withheld.');
        }
        $this->readEnvironment();
        if ($this->site->driver === 'nuxt') {
            $this->checkNuxt($this->files->nuxtFrontend($this->site));
            $this->commands->execute(['/usr/bin/systemctl','is-active','--quiet',SiteTemplates::nuxtUnit($this->site)]);
        }
        if ($this->site->driver === 'laravel') {
            $secrets = $this->secrets();
            $expected = ['database' => ($this->state['db'] ?? false) ? $this->site->identity : null,
                'prefix' => ($this->state['redis'] ?? false) ? $this->site->identity.':' : null,
                'username' => $this->site->identity,
                'passwords' => ['default' => hash('sha256', (string)($secrets['redis_persistent'] ?? '')),
                    'cache' => hash('sha256', (string)($secrets['redis_cache'] ?? ''))]];
            $code = <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$expected = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
if (!config('app.key') || config('app.debug')) exit(2);
if ($expected['database'] !== null) {
    $db = config('database.connections.'.config('database.default'));
    if (($db['host'] ?? '') !== '127.0.0.1' || ($db['database'] ?? '') !== $expected['database'] || ($db['username'] ?? '') !== $expected['database']) exit(2);
    $app->make('db')->connection()->getPdo();
}
if ($expected['prefix'] !== null) {
    foreach (['default' => 6380, 'cache' => 6379] as $connection => $port) {
        $r = config('database.redis.'.$connection);
        if (($r['host'] ?? '') !== '127.0.0.1' || (int)($r['port'] ?? 0) !== $port || (int)($r['database'] ?? -1) !== 0 || !empty($r['url'])) exit(2);
        $prefix = config('database.redis.options.prefix', '');
        if ($prefix !== $expected['prefix'] || ($r['prefix'] ?? $prefix) !== $prefix || ($r['options']['prefix'] ?? $prefix) !== $prefix) exit(2);
        if (($r['username'] ?? '') !== $expected['username'] || !hash_equals($expected['passwords'][$connection], hash('sha256', (string)($r['password'] ?? '')))) exit(2);
        $redis = $app->make('redis')->connection($connection);
        $key = 'site-manager-probe-'.bin2hex(random_bytes(6));
        $redis->setex($key, 30, 'ok');
        if ($redis->get($key) !== 'ok') exit(2);
        $redis->del($key);
    }
}
echo 'Application environment checks passed';
CODE;
            $this->asUser($this->site->identity, ['/usr/bin/php'.$this->site->phpVersion,'-r',$code], json_encode($expected, JSON_THROW_ON_ERROR));
        }
        return $this->result('Environment check completed; no secret values displayed.');
    }

    private function keyDirectory(): string
    {
        return '/var/www/web/.ssh/site-manager-'.$this->site->identity;
    }

    /** @param list<string> $arguments */
    private function gitCommand(array $arguments): string
    {
        $key = $this->keyDirectory().'/id_ed25519';
        return $this->asUser('web', ['/usr/bin/git', ...$arguments], environment: [
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_SSH_COMMAND' => '/usr/bin/ssh -F /dev/null -i '.$key.' -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=/dev/null -o GlobalKnownHostsFile=/etc/ssh/ssh_known_hosts',
        ], timeout: 900);
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function git(string $action, array $request): array
    {
        if ($action === 'info') {
            return $this->result('Git configuration.', ['repository' => $this->state['repository'] ?? null,'branch' => $this->state['branch'] ?? null,'key' => $this->keyDirectory().'/id_ed25519.pub']);
        }
        if ($action === 'setup') {
            $repository = $request['repository'] ?? $this->state['repository'] ?? null;
            $branch = $request['branch'] ?? $this->state['branch'] ?? 'main';
            if (!is_string($repository)) {
                throw new \InvalidArgumentException('Repository is required');
            }
            DeploymentRequest::validate(['operation' => 'git.setup','domain' => $this->site->domain,'repository' => $repository,'branch' => $branch]);
            if (isset($this->state['repository']) && $this->state['repository'] !== $repository) {
                throw new \RuntimeException('Repository already configured; refusing replacement');
            }
            $directory = $this->keyDirectory();
            $this->asUser('web', ['/usr/bin/mkdir','-p','--',$directory]);
            $this->asUser('web', ['/usr/bin/chmod','0700',$directory]);
            if (!$this->files->exists($directory.'/id_ed25519')) {
                $this->asUser('web', ['/usr/bin/ssh-keygen','-q','-t','ed25519','-N','','-C','site-manager-'.$this->site->domain,'-f',$directory.'/id_ed25519']);
            }
            $public = trim($this->asUser('web', ['/usr/bin/cat',$directory.'/id_ed25519.pub']));
            if (!preg_match('/^ssh-ed25519 [A-Za-z0-9+\/=]+(?: .*)?$/D', $public)) {
                throw new \RuntimeException('Invalid public deploy key');
            }
            $this->state['repository'] = $repository;
            $this->state['branch'] = $branch;
            return $this->result('Register this public key as READ-ONLY at the Git provider. Pin the verified host key in /etc/ssh/ssh_known_hosts, then run site git pull.', ['public_key' => $public,'repository' => $repository,'branch' => $branch]);
        }
        if (!is_string($this->state['repository'] ?? null) || !is_string($this->state['branch'] ?? null)) {
            throw new \RuntimeException('Run git setup first');
        }
        $branch = $this->state['branch'];
        if (!$this->files->exists($this->paths->source.'/.git')) {
            $this->gitCommand(['init']);
            $this->gitCommand(['remote','add','origin',$this->state['repository']]);
        } else {
            if (!is_dir($this->files->path($this->paths->source.'/.git')) || is_link($this->files->path($this->paths->source.'/.git')) || trim($this->gitCommand(['remote','get-url','origin'])) !== $this->state['repository']) {
                throw new \RuntimeException('Foreign Git working copy');
            }
        }
        $this->gitCommand(['fetch','--prune','origin',$branch]);
        $tracked = $this->gitCommand(['ls-tree','-r','--name-only','FETCH_HEAD']);
        foreach (explode("\n", trim($tracked)) as $file) {
            if ($this->site->driver === 'nuxt' && str_starts_with($file, 'frontend/')) {
                $file = substr($file, 9);
            }
            if ($file === '.env' || (str_starts_with($file, '.env.') && $file !== '.env.example')) {
                throw new \RuntimeException('Repository tracks an environment secret file');
            }
        }
        $head = $this->commands->execute(['/usr/sbin/runuser','-u','web','--','/usr/bin/git','rev-parse','--verify','HEAD'], cwd: $this->paths->source, allowed: [0,128]);
        if (trim($head) === '') {
            $this->gitCommand(['checkout','-b',$branch,'--track','origin/'.$branch]);
        } else {
            if (trim($this->gitCommand(['branch','--show-current'])) !== $branch || trim($this->gitCommand(['status','--porcelain','--untracked-files=no'])) !== '') {
                throw new \RuntimeException('Wrong branch or modified tracked files');
            }
            $this->gitCommand(['pull','--ff-only','origin',$branch]);
        }
        $this->permissions();
        $this->writeEnvironment($this->readEnvironment());
        return $this->result('Git working copy updated with fast-forward policy.', ['commit' => trim($this->gitCommand(['rev-parse','HEAD']))]);
    }

    private function checkNuxt(bool $frontend): void
    {
        $this->files->sourcePath($this->paths->source.($frontend ? '/frontend' : '').'/.output/server');
        $entry = '.output/server/index.mjs';
        $user = $this->site->identity;
        $this->asUser($user, ['/usr/bin/test','!','-L',$entry], frontend: $frontend);
        $this->asUser($user, ['/usr/bin/test','-f',$entry], frontend: $frontend);
        $this->asUser($user, ['/usr/bin/node',$frontend ? '--env-file=../.env' : '--env-file=.env','--check',$entry], frontend: $frontend);
    }

    private function permissions(): void
    {
        $user = $this->site->identity;
        // Все рекурсивные операции выполняет web; symlinks не обходятся.
        $prune = $this->site->driver === 'nuxt' ? ['.git','node_modules','.nuxt','frontend/node_modules','frontend/.nuxt'] : ['.git','storage','bootstrap/cache'];
        $expression = [];
        foreach ($prune as $index => $path) {
            if ($index > 0) {
                $expression[] = '-o';
            }
            $expression = [...$expression,'-path','./'.$path];
        }
        $base = ['/usr/bin/find','-P','.','(', ...$expression,')','-prune','-o'];
        $this->asUser('web', [...$base,'!','-type','l','-exec','/usr/bin/setfacl','-m','u:'.$user.':r-X,u:www-data:---,g::---,o::---','{}','+']);
        $this->asUser('web', [...$base,'-type','d','-exec','/usr/bin/setfacl','-m','d:u::rwx,d:u:'.$user.':r-x,d:u:www-data:---,d:g::---,d:m::r-x,d:o::---','{}','+']);
        $current = $this->paths->source;
        $this->asUser('web', ['/usr/bin/setfacl','-m','u:www-data:--x',$current]);
        foreach (explode('/', $this->site->documentRoot) as $part) {
            $current .= '/'.$part;
            $this->files->sourcePath($current);
            $this->asUser('web', ['/usr/bin/setfacl','-m','u:www-data:--x',$current]);
        }
        $this->asUser('web', ['/usr/bin/setfacl','-R','-P','-m','u:www-data:r-X',$this->paths->publicRoot]);
        $this->asUser('web', ['/usr/bin/find','-P',$this->paths->publicRoot,'-type','d','-exec','/usr/bin/setfacl','-m','d:u:www-data:r-x','{}','+']);
        if ($this->site->driver === 'laravel') {
            foreach (['storage','bootstrap/cache'] as $relative) {
                $path = $this->paths->source.'/'.$relative;
                $this->files->sourcePath($path);
                $this->asUser('web', ['/usr/bin/setfacl','-m','u:'.$user.':rwx,u:web:rwx,d:u::rwx,d:u:web:rwx,d:u:'.$user.':rwx,d:g::---,d:m::rwx,d:o::---',$path]);
                foreach (['web',$user] as $owner) {
                    $this->asUser($owner, ['/usr/bin/find','-P',$path,'-user',$owner,'!','-type','l','-exec','/usr/bin/setfacl','-m','u:web:rwX,u:'.$user.':rwX,u:www-data:---,g::---,o::---','{}','+']);
                    $this->asUser($owner, ['/usr/bin/find','-P',$path,'-user',$owner,'-type','d','-exec','/usr/bin/setfacl','-m','d:u::rwx,d:u:web:rwx,d:u:'.$user.':rwx,d:u:www-data:---,d:g::---,d:m::rwx,d:o::---','{}','+']);
                }
            }
            $this->asUser('web', ['/usr/bin/mkdir','-p','storage/framework/cache/data','storage/framework/sessions','storage/framework/views','storage/logs']);
        }
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function deploy(array $request): array
    {
        foreach (['queue','scheduler'] as $kind) {
            if (($this->state[$kind] ?? false) === true) {
                if ($kind === 'scheduler') {
                    $this->commands->execute(['/usr/bin/systemctl','stop',str_replace('.service', '.timer', $this->unitName($kind))]);
                }
                $this->commands->execute(['/usr/bin/systemctl','stop',$this->unitName($kind)]);
            }
        }
        $nuxt = $this->site->driver === 'nuxt';
        $this->git('pull', []);
        if (!$nuxt && $this->readEnvironment() === '') {
            $example = $this->asUser('web', ['/usr/bin/php8.4','-r','if (is_file(".env.example") && !is_link(".env.example")) { if(filesize(".env.example")>65536) exit(2); echo file_get_contents(".env.example"); }']);
            $this->writeEnvironment($example);
        }
        $this->syncEnvironment();
        if ($this->site->phpVersion !== null) {
            $this->asUser('web', ['/usr/bin/test','-f','composer.lock']);
            $this->asUser('web', ['/usr/bin/php'.$this->site->phpVersion,'/usr/local/bin/composer','install','--no-dev','--prefer-dist','--no-interaction','--optimize-autoloader'], timeout: 1200);
        }
        $frontend = $nuxt && !$this->files->exists($this->paths->source.'/package.json');
        if ($nuxt || ($request['frontend'] ?? false) === true) {
            if ($nuxt) {
                foreach (['package.json','package-lock.json'] as $manifest) {
                    $this->asUser('web', ['/usr/bin/test','!','-L',$manifest], frontend: $frontend);
                    $this->asUser('web', ['/usr/bin/test','-f',$manifest], frontend: $frontend);
                }
                $this->commands->execute(['/usr/bin/systemctl','stop',SiteTemplates::nuxtUnit($this->site)]);
            } else {
                $this->asUser('web', ['/usr/bin/test','-f','package-lock.json']);
            }
            $this->asUser('web', ['/usr/bin/npm','ci','--no-audit','--no-fund'], timeout: 1200, frontend: $frontend);
            $build = $frontend ? ['--','--dotenv','../.env'] : [];
            $this->asUser('web', ['/usr/bin/npm','run','build', ...$build], environment: $nuxt ? ['NITRO_PRESET' => 'node-server'] : [], timeout: 1200, frontend: $frontend);
        }
        $this->permissions();
        if ($nuxt) {
            $this->checkNuxt($frontend);
            $this->files->nuxtFrontend($this->site);
            $path = '/etc/systemd/system/'.SiteTemplates::nuxtUnit($this->site);
            $previous = $this->files->read($path);
            $service = SiteTemplates::nuxtService($this->site, $frontend);
            if ($previous !== $service) {
                $this->files->write($this->backup.'/nuxt.service', $previous, 0600);
                $this->files->write($path, $service);
                try {
                    $this->commands->execute(['/usr/bin/systemd-analyze','verify',$path]);
                    $this->commands->execute(['/usr/bin/systemctl','daemon-reload']);
                } catch (\Throwable $error) {
                    $this->files->write($path, $previous);
                    $this->commands->execute(['/usr/bin/systemctl','daemon-reload']);
                    throw $error;
                }
            }
            $this->commands->execute(['/usr/bin/systemctl','enable','--now',SiteTemplates::nuxtUnit($this->site)]);
        }
        if ($this->site->driver === 'laravel') {
            $env = $this->readEnvironment();
            $values = ['APP_ENV' => 'production','APP_DEBUG' => 'false','APP_URL' => (($this->state['ssl'] ?? false) ? 'https://' : 'http://').$this->site->domain];
            if (!preg_match('/^(?:export\s+)?APP_KEY\s*=([^\r\n]*)/m', $env, $key) || trim($key[1], " \t\"'") === '') {
                $values['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
            }
            $this->patchEnvironment($values);
            $this->artisan(['config:cache']);
            $this->environment('check', []);
            if (!($request['skip_migrations'] ?? false)) {
                $this->artisan(['migrate','--force']);
            }
            $this->artisan(['route:cache']);
            $this->artisan(['view:cache']);
        }
        if (($this->state['queue'] ?? false) === true) {
            $this->commands->execute(['/usr/bin/systemctl','restart',$this->unitName('queue')]);
        }
        if (($this->state['scheduler'] ?? false) === true) {
            $this->commands->execute(['/usr/bin/systemctl','start',str_replace('.service', '.timer', $this->unitName('scheduler'))]);
        }
        if ($this->site->phpVersion !== null) {
            $this->commands->execute(['/usr/bin/systemctl','reload','php'.$this->site->phpVersion.'-fpm']);
        }
        $tls = ($this->state['ssl'] ?? false) === true;
        $port = $tls ? '443' : '80';
        $url = ($tls ? 'https://' : 'http://').$this->site->domain.($request['health_path'] ?? '/');
        $retry = $nuxt ? ['--retry','8','--retry-delay','1','--retry-max-time','20','--retry-connrefused'] : [];
        $this->commands->execute(['/usr/bin/curl', ...$retry,'--noproxy','*','--fail','--silent','--show-error','--max-time','20','--resolve',$this->site->domain.':'.$port.':127.0.0.1','--output','/dev/null',$url]);
        if ($nuxt) {
            $this->commands->execute(['/usr/bin/systemctl','is-active','--quiet',SiteTemplates::nuxtUnit($this->site)]);
            $this->commands->execute(['/usr/sbin/runuser','-u','www-data','--','/usr/bin/test','-S',SiteTemplates::nuxtSocket($this->site)]);
            return $this->result('Nuxt build, service startup and HTTP healthcheck completed.', ['unit' => SiteTemplates::nuxtUnit($this->site)]);
        }
        return $this->result('Deployment and HTTP healthcheck completed. Flat working copy; migrations are not automatically reversible.');
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function dns(array $request): array
    {
        $addresses = [];
        foreach (['A','AAAA'] as $type) {
            $output = $this->commands->execute(['/usr/bin/dig','+short','+time=3','+tries=1',$this->site->domain,$type]);
            foreach (explode("\n", trim($output)) as $line) {
                if (filter_var($line, FILTER_VALIDATE_IP)) {
                    $addresses[] = $line;
                }
            }
        }
        $expected = [];
        if (isset($request['address'])) {
            $expected[] = (string)$request['address'];
        }
        $interfaces = json_decode($this->commands->execute(['/usr/sbin/ip','-j','address','show','scope','global']), true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($interfaces)) {
            throw new \RuntimeException('Interface inventory unavailable');
        }
        foreach ($interfaces as $interface) {
            foreach ($interface['addr_info'] ?? [] as $address) {
                if (is_string($address['local'] ?? null) && filter_var($address['local'], FILTER_VALIDATE_IP)) {
                    $expected[] = $address['local'];
                }
            }
        }
        $matched = $addresses !== [] && array_diff(array_map('inet_pton', $addresses), array_map('inet_pton', $expected)) === [];
        return ['status' => $matched ? 'completed' : 'blocked','message' => $matched ? 'DNS addresses match the server.' : 'DNS does not match expected addresses. Configure DNS manually; behind NAT supply --address.',
            'data' => ['domain' => $this->site->domain,'resolved' => array_values(array_unique($addresses)),'expected' => $expected]];
    }

    private function nginxConfiguration(bool $tls, bool $acme = false): void
    {
        $path = $this->paths->nginx;
        $this->files->trusted($path);
        $previous = $this->files->read($path);
        $expected = SiteTemplates::nginx($this->site, ($this->state['ssl'] ?? false) === true);
        if ($previous !== $expected && $previous !== SiteTemplates::nginx($this->site, false, true)) {
            throw new \RuntimeException('Foreign Nginx configuration');
        }
        if ($this->backup !== '' && !$this->files->exists($this->backup.'/nginx.conf')) {
            $this->files->write($this->backup.'/nginx.conf', $previous, 0600);
        }
        $this->files->write($path, SiteTemplates::nginx($this->site, $tls, $acme));
        try {
            $this->commands->execute(['/usr/sbin/nginx','-t']);
            $this->commands->execute(['/usr/bin/systemctl','reload','nginx']);
        } catch (\Throwable $error) {
            $this->files->write($path, $previous);
            $this->commands->execute(['/usr/sbin/nginx','-t']);
            $this->commands->execute(['/usr/bin/systemctl','reload','nginx']);
            throw $error;
        }
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function ssl(string $action, array $request): array
    {
        $domain = $this->site->domain;
        if ($action === 'info') {
            if (!($this->state['ssl'] ?? false)) {
                return $this->result('No managed certificate.', ['enabled' => false]);
            }
            $certificate = $this->commands->execute(['/usr/bin/openssl','x509','-in','/etc/letsencrypt/live/'.$domain.'/cert.pem','-noout','-dates','-issuer','-subject']);
            return $this->result('Certificate inspection completed.', ['enabled' => true,'certificate' => trim($certificate)]);
        }
        if ($action === 'issue') {
            if (($this->state['ssl'] ?? false) || $this->files->exists('/etc/letsencrypt/live/'.$domain)) {
                throw new \RuntimeException('Certificate already exists; use renew');
            }
            if (!is_string($request['email'] ?? null) || !$this->files->registered($domain)->enabled || $this->dns($request)['status'] !== 'completed') {
                throw new \RuntimeException('Email, enabled HTTP site and matching DNS are required');
            }
            if (!$this->files->exists('/var/lib/site-manager/acme')) {
                $this->files->mkdir('/var/lib/site-manager/acme', 0755);
            }
            $this->files->trusted('/var/lib/site-manager/acme', true);
            $this->nginxConfiguration(false, true);
            try {
                $this->commands->execute(['/usr/bin/certbot','certonly','--webroot','--webroot-path','/var/lib/site-manager/acme',
                    '--cert-name',$domain,'--domain',$domain,'--email',$request['email'],'--agree-tos','--non-interactive'], timeout: 600);
                $this->nginxConfiguration(true);
            } catch (\Throwable $error) {
                $this->nginxConfiguration(false);
                throw $error;
            }
            $this->state['ssl'] = true;
            $this->save('state', $this->state);
            $this->renewalHook();
            $this->commands->execute(['/usr/bin/systemctl','enable','--now','certbot.timer']);
            $this->patchEnvironment(['APP_URL' => 'https://'.$domain]);
            $this->refreshConfiguration();
        } elseif ($action === 'renew') {
            if (!($this->state['ssl'] ?? false)) {
                throw new \RuntimeException('No managed certificate');
            }
            $this->renewalHook();
            $this->commands->execute(['/usr/bin/certbot','renew','--cert-name',$domain,'--non-interactive'], timeout: 600);
        } elseif ($action === 'remove') {
            if (!($this->state['ssl'] ?? false)) {
                throw new \RuntimeException('No managed certificate');
            }
            $this->nginxConfiguration(false);
            $this->state['ssl'] = false;
            $this->save('state', $this->state);
            $this->commands->execute(['/usr/bin/certbot','delete','--cert-name',$domain,'--non-interactive']);
            $this->patchEnvironment(['APP_URL' => 'http://'.$domain]);
            $this->refreshConfiguration();
        }
        return $this->result('SSL '.$action.' completed.');
    }

    private function renewalHook(): void
    {
        $path = '/etc/letsencrypt/renewal-hooks/deploy/site-manager-nginx';
        $content = "#!/bin/sh\nset -eu\n/usr/sbin/nginx -t\n/usr/bin/systemctl reload nginx\n";
        $this->files->trusted(dirname($path), true);
        if ($this->files->exists($path)) {
            $this->files->trusted($path);
            if ($this->files->read($path) !== $content) {
                throw new \RuntimeException('Foreign Certbot hook');
            }
        } else {
            $this->files->write($path, $content, 0755);
        }
    }

    private function unitName(string $kind): string
    {
        return 'site-manager-'.$this->site->identity.'-'.$kind.'.service';
    }

    public static function service(SiteParameters $site, string $kind): string
    {
        $p = new SiteInfrastructure($site);
        $queue = $kind === 'queue';
        return implode("\n", ['# Site Manager: '.$site->domain,'[Unit]','Description=Site Manager '.$kind.' '.$site->domain,
            'After=network.target mariadb.service redis-server.service redis-server@persistent.service','[Service]',
            'Type='.($queue ? 'simple' : 'oneshot'),'Environment=PATH=/var/lib/site-manager/php-bin/'.$site->phpVersion.':/usr/local/bin:/usr/bin:/bin','User='.$site->identity,'Group='.$site->identity,'WorkingDirectory='.$p->source,
            'ExecStart=/usr/bin/php'.$site->phpVersion.' '.$p->source.'/artisan '.($queue ? 'queue:work --sleep=3 --tries=3 --timeout=90 --max-time=3600' : 'schedule:run --no-interaction'),
            'UMask=0077','NoNewPrivileges=true','PrivateTmp=true','ProtectSystem=strict','ProtectHome=true',
            'ReadWritePaths='.$p->runtime.' '.$p->logs.' '.$p->source.'/storage '.$p->source.'/bootstrap/cache',
            'MemoryMax=256M','CPUQuota=50%','TasksMax=64','StandardOutput=journal','StandardError=journal',
            'TimeoutStopSec=120', $queue ? 'Restart=always' : 'TimeoutStartSec=300', $queue ? 'RestartSec=5' : 'RemainAfterExit=no',
            '[Install]','WantedBy=multi-user.target','']);
    }

    public static function timer(SiteParameters $site): string
    {
        return implode("\n", ['# Site Manager: '.$site->domain,'[Unit]','Description=Site Manager scheduler '.$site->domain,'[Timer]',
            'OnCalendar=*-*-* *:*:00','AccuracySec=1s','Persistent=true','Unit=site-manager-'.$site->identity.'-scheduler.service',
            '[Install]','WantedBy=timers.target','']);
    }

    /** @return array<string,mixed> */
    private function units(string $kind, string $action): array
    {
        if ($this->site->driver !== 'laravel') {
            throw new \RuntimeException('Queue and scheduler require Laravel');
        }
        $service = $this->unitName($kind);
        $activeUnit = $kind === 'scheduler' ? str_replace('.service', '.timer', $service) : $service;
        if ($action === 'status') {
            $status = $this->commands->execute(['/usr/bin/systemctl','show',$activeUnit,'--property=LoadState,ActiveState,SubState,UnitFileState,Result'], allowed: [0,1,3,4]);
            return $this->result('Systemd status.', ['unit' => $activeUnit,'state' => trim($status)]);
        }
        if ($action === 'logs') {
            $logs = $this->commands->execute(['/usr/bin/journalctl','--unit',$service,'--lines=100','--no-pager','--output=cat']);
            return $this->result('Recent application journal; may contain application data.', ['log' => $logs]);
        }
        $files = ['/etc/systemd/system/'.$service => self::service($this->site, $kind)];
        if ($kind === 'scheduler') {
            $files['/etc/systemd/system/'.$activeUnit] = self::timer($this->site);
        }
        foreach ($files as $path => $content) {
            if ($this->files->exists($path)) {
                $this->files->trusted($path);
                if (!($this->state[$kind] ?? false) || $this->files->read($path) !== $content) {
                    throw new \RuntimeException('Foreign or modified systemd unit');
                }
                $this->files->write($this->backup.'/'.basename($path), $content, 0600);
            } elseif (($this->state[$kind] ?? false) === true) {
                throw new \RuntimeException('Managed systemd unit missing');
            }
        }
        if ($action === 'restart') {
            if (!($this->state[$kind] ?? false)) {
                throw new \RuntimeException('Queue is not enabled');
            }
            $this->commands->execute(['/usr/bin/systemctl','restart',$service]);
        } elseif ($action === 'enable') {
            $this->environment('check', []);
            foreach ($files as $path => $content) {
                $this->files->write($path, $content);
            }
            try {
                $this->commands->execute(['/usr/bin/systemd-analyze','verify', ...array_keys($files)]);
                $this->commands->execute(['/usr/bin/systemctl','daemon-reload']);
                $this->commands->execute(['/usr/bin/systemctl','enable','--now',$activeUnit]);
                $this->commands->execute(['/usr/bin/systemctl','is-active','--quiet',$activeUnit]);
            } catch (\Throwable $error) {
                $this->commands->execute(['/usr/bin/systemctl','disable','--now',$activeUnit], allowed: [0,1,5]);
                if (!($this->state[$kind] ?? false)) {
                    foreach (array_keys($files) as $path) {
                        $this->files->unlink($path);
                    }
                }
                $this->commands->execute(['/usr/bin/systemctl','daemon-reload']);
                throw $error;
            }
            $this->state[$kind] = true;
        } elseif ($action === 'disable') {
            if (!($this->state[$kind] ?? false)) {
                throw new \RuntimeException('Unit not managed');
            }
            $this->commands->execute(['/usr/bin/systemctl','disable','--now',$activeUnit]);
            if ($kind === 'scheduler') {
                $this->commands->execute(['/usr/bin/systemctl','stop',$service]);
            }
            foreach (array_keys($files) as $path) {
                $this->files->unlink($path);
            }
            $this->commands->execute(['/usr/bin/systemctl','daemon-reload']);
            $this->state[$kind] = false;
        }
        return $this->result(ucfirst($kind).' '.$action.' completed.', ['unit' => $activeUnit]);
    }
}
