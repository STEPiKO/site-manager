<?php

declare(strict_types=1);

namespace SiteManager\Application;

final readonly class DomainName
{
    public string $ascii;
    public string $unicode;
    public function __construct(string $value)
    {
        if (!extension_loaded('intl')) {
            throw new \RuntimeException('ext-intl is required');
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $value) || !preg_match('//u', $value)) {
            throw new \InvalidArgumentException('Invalid domain');
        }
        $value = trim($value, ' ');
        if ($value === '' || preg_match('/\p{C}/u', $value) || preg_match('~[/:\\\\@*;#\s]~u', $value)) {
            throw new \InvalidArgumentException('Invalid domain');
        }
        $flags = IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ;
        $info = [];
        $ascii = idn_to_ascii($value, $flags, INTL_IDNA_VARIANT_UTS46, $info);
        if ($ascii === false || ($info['errors'] ?? 1) !== 0) {
            throw new \InvalidArgumentException('Invalid IDNA domain');
        }
        $ascii = strtolower($ascii);
        if (str_ends_with($ascii, '.')) {
            $ascii = substr($ascii, 0, -1);
        }
        if (strlen($ascii) > 253 || !str_contains($ascii, '.') || preg_match('/^[0-9.]+$/D', $ascii)) {
            throw new \InvalidArgumentException('Invalid domain length or form');
        }
        foreach (explode('.', $ascii) as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label)) {
                throw new \InvalidArgumentException('Invalid DNS label');
            }
        }
        $unicode = idn_to_utf8($ascii, IDNA_NONTRANSITIONAL_TO_UNICODE | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ, INTL_IDNA_VARIANT_UTS46, $info);
        if ($unicode === false || ($info['errors'] ?? 1) !== 0 || idn_to_ascii($unicode, $flags, INTL_IDNA_VARIANT_UTS46) !== $ascii) {
            throw new \InvalidArgumentException('Invalid Punycode');
        }
        $this->ascii = $ascii;
        $this->unicode = $unicode;
    }
    public function assertFilesystemSafe(): void
    {
        if (strlen($this->ascii) > 250) {
            throw new \InvalidArgumentException('Domain exceeds registry filename limit');
        }
    }
}
