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

## Presentation (подготовка 0.2.0)

Обычный вывод использует SymfonyStyle/Table, --json сохраняет оболочку status/data. --quiet подавляет вывод, --no-ansi отключает ANSI. INFO-события выводятся только с -v и выше в stderr. Ресурсы дополнены IEC units, процентами и компактными шкалами.

Штатное completion Symfony Console (от обычного пользователя):

```sh
mkdir -p ~/.local/share/bash-completion/completions
server completion bash > ~/.local/share/bash-completion/completions/server
site completion bash > ~/.local/share/bash-completion/completions/site
mkdir -p ~/.zsh/completions
server completion zsh > ~/.zsh/completions/_server
site completion zsh > ~/.zsh/completions/_site
```

Для Zsh добавьте ~/.zsh/completions в fpath перед `autoload -Uz compinit; compinit`. Для Bash подключите bash-completion в настройках shell. Эти команды не требуют root.


## Версия 0.2.0

Обычный вывод специализирован: services — Service/Status/Startup; doctor — Check/Result/Detail; php list — Version/CLI/FPM/Default CLI/FPM status; site discover — Sites/System virtual hosts/Templates. site info и inspect показывают General, Nginx, PHP Runtime, Background Services, Registration. Недоступность не приравнивается к отсутствию; выключенная служба не считается failed.

JSON: старые checks, fpm, hosts, activation и прочие поля сохранены; startup, diagnostics, enabled, category, classification, runtime и discovery дополняют их. enabled/disabled означает наблюдаемую связь sites-enabled, а не загруженный nginx virtual host; для conf.d и недоступного каталога — unavailable. Классификация system/template/site эвристическая.

Doctor: PASS — доступная проверка, WARN — состояние требует внимания, FAIL — явно failed/invalid, SKIP — недостаточно данных/прав. Полная проверка привилегированных конфигураций не выполняется. --quiet подавляет вывод; -v/-vv/-vvv включает техническое событие в stderr. Help содержит примеры запуска.

Проверка completion: `make test-completion PHP_VERSION=8.4` регистрирует Bash completion и проверяет протокол обоих shell. Zsh-скрипты дополнительно испытаны в macOS Zsh; Zsh в Laradock не установлен.

## Визуальный стиль 0.2.1

Команды имеют индивидуальные заголовки; успешный available не дублируется. Таблицы без рамок, key-value выровнены. При недостаточной ширине строки таблицы становятся вертикальными: идентификаторы не разбиваются renderer, физический перенос сверхдлинной строки остаётся поведением терминала. Известные службы имеют понятные имена, оригинальные units доступны с -v и в JSON. Doctor группирует проверки и выводит счётчики, не меняя их достоверность.

UTF-8 locale включает Unicode-шкалы, остальные locale используют ASCII. Пороги: <75% green, >=75% yellow, >=90% red. --no-ansi отключает цвета независимо от Unicode. Uptime отображает только elapsed time; Composer — версию. Пустые секции скрываются. Registered path отделён от observed root; not-observed не переименовывается в Not registered без доказательства отсутствия регистрации. Disabled FPM остаётся WARN, поскольку действующая схема не содержит политики его необязательности.

## 0.3.0: helper в server doctor

Doctor дополнен helper.healthcheck, nginx.configtest, php.fpm.configtest 8.4/8.5. PASS только для ok; failed → FAIL, unavailable/timeout/malformed/busy/invalid → SKIP с причиной. Старые checks/startup/diagnostics сохраняются. Отдельных CLI-команд и привилегированного режима PHP нет. Dry-run доступен в протоколе helper и ничего не запускает; dry_run не считается подтверждением успешной проверки.

Hardening 0.3.0: configtest отключены. Doctor вызывает только helper.healthcheck, привилегированную валидацию конфигураций показывает SKIP с причиной. Версия и JSON protocol остаются прежними.
