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
