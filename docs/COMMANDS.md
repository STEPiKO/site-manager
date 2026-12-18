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

## v0.4.0, этап 4.2 — site create (CLI & Dry-run)

Команда **всегда только планирует**, с --dry-run или без него. Execution ещё не реализован: файлы, каталоги, пользователи, сервисы и записи реестра не создаются; sudo/helper не вызываются.

```sh
site create
site create пример.рф --driver=laravel --php=8.5 --dry-run
site create example.com --driver=php --php=8.4 --document-root=web/assets -n
site create example.com --driver=static --json
site create --help
```

Domain — optional argument синтаксиса, но обязателен для плана. Обязателен --driver=laravel|php|static|nuxt; Laravel/PHP требуют --php. Пропущенные значения запрашиваются мастером только в интерактивном терминале. --json, --quiet, --no-interaction и non-TTY отключают вопросы; отсутствие обязательного значения — invalid input. Document root по умолчанию public; Laravel и Nuxt допускают только public. Static и Nuxt отвергают --php. Порядок запуска Nuxt описан в [Application Deployment](APPLICATION_DEPLOYMENT.md#nuxt). Все ограничения DomainName/SiteParameters сохраняются, Unicode/Punycode дают общую canonical identity.

Мастер и completion предлагают только поддерживаемые 8.4/8.5, обнаруженные существующим PHP inventory с CLI и FPM binary. Если выбрать нечего, мастер завершается operational failure, ничего не устанавливает. Явно заданная поддерживаемая --php допускает построение плана даже при недоступном inventory; planner independently проверяет binaries, а missing/unavailable остаются unknown и блокируют readiness. Работающая FPM-служба не требуется для выбора установленного runtime.

Обычный вывод: Unicode/ASCII domain, driver, PHP, относительный document root, runtime identity, infrastructure paths, упорядоченные операции и settings, preconditions/conflicts/unknown/warnings. Итог READY или BLOCKED. READY означает только проверенные preconditions, не исполнение. Проверенный planner этапа 4.1 сохраняет обязательные unknown для NSS/configuration coverage и FPM budget: на этом этапе реальные планы остаются BLOCKED до авторитетных проверок. READY-ветка покрыта тестовым контролируемым планом, обхода unknown в CLI нет.

Exit codes: **0** — ready plan; **1** — blocked plan или operational failure; **2** — invalid input/синтаксис. Коды остальных команд не меняются. --quiet подавляет вывод и вопросы, включая JSON; --no-ansi убирает оформление. -v/-vv/-vvv поддерживаются стандартно, без дополнительных INFO-событий create. Длинные идентификаторы выводятся вертикально без внесённых переносов.

### JSON create: schema_version 1

stdout содержит единственный объект `status`/`data`; prompts, ANSI и INFO-логи отсутствуют. status: `ready`, `blocked`, `invalid`, `unavailable`. data имеет постоянные ключи:

- schema_version (integer), mode="plan", read_only=true, execution_supported=false, dry_run_requested (boolean);
- readiness (`ready`/`blocked` либо null при отсутствии плана);
- site и infrastructure (objects либо null при ошибке);
- operations, preconditions, conflicts, unknown, warnings, errors (arrays, включая пустые).

site: domain_ascii/domain_unicode/driver/document_root/runtime_identity — strings, php_version — string|null. infrastructure: source/document_root/runtime/logs/nginx/nginx_enabled/registry — strings, fpm_pool/fpm_socket — string|null. Operations сохраняют порядок: sequence (integer, с 1), type/target (strings), settings (object). Checks: resource/state/reason, state=`clear|conflict|unknown`. Warnings — strings; errors — objects code/message. Ошибки ввода не содержат частичный план; operational failures не раскрывают внутренние exception messages. Существующие JSON-контракты других команд не меняются.

Bash/Zsh используют штатную Symfony completion: create, options, --driver и --document-root=public; --php — наблюдаемые установленные версии (для Static не предлагаются). После обновления можно повторно сгенерировать скрипты `site completion bash` / `site completion zsh` по процедуре выше. `make test-completion PHP_VERSION=8.4` проверяет command/option/value suggestions, PHP inventory проверяется fake-adapter тестами.

## 4.3.4 — preflight в site create

`site create <domain> --driver=laravel --php=8.4 --dry-run --json` дополнительно вызывает локальный non-root Python preflight, без sudo и без изменений. Команда остаётся read-only и без --dry-run. Старые JSON поля/типы сохранены; добавлены data.preflight (v2 response либо null) и data.preflight_categories (mandatory/administrative/diagnostic lists идентификаторов). Snapshot=null, execution_supported=false; ожидаемый exit 1/BLOCKED до gate 4.3.5. Mandatory/admin UNKNOWN блокируют; diagnostics остаются warnings, conflicts никогда не скрываются.

Для проверки использовать checkout с helper/preflight_cli.py; отсутствующий worker в установленной сборке даёт unavailable, а не silent success. Profile/candidate и точная Debian VM процедура описаны в tests/helper/CONFIGURATION.md. Quiet, no-ansi, completion и existing input validation не меняются.

## 4.4 — site create execution gate

`site create ... --dry-run` сохраняет планирование без invocation executor. Без флага CLI проверяет возможность исполнения только после ready plan; production adapter сейчас всегда BLOCKED, без sudo/привилегированных операций. Старые поля JSON сохраняются, additive `execution` равен null в dry-run/validation error либо `{status: "blocked", reason: "plan_blocked" | "privileged_execution_not_approved" | "execution_unavailable", operation_id: null}`. `execution_supported=false`, `read_only=true`. Exit 0 — ready dry-run, 1 — blocked plan/execution gate/operational failure, 2 — invalid input. Readiness плана сама по себе не разрешает запись. Python simulation тестируется отдельно, не является CLI bypass. Инструкция — tests/executor/README.md.

## 4.4 — integrated execution после approvals

При trusted установленном v2 helper site create использует sudo -n для preflight, без password prompts. Аутентификацию разработчик выполняет отдельно в том же TTY; сама она approvals не открывает. Без helper сохраняется local read-only planning. `--dry-run` никогда не создаёт ресурсы сайта. После обязательного approval обычный create может вернуть execution.status=completed (exit 0), rolled_back/recovery_required/unavailable/blocked (exit 1). Invalid input — exit 2. При возможном выполнении mode=execution/read_only=false; при потере ответа требуется проверка journal, а не утверждение «No changes».

Recovery предусмотрен только fixed v2 helper operation site.recover с operation_id (32 lowercase hex); новая CLI recovery command не добавлялась. Точный VM-сценарий, включая два сайта и concurrency: tests/executor/DEBIAN_VM.md. Сейчас approval pins не заполнены, реальные mutations остаются заблокированными.

## Site Manager Lite — действующие команды управления

Ранее описанные approval/profile ограничения `site create` относятся только к
complex executor. Lite использует root-owned установленную release и обычный sudo.
Вызовы ниже выполняет администратор без root UID; `sudo -v` предварительно получает
обычную административную авторизацию. CLI использует `sudo -n`, пароль в stdin JSON
не передаётся. Непривилегированный web без sudo может использовать list/info/inspect.

```sh
sudo -v
site create
site create пример.рф --driver=laravel --php=8.4 --dry-run
site create example.test --driver=php --php=8.5 --no-interaction
site create static.test --driver=static --json
site list
site info example.test --json
site edit example.test --document-root=web
site edit example.test --php=8.4
site php example.test
site php example.test 8.5
site disable example.test
site enable example.test
site logs example.test --type=access --lines=100
site logs example.test --type=php --json
site remove example.test --confirm=example.test
# Необратимо: source, runtime, logs. Подтверждение обязательно и при --json/-n.
site remove static.test --purge --confirm=static.test
```

Edit принимает существующий безопасный public subdirectory с доступом www-data;
Laravel использует только public. Подготовку нового каталога/ACL выполняет deploy-user.
Driver/domain не меняются. Disable отключает HTTP vhost, но сохраняет pool и данные.
Logs — ограниченный tail, без follow; типы access/error/php, 1–1000 строк, максимум 4 MiB.
JSON ошибок содержит status/message, create сохраняет существующий plan/execution DTO.
Remove без purge сохраняет source/runtime/logs и identity; с purge identity тоже
сохраняется, чтобы старые процессы не получили переиспользованный UID. Повторный
create с тем же доменом не импортирует оставшиеся ресурсы и сообщает конфликт.

Create готовит инфраструктуру HTTP, а не содержимое приложения: Git, Composer,
Artisan, БД, Redis, SSL и deployment сюда не входят. Новые файлы deploy-user должен
создавать с наследуемыми ACL; перенос файлов с чужими ACL/chmod требует отдельной
проверки. Существующие вручную изменённые vhost/pool не перезаписываются.


## Блок 2 — Application Deployment

Фиксированный CLI Contract `site db/redis/git/env/dns/ssl/queue/scheduler` и
`site deploy`, параметры, protected credentials и порядок запуска описаны в
[APPLICATION_DEPLOYMENT.md](APPLICATION_DEPLOYMENT.md). Все операции используют
существующий установленный helper; новые команды поддерживают --json/--dry-run.
Пароли в CLI options и стандартном выводе отсутствуют. Предыдущие ограничения
«Git/БД/Redis/SSL не входят» относятся к блоку 1, не к этим отдельным командам.
