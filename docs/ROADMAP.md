# ROADMAP

- 0.1.0: read-only CLI, конфигурации, диагностика, обнаружение инфраструктуры и установка утилиты.
- 0.2.0–0.2.1: CLI UX & Diagnostics и visual polish завершены.
- 0.3.0 Privilege Management: **completed, deployed and verified on production**. Подтверждены Debian 13.8 ARM64 Lima VM и production Debian 13 amd64: установка основным installer, независимая установка helper/logrotate, Gateway E2E и doctor без FAIL. Production commit: `db3e6d4235ee129c2f501560b4fbed3570fba25c`. Детали и границы проверки — PROGRESS.md.

Следующий milestone — **v0.4.0 Site Provisioning**. Конкурентная запись во время ротации отдельно не тестировалась. VM E2E использовал вручную установленный root-owned release; последующая production-установка основным installer подтверждена отдельно. Previous release v0.2.1 сохранён.

Далее по исходному roadmap: read-only импорт и сверка существующих сайтов; планирование изменений с dry-run, locks, backups, validation и rollback; Laravel provisioning/deploy; остальные drivers и серверные технологии. Новые изменяющие операции требуют отдельного review. Helper пока разрешает только healthcheck. Configtest/reload остаются заблокированы до отдельной trust policy для configuration-dependent execution; успешная интеграция healthcheck их не разрешает.

v0.4.0, этап 4.1 реализован: валидируемая domain model, три drivers и детерминированный read-only provisioning plan с конфликтами/unknown. Следующий шаг — авторитетные preflight-наблюдения и registry schema для document root; executor, site create и реальные изменения остаются вне этапа 4.1. Версия CLI пока 0.3.0.

## Актуальный статус v0.4.0

Этапы 4.1/4.1.1 и 4.2 прошли review; предыдущая формулировка следующего шага после 4.1 является исторической. **4.3.1A/B завершены** в границах offline Protocol v2 и непривилегированного ICU ABI/IDNA harness. Independent Security Review: **READY для 4.3.2**, 0 Critical / 0 High / 0 Medium / 1 Low.

Development: 61 PHP tests / 932 assertions, 28 Python tests, PHPStan и PHP-CS-Fixer PASS. Independent review: 15 helper tests PASS; PHP tests unavailable из-за Docker socket. ARM64 integration: 25/25 PASS.

Следующий этап — **4.3.2**. До privileged binding обязательны отдельные amd64 verification и privileged ICU trust approval; ARM64 PASS и READY review не заменяют эти условия.

Технический долг LOW: tests/idna/icu76_harness.py:155–160 — capture_output=True накапливает вывод до проверки размера. Реализовать bounded streaming stdout/stderr с остановкой worker при превышении лимита **перед использованием harness как защищённого transport**. Исправление ещё не выполнено. Рабочий privileged dispatch остаётся ограничен helper.healthcheck.
