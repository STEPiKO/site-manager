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

## 4.3.5 Final Security Approval — завершён как архитектурный допуск

На baseline `6aad949` получен пользовательский итог Security Review: **READY TO IMPLEMENT EXECUTOR**. Это завершение архитектурного gate и разрешение начать 4.4, **не разрешение privileged/production execution**. История предыдущих этапов сохранена; записи об ожидающемся 4.3.5 относятся к их историческому состоянию.

Незакрытые обязательные gates сохранены отдельно: amd64 ICU ABI/parity verification и privileged binding trust approval; утверждение fixed configtest/reload authority с binary/module/ini/unit closure; independently installed trusted helper/templates; реальный authoritative preflight под общим lock, без mandatory UNKNOWN/conflicts; production mutation/durable journal/baseline recovery adapters и их security/VM verification. Root-доступ, profile и snapshot не являются capability на запись. Missing document_root parent пока UNKNOWN; автоматического suppression нет.

## 4.4 Infrastructure Executor — test-adapter implementation

Реализован Python executor orchestration без подключения к privileged dispatch: Parameters validation, независимые fixed paths/identity, полный required evidence set, обязательный lock/preflight/audit и bounded Budget; фиксированный resource plan для Laravel/PHP/Static. Создание system group/user nologin, source/public/runtime/log directories, owner/mode/access/default ACL, Laravel writable subtree, log files, Nginx vhost/enabled symlink, FPM pool/socket configuration и YAML registry с document_root **выполняется только через MemoryAdapter в tests**. Existing sandbox и системные файлы не меняются. Managed FPM параметры переиспользуются; Static без FPM, Laravel только exact index.php. Templates — code-owned functions, пользовательские templates/code не загружаются.

Operation journal моделирует write-ahead intents/receipts, baseline backup, CAS, commit и recovery. Rollback только собственных неизменённых объектов в обратном порядке; сохранение foreign/nonempty/changed resources. Потеря receipt, незавершённый CAS или template digest mismatch — recovery_required, без guessing/recapture; unresolved journal блокирует новую операцию. Validation failure исключает reload; после partial reload recovery требует validation/reload восстановленной конфигурации. Baseline update принимает только точный собственный delta, сторонний drift не усваивается. Audit failure не даёт successful response; committed без finish остаётся unresolved. Disk durability, kernel mutations и реальное reload поведение **не доказаны memory simulation**.

PHP SiteExecutor/ExecutionResult/BlockedSiteExecutor и site create интегрированы через закрытый gate. Dry-run не вызывает executor. Без dry-run — blocked plan или execution gate, exit 1; ready dry-run — exit 0; invalid input — 2. Старые JSON поля/типы сохранены, добавлено execution=null/blocked. По-прежнему read_only=true и execution_supported=false; нет sudo/subprocess mutation transport. Planner явно показывает public directory/ownership/mode. Help и renderer больше не обещают отсутствия всей executor реализации, а объясняют запрет privileged execution.

Проверки в Laradock workspace84, PHP 8.4.28: **make check PHP_VERSION=8.4 PASS — 69 PHP tests / 1111 assertions**, PHPStan/PHP-CS-Fixer PASS. Python: **84 helper tests (включая 19 executor tests) + 13 installer tests PASS, всего 97**. Failure injection покрывает каждый create step, validation/reload/audit errors, lost receipt/journal persistence, baseline CAS uncertainty/drift, deadlines, concurrent requests, rollback retry, crash, plan drift, missing required evidence, сохранение чужих объектов. PHP integration test реально запускает non-root Python simulation и проверяет IDN paths/identity и YAML serialization round-trip для трёх drivers.

Standalone simulation smoke: 3 drivers PASS. Реальный CLI smoke в workspace84 для пример.рф/Static: с --dry-run exit 1, read_only=true, execution_supported=false, execution=null; без флага exit 1 и execution.status=blocked/reason=plan_blocked. Offline readiness не изменён. Точная non-root VM/contract инструкция: `tests/executor/README.md`. Debian VM mutation integration не запускалась.

**4.4 не объявлен полностью завершённым:** следующий конкретный шаг — review orchestration/templates/recovery contract и реализация реальных adapters с descriptor revalidation, durable journal и строго контролируемым baseline delta; включение только после обязательных approvals и disposable VM failure/recovery tests. Baseline, audit и lock in-memory fixtures не подменяют существующие observers или root-owned production mechanisms. Глобальный roadmap неизменен. V1 helper, ICU binding, installer, sudoers, зависимости, Docker и production не менялись; SSH/sudo/commit/push не выполнялись.

## 4.4 — реальные system adapters, durable journal и baseline CAS (gates закрыты)

Продолжена реализация поверх существующей orchestration. Добавлены `provisioning_storage.py`, `provisioning_filesystem.py`, `provisioning_accounts.py`, `provisioning_process.py`, `provisioning_baseline.py`, `provisioning_system.py`. Реализованы descriptor-based exclusive create, ownership/effective/default ACL, bounded durable journal/state/backup с fsync и atomic replacement, fixed local account commands с exact row verification, process-group deadlines/output limits, exact own baseline delta/CAS и inverse recovery. Root-owned state directory — административная prerequisite, автоматически не создаётся.

В executor добавлена journal metadata phase: restrictive root-owned stage → final ACL/ownership детей перед родителями. Rollback замораживает own ancestors, удаляет только подтверждённые совпадающие ресурсы, после снятия configs восстанавливает service configuration **до удаления UID**. Changed/nonempty/foreign objects сохраняются; потерянный receipt, interrupted metadata/delete/CAS, malformed/orphan storage блокирует следующие операции и требует reconciliation. Account backup не записывается целиком поверх live passwd/shadow. Baseline update не принимает сторонний drift.

`SystemAdapter` не имеет entrypoint, не подключён к helper/CLI и безусловно отвергает activation, включая recovery mutations. Нет ENV/profile/CLI bypass. Existing offline observers, v1 allowlist, ICU binding и mandatory UNKNOWN неизменны. Approvals amd64 ICU, configtest/reload/account-tool closure, authoritative admission и trusted deployment остаются открытыми. is-active не считается доказательством загруженной конфигурации. Чувствительные account backups предназначены только root-owned 0600 storage, не logs/Git/output.

Добавлены tests в `test_system_executor.py` и regression cases в `test_executor.py`: durable reopen/CAS, fsync failure до/после publication, unsafe files/symlinks/hardlinks, parent replacement, effective/default ACL, changed/nonempty rollback, exact NSS delta и profile restore/drift, fixed command allowlist, environment/output/deadline limits, closed gate до syscall, interrupted metadata и порядок reload/UID removal. Native file syscalls tests используют TemporaryDirectory и controlled mount fixture; account runner меняет только fixture files. Production filesystem policy не ослаблена.

Подготовлены `tests/executor/debian-vm.sh` и `DEBIAN_VM.md`: текущий non-root scenario и отдельно закрытая native root crash/reboot acceptance matrix без обхода approvals. **Новые тесты, PHPStan, PHP-CS-Fixer, shell syntax и иные автоматические проверки в этой сессии НЕ запускались**, согласно AGENTS.md и прямому заданию. Предыдущие PASS относятся к прежнему состоянию, не к этим изменениям. Разработчику: `make verify PHP_VERSION=8.4`, затем disposable VM smoke и targeted review.

4.4 остаётся незавершённым до проверок/approvals/native integration. Особые блокеры: реальная durability при crash/reboot, account-tool hooks/backups/side effects и process references, loaded-state postconditions, безопасная независимая установка новых modules/templates и authoritative preflight. Нет изменений production/Docker/installer/sudoers, нет SSH/sudo/commit/push. История документации сохранена append-only.

## 4.4 — ручной verify system adapters

По предоставленному результату разработчика: **make verify — 6/6 PASS, 15 s** для состояния system adapters/durable journal предыдущего этапа. Это ручное подтверждение PHPUnit, PHPStan, PHP-CS-Fixer, helper/installer Python tests и shell syntax; новых количеств tests/assertions не предоставлено. Результат не распространяется автоматически на последующие изменения ниже.

## 4.4 — интеграция authoritative preflight, dispatch и CLI

Добавлены provisioning_authority.py, provisioning_icu.py, provisioning_preflight.py и fixed provisioning_dispatch.py. V2 допускает только site.preflight/site.create/site.recover; root-owned source-only bootstrap без __pycache__, bounded input/output/deadline и audit до чтения stdin. V1 healthcheck/allowlist не расширены; audit имеет backward-compatible optional protocol/transaction fields. SystemAdapter связан с существующими observers, authority и Executor; повторный authoritative preflight выполняется под общим lock, snapshot не используется как write capability.

Mandatory UNKNOWN/conflicts сохранены. Missing document_root parent доказывается только через trusted source absence с явным dependency reason; native create всё равно проверяет созданные parent descriptors. Existing alias/Nginx name checks получили optional approved ICU canonicalizer без расширения grammar. Unknown unsupported cases не подавляются. Baseline CAS остаётся ответственным за own managed configs; immutable native authority не включает изменяемые vhost/pool directories, чтобы второй сайт проходил относительно нового baseline без recapture.

ICU binding подготовлен с fixed canonical library path, versioned symbols, ABI layout/flags/runtime checks и IDNA round-trip; ctypes/dlopen только после verified authority. Root-owned authority описывает host/architecture/masters, hashes/native files, membership, exact links и absent preload. Три code-reviewed pins **остаются None**: amd64 ABI/parity/trust approval, configtest/reload/account-tool closure и execution approval не выданы. Manifest не является доказательством происхождения. Никакой runtime flag/profile boolean не обходит gates.

PHP ProcessProvisioningGateway подключён к CliFactory для preflight и execution: fixed sudo -n argv, controlled env, bounded output/timeout, проверка trusted helper/parents до запуска. Отсутствующий helper сохраняет legacy local planning; unavailable установленный helper не обходится fallback. Planner заменяет только точно сопоставленные UNKNOWN при полном authoritative READY и сохраняет conflicts; неподдержанные UNKNOWN блокируют. Preflight schema/types сохранены с добавлением ready как значения; snapshot=null. Execution сообщает completed/rolled_back/recovery_required/unknown outcome; потерянный ответ не выдаётся за «No changes». Dry-run не вызывает executor.

Подготовлены новые PHP/Python tests: strict allowlist/schema/duplicates, closed approval до native loading/mutations, dependent path proof, сохранение conflict/UNKNOWN, manifest drift, second-site dispatch, recovery correlation, unresolved journal, полный main при stalled stdin/audit failure, bounded gateway и безопасный CLI outcome. Подготовлен tests/executor/approved_vm.py для отдельной reviewed root-owned VM installation: реальные adapters, deterministic failure перед reload, terminal recovery и concurrency без monkeypatch approval. tests/executor/DEBIAN_VM.md дополнен конечными шагами независимого размещения, двух сайтов, rollback/concurrency и cleanup через VM snapshot.

**Новые проверки не запускались агентом** по прямому заданию. Следующий шаг разработчика — `make verify PHP_VERSION=8.4`, затем targeted review и обязательные approvals/native VM verification. Нельзя переносить прежний 6/6 PASS на эту интеграцию. 4.4 implementation интегрирован, но native/production readiness не подтверждены: остаются amd64 approval, closure review, independent helper deployment, crash/reboot и service/account-tool verification. Pins закрыты; production/Docker/installer/sudoers не менялись, SSH/sudo/commit/push не выполнялись. История сохранена append-only.

## 4.4 — исправление fixture authoritative preflight после ручного verify

Ручной `make verify PHP_VERSION=8.4`, лог `20261208-233934-RXI6Qc`: PHPUnit, PHPStan, PHP-CS-Fixer, Python installer и shell syntax PASS; Python helper — 109 tests, 1 failure, 10.878 s. Общая длительность 16 s. Положительный тест `test_missing_descendant_has_explicit_dependency_proof` ожидал READY без подготовленного `/run/site-manager`: обязательная проверка `fs.fpm_socket` корректно возвращала `unknown:parent_missing`.

В fixture AuthoritativeTests добавлен parent managed sockets с явным mode 0755 внутри временного дерева. Общие fixtures и production trust policy не изменены. Добавлен отдельный regression test: отсутствие socket parent сохраняет UNKNOWN/BLOCKED даже при доказанной зависимости document root от будущего exclusive source creation. Проверки после исправления агентом не запускались; результат ожидает ручного `make verify PHP_VERSION=8.4`. Privileged execution gates остаются закрытыми.

## 4.4 — результат повторного verify и исправление PHPStan в тесте

Ручной verify `20261208-234215-pwx8ha`: PHPUnit, PHP-CS-Fixer, Python helper (110 tests, 10.909 s), Python installer и shell syntax PASS; PHPStan FAIL, общая длительность 15 s. Предыдущий сбой fixture устранён. PHPStan обнаружил `staticMethod.alreadyNarrowedType` в ProvisioningDispatchTest: assertNull проверял свойство DTO с объявленным типом null. Проверка перенесена на сериализованный JSON: обязательное наличие ключа snapshot и значение null. Типы DTO, JSON-контракт и application code не изменены. После исправления агент проверки не запускал; требуется ручной `make verify PHP_VERSION=8.4`.

## 4.4 — текущая готовность к approvals и Debian VM integration

По актуальному подтверждению пользователя: ручной make verify — **6/6 PASS**, Python helper — **110 tests PASS**; Security Review — **READY для approvals и Debian VM integration**, blocking findings=0. Реализация executor завершена; все approval pins остаются None, production — v0.3.0.

В tests/executor/DEBIAN_VM.md исправлено устаревшее описание dispatch, подготовлены команды одноразового Debian 13 amd64 Docker build для ICU ABI/parity и порядок ICU/configtest/execution approvals и независимой установки helper на disposable VM. Application code не менялся. Агент не запускал проверки/build, не активировал approvals; amd64 результат и native VM integration — unavailable. SSH/sudo/commit/push не выполнялись. Следующий шаг: разработчик запускает подготовленный amd64 build, передаёт evidence на approvals, затем выполняет VM matrix после отдельного reviewed activation change.

## 4.4 — amd64 ICU evidence подтверждён (2026-12-09)

По результатам пользователя, Debian 13 amd64 Docker и native production x86_64: ICU 76.1 / Unicode 16.0, UIDNAInfo size=16/alignment=4, abi_report_matched=true, php_parity=true, 25/25 vectors PASS, trusted_binding=false, exit 0. Native probe использовал системные ICU/glibc; ARM64 ранее PASS. Это закрывает ожидаемый ABI/parity evidence, но не privileged trust approvals.

В DEBIAN_VM.md добавлены evidence и минимальные команды read-only сбора ARM64 VM authority candidates: native dependencies, config/unit/hook paths, provenance и hashes; окончательная closure требует review фактической VM. Следующий шаг — собрать candidate manifest и unavailable для ICU/commands/execution approvals. Все pins None; native executor VM integration unavailable, production v0.3.0. Application code не менялся, проверки/SSH/sudo/commit/push не выполнялись.

## 4.4 — одноразовый authority candidate collector (2026-12-09)

Пользователь подтвердил первичный discovery disposable aarch64 VM: ICU 76.1-4, glibc 2.41-12+deb13u5, libffi 3.4.8-2, Python 3.13, Nginx 1.26.3, PHP-FPM 8.4.28, systemd 257.13; стандартные FragmentPath, пустые DropInPaths, preload отсутствует, ELF dependencies основных binaries разрешены.

Добавлен tests/executor/collect_authority.py: непривилегированный read-only сбор native/module/config/unit/hook candidates, package ownership, stat/ACL/hash/membership/links; отдельные candidate.json, evidence.json и report.json в новом приватном каталоге. Без загрузки native libraries и без исполнения исследуемых binaries; readelf/ldconfig только discovery. Manifest не approved; semantic closure/provenance/drift остаются UNKNOWN, unavailable и превышения limits сохраняются без обрезки. Exit 2 означает необходимость review, не провал теста. Проверки не запускались; application code/pins неизменны. Следующий шаг — запуск collector на VM и review report, затем уточнение фактической closure.

## 4.4 — реализация Authority Policy v2 (2026-12-09)

По согласованному решению Debian native packages включены в TCB. Authority schema v2 разделяет metadata-only trusted_files и hashed administrative files; сохраняет descriptor ownership/mode/ACL, drift/membership/links/absence, добавляет manifest-aware merged-/usr resolution, loader override и runtime unit override refusal. ICU ABI/IDNA остаётся gated authority. Collector больше не воспроизводит native loader/package closure, выводит administrative candidate и UNKNOWN report. Contract fixture обновлён: package update допускается, administrative drift/untrusted permissions/loader overrides/v1/изменённый usr-merge alias отвергаются.

Executor/journal/rollback/baseline CAS/isolation не менялись. Pins None. Проверки, syntax checks, SSH/sudo/commit/push не запускались. Последние 6/6 PASS и 110 helper PASS относятся к прежнему состоянию; v2 не проверена. Следующий шаг — ручной make verify PHP_VERSION=8.4, затем сбор v2 candidate на disposable VM и review административной closure до approvals.

## 4.4 — изоляция environment authority fixture после verify

Ручной verify `20261209-001627-f9SgA0`: PHPUnit/PHPStan/PHP-CS-Fixer/Python installer/shell syntax PASS; Python helper — 110 tests, 1 error, 10.996 s; всего 16 s. Первый positive authority scenario получил loader_override из унаследованного окружения.

Fixture AuthorityManifestTests теперь задаёт очищенное environment с восстановлением после теста; отрицательный LD_PRELOAD scenario сохранён и проверяет точную причину loader_override. Runtime policy и pins не менялись. Проверки повторно не запускались. Следующий шаг — ручной make verify PHP_VERSION=8.4.

## 4.4 — MEDIUM: общий systemd service.d включён в authority

Добавлено обязательное coverage /etc/systemd/system/service.d: trusted absence либо reviewed membership с hashes содержимого каждого entry (symlink targets разрешаются существующей policy). Membership без content coverage отвергается. Collector собирает этот каталог рекурсивно. Regression scenarios покрывают отсутствие coverage/content и появление, изменение, добавление/удаление drop-in и удаление каталога после approval при неизменном manifest.

TCB policy и pins (None) сохранены. Проверки не запускались; SSH/sudo/commit/push не выполнялись. Следующий шаг — ручной make verify PHP_VERSION=8.4, затем обновление candidate на VM.

## 4.4 — approvals disposable ARM64 VM получены

Пользователь выдал ICU, commands и execution approvals на authority SHA256 `5679792643f6a930672665dde0a5b73b8fdd52878beabb3999ab3ba98afff09f`, machine-id `a0e0847881e044468f9911480d59e01b`, PHP master 8.4. Три APPROVED pins установлены на этот digest. Область допуска — существующая disposable Debian ARM64 VM, не production. Host binding, runtime preflight, drift checks и остальные механизмы безопасности не изменены.

Проверки, перенос и установка не выполнялись; SSH/sudo/commit/push не запускались. Следующий шаг — упаковка reviewed helper/PHP CLI с существующим vendor, перенос через limactl copy, независимая root-owned установка на указанной VM и последующая VM verification. Production не изменён.

## 4.4 — closed-approvals fixture после выдачи VM approvals

Ручной verify `20261209-004314-68DJN3`: PHPUnit/PHPStan/PHP-CS-Fixer/Python installer/shell syntax PASS; Python helper — 110 tests, 1 failure, 10.839 s. test_closed_approvals_do_not_open_native_binding_or_executor ошибочно ожидал approved()==False для реальных уже утверждённых VM pins.

Тест явно задаёт три None pins только в scoped fixture с автоматическим восстановлением. Проверки отказа native binding и executor сохранены. Утверждённые runtime pins, host binding и security policy не изменены. Повторные проверки не запускались; следующий шаг — ручной make verify PHP_VERSION=8.4.

## 4.4 — Debian default vhost: nginx_names_unverified

Первый authoritative VM preflight по сообщению пользователя: authority/ICU/execution/baseline/filesystem/NSS/FPM CLEAR; nginx.domain UNKNOWN для ASCII и IDN. Причина в Nginx.inspect: server_name _ был объединён с отсутствующим/пустым именем и требовал return 444. Штатный Debian default vhost обслуживает static root, поэтому устанавливался uncertain при CLEAR declared_graph. provisioning_preflight корректно передаёт ICU canonicalizer; причина не в ICU.

Минимально отделён exact singleton server_name _: literal non-DNS name не резервирует DNS-домены, return 444 больше не требуется только для этого случая. Проверки listen/дубликатов default endpoints, wildcard/regex/conflicts и unsupported grammar сохранены. Добавлены configuration и authoritative regression scenarios с Debian default vhost для ASCII/IDN, конфликтами, wildcard/regex и двойным default endpoint. Authority/pins и прочие подсистемы не менялись. Проверки не запускались; следующий шаг — ручной make verify PHP_VERSION=8.4 и повторный VM preflight после reviewed helper update.

## 4.4 — исправление useradd shadow 4.17.4 и защищённая диагностика

По upstream shadow 4.17.4 src/useradd.c и lib/getdef.c установлена несовместимость: -K CREATE_MAIL_SPOOL=no вызывает unknown item и E_BAD_ARG (3) до mutation, поскольку CREATE_MAIL_SPOOL относится к /etc/default/useradd, а не login.defs. Аргумент удалён; --system уже исключает mail spool. SUB_UID_COUNT=0/SUB_GID_COUNT=0 поддерживаются и сохранены. Это объясняет наблюдавшийся pending=1; исходный VM stderr был утрачен, прямое подтверждение exit code той попытки unavailable.

FixedProcess сохраняет до 4096 bytes stderr в памяти; в существующий root-only helper-audit.jsonl попадают только exact allowlisted строки (остальное [redacted stderr]), exit/signal/errno, фиксированная причина, action и operation correlation. stdout/argv/exception text не сохраняются. Diagnostics пишутся после process cleanup, в том числе при exhausted process budget; audit failure остаётся fail-closed. Recovery engine не менялся. Regression tests добавлены для argv, redaction/injection/truncation/nonzero/spawn/timeout/output limit и защищённого audit (mode/hardlink/symlink).

Pins/authority policy сохранены. Тесты/syntax checks не запускались; VM не восстанавливалась, installation/SSH/sudo/commit/push не выполнялись. Backup ~/LimaBackups/site-manager-test-before-executor-20261209-005012 содержит disk и VZ metadata; консистентность backup не проверялась. Следующий шаг — ручной verify, остановка VM, сохранение failed instance, восстановление backup, установка reviewed helper и повторный authoritative preflight/site.create. Не сбрасывать pending intent вручную.

## Site Manager Lite — управление сайтами (2026-12-09)

Ветка feature/site-manager-lite. Реализован активный workflow create/list/info/edit/
enable/disable/php/logs/remove. Существующий SiteCreateCommand, Inspector list/info,
DomainName/ext-intl, SiteParameters/Infrastructure, drivers, YAML DTO и installer
переиспользованы. SiteManagementGateway подключён вместо ProcessProvisioningGateway;
старые authority/pins/ICU ctypes/profiles/baseline/transaction engine и parser suite
не вызываются активным CLI. Старый v1 healthcheck и historical tests сохранены.

Новый root-owned bin/site-helper распространяется существующим production bundle,
проверяет release до autoload и принимает ограниченный JSON. Системные операции —
Symfony Process argv с очищенным environment и лимитами. SiteManager: flock,
canonical domain/NSS/path/config conflicts, отдельный system user/group, flat source
web-owned с узкими/default ACL, runtime/tmp/sessions, logs, Nginx/FPM 8.4/8.5,
native configtest/reload и registry последней операцией. Шаблоны перенесены в PHP
с сохранением Laravel front controller, PHP/static policy и FPM ondemand.

Edit меняет PHP/existing document root; Laravel только public, driver/domain
сохраняются. Disable снимает HTTP link и сохраняет pool. Logs — bounded tail без
follow, с отказом для symlink/hardlink. Remove требует подтверждения домена,
данные удаляются только при --purge: source/runtime через непривилегированного
владельца, logs из защищённого каталога, mounts отвергаются. UID/group сохраняются
даже после purge до ручного завершения старых процессов и удаления администратором.

Перед mutation создаются root-only backups и sites.pending. Ошибка восстанавливает
configs/links и при необходимости перезагружает прежние настройки. Interrupted/
failed restore/partial purge блокирует следующие операции; автоматического crash
recovery нет. Аккаунты и новые каталоги после неудачного create не удаляются.
Ручные config edits и legacy registrations требуют ручной миграции; импорт не добавлен.
Installer создаёт отсутствующие базовые каталоги и tmpfiles policy для /run/site-manager;
не меняет чужие объекты, sudoers, Laradock или scripts/php-switch.py.

Добавлены PHPUnit scenarios: static/IDN lifecycle и второй сайт, Laravel ACL argv,
PHP switch, edit/logs, restore после configtest/reload failures, failed restore marker,
symlink/manual config/wildcard conflicts, remove confirmation/mounted purge refusal,
fixed gateway argv/JSON и неизвестный результат при потере ответа. Системные команды
заменены fake; файловые операции — только temporary trees. Обновлены renderer tests,
AGENTS, ARCHITECTURE, DECISIONS, SECURITY, COMMANDS и DEPLOYMENT. Existing make verify
автоматически включает новые PHPUnit tests; его набор проверок сохранён.

Проверки, линтеры, syntax checks, PHP, Docker/VM, SSH, sudo, commit/push агентом
не запускались. Текущие результаты verify и Debian integration: unavailable.
Прошлые PASS относятся к complex executor и не подтверждают эту реализацию.
Следующий шаг разработчика: `make verify PHP_VERSION=8.4`; затем независимый review,
установка выбранного commit штатным installer на существующую site-manager-test VM
и acceptance из docs/DEPLOYMENT.md. Production не изменён. Git/Composer/Artisan,
SSL, БД/Redis, deployment и остальные будущие функциональные блоки не реализовывались.

## Site Manager Lite — форматирование после ручного verify (2026-12-09)

Ручной verify `20261209-121335-6tdMOK`: PHPUnit, PHPStan, Python helper,
Python installer и Shell syntax PASS; PHP-CS-Fixer FAIL, всего 16 s.
По lint.log исправлено форматирование двух match-выражений в SiteManager.php;
поведение не изменено. Проверки повторно агентом не запускались.
Следующий шаг разработчика: `make lint PHP_VERSION=8.4`; Debian integration
по-прежнему unavailable.

## Site Manager Lite — типизация журнала fake-команд после verify (2026-12-09)

Ручной verify `20261209-121428-9SdWae`: PHPUnit, PHP-CS-Fixer, Python helper,
Python installer и Shell syntax PASS; PHPStan FAIL, всего 16 s.
PHPStan сохранял сужение calls до пустого массива после прямого присваивания в тесте,
не учитывая запись через внедрённый runner внутри SiteManager. Сброс перенесён
в LifecycleCommands::resetCalls(); проверка двух reload при восстановлении сохранена.
Production-код не изменён. Повторные проверки агентом не запускались.
Следующий шаг разработчика: `make verify PHP_VERSION=8.4`.

## Site Manager Lite — блок управления сайтами завершён (2026-12-09)

По результатам разработчика: `make verify PHP_VERSION=8.4` — все 6 проверок PASS.
На существующей Lima VM site-manager-test (Debian 13, aarch64) восстановлена копия
до старого executor; прежний instance сохранён отдельно. Старый тестовый каталог
/opt/site-manager перенесён в /opt/site-manager.before-lite. Штатный installer
установил commit 50b492a85f6a8ba5e9815ee0a0346fc4918aa9f5, exit code 0.

Базовый smoke create/list/info/disable/enable/remove --purge прошёл. Расширенная
приёмка пользователя завершилась `SITE_MANAGER_LITE_ACCEPTANCE=PASS`:
- Laravel driver с кириллическим доменом и нормализацией в Punycode; HTTP fallback
  на тестовый front controller, запись из FPM в storage/framework/cache и bootstrap/cache.
- PHP 8.4 и Static: ожидаемые HTTP-ответы через curl внутри VM.
- Runtime читает свои исходники и .env, но не изменяет их и не создаёт файлы в source;
  tmp/sessions writable; www-data не читает .env; проверенные межсайтовые чтение
  секретов и запись в Laravel storage запрещены. Проверено наследование ACL
  для созданного web каталога storage/framework/cache.
- Повторное создание отклонено именно по конфликту существующего ресурса.
- Все три тестовых сайта удалены с --purge; отсутствие source/runtime/logs,
  registry, Nginx configs/links и FPM pools подтверждено сценарием.

Блок управления сайтами закрыт в согласованном объёме. Границы evidence: Laravel
framework не устанавливался — проверен драйвер с тестовым front controller.
PHP 8.5 отсутствует и не устанавливался; native переключение 8.4/8.5, edit/logs,
rollback при системных отказах и reboot в этой VM-приёмке не проверялись (unavailable).
Unit tests не заменяют эти native сценарии. UID/group и конфигурационные backups
после удаления сохраняются; автоматического crash recovery нет. CLI пока выводит
версию 0.3.0; установленная реализация идентифицирована по указанному commit.

В этой сессии агент изменил только PROGRESS.md, append-only. Код, архитектура
и production не изменены; агент проверки и команды на VM не запускал.
Следующий шаг — отдельное задание на следующий функциональный блок
(MariaDB, Redis, Git/deployment, SSL, Queue/Scheduler); автоматически не начинать.

## Application Deployment — реализация блока 2 (2026-12-09)

Добавлены все действия фиксированного CLI Contract: db create/info/import/export/
password/remove; redis create/info/clear/password/remove; git setup/info/pull;
deploy; env edit/check; dns check; ssl issue/info/renew/remove; queue enable/disable/
status/restart/logs; scheduler enable/disable/status/logs. ApplicationCommand
использует существующие renderer/gateway, поддерживает JSON, dry-run, интерактивные
repository/email/editor/confirmation. Новых пользовательских команд не добавлено.

Существующий SiteManager dispatch/lock/registry/helper/installer переиспользован.
ApplicationDeployment работает под прежним sites.lock; metadata/secrets и backups —
root-only apps/DOMAIN вне YAML/Git. SiteCommandRunner.execute передаёт stdin,
controlled env/cwd и скрывает stderr. bin/site-data потоково вызывает штатные
mariadb/mariadb-dump под runtime UID, credentials в временном client file 0600.
DB/schema/user из identity, grants только своей схемы, SQL identifiers экранированы.
Redis ACL для 6379/6380 с отдельными passwords, key/channel prefix, запретом FLUSH и
административных команд; clear — SCAN/UNLINK с проверкой prefix, credentials — stdin
или private admin file/REDISCLI_AUTH, не argv. Удаление/import требуют confirmation.

Git deploy keys создаются web вне source; verified SSH host key и read-only права
на Git provider — административные prerequisites. Flat checkout, pull --ff-only,
отказ tracked env/dirty working copy; Composer install и optional npm ci/build — web.
Выбранный PHP также задаётся дочерним scripts через protected PATH alias. Artisan,
config/migrations/caches и фоновые задачи — runtime UID; cache:clear/optimize:clear
не вызываются. env check загружает реальную Laravel config от runtime UID, проверяет
DB и оба Redis connections/probe keys; secret values не выводит. Deployment выполняет
healthcheck через loopback с Host/SNI, управляемые consumers останавливает на время
изменения кода и перезапускает после успешных шагов.

TLS расширяет прежний шаблон optional flags, обычный HTTP не изменён. Certbot
webroot — root-owned acme directory; nginx -t/reload, HTTP redirect, renewal timer
и фиксированный deploy hook. Queue/scheduler используют systemd service/timer,
runtime UID, выбранный PHP, resource limits и journald. SiteManager учитывает TLS
при сравнении шаблонов; смена PHP требует отключить активные units, удаление сайта
требует предварительно убрать прикладные ресурсы. Инспекция PHP без смены разрешена.

Добавлены tests/ApplicationDeploymentTest.php: весь contract dry-run, SQL grants/
stdin/secrets/transfer UID, Redis ACL/prefix/foreign-key refusal, redaction/partial
failure marker, deploy UID/PHP и запрет cache:clear, tracked env refusal, TLS и units,
confirmation/editor redaction, request allowlist и non-root transfer invalid input.
Обновлены AGENTS/ARCHITECTURE/DECISIONS/COMMANDS/DEPLOYMENT; порядок настройки,
Laravel Redis mapping, recovery и native acceptance — APPLICATION_DEPLOYMENT.md.

Проверки, линтеры, syntax checks, SSH, sudo, VM/Docker, commit/push агентом не запускались.
Новые verify и native acceptance — unavailable. Предыдущие 6/6 PASS и VM acceptance
относятся только к завершённому блоку 1. Production не изменён. Блок 2 реализован,
но эксплуатационная готовность пока не подтверждена проверками разработчика.

Ограничения: приложение должно поддерживать отдельные Redis cache/persistent env
variables; CLI не переписывает config/database.php репозитория. SQL import/migrations,
Redis clear, Git/Composer/build не имеют автоматического rollback; partial failure
оставляет sites.pending и backups для ручного восстановления. Secrets/private keys/
backups не удаляются общей retention. DB export по умолчанию не включает routines/
events; SQL import файл должен читаться runtime UID. SSL — один canonical domain,
DNS/публичный HTTP и Git provider setup вручную. Dry-run — intent, не external readiness.
Следующий шаг разработчика: `make verify PHP_VERSION=8.4`, затем review и native
цепочка APPLICATION_DEPLOYMENT.md на существующей VM (PHP 8.5 специально не ставить).

Дополнение к блоку 2: Laravel deploy с миграциями также требует явного подтверждения
домена (либо --skip-migrations); отказ происходит до mutations/pending marker.
Добавлен соответствующий regression test. Redis SELECT оставлен для handshake
стандартных клиентов; env check требует DB 0, clear работает в DB 0, ACL prefix
ограничивает keys независимо от выбранной DB. Проверки не запускались.

## Блок 2 — исправления первого verify (2026-12-09)

По логу разработчика `20261209-165553-MTPgcU`: PHPUnit — 1 failure из 104 tests,
PHPStan — 11 ошибок, PHP-CS-Fixer — один форматируемый вызов; Python helper,
Python installer и Shell syntax — PASS. Тест deployment теперь отличает штатную
проверку наличия executable через test от исполнения Git/Composer/npm и сохраняет
проверку UID для реальных вызовов. Убрано бессодержательное assertTrue(true).
Добавлены явные проверки строковых типов перед строковыми функциями; тип data
учитывает числовые ключи Redis-портов без изменения JSON. Вызов execute оформлен
по diff PHP-CS-Fixer. Проверки агентом не запускались; результат исправлений пока
не подтверждён. Следующий шаг: разработчик повторяет `make verify PHP_VERSION=8.4`.

## Блок 2 — verify PASS и подготовка VM acceptance (2026-12-09)

Разработчик подтвердил `make verify PHP_VERSION=8.4`: 6/6 PASS после исправлений.
Подготовлен docs/VM_ACCEPTANCE.md: обновление штатным installer из commit через
limactl copy, пакеты MariaDB/Redis, cache 6379 и persistent/AOF 6380, минимальный
Laravel 12 с /up и двумя Redis connections, локальный Git через имеющийся sshd VM.
Сценарий включает DB roundtrip, реальные Redis ACL отказы/clear isolation, job и
scheduled callback с UID-маркерами, fast-forward deploy, HTTP и поиск literal
secrets в registry/tracked files/logs/argv. Никаких внешних Git credentials.
Код Site Manager не изменён. Команды установки, sudo/SSH, commit/push и проверки
агентом не выполнялись; native PASS пока отсутствует. Installer требует commit,
текущее рабочее дерево содержит незакоммиченные изменения; сохранить их должен
разработчик. Следующий шаг — выполнить сценарий на существующей site-manager-test.
После PASS — подготовка первого production deployment; публичный DNS, реальный
Let's Encrypt/renewal и внешний read-only deploy key проверяются там отдельно.
Блок 3 не начинать.

## Блок 2 — VM acceptance остановлена (2026-12-09)

По предоставленному логу native acceptance FAIL: установленный CLI не имеет
команд блока 2; Redis 6380 недоступен. MariaDB и Redis 6379 запущены, fixture
Laravel создан, локальный Git fetch остановлен dubious ownership. Тестовый сайт
затем удалён. Напечатанный финальный PASS недействителен: выполнение продолжалось
после ошибок. Точная причина отказа Redis требует journal и unit configuration.
Исправлены ошибки инструкции VM_ACCEPTANCE.md: явные ACL filenames вместо glob
из непривилегированного shell, передача локального Git через bundle вместо доступа
к чужому working copy, PHP probes через -r вместо повторного открытия /dev/stdin.
Блоки изолированы subshell с errexit, общая автоматическая печать PASS убрана.
Site Manager code не изменён; команды/проверки агентом не запускались. Следующий
шаг — подтвердить commit установленной release/переданного bundle и получить
journal Redis persistent; затем продолжить с сохранёнными ресурсами. Production
и блок 3 не начинать.

## VM: блок 2 установлен, причина отказа Redis определена (2026-12-09)

Разработчик подтвердил BLOCK2_INSTALL=PASS. По journal Redis persistent не мог
создать AOF: ProtectSystem=strict штатного unit разрешает /var/lib/redis, но
конфигурация использует /var/lib/redis-persistent. В инструкции добавлен узкий
ReadWritePaths drop-in для этого каталога без отключения sandbox. Persistent ACL
оказался root-owned; для ACL SAVE требуется redis owner (явные имена файлов).
Команды исправления выполняет разработчик; Redis/native acceptance PASS ещё нет.

## VM: Redis PASS, исправление локального Git forced command (2026-12-09)

Разработчик подтвердил REDIS_INSTANCES=PASS: persistent 6380 AOF everysec,
noeviction. Создан app-acceptance2.test, git setup завершён. Git pull остановлен
с recovery_required; ls-remote тем же ключом показывает fatal: bad argument.
Причина инструкции: git-shell требует quoted path в forced git-upload-pack.
Исправлено quoting в VM_ACCEPTANCE.md. Working copy: unborn master, bare main
существует (d46db1c). Pending marker не удалять без проверки operation/domain
и отсутствия checkout/изменений; после исправления доступа сохранить marker
в backup и повторить pull. Native acceptance блока 2 ещё не завершена.

## Блок 2 — функциональная приёмка завершена (2026-12-09)

По результатам разработчика блок Application Deployment принят на существующей
Lima VM site-manager-test (Debian 13, PHP 8.4). Проверенная release Site Manager:
fc0f34ebcc653e47ca1cbdc097936d313d3c0995; `make verify PHP_VERSION=8.4` — 6/6 PASS.
Тестовый Laravel 12: app-acceptance2.test, локальный Git через SSH VM. Подтверждены:

- LOCAL_GIT_PULL=PASS, LARAVEL_DEPLOY_HTTP=PASS: checkout, env, Composer/migrations/
  caches, подключения MariaDB и обоих Redis, HTTP /up=200.
- DB_REDIS_ACCEPTANCE=PASS: SQL import/export roundtrip, Redis credentials,
  отказ чужих keys/channels, запрет FLUSH через ACL DRYRUN, clear своего prefix.
- QUEUE_SCHEDULER_ACCEPTANCE=PASS: реальные job и timer, UID-маркеры runtime user.
- REDEPLOY_ACTIVE_SERVICES=PASS: новый commit, fast-forward и HTTP revision,
  сохранение APP_KEY, работа queue/scheduler после deploy, повторные UID-маркеры.
- SECRET_INSPECTION=PASS и FINAL_ACCEPTANCE_CHECKS=PASS: права secret files,
  отсутствие literal известных секретов в проверенных tracked files, registry,
  CLI output, логах/journal и текущих argv; отсутствие sites.pending.

Пределы приёмки: поиск literal secrets не доказывает отсутствие закодированных
утечек; UID завершившихся коротких процессов не восстанавливался. PHP 8.5,
frontend build, rotations и дополнительные failure scenarios не подтверждены
этой VM-приёмкой. Публичный DNS, реальный Let's Encrypt/renewal и внешний
read-only deploy key остаются проверками первого production deployment.
Тестовый app-acceptance2.test и фоновые службы после проверки оставлены на VM;
последующее удаление пока не подтверждено. Все команды выполнял разработчик;
агент не запускал проверки/SSH/sudo/commit/push. Production не изменён.

Следующий этап — только первый production deployment, блок 3 не начинать:
1. Получить домен/IP, SSH repository/branch, PHP version, healthcheck, необходимость
   frontend build; уточнить новый сайт или перенос, наличие БД/uploads/APP_KEY.
2. Подготовить конкретный runbook по APPLICATION_DEPLOYMENT.md и штатному installer
   для принятой release. Сначала read-only inventory production: версии, свободное
   место, текущая установка CLI, конфликты путей/домена, DB/Redis ACL и службы,
   Certbot timer, DNS A/AAAA и доступность HTTP/HTTPS. Профиль SERVER.md не является
   результатом актуального обследования; существующий sandbox.test не пересоздавать.
3. До изменений сохранить текущие конфигурации/CLI, при переносе — данные и
   исходный APP_KEY; определить ручной возврат, поскольку flat deploy и миграции
   не имеют автоматического rollback. Не менять существующие Redis profiles
   по VM-рецепту и не переносить её admin nopass в production.
4. Подготовить verified SSH host key и внешний read-only deploy key, Laravel
   Redis mapping и env без передачи секретов в чат; выполнить HTTP deployment,
   затем DNS/SSL, проверить HTTPS и штатное renewal (--dry-run Certbot), включить
   queue/scheduler и повторить health/UID/secret checks. При переносе отдельно
   согласовать переключение трафика и остановку старых consumers.

До получения параметров первого сайта production-команды не выполняются.

## Исправление форматирования Inspector (2026-12-10)

По логу разработчика 20261210-002132-oJUzta: PHPUnit, PHPStan, Python helper,
Python installer и Shell syntax — PASS; PHP-CS-Fixer — FAIL. В Inspector.php
заменены табы на пробелы в блоке privileged configuration validation согласно
diff линтера. Текст диагностики и поведение сохранены. Проверки агентом не
запускались; следующий шаг — `make verify PHP_VERSION=8.4` у разработчика.

## Форматирование проверки FPM pools (2026-12-10)

В verify 20261210-003246-QsheAL пять проверок PASS; PHP-CS-Fixer указал только
отступы нового блока инвентаризации FPM pools в SiteManager.php. Применён diff
линтера: табы заменены пробелами без изменения логики пользователя. Проверки
агентом не запускались. Следующий шаг: `make verify PHP_VERSION=8.4`.

## Nuxt/Nitro для remont.stepanovpavel.xyz (2026-12-19)

Локально добавлен драйвер nuxt без PHP-FPM. Создание готовит Nginx и unit,
первый deploy запускает Nitro через отдельный Unix-сокет. Git и npm выполняет
web, Node читает .env от runtime UID. Использованы прежние registry, helper,
lock, backup, SSL и healthcheck. Добавлены тесты мастера, lifecycle, отката
конфигурации и повторного deploy с подменёнными системными командами.

Ограничения — npm с package-lock.json, системный Node с --env-file, Nitro
node-server с NITRO_UNIX_SOCKET. Сборка в рабочем каталоге временно останавливает
службу. При сбое проверить sites.pending и journal. Инструкция в разделе Nuxt
документа APPLICATION_DEPLOYMENT.md. Проверки агентом не запускались, production
не изменён. Следующий шаг разработчика — make verify PHP_VERSION=8.4 и проверка
на Debian с реальным проектом, включая доступ Nginx к сокету, повторный deploy,
отключение/включение и HTTPS. Нужны URL, ветка, package manager и engines проекта.

## Nuxt — исправления после verify (2026-12-19)

В запуске разработчика 20261219-011859-bJw8DQ четыре проверки прошли.
Для PHPUnit добавлен отсутствующий каталог логов тестового сайта. Проверки
безопасности путей сохранены. По замечанию PHPStan убрана избыточная проверка
пути unit на null. Следующий шаг — повторить `make verify PHP_VERSION=8.4`.
Агент проверки не запускал.

Разработчик подтвердил 6/6 PASS после исправлений. На production подтверждены
Node.js 24.24.0 и npm 11.21.3 в /usr/bin, поддержка --env-file. Следующий шаг —
включить NuxtDriver.php в commit, обновить CLI штатным installer, проверить
dry-run и создать remont.stepanovpavel.xyz. Создание и запуск Nitro пока не
подтверждены. Сборка приложения и HTTPS проверяются отдельно.

### 2026-12-19 — Nuxt в frontend/

На production подтверждены создание remont.stepanovpavel.xyz, DNS и Git pull
(dc89c41). В корне нет package.json. Добавлен выбор frontend/ при отсутствии
корневого package.json, обновление существующего unit при deploy и тесты
повторной сборки и отказа при симлинке. Git и .env остаются в корне.
Проверки изменения агент не запускал. Далее — make verify PHP_VERSION=8.4,
проверка frontend/package-lock.json и scripts.build, обновление Site Manager,
первый deploy и проверка HTTP перед HTTPS.

В make verify прошли 5/6 проверок. Единственный сбой PHPUnit — тест frontend
проверял cwd также у test -x для npm и Node. Проверка cwd ограничена запусками
npm и Node через runuser. Повторный make verify PHP_VERSION=8.4 ожидается.

### 2026-12-19 — ACL сокета Nitro

Разработчик подтвердил 6/6 для frontend. Первый deploy дошёл до HTTP 502:
Nitro запущен, но mask::--- на server.sock блокирует www-data. Добавлен
ExecStartPost от runtime UID с ожиданием сокета и установкой ACL. Следующий
deploy обновляет точные прежние шаблоны unit. Добавлена проверка миграции.
Новые проверки не запускались. Далее — восстановить ACL текущего сокета,
проверить HTTP и согласовать sites.pending, выполнить make verify, обновить
Site Manager и проверить повторный deploy и перезапуск перед HTTPS.
