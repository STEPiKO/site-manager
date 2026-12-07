<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class SiteConfiguration
{
    public function __construct(public string $domain, public string $driver, public ?string $phpVersion, public bool $enabled)
    {
    }
    public static function validateDomain(string $domain): void
    {
        if (strlen($domain) > 253 || !str_contains($domain, '.')) {
            throw new \InvalidArgumentException('Invalid domain');
        }
        foreach (explode('.', $domain) as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label)) {
                throw new \InvalidArgumentException('Invalid domain');
            }
        }
    }
    /** @param array<mixed> $data */
    public static function fromArray(array $data, string $domain): self
    {
        self::validateDomain($domain);
        if (array_diff(array_keys($data), ['domain','driver','php_version','enabled']) !== [] || ($data['domain'] ?? null) !== $domain || !in_array($data['driver'] ?? null, ['laravel','php','static','symfony','wordpress','spa','reverse-proxy'], true) || !is_bool($data['enabled'] ?? null)) {
            throw new \InvalidArgumentException('Invalid site configuration');
        }
        $version = $data['php_version'] ?? null;
        if (($version !== null && (!is_string($version) || !preg_match('/^8\.[4-9]$/D', $version))) || (in_array($data['driver'], ['laravel','php','symfony','wordpress'], true) && $version === null)) {
            throw new \InvalidArgumentException('Invalid PHP version');
        }
        return new self($domain, $data['driver'], $version, $data['enabled']);
    }
    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['domain' => $this->domain,'driver' => $this->driver,'php_version' => $this->phpVersion,'enabled' => $this->enabled,'path' => '/var/www/'.$this->domain];
    }
}
