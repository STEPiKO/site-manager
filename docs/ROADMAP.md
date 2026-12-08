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
