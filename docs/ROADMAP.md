# ROADMAP

- 0.1.0: read-only CLI, конфигурации, диагностика, обнаружение инфраструктуры и установка утилиты.
- 0.2.0–0.2.1: CLI UX & Diagnostics и visual polish завершены.
- 0.3.0 Privilege Management: **completed, deployed and verified on production**. Подтверждены Debian 13.8 ARM64 Lima VM и production Debian 13 amd64: установка основным installer, независимая установка helper/logrotate, Gateway E2E и doctor без FAIL. Production commit: `db3e6d4235ee129c2f501560b4fbed3570fba25c`. Детали и границы проверки — PROGRESS.md.

Следующий milestone — **v0.4.0 Site Provisioning**. Конкурентная запись во время ротации отдельно не тестировалась. VM E2E использовал вручную установленный root-owned release; последующая production-установка основным installer подтверждена отдельно. Previous release v0.2.1 сохранён.

Далее по исходному roadmap: read-only импорт и сверка существующих сайтов; планирование изменений с dry-run, locks, backups, validation и rollback; Laravel provisioning/deploy; остальные drivers и серверные технологии. Новые изменяющие операции требуют отдельного review. Helper пока разрешает только healthcheck. Configtest/reload остаются заблокированы до отдельной trust policy для configuration-dependent execution; успешная интеграция healthcheck их не разрешает.

v0.4.0, этап 4.1 реализован: валидируемая domain model, три drivers и детерминированный read-only provisioning plan с конфликтами/unknown. Следующий шаг — авторитетные preflight-наблюдения и registry schema для document root; executor, site create и реальные изменения остаются вне этапа 4.1. Версия CLI пока 0.3.0.
