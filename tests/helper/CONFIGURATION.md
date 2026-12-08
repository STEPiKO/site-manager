# Configuration Trust: отдельная Debian VM

Probe `configuration_vm.py` выполняется от web, без root, subprocess, SSH, sudo, configtest, reload или записи системных файлов. Использует реальные DescriptorTree, ACL, mountinfo/fdinfo и Budget. Никаких fixture adapters/ICU binding. Не запускать на production. Подготовка конфигураций администратором выполняется отдельно, только на disposable VM; script ничего не устанавливает и не ослабляет policy.

## Поддерживаемая модель

Root ext4, `/run` tmpfs либо root ext4; ограничения 4.3.2 остаются. Root-owned parents и конфигурации без group/other write, непроверяемых ACL и hardlinks. Include roots: `/etc/nginx`, `/etc/php/8.4/fpm`, `/etc/php/8.5/fpm`. Nginx relative include отсчитывается от `/etc/nginx`; FPM принимает только абсолютные includes внутри соответствующего version root. Glob только `*`/`*.conf` в последнем компоненте, без hidden/Unicode filenames. Пустой glob проверяется через доступный trusted directory, отсутствующий directory — UNKNOWN. Файл/graph, включая listing directories и sites-enabled links, перепроверяется перед response.

Nginx: main/events/http/server/location/types, `;`, `{}`, `#` comments, отдельные single/double quoted tokens. Escapes ограничены; `\.` сохраняется для regex location. Список разрешённых directives/arity — `NGINX_DIRECTIVES` в helper/preflight_configuration.py. Это ограниченный анализ деклараций, не замена Nginx validation. Обязателен include `sites-enabled/*` в http. Единственное разрешение symlink — непосредственный root-owned sites-enabled entry на regular file в sites-available: абсолютный target либо ровно `../sites-available/<name>`. Target/parents проверяются независимо. Modules-enabled links, `load_module`, map/upstream/if, dynamic includes/значения server_name/root, unsupported directives дают UNKNOWN. Содержимое сертификатов/ключей и приложений не читается. Их trust не подтверждён.

Exact canonical/legacy ASCII server_name и простые `*.example.test`, `.example.test`, `example.*` обнаруживают конфликты. Regex/Unicode/A-label без допуска ICU и ambiguous/default virtual hosts дают UNKNOWN, если нет доказанного совпадения. Повтор имени между vhosts консервативно считается неоднозначностью, даже при разных ports. Default host `_`/empty с `return 444` допускается. Loaded state никогда не выводится из sites-enabled или разобранного graph.

FPM: line-based INI subset, `;` comments, `[global]`/lowercase pool sections, literals и полные quoted values. Списки ключей и проверки — FPM_GLOBAL/FPM_POOL/fpm_parameter. Повтор key заменяет предыдущее значение по порядку; sections сохраняются между includes. Повтор pool (в том числе case alias) не эмулируется как merge: UNKNOWN. Glob-файлы обязаны начинаться с pool section и не могут задавать global overrides: так effective cap не зависит от неподтверждённой locale сортировки glob. Global overrides поддерживаются внутри файла и через явно упорядоченные absolute includes. Неизвестные directives, INI expressions/constants, env substitutions, chroot/prefix, TCP listen, listen ACL и относительные includes — UNKNOWN. `$pool` разрешён только в фиксированном `/run/php/*.sock` listen.

Process.max подтверждается отдельно для каждого master, только literal effective 4. Отсутствие/0/другое значение — UNKNOWN policy. Managed pool proposal: ondemand, max_children=4, idle_timeout=30s, max_requests=500, memory_limit=256M. Existing dynamic/static pools допускаются при проверяемых параметрах; сумма max_children не сравнивается с global cap. RAM, php.ini, бинарник/CLI overrides и loaded master state не подтверждены. Resource settings не применяются.

## Положительный smoke

На VM с поддерживаемыми декларациями sandbox.test и установленным PHP 8.5:

```bash
python3 tests/helper/configuration_vm.py --domain sandbox.test --php 8.5 \
  --expect nginx.domain=conflict:nginx_domain_conflict \
  --expect fpm.8.5.process_max=clear:fpm_process_max_four
```

Ожидается exit 0/status pass, response.readiness=blocked, snapshot=null, privileged_binding=false. Это PASS заданных assertions, не READY и не полное подтверждение окружения. Existing sandbox runtime identity может отличаться от нового deterministic naming — отсутствие identity conflict не означает отсутствие сайта.

Production-like fixtures `tests/fixtures/configuration_environment.py` моделируют Debian/Sury layouts 8.4/8.5, default 444, sandbox.test/public, index.php FastCGI и отдельный ondemand pool. Это синтетические данные, не точная копия production.

## Негативная matrix

Для каждого заранее подготовленного сценария указывать точный check/state/reason через `--expect`. Другой UNKNOWN не подтверждает нужный тест.

| VM scenario | Ожидание |
|---|---|
| `load_module` в regular trusted config | nginx.declared_graph=unknown:nginx_dynamic_module_unsupported |
| modules-enabled symlink | nginx.declared_graph=unknown:config_symlink_unsupported |
| sites-enabled escape | nginx.declared_graph=unknown:config_symlink_escape |
| missing include | nginx.declared_graph=unknown:required_file_missing |
| cycle / duplicate include | unknown:config_include_cycle / config_duplicate_include |
| regex server_name | nginx.domain=unknown:nginx_names_unverified |
| duplicate FPM pool/socket | fpm.8.5.declared_graph=unknown:fpm_duplicate_pool / fpm_duplicate_socket |
| process.max отсутствует/0/8 | fpm.8.5.process_max=unknown:fpm_process_max_unverified |
| group-write config | соответствующий declared_graph=unknown:untrusted_metadata |
| OverlayFS (Laradock negative smoke) | filesystem_trust=unknown:filesystem_unsupported |

Пример для Laradock: `python3 tests/helper/configuration_vm.py --expect filesystem_trust=unknown:filesystem_unsupported`. Положительная Debian integration и административная подготовка VM в сессии разработки не выполняются. Deterministic races, permission failures, depth/files/bytes/fds/deadline и glob mutations проверяются unit fixtures без изменения system configuration.

## Managed PHP 8.4 VM smoke — ограниченное завершение 4.3.3

Новая узкая поддержка: `worker_cpu_affinity auto;` только в main, без masks/variables. Single-label ASCII names web/html/default доказанно не равны многокомпонентному domain; это не исключение для конкретных имён. Unicode/A-label, controls, invalid names и неоднозначный suffix остаются UNKNOWN; содержимое default по-прежнему разбирается.

Новые managed sockets: `/run/site-manager/php<version>-fpm-<identity>.sock`. Каталог должен быть заранее подготовлен администратором: root:root 0755, безопасные ACL и доверенные parents/mount. Его создание и восстановление после reboot — административная prerequisite (например, отдельно проверенная tmpfiles policy); утилита этого пока не делает. Нельзя менять владельца `/run/php` или переносить существующие sockets. Existing `/run/php/*.sock` остаются допустимыми декларациями FPM; новый managed path не является автоматической миграцией. Если новый parent отсутствует/небезопасен, fs.fpm_socket остаётся UNKNOWN.

Для отдельной VM с единственным PHP 8.4 администратор вручную проверяет fixed-layout masters и создаёт `/etc/site-manager/managed-profile.json` как root:root 0644, regular nlink=1, без symlinks и writable ACL. Все parents также доверенные. Это данные, не исполняемый файл. Схема для smoke:

```json
{
  "version": 1,
  "policy": "debian13-managed-v1",
  "scope": "offline_configuration",
  "machine_id": "REPLACE_WITH_EXACT_32_HEX_ETC_MACHINE_ID",
  "php_masters": ["8.4"]
}
```

Поле machine_id заменяется реальным lowercase содержимым `/etc/machine-id`; placeholder невалиден. Допустимы только 8.4/8.5, уникальный сортированный непустой список. Профиль утверждает отсутствие иных masters вне указанных версий в согласованном fixed layout. Observer не доказывает это package inventory и не ищет произвольные процессы. Для excluded version обязательно доверенное отсутствие `/etc/php/<version>`; наличие даже CLI-only directory считается противоречием и даёт managed_profile_drift. Host mismatch, malformed/unknown/duplicate fields, unsafe file/parents или ошибка чтения — UNKNOWN, без обхода старых checks. Snapshot проверки profile/machine-id/absence выполняются перед ответом.

Профиль не означает одобрение всей конфигурации: указанный master должен пройти реальный parser. Excluded master остаётся UNKNOWN/administratively_out_of_scope; socket_coverage CLEAR/managed_scope_sockets_distinct относится только к административно заданным masters. Requested PHP вне scope получает отдельный UNKNOWN. Без валидного профиля сохраняется прежняя консервативная проверка обеих версий. Полный admission profile с dependency fingerprints/configtest authority остаётся следующим критерием 4.3, здесь не реализован.

После ручной подготовки профиля и runtime directory на disposable Debian VM запускать от web:

```bash
python3 tests/helper/configuration_vm.py --domain configuration-probe.invalid --php 8.4 \
  --expect managed_profile=clear:administrative_scope_validated \
  --expect nginx.declared_graph=clear:declared_graph_supported \
  --expect fpm.8.4.declared_graph=clear:declared_graph_supported \
  --expect fpm.8.4.process_max=unknown:fpm_process_max_unverified \
  --expect fpm.8.5.declared_graph=unknown:administratively_out_of_scope \
  --expect fpm.socket_coverage=clear:managed_scope_sockets_distinct \
  --expect fs.fpm_socket=clear:trusted_parent_absent
```

Для фактически предоставленной VM process.max отсутствует: ожидаемый UNKNOWN сохранён, его не надо менять ради smoke PASS. exit 0 означает только выполнение этих assertions; readiness=blocked, privileged_binding=false. Неизвестные дополнительные directives/небезопасные paths нельзя обходить ради положительного результата. Реальный повторный VM smoke после этих исправлений ещё требуется; локальные fixtures его не заменяют.

## 4.3.4 — Managed admission profile и PHP CLI smoke

Профиль v1 остаётся совместимым scope для наблюдений, но не проходит admission.baseline: UNKNOWN/admission_profile_required. Профиль v2 в том же `/etc/site-manager/managed-profile.json` имеет строго следующие поля:

```json
{
  "version": 2,
  "policy": "debian13-managed-v1",
  "scope": "managed_preflight",
  "machine_id": "REPLACE_WITH_EXACT_32_HEX_ETC_MACHINE_ID",
  "php_masters": ["8.4"],
  "prerequisites": {"fixed_layout": false, "resource_budget_reviewed": false},
  "baseline": {"files": {}, "directories": {}, "links": {}}
}
```

Это структура, не готовый профиль: placeholder и пустой baseline не проходят проверки. files: absolute approved configuration/NSS path → SHA-256 содержимого; directories: absolute configuration directory → полный отсортированный уникальный list names; links: sites-enabled link → точный readlink target (relative и absolute различаются). Каждый реально прочитанный config/NSS/machine-id файл, наблюдаемый config listing и sites-enabled link обязан присутствовать. Дополнительные утверждённые files/directories тоже читаются и сверяются. Полный hash profile в baseline не включается, чтобы не создавать самоссылку.

Корни ограничены `/etc/nginx`, `/etc/php/<approved-version>/fpm` и фиксированными `/etc/{machine-id,nsswitch.conf,passwd,group}`; arbitrary paths/commands запрещены. Лимиты: profile 32 KiB, 64 files, 32 directories, 32 links, <=1024 names на listing и общий Budget без увеличения. SHA-256 обнаруживает drift, не подтверждает происхождение. Profile может записать только администратор; права/ACL/symlinks/hardlinks проверяются прежним DescriptorTree. Изменение profile/dependencies во время запроса отзывает evidence. Между запросами изменившиеся hashes, listing membership или link target дают UNKNOWN. Нет автоматического baseline refresh.

### Подготовка кандидата на отдельной VM

Нужен ранее вручную утверждённый v1 профиль из предыдущего раздела (host ID и только существующие masters) и поддержанный graph. Команда от web читает, но не пишет system files:

```bash
cd /var/www/web/tools/site-manager
python3 tests/helper/configuration_vm.py --php 8.4 --domain configuration-probe.invalid --profile-candidate
```

Ожидается status=candidate_requires_review, readiness=blocked, privileged_binding=false. Поле profile содержит candidate, оба prerequisites всегда false. Отказ чтения/graph/limits не даёт разрешения обойти checks. Администратор отдельно сверяет closure/конфигурацию, фиксированный layout и ресурсный бюджет, явно выставляет соответствующие подтверждённые prerequisites в true и безопасно размещает reviewed объект profile (без внешней оболочки отчёта) в `/etc/site-manager/managed-profile.json`, root:root 0644/nlink=1, без symlinks и writable ACL. Не копировать кандидат автоматически и не утверждать неподтверждённое свойство. Утилита не выполняет установку/enrollment; отсутствие утверждения остаётся UNKNOWN.

### Точный read-only smoke через PHP gateway

Запускать от web из **рабочей копии с helper/preflight_cli.py**, PHP 8.4. Не использовать sudo:

```bash
cd /var/www/web/tools/site-manager
php8.4 bin/site create configuration-probe.invalid --driver=laravel --php=8.4 --dry-run --json --no-interaction
```

Ожидаемый exit **1** (BLOCKED), а не 0: data.execution_supported=false; data.preflight.version=2; data.preflight.readiness=blocked; snapshot=null. При корректном reviewed baseline admission.baseline=clear/baseline_matches; prerequisites отмечены administratively_attested. Gates admission.execution_gate, admission.idn_trust, admission.configtest_reload — UNKNOWN. На исходной VM без process.max он также остаётся UNKNOWN; эта команда не исправляет конфигурацию. Legacy conflicts и UNKNOWN из PHP planner не удаляются.

Машинная проверка Python части:

```bash
python3 tests/helper/configuration_vm.py --domain configuration-probe.invalid --php 8.4 \
  --expect admission.baseline=clear:baseline_matches \
  --expect admission.execution_gate=unknown:stage_4_3_5_required \
  --expect admission.idn_trust=unknown:amd64_icu_trust_approval_pending \
  --expect admission.configtest_reload=unknown:security_approval_pending
```

Ожидаемый exit 0 означает совпадение assertions, не допуск исполнения. Negative tests выполнять только на отдельных disposable fixtures: missing baseline entry, изменение hash, новый include, перенаправление link, false prerequisite, unsafe profile, snapshot race. Каждый случай обязан оставаться BLOCKED, без раскрытия содержимого файла.

PHP gateway запускает `/usr/bin/python3 -I -B <checkout>/helper/preflight_cli.py` от web с очищенным окружением/cwd `/`, без sudo. Worker запрещает root, stdin <=8192 bytes, alarm 8 s, parent timeout 12 s, суммарный stdout/stderr <=65536 bytes. Raw stderr не выводится. В установленном release, где существующая packaging policy не включает helper directory, worker отсутствует и preflight возвращает unavailable; installer не менялся. Smoke этого этапа выполняется из checkout. Допуск/упаковка transport для deployment рассматриваются отдельно после 4.3.5, без загрузки web-writable кода в root process.
