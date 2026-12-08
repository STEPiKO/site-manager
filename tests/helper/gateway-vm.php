<?php

declare(strict_types=1);

// Запуск только вручную на отдельной VM от непривилегированного пользователя.
if (!function_exists('posix_geteuid') || posix_geteuid() === 0 || getenv('SITE_MANAGER_DISPOSABLE_VM') !== 'YES') {
    exit(2);
}
$autoload = realpath('/opt/site-manager/current/vendor/autoload.php');
if ($autoload === false) {
    exit(2);
}
require $autoload;
$expected = $argv[1] ?? '';
if (!in_array($expected, ['ok', 'unavailable'], true)) {
    exit(2);
}
$result = (new \SiteManager\Infrastructure\ProcessPrivilegeGateway())->request(
    new \SiteManager\Application\Privilege\PrivilegeRequest('helper.healthcheck'),
);
echo json_encode(['status' => $result->status], JSON_THROW_ON_ERROR).PHP_EOL;
exit($result->status === $expected ? 0 : 1);
