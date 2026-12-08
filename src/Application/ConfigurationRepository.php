<?php

declare(strict_types=1);

namespace SiteManager\Application;

use Symfony\Component\Yaml\Yaml;

final readonly class ConfigurationRepository
{
    public function __construct(private FileReader $files)
    {
    }
    public function site(string $domain): ?SiteConfiguration
    {
        $lookup = $this->lookup($domain);
        if ($lookup->state === RegistryState::Invalid) {
            throw new \InvalidArgumentException('Invalid or ambiguous site configuration');
        }
        return $lookup->configuration;
    }
    public function lookup(string $domain): RegistryLookup
    {
        $name = new DomainName($domain);
        $name->assertFilesystemSafe();
        $directory = '/etc/site-manager/sites';
        $entries = $this->files->entries($directory);
        if ($entries === null) {
            return new RegistryLookup(RegistryState::Unavailable);
        }
        $matches = [];
        foreach ($entries as $entry) {
            if (!str_ends_with($entry, '.yaml') || basename($entry) !== $entry) {
                continue;
            }
            try {
                if ((new DomainName(substr($entry, 0, -5)))->ascii === $name->ascii) {
                    $matches[] = $directory.'/'.$entry;
                }
            } catch (\InvalidArgumentException) {
            }
        }
        if (count($matches) > 1) {
            return new RegistryLookup(RegistryState::Invalid);
        }
        if ($matches === []) {
            return new RegistryLookup(RegistryState::Absent);
        }
        $text = $this->files->read($matches[0]);
        if ($text === null) {
            return new RegistryLookup(RegistryState::Unavailable);
        }
        try {
            $data = Yaml::parse($text, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
            if (!is_array($data)) {
                return new RegistryLookup(RegistryState::Invalid);
            }
            return new RegistryLookup(RegistryState::Found, SiteConfiguration::fromArray($data, $name->ascii));
        } catch (\InvalidArgumentException|\Symfony\Component\Yaml\Exception\ParseException) {
            return new RegistryLookup(RegistryState::Invalid);
        }
    }
    public function configured(): bool
    {
        $text = $this->files->read('/etc/site-manager/config.yaml');
        if ($text === null) {
            return false;
        }
        try {
            $data = Yaml::parse($text, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Invalid global configuration');
        }
        if ($data !== ['schema_version' => 1]) {
            throw new \InvalidArgumentException('Invalid global configuration');
        }
        return true;
    }
}
