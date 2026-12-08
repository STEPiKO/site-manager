# ROADMAP

- 0.1.0: read-only CLI, конфигурации, диагностика, обнаружение инфраструктуры и установка утилиты.
- 0.2.0–0.2.1: CLI UX & Diagnostics и visual polish завершены.
- 0.3.0 Privilege Management: **implementation and integration verified, production deployment pending**. Подтверждены Debian 13.8 ARM64 Lima VM, независимая установка helper/logrotate, реальная ротация и PHP Gateway E2E. Детали и границы проверки — PROGRESS.md.

Следующее действие — контролируемое production deployment v0.3.0. Конкурентная запись во время ротации отдельно не тестировалась. E2E использовал вручную установленный root-owned release и не проверял production installer.

Далее по исходному roadmap: read-only импорт и сверка существующих сайтов; планирование изменений с dry-run, locks, backups, validation и rollback; Laravel provisioning/deploy; остальные drivers и серверные технологии. Новые изменяющие операции требуют отдельного review. Helper пока разрешает только healthcheck. Configtest/reload остаются заблокированы до отдельной trust policy для configuration-dependent execution; успешная интеграция healthcheck их не разрешает.
