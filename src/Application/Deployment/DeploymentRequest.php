<?php

declare(strict_types=1);

namespace SiteManager\Application\Deployment;

final class DeploymentRequest
{
    public const array ACTIONS = [
        'db' => ['create','info','import','export','password','remove'],
        'redis' => ['create','info','clear','password','remove'],
        'git' => ['setup','info','pull'], 'env' => ['edit','check'],
        'dns' => ['check'], 'ssl' => ['issue','info','renew','remove'],
        'queue' => ['enable','disable','status','restart','logs'],
        'scheduler' => ['enable','disable','status','logs'],
    ];

    public static function supports(string $operation): bool
    {
        if ($operation === 'deploy') {
            return true;
        }
        $parts = explode('.', $operation);
        return count($parts) === 2 && in_array($parts[1], self::ACTIONS[$parts[0]] ?? [], true);
    }

    /** @param array<string,mixed> $request */
    public static function validate(array $request): void
    {
        $operation = $request['operation'] ?? null;
        if (!is_string($operation) || !self::supports($operation)) {
            throw new \InvalidArgumentException('Unknown application operation');
        }
        $extra = match ($operation) {
            'git.setup' => ['repository','branch'],
            'deploy' => ['frontend','skip_migrations','health_path'],
            'env.edit' => ['content'], 'db.import' => ['file'],
            'dns.check' => ['address'], 'ssl.issue' => ['address','email'], default => [],
        };
        if (array_diff(array_keys($request), ['operation','domain','dry_run','confirmed', ...$extra]) !== []) {
            throw new \InvalidArgumentException('Unexpected application parameters');
        }
        foreach ($request as $key => $value) {
            if (in_array($key, ['dry_run','confirmed','frontend','skip_migrations'], true)) {
                if (!is_bool($value)) {
                    throw new \InvalidArgumentException('Expected boolean parameter');
                }
            } elseif (!is_string($value)) {
                throw new \InvalidArgumentException('Expected string parameter');
            }
        }
        if (in_array($operation, ['db.remove','db.import','redis.clear','redis.remove','ssl.remove'], true)
            && !($request['dry_run'] ?? false) && !($request['confirmed'] ?? false)) {
            throw new \InvalidArgumentException('Explicit domain confirmation is required');
        }
        if (isset($request['content']) && (!is_string($request['content']) || strlen($request['content']) > 65536 || str_contains($request['content'], "\0"))) {
            throw new \InvalidArgumentException('Invalid environment file');
        }
        if (isset($request['file']) && (!is_string($request['file']) || !str_starts_with($request['file'], '/') || preg_match('/[\x00-\x1f]/', $request['file']))) {
            throw new \InvalidArgumentException('Import requires an absolute local filename');
        }
        if (isset($request['repository']) && (!is_string($request['repository']) || !preg_match('~^git@[a-zA-Z0-9.-]+:[a-zA-Z0-9_./-]+$~D', $request['repository']))) {
            throw new \InvalidArgumentException('Use an SSH repository URL: git@host:owner/repository.git');
        }
        if (isset($request['branch']) && (!is_string($request['branch']) || !preg_match('~^[a-zA-Z0-9][a-zA-Z0-9_./-]{0,100}$~D', $request['branch']) || str_contains($request['branch'], '..') || str_ends_with($request['branch'], '/'))) {
            throw new \InvalidArgumentException('Invalid branch');
        }
        if (isset($request['health_path']) && (!is_string($request['health_path']) || !preg_match('~^/[a-zA-Z0-9/_-]*$~D', $request['health_path']))) {
            throw new \InvalidArgumentException('Invalid local healthcheck path');
        }
        if (isset($request['email']) && !filter_var($request['email'], FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid certificate email');
        }
        if (isset($request['address']) && !filter_var($request['address'], FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('Expected a public IPv4 or IPv6 address');
        }
    }
}
