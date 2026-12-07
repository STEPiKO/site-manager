# Site Manager

Самостоятельное CLI для администрирования Debian 13. PHP 8.4+, Symfony Console 7.4; ядро не зависит от Laravel. Текущий этап — только чтение.

## Разработка

Используется существующий ../laradock_new, рабочая папка /var/www/site-manager. Дополнительное Docker-окружение не требуется.

```sh
make workspace PHP_VERSION=8.4
make check PHP_VERSION=8.4
make format PHP_VERSION=8.4
make cli PHP_VERSION=8.4 CLI=server CLI_ARGS="info --json"
make cli PHP_VERSION=8.4 CLI=site CLI_ARGS="list --json"
```

Зависимости уже установлены; composer.lock сохраняется. Существующие Makefile-команды для Laravel/HTTP — вспомогательные средства окружения, CLI их не требует.

[Команды и схема конфигурации](docs/COMMANDS.md), [архитектура](docs/ARCHITECTURE.md), [безопасность](docs/SECURITY.md), [результаты и ограничения](docs/PROGRESS.md), [дальнейший план](docs/ROADMAP.md).
