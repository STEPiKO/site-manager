# Команды

Все запуски локально — через Makefile и Docker PHP 8.4:

```sh
make cli PHP_VERSION=8.4 CLI=server CLI_ARGS="info --json"
make cli PHP_VERSION=8.4 CLI=server CLI_ARGS="status --json"
make cli PHP_VERSION=8.4 CLI=server CLI_ARGS="doctor --json"
make cli PHP_VERSION=8.4 CLI=server CLI_ARGS="services --json"
make cli PHP_VERSION=8.4 CLI=server CLI_ARGS="php list --json"
make cli PHP_VERSION=8.4 CLI=site CLI_ARGS="list --json"
make cli PHP_VERSION=8.4 CLI=site CLI_ARGS="info example.com --json"
make check PHP_VERSION=8.4
```

--json: только JSON в stdout; журнал JSON отдельно в stderr. Без флага перед JSON выводится строка Status. --no-interaction запрещает взаимодействие; команды не требуют вопросов. completion — штатное автодополнение Symfony Console. Код 0 означает доступные данные, 1 — unavailable/invalid/degraded; неверное действие php возвращает 2. Недоступный источник не заменяется предположениями о production.

Глобальная схема /etc/site-manager/config.yaml: только schema_version: 1. Сайт /etc/site-manager/sites/<domain>.yaml: domain, driver, php_version (строка либо null), enabled (boolean). Примеры — config/*.example.yaml. Неизвестные поля отклоняются, пароли запрещены. PHP driver требует версию. Site list читает и валидирует записи, site info возвращает только разрешённые поля и вычисленный путь. Файлы должны быть обычными, без symlink в пути.


## Обнаружение

`site discover --json` перечисляет декларации Nginx из sites-available и conf.d, pools из /etc/php/*/fpm/pool.d и systemd units/timers из /etc/systemd/system. `site inspect sandbox.test --json` находит сайт без регистрации и связывает sockets с pools. Ничего не импортируется.

confirmed означает обнаруженную декларацию, inferred — предполагаемую связь, unavailable — отсутствие доступных доказательств. not-observed означает, что регистрационный файл не наблюдался; это не доказательство отсутствия при ограниченных правах. activation всегда unavailable: sites-available не доказывает включение сайта. Проверка document root подтверждает только наблюдаемость пути, а не права runtime-пользователя.

Ограниченный статический анализ не раскрывает include, переменные и наследование Nginx, systemd drop-ins и vendor units; несколько server-блоков одного файла агрегируются, поэтому связи помечены inferred. Полные ExecStart/Environment и содержимое секретов не выводятся. Недоступные файлы перечисляются отдельно. Команда не запускает nginx -T и код сайтов.
