# Прогресс

## Исторические записи предыдущих этапов

Ниже полностью сохранены записи из HEAD. Статусы, результаты тестов, ограничения и «следующие действия» относятся к моменту соответствующего этапа. Устаревшие утверждения о непройденных проверках являются историческими; актуальные подтверждения и статус релиза приведены в заключительном разделе v0.3.0. История не заменяется итогами последнего релиза.

Реализован read-only CLI: server info/status/doctor/services/php list и site list/info. Добавлены InspectionResult и SiteConfiguration, строгий YAML repository, метрики памяти/Swap, load average, число CPU, дисковое пространство корневой ФС, состояния systemd и FPM. Monolog пишет структурированные события в stderr без доменов, содержимого конфигураций и ошибок внешних процессов. Системные конфигурации не изменяются.

Проверки: make format check PHP_VERSION=8.4; PHP 8.4.28, PHPUnit: 9 тестов, 24 assertions; PHPStan level 8 и PSR-12 проходят. Подмены MemoryFiles/FakeProcesses не выполняют системные операции.

Ограничения: CPU представлен load average, а не процентом загрузки; метрики отражают окружение процесса (в Docker могут отражать хост), cgroup-квоты не рассчитываются. Диск проверяется для /. Doctor проверяет доступность конфигурации, ОС и основных служб; это не аудит безопасности или проверка nginx -t. PHP-каталоги показывают зарегистрированные версии, FPM проверяется отдельно. Нет сетевых проверок MariaDB/Redis и доступа к секретам. Чтение запрещает symlinks, но не обеспечивает защиту от конкурентной подмены файлов; привилегированный запуск пока не рекомендуется. Полное импортирование sandbox.test и операции изменения относятся к следующим этапам.

Следующий этап: read-only импорт и сверка существующей инфраструктуры sandbox.test, затем планирование изменений с dry-run, locks, backups и rollback.


## Подготовка установки и discovery

Добавлены install/update/uninstall с явным PHP 8.4, сборкой от web, root-owned установкой, сохранением конфигурации и предыдущей версии. Добавлены site discover и site inspect для незарегистрированного sandbox.test; связь Nginx sockets с FPM pools, runtime users и PHP versions, декларации systemd workers/timers, наблюдаемость document roots. Чтение ограничено разрешёнными полями; секреты не выводятся.

Ограничения discovery и последовательность установки: docs/COMMANDS.md и docs/DEPLOYMENT.md. Реальной установки и SSH не выполнялось. Следующее действие: проверить установку/обновление/откат на отдельной тестовой Debian 13 VM, затем собрать read-only отчёт sandbox.test от web и уточнить неподдержанные формы конфигурации. Автоматического импорта нет.

Последние проверки этапа: `bash -n scripts/install.sh scripts/update.sh scripts/uninstall.sh` — успешно; `make check PHP_VERSION=8.4` — PHPUnit 12 тестов/33 assertions, PHPStan level 8 без ошибок, PHP-CS-Fixer без изменений. Установочные сценарии проверены только синтаксически и просмотром кода, не исполнением.

## Ревью установщика

Добавлены releases/current/previous только для утилиты, rollback, общий доверенный модуль, проверка SHA-256 manifest и ограниченный архивный валидатор. Origin переведён на приватный Deploy Key alias. PHP-команды не изменялись. Root execution запрещён в установленных entrypoints; manifest подтверждает целостность, не происхождение сборки.

Проверки: каждый из пяти shell-файлов отдельно через bash -n; Python archive/switch tests — 7 тестов; make check PHP_VERSION=8.4 — 12 PHP-тестов/33 assertions, PHPStan и форматирование успешно. Тесты переключения используют временные каталоги и имитацию ошибки mv; проверка сохранения конфигурации статическая. Полные сценарии неудачной сборки, reboot/crash и uninstall на Debian ещё не испытаны. Реальная установка не запускалась. Следующий шаг — интеграционные проверки на отдельной Debian 13 VM.

## Финальные точечные исправления

Исправлены PATH, pipefail, наследование flock, update без двойной блокировки, проверки типов/маркеров и обязательных файлов. Запрет root перенесён в PHP entrypoints; sed-инъекция удалена. Rollback executable. Retention оставляет current/previous/один дополнительный release, неизвестные объекты не удаляет; uninstall проверяет их заранее. Git ignore Python/PHP-CS-Fixer кешей подтверждён.

Проверки: Python — 11 тестов успешно; каждый scripts/*.sh проверен отдельным bash -n; make check PHP_VERSION=8.4 с macOS Host — 12 тестов/33 assertions, PHPStan и PHP-CS-Fixer успешно. Реальные установка/удаление и аварийные сценарии на Debian VM не выполнялись; это остаётся следующим действием. Manifest не доказывает происхождение кода.

## Исправление production bundle

В Laradock воспроизведена ошибка после установки 17 production-зависимостей из composer.lock во временный каталог. Первый отклонённый объект: `vendor/psr/container/.gitignore`; причиной был общий запрет скрытых компонентов пути. Рабочий vendor не изменялся.

Security policy теперь разрешает обычные скрытые файлы, но запрещает .git, .env*, абсолютные пути, traversal, ссылки, специальные файлы, дубликаты и конфликты file/directory. Сохраняются ограничения корней, размеров и числа записей. Ошибки содержат экранированное имя и причину. Packaging исключает служебные файлы проекта отдельно; vendor/bin и обычные vendor dotfiles сохраняются.

Добавлен `make test-bundle PHP_VERSION=8.4`: реальный composer install --no-dev во временном каталоге, сборка/распаковка, required/record/verify, обе CLI --version и проверка JSON. Проверки: 13 Python-тестов, интеграционный тест успешно, отдельные shell syntax checks успешно, make check PHP_VERSION=8.4 — PHPUnit 12/33, PHPStan и PHP-CS-Fixer успешно. Production не изменялся. Модель доверия manifest неизменна; установка и атомарное переключение на Debian VM остаются отдельной проверкой.

## Milestone 0.2.0 — завершён

Версия CLI 0.2.0. Поверх ResultRenderer добавлены отдельные таблицы info/status/services/doctor/php/list/discover и секции General/Nginx/PHP Runtime/Background Services/Registration. JSON сохраняет существующие поля и типы, новые данные добавлены отдельно.

ServiceProbe разделяет runtime и startup (is-enabled, fallback UnitFileState). Doctor показывает PASS/WARN/FAIL/SKIP, проверяет бинарники, конфигурацию, ресурсы и доступность каталогов без повышения привилегий. PHP matrix отражает CLI, наличие FPM и default CLI. Discovery сопоставляет realpath ссылок sites-enabled с sites-available; enabled — декларативное включение, activation остаётся unavailable. Системные virtual hosts и шаблоны классифицируются эвристически, classification=inferred. Фоновые units получают runtime/startup; обычный вывод ограничен связанными с сайтом units, JSON сохраняет полный набор.

Проверки: make check PHP_VERSION=8.4 — 18 тестов/59 assertions, PHPStan и PHP-CS-Fixer успешно; Python — 13 тестов; production bundle успешно, обе CLI 0.2.0; каждый shell-файл прошёл bash -n. Bash completion зарегистрирован в Laradock, Zsh-скрипты проверены и зарегистрированы в macOS Zsh (в контейнере Zsh отсутствует). Протокол _complete проверен для обоих shell, включая php list. Docker/зависимости/production не изменялись.

Ограничения: статический анализ не раскрывает include, переменные и drop-ins, неизвестные формы не выдаются за проверенную конфигурацию. sites-enabled не подтверждает nginx runtime. Недоступные unprivileged источники — SKIP/unavailable. CPU метрики могут отражать host контейнера. Следующее действие — ручная read-only проверка UX на установленном Debian; следующие milestone не реализованы.

## Milestone 0.2.1 — завершён

ResultRenderer получил индивидуальные заголовки, borderless и key-value layouts, вертикальный fallback для длинных значений, цвета состояний, сводки служб/doctor, группы диагностики, выделение default CLI, адаптивные Unicode/ASCII resource bars. Uptime форматируется без idle time, Composer — только версия, load average разделяется слешами. Пустые секции скрыты. JSON и exit codes не менялись, сбор данных не изменён (кроме номера версии 0.2.1).

Проверки: make check PHP_VERSION=8.4 — 22 теста/124 assertions, PHPStan и PHP-CS-Fixer успешно; Python — 13 тестов; production bundle успешно, server/site 0.2.1. Детерминированные тесты ширины 60/80/120, Unicode/ASCII, ANSI/no-ansi, uptime, GiB, порогов 74/75/90%, длинных идентификаторов и пустых данных. Installer, Docker, зависимости, php-switch.py и production не изменялись. Ограничения: отсутствие регистрации не утверждается без доказательства; политика необязательного FPM отсутствует, поэтому WARN не скрывается. Следующее действие — ручная read-only оценка визуального вывода на Debian.

## v0.3.0 Privilege Management — implementation and integration verified, production deployment pending

Результаты интеграции подтверждены пользователем на Debian 13.8 ARM64, Lima VM: PHP 8.4.28, Composer 2.11.3, logrotate 3.22.0.

- Production bundle: 17 dependencies, server/site 0.3.0.
- Независимая установка и повторная установка helper, установка logrotate policy: PASS. Policy идентична helper/logrotate.conf, root:root 0644, nlink=1.
- Реальная принудительная ротация audit: PASS. SHA256 исходного журнала и архива .1 совпадает, сохранены все 5212 байт. Новый audit-файл: root:root 0600, nlink=1. Healthcheck и audit start/finish после ротации: PASS.
- Реальный PHP Gateway E2E через Symfony Process → sudo -n → Python helper: PASS. До sudo -v — unavailable; после sudo -v в том же TTY — ok; после sudo -K — unavailable. Все три exit code = 0, audit correlation ID совпадает.
- Cleanup: временная PASSWD-policy удалена, пароль тестового пользователя заблокирован, visudo -c PASS, sudo-доступ тестового пользователя отсутствует.
- Предыдущие VM-проверки также подтверждены: visudo, PASSWD denial/NOPASSWD authorization/cleanup, allowlist rejection, flock busy, start/finish correlation; stalled stdin — timeout за 4755 ms; missing audit — unavailable; unsafe lock permissions и hardlink lock — invalid. После восстановления ownership/permissions healthcheck успешен.

Границы проверки: конкурентная запись **во время реальной ротации отдельно не тестировалась**. E2E использовал вручную установленный root-owned тестовый release, а не production installer; этот прогон не подтверждает сквозную установку PHP production installer. Развёртывание v0.3.0 на production ещё предстоит.

## Состояние реализации

Read-only CLI, presentation layer и JSON-контракт сохранены. PrivilegeGateway и независимый Python helper используют protocol v1; allowlist содержит только helper.healthcheck. Configtest/reload запрещены до отдельной trust policy. Audit start/finish связан внутренним correlation ID; deadline, ограничения ввода/вывода, проверка доверенных файлов и fail-closed сохранены. Logrotate установлен независимо от PHP releases. Manifest подтверждает целостность, не происхождение.

Последние локальные проверки: make check PHP_VERSION=8.4 — PHPUnit 26/140, PHPStan и PHP-CS-Fixer успешно; Python helper 10, installer 13 успешно; production bundle и shell syntax checks успешно. При финализации релиза изменена только документация; тесты повторно не запускались.

Следующее действие: подготовить контролируемое production deployment v0.3.0 по DEPLOYMENT.md. Конкурентную ротацию при необходимости проверить отдельно на VM. Site create и изменяющие системные операции не реализованы; web с полным sudo пока не ограничен helper как пользователь.

## v0.3.0 Privilege Management — completed, deployed and verified on production

Подтверждено пользователем на production Debian 13, amd64. Release commit: `db3e6d4235ee129c2f501560b4fbed3570fba25c`.

- server/site 0.3.0 успешно установлены основным installer; previous release v0.2.1 сохранён.
- SHA256 всех четырёх helper-файлов совпали с протестированными. Независимая установка helper и logrotate policy: PASS.
- Права: helper.py root:root 0644, operation.lock root:root 0600, audit root:root 0600.
- Logrotate policy идентична исходнику; debug validation: PASS.
- Production Gateway E2E: unavailable → sudo -v → ok → sudo -K → unavailable.
- Audit correlation: PASS; duration 1 ms.
- Doctor после авторизации: 21 PASS, 1 WARN, 2 SKIP, 0 FAIL.
- Sudoers не изменялся, NOPASSWD не добавлялся. Системные службы без выявленных регрессий.

Предыдущий статус production deployment pending является историческим и заменён настоящим подтверждением. VM E2E использовал вручную установленный root-owned release; отдельно подтверждена production-установка основным installer. Конкурентная запись во время реальной ротации по-прежнему отдельно не тестировалась; production debug validation не подменяет такой тест.

Следующий milestone — **v0.4.0 Site Provisioning**. При фиксации результатов изменена только документация; новые тесты и production-операции не выполнялись.

## v0.4.0 Site Provisioning — этап 4.1: domain model and provisioning planner

Добавлены SiteParameters, SiteInfrastructure, SiteDriver/DriverRegistry и Laravel/Php/Static drivers; immutable ProvisioningPlan/PlanOperation/PlanCheck, OperationType/CheckState и ProvisioningPlanner. Переиспользованы SiteConfiguration, ConfigurationRepository, Discovery, ProcessRunner и FileReader. Нормализация domain/driver/PHP, безопасный относительный document root, derived runtime identity, детерминированные Linux names/socket/paths. План строго read-only, с явными conflicts/unknown/warnings. Existing registry/directories/vhosts/pools/users/groups/sockets не импортируются и не перезаписываются.

Модель сохраняет flat /var/www/{domain}, source owner web, nologin runtime identity, ограниченный доступ www-data, Laravel writable paths, отдельные runtime/log directories и FPM ondemand. PHP 8.4/8.5 проверяются только PHP-драйверами; Static не зависит от PHP/FPM. Данные профиля sandbox.test не выдаются за результат обследования сервера.

Проверки: make format check PHP_VERSION=8.4 через существующий Laradock — PHPUnit 31 тест/214 assertions, PHPStan level 8 и PHP-CS-Fixer успешно. Добавлены тесты normalization/malicious inputs, deterministic naming, long domains, занятых derived identities и инфраструктуры, symlink ancestors, driver differences, unknown, deterministic plans и allowlist только read-only вызовов.

Ограничения: текущие адаптеры не доказывают отсутствие identity во всех NSS источниках и конфликтов во всех Nginx/FPM includes; planner оставляет обязательные unknown и не объявляет такой план готовым. Ресурсный бюджет FPM требует отдельной проверки. YAML schema для custom document root должна быть расширена до исполнения. Executor, templates, site create/wizard, БД/Redis/SSL/Git/queue/scheduler не реализованы. Helper/sudoers, Docker, php-switch.py и production installer не менялись; SSH/sudo/commit/push не выполнялись. CLI остаётся 0.3.0, milestone 0.4.0 ещё не завершён.

Следующий шаг в рамках Site Provisioning: согласовать авторитетные preflight-наблюдения и расширение registry schema, затем проектировать безопасное исполнение отдельным этапом. История предыдущих релизов сохранена.

## Перед этапом 4.2 — поддержка IDN

Добавлен immutable DomainName с ASCII/Unicode, UTS #46 non-transitional/STD3/BIDI/CONTEXTJ и проверкой IDNA errors/roundtrip. Нормализация подключена к SiteConfiguration, YAML repository, Inspector, Discovery и provisioning; renderer показывает Unicode. Canonical ASCII задаёт registry key, SHA256 identity и infrastructure paths. Существующие поля YAML/JSON не удалены и не меняют типов; canonical_server_names добавлен к Discovery. Unicode/Punycode aliases и legacy Unicode paths обнаруживаются как конфликты; автоматических миграций/переименований нет.

Тесты: пример.рф, сессия-под-ключ.рф, кириллические поддомены, uppercase/trailing dot, equivalence, invalid Punycode/IDN/control/injection/long labels, filename budget, одинаковые infrastructure paths/identity и конфликты регистраций/legacy paths. make check PHP_VERSION=8.4 — PHPUnit 35 тестов/267 assertions, PHPStan и PHP-CS-Fixer успешно.

ext-intl подтверждён в Laradock (8.4.28, ICU 74.2), добавлен в composer.json/lock. Lock diff: только platform ext-intl и content-hash, без изменения пакетов. Production PHP 8.4 требует intl; установка/проверка production не выполнялись. Ограничения полноты наблюдений 4.1 сохраняются. Helper, Docker и production не изменялись, executor/site create/templates не добавлены. Следующее действие — этап 4.2 после проверки platform requirements целевого окружения.

## Security review этапов 4.1/4.1.1 — исправления

Расширена YAML schema необязательным document_root с SiteConfiguration registryData/toYaml и round-trip; registry operation содержит выбранный root и остальные параметры. Legacy YAML без поля сохраняет unspecified root/null и прежний source path, автоматически не переписывается. Source root '.' запрещён для новых сайтов; DocumentRoot запрещает traversal/absolute/hidden/private/runtime пересечения, Laravel только public, PHP/Static configurable subdirectory/default public. Неопределённые deny-категории заменены конкретными basename patterns; отдельно зафиксировано, что они не предотвращают публикацию произвольно названных секретов. Требования authoritative filesystem/symlink validation, ACL и source isolation отнесены к будущему executor.

Добавлены RegistryState/RegistryLookup и явный lookup found/absent/unavailable/invalid. FileReader.entries различает успешную инвентаризацию и unavailable. Нечитаемые файлы, symlinks/dangling symlinks не считаются отсутствующими; invalid YAML — invalid. Planner блокируется conflict/unknown. Совместимые CLI/JSON-поля сохраняются, document_root — дополнительное nullable поле.

Проверки через make check PHP_VERSION=8.4/Laradock: PHPUnit 40 тестов/300 assertions, PHPStan и PHP-CS-Fixer успешно. Добавлены NFC/NFD, DNS 63/64-byte label и 253/254-byte domain boundaries, custom-root round-trip/registry operation, legacy schema, unsafe roots, unreadable/invalid entries и реальные symlink/dangling symlink проверки без root. История сохранена append-only. Helper, installer, Docker и production не менялись; executor/templates/CLI site create отсутствуют. Следующий шаг — дальнейший review preflight перед этапом 4.2.

## v0.4.0 — этап 4.2 CLI & Dry-run

После независимого READY review этапов 4.1/4.1.1 добавлен site create: optional domain, --driver/--php/--document-root/--dry-run/--json, standard options, interactive wizard только для отсутствующих обязательных значений в TTY. Unicode/Punycode используют существующую DomainName identity. PHP choices — существующий Inspector inventory; Static не спрашивает PHP и отвергает явный параметр. Laravel public и все ограничения SiteParameters сохраняются.

SiteCreateCommand переиспользует ProvisioningPlanner через SitePlanner interface, immutable ProvisioningPlan и ResultRenderer. Добавлены стабильная сериализация JSON schema_version=1, read_only/execution_supported, READY/BLOCKED, полный ordered plan/settings, preconditions/conflicts/unknown/warnings и paths. Invalid input=2, blocked/operational=1, ready=0; ошибки синтаксиса create тоже дают машиночитаемый JSON. Quiet/no-ansi/noninteractive и narrow terminals поддержаны. Execution не реализован независимо от --dry-run, вызовов sudo/helper и изменений системы нет.

Проверки: make format check test-completion PHP_VERSION=8.4 через существующий Laradock — PHPUnit 50 тестов/502 assertions, PHPStan level 8 и PHP-CS-Fixer успешно; реальные Bash/Zsh completion protocol suggestions для create/options/driver, PHP choices через fake inventory. Тесты: interactive/noninteractive/non-TTY, Laravel/PHP/Static, IDN equivalence, custom root, invalid/missing/conflicting/syntax options, READY/BLOCKED/unknown, stable JSON keys/types/exit codes, отсутствие ANSI/INFO/prompts, quiet, widths 60/80/120, operational errors без утечки, отсутствие helper calls и только read-only process allowlist.

Ограничения преднамеренно сохранены: реальный planner 4.1 оставляет NSS/configuration coverage/FPM budget unknown и потому BLOCKED; READY проверяется синтетическим планом и не означает наличие executor. Helpers, sudoers, installer, Docker, зависимости, php-switch.py и production не изменялись. CLI-версия остаётся 0.3.0 до завершения milestone v0.4.0. История сохранена append-only. Следующее действие — независимый review 4.2 и согласование следующего этапа; executor/templates/privileged operations не добавлены.

## Этап 4.2 — исправление интерактивного ввода домена

В workspace84 (PHP 8.4.28) ошибка Invalid domain воспроизведена на настоящем bin/site через TTY для термоосина.рф и termoosina.ru при передаче bracketed paste ESC[200~…ESC[201~]. Обычный ввод без маркеров проходил. Symfony QuestionHelper передаёт маркеры в validator как часть строки; DomainName обоснованно отвергает управляющий ESC. Ошибка не в IDNA, типах аргументов или преобразовании Unicode. В interactive validator снимается только точная парная внешняя оболочка paste перед прежней проверкой DomainName. CLI arguments не нормализуют terminal escapes; непарные маркеры, внутренние ESC и traversal остаются запрещены. IDNA/security constraints не изменены.

Регрессии запускают настоящий PHP entrypoint с production planner: оба домена через stdin pipe/non-interactive arguments и через PTY, обычный ввод и paste. Валидация проходит; ожидаемый BLOCKED/exit 1 связан с инфраструктурными unknown Laradock. Дополнительно проверены запрещённые terminal/control inputs. Безопасное non-TTY поведение без prompts сохранено. Проверки make check PHP_VERSION=8.4: 52 теста/543 assertions, PHPStan и PHP-CS-Fixer PASS. Попутно устранены замечания анализа существующих тестов (assertTrue(true), избыточный nullable type) и их форматирование. PROGRESS дополнен append-only; helper, installer, Docker и production не изменялись. Следующий шаг — повторный smoke test в исходном терминале пользователя и review этапа 4.2.

## Этап 4.2 — повторный interactive smoke test и компактный план

Уточнение предыдущей диагностики: bracketed paste воспроизводил отдельный сценарий, но не доказывал причину сообщённого ручного ввода. В текущем workspace84 обычный ввод termoosina.ru и термоосина.рф в полном wizard (domain → driver) принят настоящим CLI. Повторный smoke test пользователя также дошёл до выбора Laravel; фактическая остановка — php_inventory_unavailable, а не Invalid domain. Inventory не подтверждает установленную пару CLI/FPM для выбора; явный --php=8.4 позволяет получить read-only план с блокирующими наблюдениями. Эта политика не изменена. При ошибках interactive validator теперь сообщает только обнаруженные control-byte codes либо invalid UTF-8, не выводя исходную строку и escape sequences. Причина исходного отказа обычного ручного ввода не подтверждена; дополнительное ослабление DomainName не выполнялось.

Presentation: одна таблица ordered operations, подробные settings только -v, группировка checks по state/reason без дублирующего Unknown observations, Clear/Conflict/Unknown counters и выделенный READY/BLOCKED. По умолчанию показываются блокирующие checks, -v включает clear. Длинные пути сокращаются с явным маркером; -v/JSON сохраняют полные значения. Static PHP/FPM отображаются not required/not applicable, включая registry operation; JSON null сохранён. Убрано повторение read-only warning, остальные ограничения сохранены.

Регрессии: полный wizard в PTY для обоих доменов (обычный ввод и paste), non-interactive stdin, безопасная диагностика invalid input, default/verbose, ширина 60/80/120, длина строк infrastructure paths, неизменность JSON при verbosity, static semantics. Реальные smoke tests выполнены в workspace84, включая default и -v. make check PHP_VERSION=8.4: 53 теста/706 assertions, PHPStan и PHP-CS-Fixer PASS. Helper, installer, Docker, security policy и production не изменялись. Следующий шаг — review этапа 4.2; исполнение плана отсутствует.
