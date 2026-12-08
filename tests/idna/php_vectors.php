<?php

declare(strict_types=1);

// Standalone: только DomainName, без vendor, CLI bootstrap и privileged gateway.
if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
    fwrite(STDERR, "Root execution is forbidden\n");
    exit(2);
}
require dirname(__DIR__, 2).'/src/Application/DomainName.php';
$rows = [];
foreach (json_decode((string)file_get_contents(__DIR__.'/vectors.json'), true, 16, JSON_THROW_ON_ERROR) as $vector) {
    try {
        $ascii = (new \SiteManager\Application\DomainName($vector['input']))->ascii;
    } catch (\InvalidArgumentException) {
        $ascii = null;
    }
    $rows[] = ['id' => $vector['id'],'ascii' => $ascii];
}
echo json_encode(['icu' => INTL_ICU_VERSION,'icu_data' => INTL_ICU_DATA_VERSION,
    'unicode' => IntlChar::getUnicodeVersion(),'results' => $rows], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
