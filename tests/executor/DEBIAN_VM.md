# 4.4 — durable adapters: отдельная Debian 13 VM

Сценарий подготовлен, **не запускался агентом**. Не использовать production. Root-owned installation, ICU/configtest/reload authority и activation остаются отдельными approvals; этот документ не разрешает открывать gate. `SystemAdapter` подключён к v2 `provisioning_dispatch.py` для site.preflight/site.create/site.recover; реальные mutations и recovery блокируются незаполненными code-reviewed approval pins (`icu`, `commands`, `execution` — None). Нет флага/environment/profile для обхода.

## Сейчас: non-root integration

Разработчик проверяет рабочую копию на Host командой `make verify PHP_VERSION=8.4`. На существующей disposable Debian VM с PHP 8.4 и development vendor, от web:

```sh
SITE_MANAGER_DISPOSABLE_VM=1 bash tests/executor/debian-vm.sh
```

Сценарий использует настоящие openat/O_NOFOLLOW, write/fsync, ACL xattrs, exclusive publication, atomic replace, rename/unlink/rmdir **только внутри TemporaryDirectory**. Fixture ownership соответствует UID тестирующего пользователя; mount policy подменяется контролируемой test fixture, production ext4 policy не меняется. Account commands заменены fixture runner; процессные tests выполняют только непривилегированные Python subprocess, не Nginx/FPM/useradd. Проверяется отказ SystemAdapter до первого syscall при закрытом gate. Тесты ничего не устанавливают, не запускают sudo и не меняют существующие сайты.

Ожидается PASS для codec/reopen, exclusive journal create/CAS, fsync failure до/после publication, symlink/hardlink/permissions/type/parent rebind, ACL и staged metadata, changed/nonempty rollback, exact NSS row delta, profile drift/restore, bounded process output/timeout, lock/metadata uncertainty и порядка reload → удаления UID. PASS здесь **не подтверждает** power-loss durability или реальные account/service semantics.

## После approvals: обязательная системная matrix

Только отдельный reviewed activation change с независимо установленным root-owned helper и templates, под административной консолью disposable VM. Не редактировать gate через sed, monkeypatch или ENV для теста production adapter. До этого positive privileged сценарии ниже являются отложенной acceptance matrix, а не инструкцией обхода.

1. Снимок VM; hash baseline/NSS/configs и состояния sandbox. Администратор подготавливает root:root 0700 `/var/lib/site-manager/operations`, root:root 0755 `/run/site-manager`, доверенные parents. Existing operation.lock и audit должны оставаться root:root 0600, regular nlink=1. Ничего не создавать автоматически при отсутствии prerequisites.
2. Утвердить dependency closure fixed account tools (включая `/etc/login.defs`, defaults и shadow-maint hooks), Nginx/FPM configtest и systemd units/drop-ins. Подтвердить host profile и amd64 ICU trust отдельно. Нельзя использовать единственный is-active как доказательство loaded config.
3. Создать уникальные тестовые Laravel/PHP/Static/IDN сайты через интегрированный v2 dispatch после approvals. Проверить UID/GID/nologin, отсутствие home/mail side effects, effective/default ACL, nginx доступ только public, writable paths только driver-specific, logs root:adm 0750, socket в /run/site-manager, configtest, reload и фактическую доступность pool/vhost без root application execution.
4. Failure injection на каждом durable boundary: до/после create, metadata handoff/freeze, fsync файла/каталога, reload, profile replace и terminal audit. После process kill и reboot перезапустить recovery с тем же internal ID. Ни один pending intent не интерпретируется как успех. Неопределённые create/metadata/delete/CAS требуют reconciliation, без удаления по одному лишь имени.
5. Проверить чужой файл в новом source/public, изменённый log/config, подмену symlink, hardlink, concurrent operation, сторонний profile/NSS/include drift. Executor сохраняет неизвестные объекты, не принимает drift в baseline, блокирует следующую operation при unresolved journal/temp/backup.
6. Rollback: сначала собственные configs, затем validation/reload старой конфигурации, затем directories и identity. Проверить отсутствие работающих процессов/сторонних references удаляемого UID/GID и поведение userdel/groupdel. Проверить account-tool backups/side effects, не записывать весь passwd/shadow из backup поверх live файлов.
7. До/после baseline CAS проверить точные ожидаемые hashes, membership и targets; rollback должен вернуть исходный baseline только после inverse delta собственных ресурсов. CAS предполагает общий lock у административных writers; от hostile root вне lock абсолютной гарантии нет.
8. Audit fail-closed, correlation и recovery outcome без config payload/shadow/raw stderr. Затем сравнить sandbox и системные службы с исходным снимком. При uncertainty сохранить journal/backup и VM для review; не применять автоматическую очистку неизвестных объектов.

Администратор фиксирует версии ОС/PHP/ICU, результаты и failure boundaries. До этой проверки реальное privileged execution не считается готовым.

## Конечный сценарий после интеграции dispatch

По текущему подтверждению пользователя: ручной `make verify` — **6/6 PASS**, Python helper — **110 tests PASS**; Security Review — **READY для approvals и Debian VM integration, blocking findings=0**. Это не выдача approvals и не результат native VM integration. Гейты в `provisioning_authority.APPROVED` сейчас **None**; установка файлов или root-owned JSON не открывает их.

### 1. Обязательное approval и независимое размещение

На disposable Debian VM (не production) администратор утверждает:

- amd64 ICU ABI/parity и разрешение privileged binding, отдельно от ARM64 harness PASS;
- Debian native TCB, trusted paths/metadata и отсутствие loader overrides/ld.so.preload;
- binaries, modules, PHP ini/extensions, systemd units/drop-ins и account-tool defaults/hooks;
- host-bound `/etc/site-manager/authority.json`, profile v2 и ресурсный бюджет.

Schema authority v2: version=2, policy=debian13-admin-v2, trusted_files=[canonical TCB paths], machine_id, architecture=x86_64|aarch64, icu_library=canonical `/usr/lib/<triplet>/libicuuc.so.76.1`, files={canonical path:sha256}, directories={path:sorted names}, links={path:exact raw target}, absent=[... включая /etc/ld.so.preload], php_masters=[8.4 и/или 8.5]. Files <=128, <=32 MiB каждый, суммарно <=128 MiB; остальные limits проверяются кодом. В files включаются reviewed административные configs/units/hooks; системные binaries/ICU/modules входят в trusted_files без рекурсивных native dependencies. Manifest не доказывает происхождение и не заменяет review. Не добавлять managed sites-available/sites-enabled/pool.d в immutable authority: их точные изменения контролируются mutable baseline CAS, иначе второй сайт был бы ошибочно заблокирован.

Только отдельный approved code change устанавливает три review pins (icu/commands/execution) в один согласованный SHA256 authority. В этой реализации pins не заполнены. Нельзя открывать gate посредством sed/ENV/mock или одного `approved:true` в profile.

Независимо разместить **reviewed root-owned artifact**, не исполняя working copy от root. Fixed destination `/usr/local/libexec/site-manager/`: provisioning_dispatch.py и точный список MODULES из него (включая обновлённый helper.py с обратно совместимым audit). Каждый файл root:root 0644, regular nlink=1; каталоги root-owned без group/other write. Сравнить SHA256 с reviewed artifact. Bootstrap читает source bytes и не загружает __pycache__. Старый helper installer сам эти файлы не устанавливает; основной PHP installer не менялся. Отдельно установить reviewed PHP release с новым gateway. Нельзя объявлять deploy завершённым после обновления одного лишь PHP release.

Администратор также подготавливает fixed root-owned parents, `/var/lib/site-manager/operations` root:root 0700, `/run/site-manager` root:root 0755, существующие lock/audit 0600. Не менять существующие сайты. Фиксированный вызов v2: `/usr/bin/python3 -I -B /usr/local/libexec/site-manager/provisioning_dispatch.py`, только stdin JSON. Существующий полный sudo-доступ web достаточен; новую NOPASSWD policy не добавлять. Если применяется ограниченная PASSWD policy, её отдельное review/visudo обязательно, этот сценарий её не устанавливает.

### 2. Первый и второй сайт — от web в одном TTY

Разработчик заранее делает snapshot VM. До approvals dry-run должен быть BLOCKED; sudo-аутентификация сама approvals не заменяет. После всех approval и размещения:

```sh
sudo -v
php8.4 bin/site create пример.executor.test --driver=laravel --php=8.4 --dry-run --json
# Требование: exit 0, readiness=ready, snapshot=null; иначе остановиться.
php8.4 bin/site create пример.executor.test --driver=laravel --php=8.4 --json
# Требование: exit 0, execution.status=completed; сохранить operation_id.
php8.4 bin/site create executor-second.test --driver=php --php=8.4 --document-root=htdocs --dry-run --json
# Проверяет новый baseline, первый IDN vhost и общий process.max=4.
php8.4 bin/site create executor-second.test --driver=php --php=8.4 --document-root=htdocs --json
php8.4 bin/site list --json
php8.4 bin/site inspect пример.executor.test --json
php8.4 bin/site inspect executor-second.test --json
```

Проверить разные runtime identities/pools/sockets, document roots public/htdocs, root:adm logs, минимальный ACL и root-owned configs/registry. Не суммировать max_children как отдельный конфликт при global process.max=4. Static дополнительно проверить тем же сценарием с новым доменом и --driver=static без --php: FPM resources не создаются. Пустое Laravel дерево не содержит приложения; HTTP/Artisan/Composer success не обещается. DNS/DB/Redis/Git/SSL/queues не создаются.

Повтор create первого имени должен вернуть conflict без mutations. Второй сайт обязан пройти новый authoritative preflight и CAS относительно baseline **после первого**, без recapture. Snapshot/ready предыдущего dry-run не используется как write capability.

### 3. Детерминированный rollback/recovery/concurrency

Из reviewed artifact администратор устанавливает `tests/executor/approved_vm.py` как `/root/site-manager-executor-vm.py` root:root 0600. Не запускать исходник из web working copy от root. Создать root-owned 0600 `/etc/site-manager/disposable-vm.json` с точным `{"purpose":"site-manager-executor-vm","machine_id":"<VM machine-id>"}`. Маркер ограничивает test runner VM, но не открывает production approval gates.

Из root-консоли disposable VM:

```sh
/usr/bin/python3 -I -B /root/site-manager-executor-vm.py
```

Runner использует установленный trusted source loader, реальные adapters и **не подменяет approvals**. На отдельном executor-recovery.test вызывает failure после успешного configtest, до reload; требует rolled_back, затем идемпотентный recovery того же journal. Далее удерживает общий lock и проверяет отдельный v2 process: busy, без mutations. Проверить PASS и operation_id, исходный baseline и неизменность двух созданных сайтов/sandbox. При failure не чистить неизвестные объекты — сохранить VM/journal для review.

Для crash/reboot остаётся ранее описанная matrix: pending intents/CAS/metadata должны дать recovery_required, не автоматический success. Запрос ручного recovery (валидный ID из root-owned journal/audit):

```json
{"version":2,"operation":"site.recover","parameters":{"operation_id":"<32 lowercase hex>"},"dry_run":false}
```

Передавать JSON через stdin фиксированному установленному helper; не передавать paths/commands. Terminal recovery не повторяет создание. Неопределённый syscall требует административной reconciliation, без --force. При потере stdout CLI сообщает unknown outcome, а не «No changes».

### 4. Завершение VM проверки

Сравнить sandbox/system services с snapshot, подтвердить audit request/transaction correlation, profile CAS, root permissions и отсутствие чужих изменений. Выполнить `sudo -K`, убедиться в unavailable privileged preflight без аутентификации. Архивировать результаты/operation IDs и восстановить VM snapshot; не добавлять массовое удаление сайтов в продукт. Production rollout остаётся отдельным решением после review и native matrix.

## amd64 ICU: одноразовый Docker build с macOS Host

Команды подготовлены, не выполнялись. Запускать из корня проекта; Docker должен поддерживать linux/amd64 (на ARM Host используется эмуляция). Это отдельный эксперимент, не замена Laradock и не проверка native VM/services. Контекст содержит только harness и DomainName, без vendor и секретов. Установка пакетов выполняется только внутри build; probe/PHP/harness — от UID 1000.

```sh
(
    set -eu
    icu_build=$(mktemp -d)
    trap 'rm -rf -- "$icu_build"' EXIT
    mkdir -p "$icu_build/tests/idna" "$icu_build/src/Application"
    cp tests/idna/icu_abi_probe.c tests/idna/icu76_harness.py tests/idna/php_vectors.php tests/idna/vectors.json "$icu_build/tests/idna/"
    cp src/Application/DomainName.php "$icu_build/src/Application/"
    cat > "$icu_build/Dockerfile" <<'DOCKERFILE'
FROM debian:13
RUN apt-get update && apt-get install -y --no-install-recommends gcc libc6-dev pkg-config libicu-dev python3 php8.4-cli php8.4-intl && rm -rf /var/lib/apt/lists/*
WORKDIR /work
COPY . /work/
RUN mkdir /results && chown 1000:1000 /results
USER 1000:1000
RUN test "$(dpkg --print-architecture)" = amd64 && uname -m && dpkg-query -W libicu76 libicu-dev libc6 python3 php8.4-cli php8.4-intl
RUN cc -std=c11 -Wall -Wextra -Werror tests/idna/icu_abi_probe.c -o /results/icu-abi-probe $(pkg-config --cflags --libs icu-uc) && /results/icu-abi-probe > /results/abi.json && php8.4 tests/idna/php_vectors.php > /results/php.json
RUN cat /results/abi.json && python3 -I tests/idna/icu76_harness.py --abi-report /results/abi.json --php-report /results/php.json
DOCKERFILE
    docker build --platform linux/amd64 --no-cache --progress=plain "$icu_build"
)
```

Сохранить build stdout/stderr и exit code средствами терминала. PASS: build exit 0, harness status=pass, abi_report_matched=true, php_parity=true, все results.pass=true; trusted_binding=false. При другой ICU версии или отказе остановиться, не ослаблять harness. Версии пакетов и digest базового образа из build log входят в evidence; тег Debian изменяемый. Результат amd64 подтверждён пользователем; см. evidence ниже. Build cache остаётся локально; глобальный docker prune не требуется.

### Передача evidence на approvals и активацию VM

1. Передать reviewer amd64 build evidence, версии/архитектуру и существующий ARM64 результат. Эмуляция не подтверждает native crash/reboot semantics; ICU trust approval отдельно связывается с native closure целевой VM.
2. В административной консоли disposable VM подготовить authority/profile по разделу 1: проверить происхождение ICU и всех native dependencies, configtest/reload/account-tool closure и точные units/drop-ins. Зафиксировать scope VM и SHA256 **точных байтов** окончательного authority.json (`sha256sum /etc/site-manager/authority.json`). Hash сам по себе approval не выдаёт.
3. Получить отдельные ICU, commands и execution approvals на этот authority digest; только затем отдельным reviewed code change заполнить три pins одним digest. Изменение JSON после review требует нового digest и approvals. В текущей задаче pins остаются None.
4. Независимо установить утверждённый artifact и PHP release, проверить hashes/ownership/prerequisites по разделу 1. После этого выполнить разделы 2–4 и crash/reboot matrix. При UNKNOWN/conflict/drift остановиться; ready dry-run не заменяет повторный preflight под lock.

Production остаётся на v0.3.0; перенос VM authority/pins на production не допускается как автоматическое продолжение этой инструкции.

## ICU evidence — 2026-12-09

По сообщению пользователя, Debian 13 amd64 Docker **и native production x86_64**: ICU 76.1, Unicode 16.0, UIDNAInfo size=16/alignment=4, abi_report_matched=true, php_parity=true, **25/25 vectors PASS**, trusted_binding=false, exit 0. Native production probe использовал системные ICU/glibc libraries. ARM64 verification ранее PASS. Агент probes не запускал. Это ABI/parity evidence, не privileged binding approval; pins остаются None. Native executor VM integration пока unavailable, production остаётся v0.3.0.

## Authority Policy v2: следующий шаг на VM

Debian packages/Python/ICU/glibc/loader входят в TCB. Рекурсивный ELF/package closure не собирается и не проверяется admission. Системные обновления доверенного администратора допустимы; изменение administrative hashes/membership требует нового review. Generated cache (ld.so.cache) не хешируется. Generated конфигурации, влияющие на административные операции, сохраняют контроль drift независимо от package provenance.

Schema: version=2, policy=debian13-admin-v2; остальные host fields прежние. `trusted_files` — canonical paths системных binaries/ICU/выбранных modules/extensions, metadata-only (≤64); `files` — hashes административных configs/units/hooks; directories/links/absent фиксируют точки расширения. Лимиты остальных полей прежние. Все три pins относятся к точным байтам **v2** manifest и остаются None; v1 отвергается. Preflight protocol policy не меняется.

Из рабочей копии непривилегированным пользователем:

```sh
python3 -I -B tests/executor/collect_authority.py --php 8.4 --output "/tmp/site-manager-authority-$(date +%Y%m%d-%H%M%S)"
```

Нужны существующие dpkg-query/getfacl/systemctl; readelf/ldd/ldconfig больше не нужны. Candidate/evidence/report — приватные файлы, exit 2 / UNKNOWN означает review. Collector не утверждает перечень активных modules/includes/hooks; проверить фактическую administrative closure, внешние paths, unit Exec/EnvironmentFile, NSS/PAM и отсутствие runtime overrides. Не удалять зависимости ради limits; сузить candidate можно только до реально выбранных административных объектов с обоснованным review. Непрочитанное остаётся unavailable. Ни installation, ни configtest/reload/account mutations не выполняются.
