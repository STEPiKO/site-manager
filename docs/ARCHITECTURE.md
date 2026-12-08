# ARCHITECTURE

Console → Inspector → ProcessRunner/FileReader → локальные адаптеры. Constructor DI позволяет подменить инфраструктуру. Сейчас только чтение, без контейнера зависимостей. Дальнейшие application services разделяются по операциям; configuration objects и DTO должны появиться вместе со строгой схемой конфигурации. Symfony Lock, Filesystem, Finder, YAML, Twig и Monolog установлены, но пока не задействованы.

Результаты представлены InspectionResult, сайт — SiteConfiguration. ConfigurationRepository читает строгую YAML-схему без загрузки объектов. Monolog используется для событий завершения; stderr позволяет внешнему сборщику сохранять журнал без записи инфраструктуры самим CLI.

Presentation отделён в ResultRenderer: получает InspectionResult и использует SymfonyStyle/Table. Сбор системных данных остаётся в Inspector/Discovery; renderer не выполняет инфраструктурные операции. JSON сериализуется отдельно от человекочитаемого вывода.

ServiceProbe собирает runtime/startup без изменения служб. Discovery использует readlink только для сопоставления деклараций enabled, не для выполнения или загрузки пользовательского кода. Старые JSON-поля сохранены, детализация добавляется отдельными полями.

PrivilegeGateway принимает типизированный PrivilegeRequest и возвращает PrivilegeResponse. Production adapter использует Symfony Process с фиксированным argv sudo -n/python3 -I/helper.py и JSON stdin; FakePrivilegeGateway используется unit-тестами. Ответы ограничены размером и схемой, timeout/nonzero/malformed различаются. Inspector получает gateway через constructor DI и добавляет helper-проверки в diagnostics doctor без удаления старых JSON-полей. Helper распространяется независимо и не входит в production bundle PHP.

## v0.4.0, этап 4.1: domain model и read-only planner

`Application/Provisioning`: SiteParameters нормализует domain/driver/PHP version и валидирует относительный document root; SiteInfrastructure вычисляет фиксированные пути. Переиспользуется SiteConfiguration для доменной проверки и модели реестра. SiteDriver/DriverRegistry содержит только LaravelDriver, PhpDriver и StaticDriver; старые значения driver в YAML repository остаются совместимыми, но не доступны для нового provisioning.

ProvisioningPlanner получает ProcessRunner/FileReader через DI, использует ConfigurationRepository и Discovery для существующих деклараций. Inspector не меняется: planner не является CLI-командой и не превращает вывод диагностики в команды изменения. ProvisioningPlan, PlanOperation и PlanCheck — readonly; типы операций/состояний — enums. План содержит preconditions, вычисляемый список conflicts и warnings. В нём нет timestamp, случайных идентификаторов или shell-команд; порядок стабилен. isReady=false при любом conflict/unknown.

Проверяются целевые source/runtime/log/registry/vhost/pool/socket paths, предки без следования symlink, существующие системные identity, Nginx domain/root и FPM name/user/socket. Успешная NUL-separated enumeration родителя позволяет подтвердить отсутствие конкретного файла; ошибки дают unknown. NSS enumeration и ограниченный статический Discovery не доказывают глобальное отсутствие конфликтов: соответствующие preconditions остаются unknown. До executor нужна авторитетная повторная проверка под блокировкой.

Для PHP-драйверов проверяются фиксированные CLI/FPM binaries с -n, без загрузки php.ini; версия и fpm-fcgi должны совпасть. Это не проверка работающей службы или ресурсной ёмкости. Static не требует PHP/FPM и не выполняет эти probes. Глобальный process.max=4 из серверного профиля — baseline, не измеренный свободный бюджет.

### IDN перед этапом 4.2

Единая readonly DomainName хранит canonical ASCII (`ascii`) и Unicode для отображения (`unicode`). Используется ext-intl/ICU: UTS #46, non-transitional processing, STD3, BIDI/CONTEXTJ, проверка errors и обратного преобразования Punycode. Все lookup через Inspector, ConfigurationRepository, SiteConfiguration и Discovery нормализуют домен. SiteParameters хранит DomainName и совместимое строковое поле domain=ASCII; naming и SiteInfrastructure используют только ASCII. Существующие YAML/JSON-поля сохраняют типы, ASCII-домены не меняются; Discovery сохраняет исходные server_names и добавляет canonical_server_names. Renderer преобразует имена для отображения, а не для инфраструктуры.

Repository читает единственную совпадающую регистрацию, включая legacy Unicode filename, без записи/переименования. Несколько эквивалентных регистраций — ошибка неоднозначности. Planner обнаруживает эквивалентные Unicode/Punycode/case aliases среди source/runtime/log/Nginx/registry paths и деклараций; ресурс считается конфликтом, недоступная инвентаризация — unknown. Полнота проверки includes/NSS остаётся ограничением этапа 4.1.

### Security review 4.1/4.1.1: document root и registry lookup

SiteConfiguration поддерживает необязательное YAML-поле `document_root`. Новые SiteParameters всегда задают безопасный относительный подкаталог (default public), а registry operation использует SiteConfiguration::registryData(), включая document_root. toYaml()/fromArray() обеспечивают round-trip. Старые YAML без поля сохраняют documentRoot=null (не задан), старое поле path остаётся source path; сериализация не добавляет неявный root. Существующие файлы не переписываются. Это заменяет прежнее ограничение о невозможности сохранить custom root.

DocumentRoot централизует lexical validation: source root (`.`), absolute/traversal, скрытые компоненты и пересечения с app/bootstrap/config/database/routes/storage/vendor/node_modules/tests/private/secrets/keys/runtime/logs запрещены. Laravel — только public; PHP/Static — относительный подкаталог. Проверка не доказывает безопасность фактического содержимого или symlinks.

ConfigurationRepository::lookup возвращает RegistryLookup с RegistryState found/absent/unavailable/invalid. FileReader::entries возвращает null при недоступном/небезопасном каталоге, отдельный список — при успешном чтении. Absence устанавливается только после успешной инвентаризации, читаемый валидный YAML даёт found; нечитаемый файл/ссылка/dangling symlink — unavailable; некорректный YAML или неоднозначные IDN aliases — invalid. Совместимый site() сохраняет прежний nullable return, но provisioning использует только явный lookup. Discovery и site list не выводят отсутствие на основе неудачного чтения. Старые JSON-поля и типы сохранены, document_root добавлен как nullable string.

### Этап 4.2 — CLI & Dry-run

SiteCreateCommand — тонкий Symfony Console adapter: аргументы/мастер → SiteParameters → SitePlanner → ProvisioningPlan → существующий ResultRenderer. ProvisioningPlanner реализует узкий SitePlanner interface: production сохраняет preflight этапа 4.1, тесты могут предоставить контролируемый immutable READY/BLOCKED план без подмены системной инфраструктуры или исполнения. Внешнего CLI-способа обойти preconditions нет.

ProvisioningPlan::toArray сериализует enum-backed операции/checks в стабильные scalars/arrays; command добавляет JSON envelope schema_version=1, mode=plan, read_only=true, execution_supported=false и ошибки. JSON-форма общая для успеха/blocked/ошибок, но site/infrastructure/readiness nullable при отсутствии плана. Старый InspectionResult/ResultRenderer переиспользован. Renderer выводит план и настройки операций, не запрашивая системных данных.

Inspector::inspect('php') используется только для interactive/completion choices, без вызова privileged gateway. Явные параметры проверяет SiteParameters, наличие PHP/FPM — существующий planner. --dry-run — явное намерение пользователя в метаданных, не переключатель исполнения. JSON/quiet/noninteractive/non-TTY никогда не вызывают questions. Обработка parse errors нормализована для create в invalid/code 2 без изменения поведения других команд.

## 4.3.1 — исследование Protocol v2 & IDNA (реализация остановлена)

Предполагаемый v2 остаётся отдельным codec/DTO для site.preflight; v1 helper.healthcheck и рабочий PrivilegeGateway не изменены. Схема request: version/operation/parameters(domain_ascii, driver, php_version, document_root)/dry_run; response: version/status/correlation_id/policy_version/readiness/checks/snapshot. Strict duplicate/type/size validation и собственные bounded limits требуются до реализации. Профиль debian13-managed-v1 пока является проектом, не активной policy. В 4.3.1 authoritative READY запрещён независимо от status=ok.

Исследован C API ICU 76.1: uidna_openUTS46, uidna_close, uidna_nameToASCII_UTF8, uidna_nameToUnicodeUTF8; binding должен задавать argtypes/restype, фиксированный буфер, проверять возвращённую длину, UErrorCode и UIDNAInfo.errors, выполнять ASCII→Unicode→ASCII round-trip. UIDNAInfo из исходника содержит int16 size, два UBool, uint32 errors и два int32 reserved; ожидаемый layout требует отдельной проверки на amd64/ARM64. Символы должны быть закреплены за _76 без fallback, runtime version — 76.1; flags задаются явно (STD3, BIDI, CONTEXTJ, nontransitional для обоих направлений), а не через изменявшийся UIDNA_DEFAULT. Источник: https://raw.githubusercontent.com/unicode-org/icu/release-76-1/icu4c/source/common/unicode/uidna.h . Это проверка API по исходнику, не доказательство ABI на целевой VM.

Дальнейшая реализация остановлена до определения доверенной цепочки загрузки ICU (SECURITY). Новая инфраструктурная модель пока не внесена в PHP: ожидаются Nginx {canonical-domain}.conf с проверкой legacy имён и logs root:adm 0750. Не считать текущие операции planner уже соответствующими этой новой модели.

## 4.3.1A/4.3.1B — offline protocol и эксперимент ABI

Границы A/B подтверждены пользователем: A — offline v2/independent parameter validation; B — непривилегированный ICU harness без допуска binding в production. PreflightRequest/Response/Check и PreflightCodec отделены от старых PrivilegeRequest/Response/Gateway; никаких union-dispatch или вызовов site.preflight из CLI нет. Python helper/preflight_protocol.py не импортируется установленным helper. v1 schema, limits и allowlist неизменны.

Профиль debian13-managed-v1: request version=2/operation=site.preflight/parameters={domain_ascii,driver,php_version,document_root}/dry_run; exact fields/types, duplicate decoded keys rejection, лимиты 8192 bytes request, 65536 response, depth 16, 128 checks. Response: version/status/correlation_id (32 lowercase hex)/policy_version/readiness/checks/snapshot. Check содержит id/state/reason_code/evidence; идентификаторы ограничены, check ids уникальны. На этой стадии readiness только blocked, snapshot только null, evidence только пустой list; это reserved поля, не фиктивные наблюдения. ok означает успешную offline обработку. Будущее расширение snapshot/evidence требует отдельного согласования schema, а не молчаливого приёма неизвестных объектов.

Python самостоятельно проверяет lowercase ASCII syntax, длины, driver, PHP version, безопасный relative root и вычисляет SHA256 identity/фиксированные paths. ASCII syntax проверяется независимо; A-labels требуют ICU и получают unknown, включая лексически корректный malformed Punycode. Это не успешная IDNA-валидация. PHP DTO дополнительно использует существующий DomainName. До trusted binding наборы ошибок decoder могут отличаться, но Python не выдаёт READY или подтверждение IDN. Обе стороны не принимают username, socket, path или command от клиента.

SiteInfrastructure/Planner обновлены: Nginx {canonical-domain}.conf, legacy filename/Unicode aliases остаются conflicts; logs root:adm 0750. Реальных изменений ФС нет. B реализован как tests/idna/icu_abi_probe.c + icu76_harness.py + php_vectors.php + shared vectors.json. Команды и границы результата — tests/idna/README.md.
