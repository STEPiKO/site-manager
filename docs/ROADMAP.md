# ROADMAP

- 0.1.0: read-only CLI, конфигурации, диагностика, обнаружение инфраструктуры и установка утилиты.
- 0.2.0–0.2.1: CLI UX & Diagnostics и visual polish завершены.
- 0.3.0 Privilege Management: **completed, deployed and verified on production**. Подтверждены Debian 13.8 ARM64 Lima VM и production Debian 13 amd64: установка основным installer, независимая установка helper/logrotate, Gateway E2E и doctor без FAIL. Production commit: `db3e6d4235ee129c2f501560b4fbed3570fba25c`. Детали и границы проверки — PROGRESS.md.

Следующий milestone — **v0.4.0 Site Provisioning**. Конкурентная запись во время ротации отдельно не тестировалась. VM E2E использовал вручную установленный root-owned release; последующая production-установка основным installer подтверждена отдельно. Previous release v0.2.1 сохранён.

Далее по исходному roadmap: read-only импорт и сверка существующих сайтов; планирование изменений с dry-run, locks, backups, validation и rollback; Laravel provisioning/deploy; остальные drivers и серверные технологии. Новые изменяющие операции требуют отдельного review. Helper пока разрешает только healthcheck. Configtest/reload остаются заблокированы до отдельной trust policy для configuration-dependent execution; успешная интеграция healthcheck их не разрешает.

v0.4.0, этап 4.1 реализован: валидируемая domain model, три drivers и детерминированный read-only provisioning plan с конфликтами/unknown. Следующий шаг — авторитетные preflight-наблюдения и registry schema для document root; executor, site create и реальные изменения остаются вне этапа 4.1. Версия CLI пока 0.3.0.

## Исторический статус после 4.3.1A/B

Этапы 4.1/4.1.1 и 4.2 прошли review; предыдущая формулировка следующего шага после 4.1 является исторической. **4.3.1A/B завершены** в границах offline Protocol v2 и непривилегированного ICU ABI/IDNA harness. Independent Security Review: **READY для 4.3.2**, 0 Critical / 0 High / 0 Medium / 1 Low.

Development: 61 PHP tests / 932 assertions, 28 Python tests, PHPStan и PHP-CS-Fixer PASS. Independent review: 15 helper tests PASS; PHP tests unavailable из-за Docker socket. ARM64 integration: 25/25 PASS.

Следующий этап — **4.3.2**. До privileged binding обязательны отдельные amd64 verification и privileged ICU trust approval; ARM64 PASS и READY review не заменяют эти условия.

Технический долг LOW: tests/idna/icu76_harness.py:155–160 — capture_output=True накапливает вывод до проверки размера. Реализовать bounded streaming stdout/stderr с остановкой worker при превышении лимита **перед использованием harness как защищённого transport**. Исправление ещё не выполнено. Рабочий privileged dispatch остаётся ограничен helper.healthcheck.

4.3.2 Filesystem & NSS реализован как offline observers, ожидает независимого security review и Debian VM integration. Development checks: 62 PHP tests / 941 assertions, PHPStan/PHP-CS-Fixer и 41 Python tests PASS. Descriptor/ACL/local-files NSS evidence не даёт authoritative READY; configuration parser/executor и privileged dispatch не добавлены. Обязательные amd64 ICU verification/privileged trust approval и LOW bounded streaming harness сохраняются.

## Актуальный статус v0.4.0 — 4.3.2 закрыт

**4.3.2 Filesystem & NSS завершён.** Оба MEDIUM findings закрыты; Final targeted Security Review: **READY**, новых findings нет. Независимый Linux test suite unavailable — результат не обозначается как PASS.

Debian 13.8 ARM64, web UID 1000, umask 002: mount integration PASS/exit 0 (root ext4, /run tmpfs, descriptor confirmed); 38 helper tests PASS за 1.214s, exit 0. Regression failures устранены детерминированными fixtures без ослабления production policy. Последние development checks: 63 PHP tests / 971 assertions, PHPStan/PHP-CS-Fixer PASS, 38 helper + 13 installer Python tests PASS.

Следующий этап — **4.3.3 Configuration Trust**. Offline readiness=blocked и privileged_binding=false сохраняются; authoritative READY и подключение privileged dispatch не разрешены. amd64 ICU verification, отдельный privileged ICU trust approval и LOW bounded streaming harness остаются обязательными незакрытыми условиями. Предыдущие формулировки ожидания review/VM integration выше являются историческими; подробная история сохранена в PROGRESS.md.

## 4.3.3 — Configuration Trust: реализация подготовлена

Добавлены offline Nginx/FPM observers, trusted bounded include graph, declared-name/pool/socket conflicts, effective declared process.max и managed pool resource policy. Границы supported grammar и Debian VM matrix — tests/helper/CONFIGURATION.md. Следующий шаг — независимый security review 4.3.3 и отдельная Debian VM integration. Этап не объявляется integration verified до этих проверок; authoritative READY, privileged dispatch, ICU binding, configtest/reload и executor не разрешены.


## Согласованное завершение 4.3 для managed MVP

Глобальный roadmap v0.1.0–v1.0.0 сохраняется без изменения этапов/версий. Ниже — конечный gate внутри текущего этапа, заменяющий открытое расширение parsers/inventory/audit. Предыдущие записи сохраняются как история. Все пять критериев пока требуют выполнения/подтверждения; согласование плана не означает PASS.

| Acceptance criterion | Минимальная реализация | Способ проверки |
|---|---|---|
| 1. Закрыть 4.3.3 в ограниченном managed profile | Зафиксировать один фактический Debian layout и поддержанные формы; переиспользовать observers. Точечно устранить ложную неоднозначность доказанно не-доменных ASCII names; диагностировать конкретные unsupported directives. Проверить реальные права /run/php, не добавляя исключения по имени. Baseline graph вне parser subset допускается только по явной проверенной prerequisite, без маскировки conflicts | Targeted review; non-root Debian VM fixtures/baseline с точными expected states; UNKNOWN вне профиля и unsafe paths остаются BLOCKED. Baseline PASS не равен полной готовности |
| 2. Root-owned profile и минимальный preflight | Strict декларативная schema с server/operation scope, применимыми версиями и dependency baseline; trusted ownership/ACL/type checks; fingerprints и include membership drift. Разделить три категории и admission result, сохранив observer evidence. Проверять только необходимые targets существующими adapters; без универсального inventory | Unit tests: отсутствующий/неверный/writable/symlink/hardlink profile, drift, новые includes, conflicts и UNKNOWN mandatory — отказ; warnings не отменяют блокировки. VM положительный сценарий подготовленного профиля. Утверждённая prerequisite явно отличима от observed CLEAR |
| 3. IDN amd64 verification/trust approval | Существующий ICU 76.1 harness и общий corpus на Debian amd64; документированное принятие loader/ICU/dependencies/data и условий безопасной загрузки. Независимая Python canonical validation, без замены intl стандартным idna codec | Native ABI/header/runtime report, PHP parity и все IDNA vectors PASS на amd64; targeted trust review. ARM64 результаты сохраняются отдельно. Неподдержанная ICU/невалидный IDN — отказ; никакого privileged binding до approval |
| 4. Configtest/reload trust policy | Утвердить точные binaries/units и их config/module/ini/extension/service dependencies в profile; фиксированные аргументы, controlled environment, bounded process handling, lock/audit, drift check; staged validation до reload. Это gate policy, не разрешение произвольных configtest | Review allowlist и dependency chain; fake adapters проверяют отказ при drift, timeout, invalid config, audit failure и запрет reload после failed validation. На disposable Debian VM — отдельно утверждённая проверка fixed commands и отсутствия исполнения site code от root; production не используется |
| 5. Допуск к Infrastructure Executor | Свести критерии 1–4 в конечный admission contract: независимая проверка запроса, обязательные targets без conflicts/UNKNOWN, применимые prerequisites, повторный preflight под общим lock, фиксированные operations/templates, backup/operation journal/rollback только собственных изменений | Gate review и fake contract tests: stale plan, конкурентная операция, resource collision, ошибка validation/audit и recovery requirements. Выход — разрешение начать разработку executor, не разрешение production execution; его реальные failure/recovery tests обязательны отдельным следующим этапом |

После gate: Infrastructure Executor (identity/directories/ACL/Nginx/FPM/registry) → MariaDB (изолированные database/user/GRANT и secrets) → Git deployment от непривилегированных пользователей по composer.lock в одном working copy → отдельный SSL → Debian VM end-to-end/failure recovery → первый production Laravel-сайт. Не добавляются новые версии или milestones к глобальному roadmap.

### Backlog после MVP

- Универсальная грамматика Nginx/FPM, произвольные modules/layouts, автоматическое доказательство всех свойств системы.
- Обобщённый PHP inventory, произвольные NSS/filesystems/mounts, автоматический аудит внешних masters и service overrides за пределами профиля.
- Автоматический tuning/прогноз RAM, расширенный security audit и установка пакетов.
- DNS automation, расширенный импорт, Redis provisioning, queue/scheduler automation — после первого сайта, если они не являются обязательной зависимостью выбранного приложения.
- LOW bounded streaming ICU harness — сохраняется как технический долг; до использования harness как защищённого transport исправление обязательно, перенос не разрешает небезопасный transport.

Не откладываются IDN, изоляция, trusted paths, обязательные conflict checks, lock/audit/deadline, secret handling и backup/rollback. Ни prerequisite, ни warning не являются blanket exception.

## 4.3.3 — минимальные исправления managed profile реализованы

Реализованы worker_cpu_affinity auto, безопасная single-label ASCII alias classification, новые root-owned managed socket paths и узкий административный PHP scope для configuration smoke. Подготовлен конкретный положительный smoke существующей Debian VM с PHP 8.4 (tests/helper/CONFIGURATION.md). Критерий 1 реализован в коде; окончательный integration/review допуск требует повторного VM smoke и targeted review. Не объявляется выполненным весь gate 4.3: полный profile/minimal admission preflight (критерий 2), amd64 IDN trust approval, configtest/reload policy и допуск executor остаются отдельными незавершёнными критериями. Глобальный roadmap и backlog неизменны.


## Итог 4.3.3 и переход к 4.3.4

4.3.3 Configuration Trust завершён в согласованном ограниченном scope: пользователь подтвердил Debian 13.8 ARM64 smoke (7/7 assertions, exit 0) и helper regression (56/56, exit 0); targeted Security Review — READY, blocking findings=0. Подробные результаты и ограничения независимого воспроизведения зафиксированы в PROGRESS. Offline BLOCKED, privileged_binding=false и snapshot=null сохранены.

Текущий этап — 4.3.4: root-owned profile и минимальный admission preflight (критерий 2 согласованного gate 4.3). Критерий 1 закрыт; критерии 2–5 остаются незавершёнными. Весь gate 4.3, допуск Infrastructure Executor и production execution не объявляются завершёнными или разрешёнными. Согласованные acceptance criteria и backlog сохраняются без расширения.

## 4.3.4 — Managed Profile & Preflight реализован offline

Подготовлены strict root-owned profile v2, bounded baseline drift checks, разделение mandatory/admin/diagnostic и PHP planner/site create integration через непривилегированный transport. Существующие observers переиспользованы; configtest/reload policy подготовлена, но не активирована. Точная схема/candidate/VM smoke — tests/helper/CONFIGURATION.md. Следующий шаг — targeted review и Debian VM smoke 4.3.4, затем gate 4.3.5; это не автоматический допуск Infrastructure Executor.

Сохраняются обязательные blockers: amd64 IDN trust approval; утверждение binary/module/ini/service closure для configtest/reload; реальное административное утверждение profile на сервере; полный approval 4.3.5 до любых privileged operations. V1 dispatch остаётся healthcheck-only. Snapshot не является capability. Глобальный roadmap и ранее согласованный backlog не изменены.


## 4.3.4 завершён — текущий этап 4.3.5

Managed Profile & Preflight **завершён** в согласованных offline-границах. По предоставленным результатам Debian 13.8 ARM64: profile v2 (9 files, 5 directories, 1 symlink) прошёл административный review; 65/65 helper tests PASS за 9.655s; Python smoke 4/4 assertions PASS/exit 0; PHP CLI smoke exit 1, ожидаемый BLOCKED. admission.baseline=clear/baseline_matches, administrative prerequisites CLEAR, Protocol v2/categories присутствуют, conflicts/errors пусты, execution_supported=false, snapshot=null.

Targeted Security Review: **READY**, blocking findings=0. Независимые PHP/Linux tests unavailable — не обозначаются как PASS. Предыдущие записи об ожидании integration/review 4.3.4 сохраняются как исторические.

**Текущий этап — 4.3.5.** IDN/configtest/execution gates остаются закрытыми; завершение 4.3.4 не разрешает privileged execution. Для будущего executor обязателен контролируемый baseline update после собственных изменений: под общим lock, с повторной проверкой исходного baseline, журналом принадлежности изменений и успешной validation; обновлять только подтверждённые dependencies собственной операции. Baseline и инфраструктура должны иметь согласованный recovery/rollback. Автоматическое принятие стороннего drift запрещено; незавершённый update блокирует последующие изменения до восстановления. Глобальный roadmap не меняется.

## 4.3.5 закрыт — архитектурный допуск; 4.4 начат

На baseline `6aad949` получен пользовательский итог Security Review: **READY TO IMPLEMENT EXECUTOR**. 4.3.5 завершён как архитектурный допуск к разработке 4.4, **не допуск к privileged/production execution**. Исторические записи, связывающие разработку executor с завершением его реализации, больше не являются текущим blocker. Глобальный roadmap v0.1.0–v1.0.0 и scope следующих релизов неизменны.

Обязательные execution gates сохранены: amd64 ICU ABI/parity + отдельное privileged binding trust approval; утверждение fixed configtest/reload binary/module/ini/unit closure; independently installed trusted helper/templates; реальный authoritative preflight под lock без mandatory UNKNOWN/conflicts; production mutation adapters, durable journal и проверенное VM failure/recovery/baseline update. Root-доступ и baseline snapshot не заменяют эти условия.

4.4: реализована первая, разрешённая часть — Infrastructure Executor с test adapters, failure injection, фиксированными templates и closed CLI execution gate. Системные user/group/directories/ACL/config/registry изменения моделируются в памяти; v1 dispatch неизменен. Реальные adapters/activation и VM mutation/reboot recovery ещё не завершены. Точный contract и non-root smoke: `tests/executor/README.md`. Это не объявление всего 4.4 завершённым и не открытие новых этапов.

## 4.4 — durable system adapters подготовлены, проверка ожидается

Добавлены реальные filesystem/local account/process adapters, fsync journal/state/backup, rollback freeze/reload ordering и контролируемый baseline CAS/restore. Gate и privileged dispatch не открыты; existing offline preflight остаётся BLOCKED. Не объявляется завершение 4.4 или production readiness.

Следующий шаг: разработчик запускает `make verify PHP_VERSION=8.4`, затем non-root disposable Debian VM сценарий `tests/executor/debian-vm.sh` и targeted review. Native root mutation/crash/reboot matrix приведена в tests/executor/DEBIAN_VM.md и допускается только после обязательных approvals/отдельного reviewed activation change. Остаются amd64 ICU trust approval, authoritative admission, binary/module/ini/unit/account-tool closure, loaded-state proof и независимая trusted installation. Новые parsers/observers, inventory и milestones не добавляются.

## 4.4 — реализация интегрирована; approval и native verification ожидаются

По сообщению разработчика, system-adapter/durable-journal состояние прошло ручной `make verify`: **6/6 PASS, 15 s**. Это результат предыдущего состояния, не новой интеграции.

Связаны authoritative preflight, реальные adapters, ограниченный v2 dispatch и PHP CLI; подготовлены reviewed-authority manifest/pins, gated ICU binding и configtest/reload authority. Конечный Debian VM сценарий включает первый IDN Laravel-сайт, второй PHP-сайт, baseline evolution, deterministic rollback/recovery и общий lock. Parsers/observers не расширены новыми grammars или inventory; существующая нормализация получила gated IDNA callback.

Реализация передана на проверку разработчику: `make verify PHP_VERSION=8.4`, затем security review/amd64 trust approval и native VM matrix после независимой trusted installation. Все approval pins None; production execution не разрешено. 4.4 не объявляется production-verified или полностью закрытым до этих подтверждений. Глобальный roadmap и следующие MariaDB/Git/SSL этапы неизменны.
