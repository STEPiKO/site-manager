<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class SiteConfiguration
{
    public string $domain;
    public function __construct(string $domain, public string $driver, public ?string $phpVersion, public bool $enabled, public ?string $documentRoot = null)
    {
        $this->domain = (new DomainName($domain))->ascii;
        if ($documentRoot !== null) {
            DocumentRoot::validate($documentRoot, $driver);
        }
    }
    public static function validateDomain(string $domain): void
    {
        new DomainName($domain);
    }
    /** @param array<mixed> $data */
    public static function fromArray(array $data, string $domain): self
    {
        $domain = (new DomainName($domain))->ascii;
        if (isset($data['domain']) && is_string($data['domain'])) {
            $data['domain'] = (new DomainName($data['domain']))->ascii;
        }
        if (array_diff(array_keys($data), ['domain','driver','php_version','enabled','document_root']) !== [] || ($data['domain'] ?? null) !== $domain || !in_array($data['driver'] ?? null, ['laravel','php','static','nuxt','symfony','wordpress','spa','reverse-proxy'], true) || !is_bool($data['enabled'] ?? null)) {
            throw new \InvalidArgumentException('Invalid site configuration');
        }
        $version = $data['php_version'] ?? null;
        if (($data['driver'] === 'nuxt' && $version !== null) || ($version !== null && (!is_string($version) || !preg_match('/^8\.[4-9]$/D', $version))) || (in_array($data['driver'], ['laravel','php','symfony','wordpress'], true) && $version === null)) {
            throw new \InvalidArgumentException('Invalid PHP version');
        }
        if (array_key_exists('document_root', $data) && !is_string($data['document_root'])) {
            throw new \InvalidArgumentException('Invalid document root');
        }
        return new self($domain, $data['driver'], $version, $data['enabled'], $data['document_root'] ?? null);
    }
    /** @return array<string,string|bool|null> */
    public function registryData(): array
    {
        $data = ['domain' => $this->domain,'driver' => $this->driver,'php_version' => $this->phpVersion,'enabled' => $this->enabled];
        if ($this->documentRoot !== null) {
            $data['document_root'] = $this->documentRoot;
        }
        return $data;
    }
    public function toYaml(): string
    {
        return \Symfony\Component\Yaml\Yaml::dump($this->registryData());
    }
    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['domain' => $this->domain,'driver' => $this->driver,'php_version' => $this->phpVersion,'enabled' => $this->enabled,'path' => '/var/www/'.$this->domain,'document_root' => $this->documentRoot];
    }
}
