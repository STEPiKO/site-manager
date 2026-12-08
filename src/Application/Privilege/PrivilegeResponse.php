<?php

declare(strict_types=1);

namespace SiteManager\Application\Privilege;

final readonly class PrivilegeResponse
{
    public function __construct(public string $status)
    {
    }
    public static function decode(string $json, int $exitCode): self
    {
        if ($exitCode !== 0) {
            return new self('unavailable');
        }
        if (strlen($json) > 4096) {
            return new self('malformed');
        }
        try {
            $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new self('malformed');
        }
        if (!is_array($value) || count($value) !== 2 || ($value['version'] ?? null) !== 1 || !in_array($value['status'] ?? null, ['ok','failed','timeout','unavailable','invalid','busy','dry_run'], true)) {
            return new self('malformed');
        }
        return new self($value['status']);
    }
}
