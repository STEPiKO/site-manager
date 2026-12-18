# ARCHITECTURE

## Действующая архитектура Site Manager Lite

Диагностика: Console → Inspector → ProcessRunner/FileReader. Управление:
существующий SiteCreateCommand и SiteManageCommand → SiteManagementGateway →
`sudo -n -- /usr/bin/php8.4 /opt/site-manager/current/bin/site-helper` → SiteManager.
Constructor DI сохраняется. SiteParameters, DomainName/ext-intl, SiteInfrastructure,
DriverRegistry и SiteConfiguration переиспользуются; list/info остаются в Inspector.
SiteTemplates переносит существующие Nginx/FPM настройки в PHP без Python ICU.

Helper принимает только параметры операции, пересчитывает пути и шаблоны, проверяет
root-owned release до autoload. Debian packages, системные ini/includes/modules и
конфигурации входят в административную доверенную базу. Ни сайт, ни web checkout
не загружаются в root-процесс. SiteCommandRunner использует Symfony Process argv,
очищенное окружение, timeout и ограничение вывода; сырой config dump не выдаётся CLI.

SiteManager сериализует операции flock в `/var/lib/site-manager/sites.lock`.
Create повторяет preflight под lock: canonical aliases, NSS, существующие ресурсы,
штатные nginx -T/php-fpm -tt, доступность нужных служб. Nginx literal/wildcard names
проверяются по dump; regex/dynamic names требуют ручной настройки, универсального
парсера нет. Конфигурации готовятся через atomic rename, затем configtest всех
затронутых FPM masters и Nginx, reload, YAML registry последней операцией.

Перед изменением сохраняются root-only `site-backup-{id}` (manifest + `.bak`) и
`sites.pending`. Ошибка восстанавливает прежние конфигурации и links, затем повторяет
configtest/reload при необходимости. При неполном восстановлении/обрыве новые
операции блокируются до ручного разбора. Это не crash-safe transaction engine:
нет автоматического recovery, account rollback или гарантии loaded-state при crash.
Новые аккаунты/каталоги после неудачного create сохраняются для осмотра.

Source принадлежит web, runtime identity получает r-x/default ACL; Laravel storage
и bootstrap/cache — rwx. Nginx получает traversal ancestors и чтение public,
`disable_symlinks on`. Runtime tmp/sessions принадлежат отдельному пользователю.
Mutable source/runtime очищаются через runuser их владельца; purge отвергает mounts,
не следует symlinks. UID/group сохраняются даже после purge во избежание повторного
использования UID, пока старые FPM workers завершаются.

Edit меняет PHP и существующий document root, сохраняя driver/domain. Disable снимает
HTTP vhost, pool сохраняется. Изменённые вручную конфигурации не перезаписываются:
требуется ручная сверка с шаблоном. Remove по умолчанию сохраняет данные; `--purge`
требует явного подтверждения домена. Секреты в registry не сохраняются.

## Application Deployment

ApplicationCommand регистрирует только группы фиксированного CLI Contract и deploy;
использует прежний ResultRenderer и SiteManagementGateway. DeploymentRequest проверяет
allowlist actions/options/types и destructive confirmation до dispatch. SiteManager
читает существующую регистрацию и передаёт application operation в ApplicationDeployment
под тем же sites.lock/sites.pending. Низкоуровневые file primitives переиспользуются.
Схема YAML сайта не меняется: дополнительные metadata/secrets находятся в root-only
`/var/lib/site-manager/apps/DOMAIN/`. Editor protocol отдельно передаёт .env в локальный
editor вызывающего пользователя, renderer никогда не получает content.

SiteCommandRunner.execute добавляет stdin, controlled environment/cwd, timeout и
секретобезопасный ответ без stderr. Существующий run для блока 1 не изменён.
SQL import/export выполняет упакованный bin/site-data с Symfony Process под runtime UID:
streaming file I/O, временный client file 0600, неограниченный размер dump без JSON/base64.
Redis использует redis-cli, RESP stdin для ACL mutations и admin SCAN/UNLINK по prefix.
Git/Composer/npm выполняются через runuser web, Artisan — runtime user. Выбранный PHP
доступен также в PATH дочерних scripts через root-owned version alias вне apps secrets.

TLS — optional параметры существующего SiteTemplates; HTTP-шаблон без TLS сохраняет
прежний результат. SiteManager учитывает protected SSL state при сравнении/перезаписи
своих vhosts. Certbot webroot из root-owned каталога, native configtest/reload и timer
с фиксированным deploy hook. systemd units/timers выводятся из domain/identity/PHP и
проверяются systemd-analyze; ручные/чужие файлы не перезаписываются.

Установка использует прежний bundle bin/src/vendor; новых сервисов Site Manager нет.
Прежняя семантика sites.pending распространена на partial SQL/Git/deploy/ACL failures;
нет нового transaction engine и обещания rollback прикладных данных. Детали CLI,
предпосылок, Laravel Redis configuration и ограничений — APPLICATION_DEPLOYMENT.md.

Ниже — описание диагностики и исторических контрактов v0.4 complex executor.
Разделы про authority/pins/profiles/baseline/journal больше не задают активный workflow.

Результаты представлены InspectionResult, сайт — SiteConfiguration. ConfigurationRepository читает строгую YAML-схему без загрузки объектов. Monolog используется для событий завершения; stderr позволяет внешнему сборщику сохранять журнал без записи инфраструктуры самим CLI.

Presentation отделён в ResultRenderer: получает InspectionResult и использует SymfonyStyle/Table. Сбор системных данных остаётся в Inspector/Discovery; renderer не выполняет инфраструктурные операции. JSON сериализуется отдельно от человекочитаемого вывода.

ServiceProbe собирает runtime/startup без изменения служб. Discovery использует readlink только для сопоставления деклараций enabled, не для выполнения или загрузки пользовательского кода. Старые JSON-поля сохранены, детализация добавляется отдельными полями.

PrivilegeGateway принимает типизированный PrivilegeRequest и возвращает PrivilegeResponse. Production adapter использует Symfony Process с фиксированным argv sudo -n/python3 -I/helper.py и JSON stdin; FakePrivilegeGateway используется unit-тестами. Ответы ограничены размером и схемой, timeout/nonzero/malformed различаются. Inspector получает gateway через constructor DI и добавляет helper-проверки в diagnostics doctor без удаления старых JSON-полей. Helper распространяется независимо и не входит в production bundle PHP.

## v0.4.0, этап 4.1: domain model и read-only planner

`Application/Provisioning`: SiteParameters нормализует domain/driver/PHP version и валидирует относительный document root; SiteInfrastructure вычисляет фиксированные пути. Переиспользуется SiteConfiguration для доменной проверки и модели реестра. SiteDriver/DriverRegistry содержит LaravelDriver, PhpDriver, StaticDriver и NuxtDriver; старые значения driver в YAML repository остаются совместимыми, но не доступны для нового provisioning.

ProvisioningPlanner получает ProcessRunner/FileReader через DI, использует ConfigurationRepository и Discovery для существующих деклараций. Inspector не меняется: planner не является CLI-командой и не превращает вывод диагностики в команды изменения. ProvisioningPlan, PlanOperation и PlanCheck — readonly; типы операций/состояний — enums. План содержит preconditions, вычисляемый список conflicts и warnings. В нём нет timestamp, случайных идентификаторов или shell-команд; порядок стабилен. isReady=false при любом conflict/unknown.

Проверяются целевые source/runtime/log/registry/vhost/pool/socket paths, предки без следования symlink, существующие системные identity, Nginx domain/root и FPM name/user/socket. Успешная NUL-separated enumeration родителя позволяет подтвердить отсутствие конкретного файла; ошибки дают unknown. NSS enumeration и ограниченный статический Discovery не доказывают глобальное отсутствие конфликтов: соответствующие preconditions остаются unknown. До executor нужна авторитетная повторная проверка под блокировкой.

Для PHP-драйверов проверяются фиксированные CLI/FPM binaries с -n, без загрузки php.ini; версия и fpm-fcgi должны совпасть. Это не проверка работающей службы или ресурсной ёмкости. Static не требует PHP/FPM и не выполняет эти probes. Глобальный process.max=4 из серверного профиля — baseline, не измеренный свободный бюджет.

### IDN перед этапом 4.2

Единая readonly DomainName хранит canonical ASCII (`ascii`) и Unicode для отображения (`unicode`). Используется ext-intl/ICU: UTS #46, non-transitional processing, STD3, BIDI/CONTEXTJ, проверка errors и обратного преобразования Punycode. Все lookup через Inspector, ConfigurationRepository, SiteConfiguration и Discovery нормализуют домен. SiteParameters хранит DomainName и совместимое строковое поле domain=ASCII; naming и SiteInfrastructure используют только ASCII. Существующие YAML/JSON-поля сохраняют типы, ASCII-домены не меняются; Discovery сохраняет исходные server_names и добавляет canonical_server_names. Renderer преобразует имена для отображения, а не для инфраструктуры.

Repository читает единственную совпадающую регистрацию, включая legacy Unicode filename, без записи/переименования. Несколько эквивалентных регистраций — ошибка неоднозначности. Planner обнаруживает эквивалентные Unicode/Punycode/case aliases среди source/runtime/log/Nginx/registry paths и деклараций; ресурс считается конфликтом, недоступная инвентаризация — unknown. Полнота проверки includes/NSS остаётся ограничением этапа 4.1.

### Security review 4.1/4.1.1: document root и registry lookup

SiteConfiguration поддерживает необязательное YAML-поле `document_root`. Новые SiteParameters всегда задают безопасный относительный подкаталог (default public), а registry operation использует SiteConfiguration::registryData(), включая document_root. toYaml()/fromArray() обеспечивают round-trip. Старые YAML без поля сохраняют documentRoot=null (не задан), старое поле path остаётся source path; сериализация не добавляет неявный root. Существующие файлы не переписываются. Это заменяет прежнее ограничение о невозможности сохранить custom root.

DocumentRoot централизует lexical validation: source root (`.`), absolute/traversal, скрытые компоненты и пересечения с app/bootstrap/config/database/routes/storage/vendor/node_modules/tests/private/secrets/keys/runtime/logs запрещены. Laravel и Nuxt — только public; PHP/Static — относительный подкаталог. Проверка не доказывает безопасность фактического содержимого или symlinks.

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

## 4.3.2 — offline Filesystem & NSS

Добавлен helper/preflight_observers.py, не импортируемый рабочим helper.py. DescriptorTree использует внутренний root fd, dir_fd/open с O_NOFOLLOW/O_DIRECTORY, fstat и удерживает дескрипторы предков до итоговой проверки. Логические пути берутся из Parameters.infrastructure(); request не получает новых path/UID/command полей. Production defaults: root trust anchor `/`, trusted UID 0. Подмена root fd/UID в тестах — внутренняя DI, не transport API.

Budget общий на один обход: 5 секунд monotonic, depth 16, 4096 entries/строк БД, 1 MiB суммарно прочитанных данных/имён/xattrs, 256 удерживаемых fd. Вызовы проверяют budget до/после I/O. Сохранённые inode/metadata timestamps и связи parent/name повторно проверяются перед сериализацией; отсутствие leaf перепроверяется. При изменениях snapshot FS/NSS checks становятся unknown, их evidence отзывается. Не получается атомарного snapshot нескольких файлов; snapshot остаётся null, READY запрещён.

Filesystem наблюдает source/document root/runtime/logs/registry/Nginx/FPM/socket. Leaf существует — conflict независимо от владельца; не открываем конечные FIFO/device/socket и не следуем symlinks. Missing leaf даёт clear только у открытого доверенного непосредственного parent; missing ancestor — unknown. Владельцы/режимы/ACL проверяются для всех доверенных предков и читаемых NSS-файлов; существующие target resources не допускаются к reuse. Legacy scan bounded: ASCII/case/trailing-dot и .conf/.yaml aliases обнаруживаются, Unicode filenames дают unknown до trusted ICU, без попытки Python idna. Содержимое Nginx/FPM/registry не анализируется: configuration_coverage остаётся unknown.

NSS — декларативная local-files модель, не libc lookup: exact passwd/group keyed lookup по полным ограниченным и проверенным локальным БД после проверки nsswitch.conf. Поддерживаются только passwd: files / group: files и отсутствующий либо initgroups: files; actions/повторы/другие источники дают unknown. Не запускаются getent, pwd/grp lookups, NSS modules. Runtime user/group и supplementary membership дают conflicts; web/www-data/adm и primary GID проверяются как обязательные prerequisite identities. Malformed records, duplicate names/IDs, отсутствующие обязательные identity или untrusted input не подтверждают отсутствие runtime identity.

Offline v2 evidence расширен согласованно с задачей 4.3.2: list до 4 элементов {source: filesystem|local_files, resource: ограниченный identifier, result: present|absent}. PHP PreflightEvidence — immutable DTO; Python Evidence/Observation типизируют результаты. Старая evidence=[] остаётся допустимой, неизвестные поля/типы отклоняются. Секреты, строки passwd/group, абсолютные произвольные пути и raw exceptions не возвращаются. Пустой snapshot и readiness=blocked сохраняются независимо от clear checks. Рабочий PrivilegeGateway/CLI dispatch остаётся v1-only.

## Security Review 4.3.2 — legacy aliases и mount policy

ASCII alias normalization теперь следует DomainName: до trim отклоняются controls; удаляется только ASCII space по краям, затем lowercase и ровно одна завершающая DNS-точка; проверяются labels/domain length, reserved hyphens и numeric-only domain. `.yaml`/`.conf` удаляются case-sensitive из исходного имени **до** DomainName normalization; Nginx сохраняет обе legacy-интерпретации. Изменённый регистр suffix, пробелы/точка после suffix, invalid/Unicode/A-label кандидаты не подтверждают отсутствие: UNKNOWN (legacy_alias_unverified). Доказанное совпадение даёт CONFLICT. Общий corpus tests/fixtures/legacy_alias_vectors.json проверяется фактическим PHP DomainName/planner и Python.

MountPolicy в preflight_mounts.py добавляет обязательную проверку до ACL: bounded /proc/self/mountinfo (256 KiB, строка 8192 bytes), fdinfo (4096 bytes) и kernel mnt_id каждого удержанного fd, включая O_PATH leaf. Размеры/entries учитываются в общем Budget. mnt_id должен соответствовать наиболее специфичному mountpoint, st_dev — major/minor записи, переход — parent mount ID. Namespace snapshot и fd mount identity повторно проверяются вместе с прежними inode/metadata checks. Неподтверждённое mount identity не получает fallback на st_dev.

Начальный debian13-managed-v1 допускает persistent infrastructure только на root ext4 mount (`mountpoint=/`, `root=/`); отдельные persistent mounts, включая ext4, пока UNKNOWN. Это намеренное ограничение до отдельного допуска переходов. Для `/run` и вложенных socket paths допускается тот же root ext4 либо отдельная tmpfs ровно на `/run` с root=/ и parent=root mount; дополнительные mounts под `/run` не разрешены. `/var/lib/sites` остаётся persistent, tmpfs туда не допускается. Subtree bind, повторный device с различными mount IDs, stacked mounts, noacl/bind options, непредусмотренные transitions/FS и malformed metadata блокируют наблюдение.

Тесты на OverlayFS используют явную test-only kernel metadata fixture через внутреннюю DI; production policy не расширена. Read-only Debian VM probe и matrix описаны в tests/helper/MOUNTS.md. Рабочий dispatch и authoritative READY не меняются.

## 4.3.3 — offline Configuration Trust

Добавлен preflight_configuration.py: IncludeGraph, bounded Nginx lexer/parser и Fpm INI subset. configuration() вызывается только из offline observe(); установленный helper.py и privileged dispatch не импортируют модуль. Корни фиксированы профилем debian13-managed-v1: /etc/nginx и /etc/php/{8.4,8.5}/fpm. Все configuration reads проходят DescriptorTree, mount policy, ownership/mode/ACL/nlink checks; никаких Nginx/FPM subprocess. Прежняя запись «configuration_coverage not implemented» историческая: теперь поддержанный declared graph наблюдается, но полное coverage остаётся UNKNOWN/runtime_and_binary_trust_pending.

Include graph ограничен 64 файлами на observer, depth <=16, token/INI line <=4096; общий Budget 4.3.2 остаётся 5 секунд, 1 MiB, 4096 entries/tokens/строк, 256 удерживаемых fd. Фактический предел может наступить раньше из-за открытых предков. При превышении/ошибке нет частичного подтверждения graph. Cycle/duplicate include, missing files, unsafe paths и непроверенные symlinks дают stable UNKNOWN. Glob только `*`/`*.conf` в последнем компоненте; listing проверяется descriptor-based повторно, а не только по directory timestamps. Любое наблюдаемое изменение names→inode, metadata, ACL, mount graph или listing отзывает evidence перед response.

Поддержанная Nginx grammar: main/events/http/server/location/types, literals/ограниченные quotes/escapes и allowlist directives/arity. Relative include — от /etc/nginx; sites-enabled/* обязателен в http. Единственная symlink exception — непосредственный root-owned sites-enabled link на sites-available regular file, с независимой проверкой target/parents и сохранением link inode для повторной проверки. Names анализируются отдельно от loaded state: exact/legacy ASCII/simple wildcards дают conflict; regex/непроверенный IDN/ambiguous hosts — unknown. Empty/default host с return 444 допускается. Dynamic modules/includes и неподдержанные contexts/directives не пропускаются. Полная спецификация subset и read-only VM matrix: tests/helper/CONFIGURATION.md.

FPM парсится отдельно для 8.4/8.5: global и pool sections, literals, ограниченные typed parameters, ordered key overrides и explicit absolute includes. Повтор pool (включая case aliases) не сливается автоматически; duplicate pool/socket — unknown, пересечение sockets двух подтверждённых masters — conflict. Glob pool-файлы начинаются с собственной pool section, global overrides в glob запрещены как order-unverified. Это исключает зависимость effective process.max от неподтверждённой locale сортировки. Декларативный cap подтверждается только при effective process.max=4 на master. RAM и loaded state — отдельные unknown checks; сумма max_children не является самостоятельным конфликтом.

ManagedPoolPolicy и PHP planner согласованы тестом: pm=ondemand, max_children=4, idle_timeout=30s, max_requests=500, memory_limit=256M, required_process_max=4. Это параметры предложения, не изменение global config и не обещание RAM budget. Evidence v2 расширен source nginx_configuration/fpm_configuration с прежними resource/result и ограничениями; raw paths/config contents/secrets не возвращаются. PHP/Python codecs проверяют round-trip. Старые evidence sources и v1 неизменны, readiness=blocked/snapshot=null обязательны.

При ограничении грамматики сверены первичные реализации: [Nginx 1.26.3 lexer/include prefix](https://raw.githubusercontent.com/nginx/nginx/release-1.26.3/src/core/ngx_conf_file.c) и [PHP 8.4 FPM section/include/override handling](https://raw.githubusercontent.com/php/php-src/PHP-8.4/sapi/fpm/fpm/fpm_conf.c). Собственный subset намеренно уже; это не подтверждает применимость всех native parser возможностей или фактический запуск именно этих файлов.


## Managed MVP — согласованная граница 4.3

Это уточнение приоритетов следующих работ; описанная ниже модель ещё не реализована. Существующие DomainName, planner, gateway, typed evidence, DescriptorTree, mount/ACL policy и observers сохраняются. Новые универсальные observers/parsers/inventory не добавляются. Текущий offline protocol остаётся BLOCKED до отдельного допуска; документация не включает privileged dispatch.

| Категория | Содержание | Влияние на допуск |
|---|---|---|
| Mandatory safety preconditions | Независимая валидация IDN/параметров; отсутствие конфликтов целевых ресурсов; trusted paths/ownership/ACL/symlinks/hardlinks; изоляция; целостность profile; lock, audit и проверяемые предпосылки rollback | Conflict/UNKNOWN/ошибка блокируют затрагиваемую операцию |
| Administrative prerequisites | Явно подготовленные версии PHP и конфигурационные roots/includes/modules, NSS/mount layout, service entrypoints, socket directory policy, FPM cap и административно принятый ресурсный бюджет | Неутверждённая, несоответствующая либо изменённая предпосылка блокирует операцию; не переписывает результат observer |
| Diagnostic warnings | Прогноз RAM сверх обязательного бюджета, tuning, наблюдения о незатрагиваемых технологиях | Видимы пользователю, не заменяют safety evidence; нехватка места для изменений/backup не является warning |

Предлагаемый минимальный managed profile: декларативные данные со strict schema/version, server binding и перечнем разрешённых операций; конкретные fixed roots, версии/бинарники/units, доверенные configuration dependencies и fingerprints, принятые административные предпосылки и ресурсные ограничения. Никаких executable templates, arbitrary commands, secrets, выключателей checks или client-supplied profile paths. Profile и его родители root-owned, недоступны на запись web; regular file без symlink/hardlink, с проверкой ACL. Fingerprints обнаруживают изменения, но не доказывают происхождение кода.

Минимальный preflight проверяет только затрагиваемые ресурсы и применимые prerequisites. Существующие UNKNOWN сохраняются в diagnostics; решение допуска отдельно указывает проверенное safety evidence и применимое административное основание. Конкретный config coverage может опираться на вручную проверенный и зафиксированный baseline graph, но факт отсутствия конфликта нового domain/identity/path требует проверки. Неподдержанная конфигурация вне утверждённого baseline блокирует операцию. Переклассификация checks задаётся review политики, не запросом пользователя.

Drift profile, dependencies, include-directory membership или service entrypoints требует остановки и административного пересмотра. Изменения, произведённые будущим executor, должны обновлять принадлежащий ему baseline только как часть подтверждённой операции под lock, с журналом и восстановлением; автоматическое принятие стороннего drift запрещено. Повторный preflight перед записью обязателен. Условия допуска к executor и проверки перечислены в ROADMAP.md; сам executor в 4.3 не реализуется.

## Ограниченное завершение 4.3.3 — managed VM PHP 8.4

Точечно поддержан только worker_cpu_affinity auto в main. Legacy alias proof расширен лишь на одиночный корректный ASCII DNS label после прежних trim/lowercase/trailing-dot правил: он не может совпасть с domain, содержащим точку. Проверяется исходный ASCII, поэтому Unicode case folding не становится обходом; A-labels/reserved hyphens, controls и suffix ambiguity остаются unknown. Конкретных исключений web/html/default нет.

Canonical new socket path в PHP и Python: /run/site-manager/php<version>-fpm-<identity>.sock. Root:root 0755 directory — административная prerequisite с прежними trusted parents/mount/ACL checks; отсутствие/unsafe metadata блокирует наблюдение. Existing pools/sockets в /run/php не мигрируются и не меняются. Имя sm_+24 hex SHA256 и Unix socket length constraint сохранены.

Добавлена узкая root-owned административная область offline_configuration в /etc/site-manager/managed-profile.json: exact version/policy/scope/machine_id/php_masters, bounded JSON 4096 bytes, duplicate rejection, trusted descriptor reads и host binding. Профиль не приходит из v2 request. Excluded PHP требует проверяемого отсутствия фиксированного /etc/php/<version>; появление пути, link или ошибка — UNKNOWN/drift. Это не package/process inventory. Excluded master остаётся unknown/administratively_out_of_scope; socket comparison ограничено утверждёнными masters и явно имеет reason managed_scope_sockets_distinct. Неутверждённый requested master — отдельный unknown. Profile не отменяет реальный parser/checks выбранных masters. При отсутствующем/invalid profile сохраняется старый conservative scope двух версий и отдельный UNKNOWN profile check.

Это только минимальная область для configuration smoke, не полный admission profile критерия 2: dependency fingerprints, права configtest/reload и executor admission ещё не реализованы. Offline BLOCKED, v1 и privileged dispatch неизменны. Порядок подготовки и положительный smoke для существующей VM 8.4 — tests/helper/CONFIGURATION.md.

## 4.3.4 — Managed Profile & Preflight

Добавлен preflight_profile.py как узкая проверка административных данных, не новый системный observer. Переиспользуются filesystem/NSS/configuration и DescriptorTree; последний сохраняет hashes прочитанных files и точные readlink targets. Schema managed profile v2 расширяет существующий fixed-path root-owned v1: scope=managed_preflight, два явных boolean prerequisites fixed_layout/resource_budget_reviewed, baseline files(SHA-256)/directories(names)/links(target). Exact fields/types, duplicate rejection и bounded counts. V1 читается для compatibility, но не проходит admission.baseline. Profile не содержит команды, runtime approvals или выключатели safety checks.

Все реально прочитанные config/NSS/machine-id dependencies и observed config listings/links должны покрываться baseline; extras files/directories тоже проверяются. Hash mismatch, новое имя, changed target, incomplete scope и ошибка доступа дают UNKNOWN. Итоговый descriptor/mount/listing snapshot повторно проверяется и отзывает evidence при изменениях. snapshot Protocol v2 остаётся null: ни response, ни baseline не являются capability на последующую запись. Profile changes только административные, без автообновления из candidate.

Категория check определяется фиксированными правилами в Python Observation и PHP PreflightCheck, с shared vectors: default mandatory; managed_profile/prerequisites/configtest approval — administrative; runtime-loaded/RAM diagnostics и подтверждённый административный excluded master — diagnostic. Любой conflict остаётся блокирующим; неизвестный check по умолчанию mandatory. Raw state/reason/evidence не меняются. Prerequisite=true означает administratively_attested, не факт автоматического обследования. Diagnostic UNKNOWN сохраняется в response/warnings; mandatory/admin UNKNOWN блокируют план.

ProcessPreflightGateway — отдельный непривилегированный adapter к существующим typed v2 DTO, без изменения PrivilegeGateway v1. Symfony Process запускает isolated Python worker из checkout без sudo, с очищенным environment и bounded input/output/deadline. Worker не допускает root. CliFactory подключает его к ProvisioningPlanner: прежние conflicts/UNKNOWN сохраняются, preflight checks добавляются. JSON site create расширен только data.preflight и data.preflight_categories; прежние поля/типы/exit codes сохраняются. ResultRenderer переиспользован: блокирующие причины показывают category, диагностические findings — warnings; quiet/no-ansi сохраняются.

Безусловные gates admission.execution_gate (4.3.5), admission.idn_trust (amd64 ICU approval), admission.configtest_reload (security approval) остаются UNKNOWN. Planner дополнительно сохраняет execution block даже при пустом/ошибочном response. Полный kernel/native/runtime trust и замена legacy Unknown авторитетными доказательствами здесь не объявляются завершёнными. Новый transport не включён в privileged helper/installer; при отсутствии offline worker в установленном release — unavailable. Checkout VM smoke описан в tests/helper/CONFIGURATION.md.

## 4.4 — Infrastructure Executor с тестовыми adapters

Архитектурный допуск 4.3.5 принят на baseline 6aad949; execution gates остаются закрыты. `helper/provisioning_executor.py` переиспользует Parameters, Budget, Observation/category и deterministic paths. Admission требует полного фиксированного набора применимых checks, unique IDs, authoritative adapter и отдельных approvals; mandatory/admin UNKNOWN или любой conflict запрещает transaction. Существующий offline response не удовлетворяет admission и не изменён.

Фиксированный resource plan: system group/user (nologin, без запуска application code), source/public/runtime/log directories, Laravel writable subtree, log files, FPM pool при PHP driver, Nginx config/enabled link, YAML registry с document_root. Templates — code-owned functions в provisioning_templates.py, не пользовательский Twig/PHP. FPM значения переиспользуют MANAGED_POOL; socket `/run/site-manager`, resource cap остаётся обязательной precondition. Source/public web:runtime 2750, default ACL runtime read-only; www-data только traverse ancestors и read/traverse public. Laravel storage/bootstrap/cache 2770, остальные private parents 2750. Runtime runtime:runtime 0750. Logs root:adm 0750 с runtime traverse-only ACL; runtime пишет только выделенный php-error.log runtime:adm 0640, не владеет log directory. Registry root:root 0644 без секретов. Default ACL для обычных файлов не должен добавлять execute при реализации adapter.

Laravel разрешает PHP только exact index.php; PHP driver — существующие .php внутри document root; Static не создаёт pool/socket и запрещает выдачу PHP paths. Basename deny rules — лишь дополнительный барьер, не доказательство отсутствия секретов в public. Shared `/run/site-manager` остаётся административной root-owned prerequisite, не ресурсом сайта для rollback.

Orchestration: общий lock → audit → новый authoritative preflight → baseline backup → write-ahead intents/receipts → validate → reload → baseline CAS → commit/audit. Exclusive create не принимает существующие ресурсы. Reverse rollback проверяет object identity/metadata/ownership receipt; changed/foreign/nonempty objects сохраняются. Recovery budget отдельный; pending syscall/CAS, changed plan или rollback failure оставляет recovery_required. Будущий adapter обязан выполнить descriptor rechecks, durable fsync и supervised subprocess; текущий MemoryAdapter их только моделирует. Полный контракт/ограничения — tests/executor/README.md.

PHP `SiteExecutor`, `ExecutionResult`, `BlockedSiteExecutor` подключены к site create после ready plan, только без --dry-run. Реального gateway mutation transport нет. Без dry-run возвращается exit 1 для закрытого execution gate; dry-run сохраняет 0 для ready plan, 1 blocked, invalid input 2. Старые JSON поля/типы и offline BLOCKED сохранены; execution добавлено отдельно. CLI никогда не интерпретирует успех simulation как production success.

## 4.4 — реальные adapters и durable recovery (activation закрыта)

Продолжение предыдущего test-adapter этапа: добавлены `provisioning_system`, `provisioning_storage`, `provisioning_filesystem`, `provisioning_accounts`, `provisioning_process`, `provisioning_baseline`. Это реализации syscall/subprocess adapters, а не новый dispatch. `SystemAdapter` не имеет executable entrypoint; безусловный `require_execution_approval()` запрещает вход в operation lock и системные mutations/recovery. Нет runtime bypass через PHP, ENV, profile или --force. Offline preflight переиспользуется без подмены UNKNOWN и пока не даёт authoritative Admission.

DurableStore работает относительно уже trusted directory FD `/var/lib/site-manager/operations` (root:root 0700, административная prerequisite). Journal/backup/state — bounded strict JSON, root-owned 0600 regular nlink=1, без xattrs/symlinks. Exclusive publication, fsync файла и каталога, compare/hash + atomic replace под общим lock; initial backup/state orphan и неизвестные crash temps блокируют следующую операцию, не удаляются. Journal сохраняет ordered receipts и metadata intent; state сохраняет inode/content/ACL fingerprints и tombstones. Изменённый plan digest не переинтерпретируется. Terminal audit обязателен. Потеря receipt или неопределённые create/metadata/delete/profile replacement остаются recovery_required для административной reconciliation.

Filesystem adapter переиспользует DescriptorTree, mount policy и Budget. Все пути выводятся из Parameters; openat/O_NOFOLLOW, fd-based ACL/owner/mode, exclusive create, проверки binding и root-controlled parents. Новый ресурс сначала restrictive root-owned, inherited ACL снимаются. После создания всего дерева отдельная journal phase выдаёт final metadata детям перед родителями. Перед rollback ancestors замораживаются root:root 0700, затем удаляются только совпадающие owned objects, только empty rmdir, без recursive удаления и без следования ссылкам. Changed/nonempty/foreign ресурсы сохраняются. Root stage и metadata handoff не являются атомарным multi-file deployment.

Accounts adapter использует существующие local-files policy/database validators и фиксированные groupadd/useradd/userdel/groupdel; никаких getent/NSS plugins. Подтверждает точный row delta в passwd/group/shadow/gshadow, nologin, locked password и runtime home без создания home/mail. Rollback — обратная операция с exact owned rows, без wholesale восстановления account files. Restore reload после удаления собственных configs выполняется до удаления runtime UID. Account-tool dependencies/hooks/backups и отсутствие живых процессов удаляемого UID ещё требуют native VM/security approval.

FixedProcess: абсолютные фиксированные argv, controlled env/cwd, close_fds, session/process group, combined stdout/stderr <=64 KiB, Budget и TERM/KILL/reap. Linux WNOWAIT удерживает PID leader до cleanup группы. Raw output не возвращается и не журналируется. Uninterruptible sleep не имеет абсолютной гарантии reap; systemd is-active не доказывает loaded configuration.

Baseline adapter сохраняет original profile/account snapshot в защищённом backup, доказывает точный собственный NSS row delta и добавление generated Nginx/FPM files/link/membership, повторно проверяет untouched dependencies и заменяет profile по compare/hash/metadata. Restore допускается только после доказанного inverse delta и совпадения old/own-after profile. Это cooperative CAS под общим lock, не защита от hostile root вне lock. Shared state и template installation не добавлены в installer автоматически. Positive privileged VM matrix остаётся закрытой до approvals; текущий non-root сценарий — tests/executor/DEBIAN_VM.md.

## 4.4 — интегрированный gated dispatch и authoritative preflight

Добавлен отдельный fixed v2 entrypoint `/usr/local/libexec/site-manager/provisioning_dispatch.py`: только site.preflight, site.create и site.recover. V1 helper.healthcheck/allowlist неизменны; audit получил optional protocol/transaction_id с прежними defaults. Root bootstrap принимает только isolated Python без дополнительных argv, проверяет fixed installation/parents/modules и исполняет проверенные source bytes без __pycache__. Start audit до чтения stdin, input <=8192, output <=65536, общий deadline 30 s включая bootstrap/read/операцию и резерв завершения. Мутации — прежний Executor/SystemAdapter под общим operation.lock, без команд/путей от PHP; recovery принимает только internal operation ID.

Authoritative collector переиспользует filesystem/NSS/configuration/profile observers. Добавлен только необязательный canonicalizer hook в существующие alias/name checks; offline путь и grammar неизменны. Native ICU binding используется лишь после verification reviewed authority. Missing document_root parent получает конкретное dependency evidence только при доказанном отсутствии source в trusted parent; root create повторно проверяет descriptors созданных parents. Иные UNKNOWN/conflicts не понижаются. Authoritative ready требует всех required checks и approvals; snapshot остаётся null. Reload/loaded state не смешиваются: loaded-state observations остаются диагностическими, is-active не обещает готовность приложения.

Authority — root-owned `/etc/site-manager/authority.json`, checksum которого должен совпасть с тремя **code-reviewed** pins icu/commands/execution. Сейчас все pins None. Manifest связывает host/architecture/masters, hashes canonical native/config files, directory membership, exact symlinks и absent paths; отдельный native byte budget не расширяет grammar observers. Loader/ICU/data/_ctypes/libffi и command/module/ini/unit/hook closure утверждаются review, не выводятся автоматически из ownership/hash. Managed vhost/pool directories исключены из immutable authority: их membership/hash changes принадлежат существующему baseline CAS, что позволяет создать второй сайт без переподписания native closure.

PHP ProcessProvisioningGateway подключён в CliFactory для preflight и execution, fixed argv sudo -n /usr/bin/python3 -I -B <installed helper>, controlled environment, timeout 35 s, combined output <=64 KiB. До sudo проверяются root ownership/type/nlink/permissions helper и parents. При отсутствии trusted v2 installation используется прежний local read-only preflight; установленный, но недоступный helper не обходится fallback-ом. Planner сохраняет conflicts и неподдержанные UNKNOWN; только точно сопоставленные UNKNOWN могут быть заменены независимым authoritative CLEAR с указанием источника. Execution всегда повторяет полный preflight под lock, не принимает client plan/snapshot как разрешение.

Preflight JSON v2 сохраняет schema/types, дополнительно допускает readiness=ready с обязательными gate checks; offline остаётся blocked. Execution response содержит version/status/correlation_id/operation_id/reason/execution_supported. CLI выводит completed/rolled_back/recovery_required или unknown outcome; потерянный ответ не сопровождается утверждением «No changes». Dry-run не вызывает executor. Native mutations до approvals заблокированы; VM-порядок установки/двух сайтов/recovery/concurrency — tests/executor/DEBIAN_VM.md.

## Authority Policy v2 — Debian TCB (2026-12-09)

Authority schema v2 (`debian13-admin-v2`) отделена от неизменного preflight protocol. `trusted_files` хранит canonical TCB paths для metadata-only admission; `files` — hashes административных объектов. Все pins None. Контракт и граница доверия: SECURITY.md, раздел Authority Policy v2.
