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

## Security Review 4.2 — безопасные ошибки interactive choices

MEDIUM finding устранён: driver/PHP используют общий SafeChoice с ChoiceQuestion и фиксированным сообщением Invalid choice. Select a listed index or value. Пользовательский ответ не интерполируется в ошибку. Редактор autocomplete ответов отключён, чтобы исключить повторный вывод введённых байтов; index/value selection, повторный запрос и defaults сохранены. Shell completion не менялся. Проверены остальные prompts/validation exceptions: DomainName/DocumentRoot/driver/runtime ошибки имеют фиксированный текст, interactive domain diagnostic выводит только hex-коды контролов; renderer экранирует validation errors. IDNA и bracketed paste policy не изменены.

Регрессии для обоих choices: ESC, OSC, ANSI CSI, Symfony markup, invalid UTF-8, обычный invalid choice, decorated/no-ansi вывод, восстановление после ошибки, defaults по значению/индексу и отсутствие default. Реальные CLI/PTY тесты в workspace84: OSC в полном bin/site wizard; отдельный процесс с общими driver/PHP prompts (фиксированные choices без зависимости от локального FPM) проверяет отсутствие injected bytes в фактическом stdout/stderr. Echo TTY отключён в этом тесте для отделения вывода приложения от kernel echo. make check PHP_VERSION=8.4: 56 тестов/852 assertions, PHPStan и PHP-CS-Fixer PASS. JSON, exit codes, quiet и read-only behavior сохранены. Helper, installer, Docker и production не изменялись. Следующий шаг — повторный security review 4.2.

## Этап 4.2 — подтверждённые Debian VM smoke tests и финальный review

По результатам реальных VM-проверок, предоставленным пользователем: Debian 13.8 ARM64, Nginx 1.26.3, PHP CLI/FPM 8.4.28, ICU 76.1.

- Laravel: Unicode/Punycode дают идентичные infrastructure paths, runtime identity и preconditions — 11 clear, 0 conflicts, 4 unknown. Unknown сохраняют BLOCKED.
- Static с существующим source directory: 6 clear, 2 conflicts, 3 unknown, BLOCKED. Тестовый конфликтующий каталог после проверки удалён.
- Interactive Laravel wizard и PHP inventory работают.
- Development checks: 56 tests / 852 assertions, PHPStan и PHP-CS-Fixer PASS.
- Final independent static security review: READY, findings 0. Предыдущая запись об ожидании повторного review является исторической; review этапа 4.2 завершён.

При проектировании будущего privileged preflight root-доступ не считается достаточным доказательством полноты наблюдений: доступность чтения не доказывает понимание и охват всех конфигураций. Неизвестные или неподдерживаемые конфигурации должны оставаться BLOCKED; unknown нельзя автоматически превращать в clear при выполнении от root. READY security review относится к реализации этапа 4.2, а не к готовности конкретного provisioning plan или наличию executor.

История сохранена append-only. В этой сессии изменена только документация; VM-проверки и development tests повторно не запускались. Следующий шаг — проектирование privileged preflight с явными границами поддерживаемых конфигураций и доказательствами полноты наблюдений.

## 4.3.1 — Protocol v2 & IDNA: исследование, остановка до trust decision

Изучены текущие DTO/PrivilegeGateway, helper, DomainName/DocumentRoot, planner и документация. По официальным исходникам ICU 76.1 проверены предполагаемые C signatures/UIDNAInfo/flags, описаны требования versioned symbols и round-trip. В workspace84 фактически PHP 8.4.28, ICU 74.2, aarch64; libicuuc 76.1 отсутствует. Проверка native ABI/поведения целевой ICU 76.1 на amd64/ARM64 не выполнялась.

Использовано явное условие задания «если безопасность ICU-binding нельзя обосновать, остановись»: absolute .so path и post-load version check не подтверждают доверенное разрешение транзитивных зависимостей и ICU data до исполнения native-кода. Требуется явное решение о включении системного loader/ICU/dependencies/data в доверенную базу либо выборе другого подхода. Это ограничение обоснования будущего binding, не finding об эксплуатации существующего helper. Альтернативы и предпосылки добавлены в SECURITY/ARCHITECTURE/DECISIONS.

Код не изменён: v2 codec/DTO, Python validation, shared vectors, trust profile и новые infrastructure paths НЕ реализованы; рабочий v1 и allowlist неизменны. Этап 4.3.1 не завершён. Базовые regression checks через Laradock PHP 8.4: make check PASS — 56 tests / 852 assertions, PHPStan и PHP-CS-Fixer PASS. Python unittest discover: tests/helper — 10 PASS; tests/installer — 13 PASS. Эти результаты не являются проверкой отсутствующего v2/binding. Зависимости, helper, installer, Docker и production не изменялись. Следующий шаг — согласовать ICU trust assumptions и проверку на отдельной Debian 13/ICU 76.1 VM, затем возобновить реализацию 4.3.1.

## 4.3.1A/4.3.1B — offline Protocol v2 и standalone ABI harness

Пользователь подтвердил границы: A — offline v2/independent parameter validation; B — non-root ICU 76.1 harness без допуска binding в production. Предоставленные VM-сведения: Debian 13.8 ARM64, libicu76:arm64 76.1-4, libc6:arm64 2.41-12+deb13u5, Python 3.13.5, PHP intl ICU/Data 76.1 и Unicode 16.0; dpkg -V libicu76 libc6 без расхождений. Непривилегированный CDLL системной libicuuc.so.76 успешен, шесть symbols _76 доступны, ldd показывает системные ICU data/C++/libm/libgcc/libc/loader paths. Эти факты не считаются ABI/trust proof.

A: добавлены PreflightRequest/Response/Check/Codec, независимый offline helper/preflight_protocol.py, профиль debian13-managed-v1. Exact fields/types, duplicate decoded keys rejection, separate limits, immutable PHP DTO, canonical ASCII syntax/driver/PHP/root validation, SHA256 identity и fixed paths. Только readiness=blocked, snapshot=null/evidence=[]; ok не означает READY. A-label IDNA validation в Python пока unknown: production ICU binding отсутствует. v1 DTO/gateway/helper/allowlist/installer не менялись; v2 не подключён к CLI или privileged dispatch. PHP planner теперь предлагает logs root:adm 0750 и Nginx {domain}.conf, обнаруживает legacy Unicode/ASCII filenames без миграции.

B: tests/idna содержит C ABI probe, standalone ctypes harness, standalone PHP DomainName report и общие vectors. Проверки layout до native load, signatures/symbol suffix, version/Unicode, преобразования и round-trip, ошибки ICU/IDNA, output overflow, memory guards, repeated open/close; native worker непривилегированный, isolated mode/очищенное окружение/timeout. Инструкция VM-прогона — tests/idna/README.md; нужны уже установленные compiler/pkg-config/ICU 76.1 headers, автоматической установки нет. PASS всегда содержит trusted_binding=false и не разрешает root loading.

Локальные проверки workspace84: make check PHP_VERSION=8.4 PASS — 61 tests / 932 assertions, PHPStan и PHP-CS-Fixer PASS. Python tests/helper: 15 PASS, tests/installer: 13 PASS. C probe собран с -Wall -Wextra -Werror: ICU 74.2, size 16, alignment 4, offsets 0/2/3/4/8/12, widths 1/4/4/8, flags 62. Harness отверг этот неподдерживаемый report (exit 2), без fallback. Успешные target ICU 76.1 conversions на VM ещё НЕ выполнены нами. Следующий шаг — получить отчёт harness на ARM64 VM; затем отдельные amd64 ABI/parity и trust review. История сохранена append-only; зависимости, Docker, sudoers, production installer и production не изменялись. Полная 4.3.1/privileged preflight пока не завершены.

## 4.3.1B — ICU 76.1 ARM64 integration PASS

По предоставленным пользователем результатам реального прогона на Debian 13.8 ARM64 от непривилегированного web: GCC 14.2.0, libicu-dev/libicu76 76.1-4; ICU header/runtime 76.1, Unicode 16.0. C ABI report: UIDNAInfo size=16, alignment=4, offsets=[0,2,3,4,8,12], widths=[1,4,4,8], flags=62.

Harness завершился с exit code 0: status=pass, abi_report_matched=true, php_parity=true; все 25 results.pass=true; trusted_binding=false. **ARM64 ABI/IDNA integration: PASS.** Предыдущая запись об ожидании ARM64 отчёта является исторической; отчёт теперь получен.

Результат не переносится на amd64 и не разрешает privileged binding/root loading. Отдельные amd64 ABI/IDNA integration и trust review остаются необходимыми; полноценный privileged preflight не объявляется завершённым. В этой сессии обновлена только документация; код не менялся, тесты повторно не запускались. История сохранена append-only.

## 4.3.1A/B завершены — READY для 4.3.2

По предоставленному Independent Security Review: **READY для 4.3.2**, findings: 0 Critical, 0 High, 0 Medium, 1 Low. Этапы 4.3.1A (offline Protocol v2) и 4.3.1B (непривилегированный ABI/IDNA harness) завершены в согласованных границах. Предыдущие записи об ожидании review/интеграции сохраняются как исторические.

Подтверждения разделены по источникам: independent review — 15 helper tests PASS; PHP tests unavailable из-за Docker socket (не PASS этого прогона). Development — 61 PHP tests / 932 assertions, 28 Python tests, PHPStan и PHP-CS-Fixer PASS. Реальная ARM64 integration — 25/25 PASS.

Технический долг LOW: tests/idna/icu76_harness.py:155–160 использует capture_output=True; размер результата проверяется после накопления вывода, поэтому жёсткого потокового ограничения памяти нет. До использования harness как защищённого transport реализовать bounded streaming stdout/stderr с прекращением worker при превышении лимита. Finding сейчас зафиксирован, код не исправлялся.

Следующий этап — 4.3.2. READY для продолжения разработки не разрешает privileged binding: amd64 verification и отдельный privileged ICU trust approval остаются обязательными. ARM64 PASS не переносится на amd64; trusted_binding=false сохраняется. В этой сессии изменены только PROGRESS и ROADMAP; тесты повторно не запускались, история PROGRESS сохранена append-only.

## 4.3.2 — Filesystem & NSS: offline implementation

Работа начата с чистого f55551e. Добавлен preflight_observers.py: descriptor-based traversal (dir_fd/O_NOFOLLOW/O_DIRECTORY/fstat), root-owned trusted parents, Linux POSIX access/default ACL v2 с effective mask, type/symlink/hardlink проверки. Canonical targets и bounded legacy scans используют paths 4.3.1; missing leaf clear только при доверенном доступном непосредственном parent. Проверяются root/runtime/logs/registry/Nginx/FPM/socket; existing target — conflict без reuse/import. Unicode legacy coverage без trusted ICU остаётся unknown. Budget: 5 секунд monotonic, depth 16, 4096 entries/строк, 1 MiB bytes, 256 descriptors.

NSS: bounded trusted reads nsswitch/passwd/group; только local-files passwd/group и отсутствующий либо files-only initgroups, без NSS module loading/getent/libc lookups. Exact runtime user/group lookup, supplementary membership, обязательные web/www-data/adm/primary GID. Unsupported sources/actions, ambiguous IDs/names, malformed files и permission/ACL failures дают unknown. Удержанные descriptors и повторная сверка parent/name/inode/metadata/absence отзывают evidence при обнаруженной гонке. Нет атомарного snapshot или гарантии защиты от злонамеренного root; deadline кооперативный, kernel I/O может требовать внешнего timeout.

Typed Observation/Evidence и PHP PreflightEvidence интегрированы в offline v2 codec: evidence list с фиксированными source/resource/result, bounded count, strict types/fields. Старый evidence=[] допустим; status=ok не даёт READY, readiness=blocked/snapshot=null сохранены. Configuration coverage и authoritative preflight остаются unknown. Рабочий helper, gateway/CLI privileged dispatch, ICU binding, sudoers и installers не изменены.

Проверки Laradock PHP 8.4.28: make check PASS — 62 PHP tests / 941 assertions, PHPStan и PHP-CS-Fixer PASS. Python: 28 helper tests + 13 installer tests PASS (41). Добавлены реальные non-root fixtures symlink/dangling/hardlink/FIFO/socket, access/default ACL, unsafe/missing parents, permission injection, races между stat/open и после наблюдения, metadata/ACL/leaf replacement, NSS collisions/unsupported/malformed, limits/deadline и cross-language evidence round-trip. После последней корректировки budget NSS parser повторно прошли 28 helper tests. Реальный non-root Laradock smoke: ok/blocked, fs.source unknown/untrusted_metadata, nss.web unknown/required_identity_unverified; unavailable не подменены clear.

Документация дополнена append-only. Не выполнялись SSH/sudo/commit/push, production и Docker не менялись. Следующий шаг — независимый security review 4.3.2 и отдельная Debian VM проверка; текущий результат не разрешает privileged dispatch/READY. amd64 ICU verification/trust approval и LOW bounded streaming harness остаются отдельными незакрытыми условиями.

## Повторный Security Review 4.3.2 — исправлены два MEDIUM findings

Legacy aliases: ASCII normalization согласована с PHP DomainName (controls до trim; trim только space; lowercase; одна trailing dot; DNS constraints). Case-sensitive .yaml/.conf удаляется до normalization. Неподтверждённые/неоднозначные suffix, Unicode/A-label и invalid candidates дают UNKNOWN, а не CLEAR; доказанное совпадение — CONFLICT. Добавлен общий PHP/Python negative corpus, проверены реальные DomainName/planner результаты и Python alias states.

Filesystem/mount: добавлен preflight_mounts.py с bounded mountinfo parsing, fdinfo mnt_id, привязкой к longest mountpoint/device/parent и итоговой сверкой namespace/descriptors. Production profile допускает persistent paths только на root ext4; отдельные persistent transitions пока UNKNOWN. `/run` допускает отдельную tmpfs либо наследование root ext4, дополнительные runtime mounts не допускаются. Subtree/full bind ambiguity, stacked mounts, unknown FS, noacl, malformed metadata, missing mnt_id и races fail closed. ACL ENODATA проверяется лишь после mount trust. Leaf mount identity проверяется через O_PATH без I/O. Root namespace/procfs provenance остаётся внешней trust assumption, не выводится из root UID.

Проверки Laradock: make check PHP_VERSION=8.4 PASS — 63 PHP tests / 971 assertions, PHPStan и PHP-CS-Fixer PASS. Python: 34 helper + 13 installer tests PASS (47). Контролируемые fixtures не ослабляют production policy: реальный OverlayFS smoke и mount_vm.py --expect-unknown вернули filesystem_unsupported/UNKNOWN/BLOCKED. Добавлены tests/helper/mount_vm.py и MOUNTS.md для отдельных read-only Debian VM tests; положительные ext4/tmpfs и реальные bind/transition VM сценарии в этой сессии не запускались.

ARCHITECTURE, SECURITY, DECISIONS и PROGRESS дополнены append-only. Сохранены descriptor traversal, limits/race detection и offline BLOCKED. ICU binding, helper dispatch, installers, sudoers, Docker и production не изменялись. SSH/sudo/commit/push не выполнялись. Следующий шаг — повторный независимый security review и Debian VM integration; исправление findings не означает разрешение privileged execution.

## 4.3.2 — Debian non-root regression: детерминированные fixtures

Получены внешние результаты Debian 13.8 ARM64: mount smoke PASS/exit 0, root_filesystem=ext4, run_filesystem=tmpfs, run_descriptor_confirmed=true, readiness=blocked, privileged_binding=false. Helper suite от web UID 1000, Python 3.13.5: исторический результат 34 tests, 10 failures, 9 errors. Он не подтверждает прохождение regression suite; mount smoke проверяет отдельный сценарий.

Причина воспроизведена в Laradock: прежние fixtures использовали mkdir/write_text с ambient umask. При 002 создавались каталоги 0775 и файлы 0664, что закономерно отклоняется trusted() как untrusted_metadata (group-write). Тот же observer suite дал ровно 10 failures и 9 errors. Обычный Laradock umask=022, UID/GID=1000/1000; при нём создавались 0755/0644 и дефект скрывался. Фактические umask/GID и stat fixtures исходного VM-прогона не предоставлены, поэтому значение 002 на VM не объявляется измеренным. UID 1000 сам по себе не причина: fixtures используют getuid() как ожидаемого владельца, GID не является условием этого metadata predicate; NSS UID/GID — синтетические данные.

Изменены только тестовые fixtures и этот журнал: ObserverTests временно фиксирует umask=022 и восстанавливает его через cleanup, включая ошибку setUp. Descriptor cleanup предшествует закрытию anchor и удалению temporary directory. Leaf subtests и socket используют finally, исключая вторичные FileExistsError/Address already in use после ошибки наблюдения. PHP/Python evidence bridge явно задаёт 0755 собственным каталогам. Новые regression tests прогоняют весь observer suite при ambient 000/002/022/027/077, проверяют mode/owner, восстановление umask, cleanup при setup/observation failures и bridge при нескольких umask.

Локальные проверки через существующий Laradock: make check PHP_VERSION=8.4 PASS — 63 PHP tests / 971 assertions, PHPStan и PHP-CS-Fixer PASS. Python: 38 helper + 13 installer tests PASS, всего 51; вложенные observer-прогоны в пяти umask не считаются отдельными top-level tests. Прежние 47 development tests означали 34 helper + 13 installer, а не 47 helper tests на VM.

Production trust policy, privileged dispatch, ICU binding, installer, sudoers и Docker не менялись; offline BLOCKED сохранён. Исправленная suite ещё требует повторного запуска от web на Debian VM. SSH/sudo/commit/push не выполнялись.

## 4.3.2 завершён — Filesystem & NSS

По предоставленным результатам повторной integration на Debian 13.8 ARM64, от web UID 1000 с umask 002: mount integration PASS, exit 0; root ext4, /run tmpfs, descriptor confirmed. Python helper suite: **38 tests PASS**, 1.214s, exit 0. Сохранены offline readiness=blocked и privileged_binding=false. Первоначальные regression failures устранены детерминированными fixtures без ослабления production trust policy.

Оба MEDIUM findings (legacy aliases и filesystem/mount trust) закрыты. Final targeted Security Review: **READY**, новых findings нет. Независимый Linux test suite был unavailable; это не PASS независимого прогона и не отменяет отдельно предоставленные результаты Debian VM и development checks.

Этап **4.3.2 закрыт** в согласованных offline-границах. Предыдущие записи об ожидаемых review/VM tests и первоначальных failures сохранены как исторические; ожидание повторного VM-прогона снято. Следующий этап — **4.3.3 Configuration Trust**. Закрытие этапа не разрешает authoritative READY или privileged dispatch; amd64 ICU verification, privileged ICU trust approval и технический долг bounded streaming harness остаются отдельными условиями.

В этой сессии обновлены только PROGRESS и ROADMAP; код не менялся, тесты повторно не запускались, commit/push не выполнялись.

## 4.3.3 — Configuration Trust: offline implementation

База — HEAD 4fd6cb7 после закрытия 4.3.2. Реализован helper/preflight_configuration.py: bounded IncludeGraph, Nginx lexer/parser и PHP-FPM observers 8.4/8.5. Используются DescriptorTree, mount policy, ACL, общий Budget и typed Observation/Evidence. Trusted reads, cycle/duplicate/missing include, ограниченные glob, sites-enabled symlink exception с независимой проверкой target; canonical/legacy ASCII/simple wildcard conflicts и UNKNOWN для regex/IDN/unsupported/dynamic configurations. Loaded state не выводится из деклараций.

FPM учитывает sections и ordered explicit overrides, duplicate pools/sockets/runtime identity и коллизии sockets между masters. Global overrides внутри glob не подтверждаются из-за зависимости от порядка; самостоятельные pool files поддержаны. Effective declared process.max=4 проверяется отдельно на master; сумма max_children не считается самостоятельным конфликтом и RAM остаётся UNKNOWN. ManagedPoolPolicy и PHP planner согласованы: ondemand/4/30s/500/256M, required_process_max=4. Existing pools не изменяются.

В ходе race tests обнаружена недостаточность одной metadata-проверки directory для glob coverage: DescriptorTree теперь повторяет listing через удержанный fd с тем же bounded Budget. Отдельный deterministic test скрывает изменения directory timestamps/size и проверяет отзыв evidence при новом include. Любой обнаруженный snapshot/graph race превращает наблюдения в UNKNOWN. Offline v2 добавляет только nginx_configuration/fpm_configuration evidence sources с прежними строгими полями; raw config, paths, credentials и secrets не выводятся. v1 не менялся, readiness=blocked/snapshot=null сохранены.

Проверки в Laradock PHP 8.4.28: **make check PHP_VERSION=8.4 PASS — 63 PHP tests / 992 assertions**, PHPStan и PHP-CS-Fixer PASS. Python: **52 helper + 13 installer tests PASS (65)**. Новые 14 configuration tests покрывают production-like Debian/Sury layouts с sandbox.test, quotes/comments, include cycles/duplicates/globs/depth/files, symlink escapes/target trust, malformed/unsupported directives, wildcard/regex/ambiguous names, duplicate pools/sockets и cross-master collisions, overrides, resource policy, permission errors, deadline/bytes/entries/fds, graph races, отсутствие записей и утечки содержимого. PHP/Python evidence round-trip и managed pool settings parity подтверждены.

Подготовлены read-only tests/helper/configuration_vm.py и CONFIGURATION.md: non-root, реальная mount policy, точные check/state/reason assertions, без установки fixtures/запуска Nginx/PHP-FPM. Реальный Laradock negative smoke PASS: filesystem_unsupported/UNKNOWN/BLOCKED, privileged_binding=false. Положительные Debian 4.3.3 integration tests в этой сессии не запускались; прежний ARM64 PASS 4.3.2 не переносится на новый parser.

ARCHITECTURE, SECURITY, DECISIONS, ROADMAP и PROGRESS дополнены append-only. Поддержанная grammar намеренно ограничена; binary/compiled module/CLI override trust, php.ini, loaded state, RAM и неподтверждённые IDN не закрыты. Следующий шаг — независимый security review 4.3.3 и отдельная Debian VM integration. Privileged dispatch, ICU binding, executor, configtest/reload, installer, sudoers, Docker и production не изменялись. SSH/sudo/commit/push не выполнялись.


## Managed MVP — согласовано сокращение scope до конечного gate 4.3

Зафиксировано решение пользователя: функциональный MVP для одного явно подготовленного single-admin managed Debian 13 сервера. Глобальный roadmap v0.1.0–v1.0.0 не меняется. Расширение универсальных parsers, PHP inventory и общего системного аудита остановлено; существующие observers сохраняются и переиспользуются. Приоритет — Infrastructure Executor, MariaDB, Git deployment, SSL и первый Laravel-сайт.

В PRODUCT, ARCHITECTURE, SECURITY, DECISIONS и ROADMAP разделены mandatory safety preconditions, administrative prerequisites и diagnostic warnings. UNKNOWN обязательной safety precondition блокирует исполнение. Administrative prerequisites проектируются как root-owned strict profile с server/operation scope, явной областью доверия, baseline и drift detection. Они не переписывают UNKNOWN в CLEAR; blanket exceptions/--force запрещены. IDN, изоляция, trusted paths/ACL, independent validation, lock, audit и rollback сохранены.

В ROADMAP зафиксированы пять конечных acceptance criteria с минимальной реализацией и проверкой: ограниченное закрытие 4.3.3; root-owned profile/минимальный preflight; amd64 IDN verification/trust approval; configtest/reload trust policy; reviewed admission contract к Infrastructure Executor. Это согласованный план, не объявление критериев выполненными. Следующий шаг — подготовить и проверить ограниченный baseline/profile для первого критерия, без новых универсальных observers. Отложенные задачи перечислены в backlog; обязательные safety blockers туда не перенесены.

Полученный ранее от пользователя Debian 13.8 ARM64 baseline 4.3.3: 52 helper tests PASS при umask 002, exit 0; configuration probe exit 0, readiness=blocked, privileged_binding=false. PHP 8.4 graph/identity clear, process.max unknown (не задан); Nginx directive unsupported; socket parent untrusted metadata; legacy aliases unknown; PHP 8.5 parent missing, cross-master coverage unknown; NSS checks clear. Это подтверждает работу baseline/диагностики, не полную готовность managed profile. Ранее описанное ожидание положительных VM tests уточнено этими фактическими результатами, история не удалена.

В этой сессии изменены только шесть документов append-only. Application code, installer, sudoers и production не менялись, новые observers не создавались; тесты не запускались. SSH/sudo/commit/push не выполнялись.

## 4.3.3 — ограниченные managed MVP исправления завершены в коде

Реализован только согласованный минимальный scope: Nginx worker_cpu_affinity auto (main, без masks/variables); доказанная неэквивалентность простых single-label ASCII names и общего PHP/Python negative corpus; canonical managed socket paths /run/site-manager/php<version>-fpm-<identity>.sock в PHP/Python. Старые /run/php sockets не мигрируются. Новый parent — предварительная административная root:root 0755 prerequisite; обязательные trusted path/mount/ACL checks не ослаблены.

В существующем configuration observer добавлена узкая administrative scope загрузка /etc/site-manager/managed-profile.json через DescriptorTree: exact schema, version/policy/scope, machine-id binding, bounded JSON/duplicate rejection, доверенный файл/parents и повторная проверка snapshot. Profile задаёт только 8.4/8.5 masters для offline smoke. Excluded version требует доверенного отсутствия /etc/php/<version>; противоречие даёт drift. Excluded master остаётся UNKNOWN/administratively_out_of_scope, а socket coverage явно ограничено managed scope. Это не package inventory и не полный executor admission profile; v1/privileged dispatch не менялись.

Добавлена конкретная инструкция положительного smoke существующей PHP 8.4 Debian VM в tests/helper/CONFIGURATION.md с profile schema и административными prerequisites. Для отсутствующего process.max ожидается UNKNOWN, а не исправленная конфигурация ради PASS. Unit fixture воспроизводит подготовленную VM: worker_cpu_affinity auto, web/html/default, root-owned managed socket directory, единственный 8.4 и отсутствующий global cap. Декларативные graph/path/alias checks clear, cap unknown, readiness blocked.

Regression через Laradock: make check PHP_VERSION=8.4 PASS — 63 PHP tests / 1001 assertions; PHPStan/PHP-CS-Fixer PASS. Python: 56 helper + 13 installer tests PASS (69). После дополнения positive fixture assertions повторно прошли все 18 configuration tests. Покрыты affinity rejection, ASCII/Unicode/Punycode/suffix ambiguity, profile malformed/duplicate/unknown fields/host mismatch/unsafe mode/symlink/hardlink, excluded path drift и отсутствие/небезопасность managed socket parent. git diff --check PASS.

Реальный обновлённый Debian smoke и targeted review ещё требуются для integration closure 4.3.3; результаты не симулируются. Критерии 2–5 общего gate 4.3 остаются отдельными незавершёнными задачами. Документация дополнена append-only. Universal observers/parsers/inventory и audit mechanisms не расширялись; installer, sudoers, ICU binding и production не менялись. Offline BLOCKED сохранён. SSH/sudo/commit/push не выполнялись.


## 4.3.3 Configuration Trust — завершён; текущий этап 4.3.4

Финальная интеграция подтверждена пользователем на Debian 13.8 ARM64: managed profile root:root 0644, nlink=1, safe ACL; /run/site-manager root:root 0755, safe ACL. Configuration smoke: все 7 assertions PASS, exit 0; correlation ID f468d208851a4afba87b5c03e3281d6e. Helper regression: 56/56 tests PASS, 1.378s, exit 0. Legacy aliases, Nginx/FPM declared graphs, managed profile и scoped socket coverage — CLEAR. Offline readiness остаётся BLOCKED, privileged_binding=false, snapshot=null; declared graphs не подтверждают loaded state.

Targeted Security Review: READY, blocking findings=0. PHP/Linux tests независимо reviewer не воспроизведены; приведённые VM результаты получены от пользователя. Этот итог заменяет прежний pending-статус ограниченного закрытия 4.3.3, сохраняя историю.

Текущий этап — 4.3.4: полный root-owned profile и минимальный admission preflight по согласованному критерию 2 gate 4.3. Следующее действие — реализация этого критерия в согласованном scope. Остальные acceptance criteria gate 4.3 не объявлены выполненными: amd64 IDN verification/trust approval, configtest/reload trust policy и reviewed admission contract к Infrastructure Executor остаются открытыми. Закрытие 4.3.3 не разрешает privileged execution или production deployment.

При фиксации итогов изменены только PROGRESS и ROADMAP append-only. Код не изменялся, повторные тесты, SSH, sudo, commit/push не выполнялись.

## 4.3.4 — Managed Profile & Preflight: offline implementation

Переиспользованы Protocol v2 и существующие Filesystem/NSS/Configuration observers. Добавлен preflight_profile.py: strict root-owned profile v2 по прежнему fixed path с host binding, явными administrative prerequisites и baseline files SHA-256/directories membership/exact symlink targets. Existing v1 scope совместим, но admission требует v2. Missing/incomplete/drifting/unsafe profile блокирует; нет автообновления baseline или преобразования UNKNOWN в CLEAR. Capture candidate в read-only VM tool всегда оставляет prerequisites=false и ничего не устанавливает.

Категории mandatory/admin/diagnostic определены фиксированными общими Python/PHP правилами и shared vectors. Неизвестный check — mandatory, conflict не понижается. Diagnostic UNKNOWN остаётся в response/warnings; mandatory/admin UNKNOWN блокирует план. Безусловно закрыты execution gate 4.3.5, amd64 IDN/ICU trust approval и configtest/reload security approval. Snapshot=null, не capability для последующей записи. Configtest/reload policy подготовлена в SECURITY, операции не реализованы/не активированы.

ProcessPreflightGateway подключён к PHP planner и CLI site create, включая --dry-run. Запуск только non-root `/usr/bin/python3 -I -B`, без sudo/privileged dispatch, с controlled environment/cwd, bounded input/output и deadlines. Existing local conflicts/UNKNOWN не заменяются; добавляются preflight checks и отдельный execution blocker даже для пустого response. JSON расширен additive полями preflight/preflight_categories, остальные поля/типы/exit codes и UX сохранены. Root worker запрещён; unavailable/malformed/nonzero exit/overflow/timeout дают безопасные typed failures без raw stderr.

Проверки Laradock PHP 8.4.28: **make check PHP_VERSION=8.4 PASS — 66 PHP tests / 1042 assertions**, PHPStan/PHP-CS-Fixer PASS. Python: **65 helper + 13 installer tests PASS (78)**. Покрыты v1/v2 profile compatibility, positive baseline одного/двух masters в прежнем Budget, incomplete/unsafe/file/listing/link drift, race withdrawal, false prerequisites, candidate без записи/утверждения, category parity, JSON/CLI conflicts/quiet/no-ansi, malformed/oversized/nonzero transport, timeout и реальный stalled stdin (deadline 8 s, проверяемое завершение <12 s). git diff --check PASS.

Реальный CLI smoke из checkout в Laradock: exit 1/BLOCKED, clean JSON, preflight unavailable/filesystem_unsupported на OverlayFS, mandatory category; safety policy не ослаблялась. Debian VM 4.3.4 smoke не запускался. Точная read-only процедура candidate → отдельное административное review/profile placement → php8.4 bin/site create ... --dry-run --json и ожидаемые gates приведены в tests/helper/CONFIGURATION.md. Существующий production bundle не включает helper directory; пока smoke выполняется из checkout, установленный release без worker возвращает unavailable. Installer/packaging здесь не менялись.

Документация дополнена append-only. Следующие blockers: targeted review/VM smoke 4.3.4, amd64 IDN trust approval, binary/native/service closure для configtest/reload и завершение 4.3.5 до любых privileged operations. Infrastructure Executor, новые универсальные observers/parsers/inventory и audit mechanisms не реализованы. Privileged v1 helper, installer, sudoers, Docker и production неизменны. SSH/sudo/commit/push не выполнялись.


## 4.3.4 Managed Profile & Preflight — завершён

По предоставленным фактическим результатам Debian 13.8 ARM64: root-owned profile v2 содержит **9 files, 5 directories, 1 symlink**, административный review выполнен. Helper suite: **65/65 tests PASS**, 9.655s. Python smoke: **4/4 assertions PASS**, exit 0, correlation `415e909bb46f43009eb4042026026b2b`. PHP CLI smoke: exit **1**, ожидаемый **BLOCKED**, correlation `41f04e0858e4409a9113decd375ff68b`.

Подтверждены admission.baseline=clear/baseline_matches, administrative prerequisites CLEAR, наличие Protocol v2 и categories. Conflicts=[], errors=[], execution_supported=false, snapshot=null. IDN/configtest/execution gates остаются закрытыми: baseline не является разрешением на последующую запись.

Targeted Security Review: **READY**, blocking findings=0. Независимые PHP/Linux tests были unavailable; это не PASS независимого прогона. Указанные Debian результаты и ранее зафиксированные development checks имеют отдельные источники подтверждения. Предыдущие записи об ожидаемом review/VM smoke сохраняются как исторические; ожидание закрытия 4.3.4 снято.

**4.3.4 завершён; текущий этап — 4.3.5.** Зафиксировано обязательное требование к будущему executor: контролируемое обновление baseline после собственных подтверждённых изменений под общим lock, с проверкой исходного baseline, operation journal, validation и согласованным recovery/rollback инфраструктуры и baseline. Нельзя включать сторонний drift или автоматически переснимать baseline; незавершённое обновление блокирует новые изменения до восстановления. Реализация executor и открытие privileged gates этим подтверждением не разрешаются.

В этой сессии обновлены только ROADMAP и PROGRESS append-only. Код не менялся, тесты повторно не запускались; SSH/sudo/commit/push не выполнялись.
