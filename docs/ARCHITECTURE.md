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
