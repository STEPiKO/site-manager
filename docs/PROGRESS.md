# Прогресс

Реализован read-only CLI: server info/status/doctor/services/php list и site list/info. Добавлены InspectionResult и SiteConfiguration, строгий YAML repository, метрики памяти/Swap, load average, число CPU, дисковое пространство корневой ФС, состояния systemd и FPM. Monolog пишет структурированные события в stderr без доменов, содержимого конфигураций и ошибок внешних процессов. Системные конфигурации не изменяются.

Проверки: make format check PHP_VERSION=8.4; PHP 8.4.28, PHPUnit: 9 тестов, 24 assertions; PHPStan level 8 и PSR-12 проходят. Подмены MemoryFiles/FakeProcesses не выполняют системные операции.

Ограничения: CPU представлен load average, а не процентом загрузки; метрики отражают окружение процесса (в Docker могут отражать хост), cgroup-квоты не рассчитываются. Диск проверяется для /. Doctor проверяет доступность конфигурации, ОС и основных служб; это не аудит безопасности или проверка nginx -t. PHP-каталоги показывают зарегистрированные версии, FPM проверяется отдельно. Нет сетевых проверок MariaDB/Redis и доступа к секретам. Чтение запрещает symlinks, но не обеспечивает защиту от конкурентной подмены файлов; привилегированный запуск пока не рекомендуется. Полное импортирование sandbox.test и операции изменения относятся к следующим этапам.

Следующий этап: read-only импорт и сверка существующей инфраструктуры sandbox.test, затем планирование изменений с dry-run, locks, backups и rollback.


## Подготовка установки и discovery

Добавлены install/update/uninstall с явным PHP 8.4, сборкой от web, root-owned установкой, сохранением конфигурации и предыдущей версии. Добавлены site discover и site inspect для незарегистрированного sandbox.test; связь Nginx sockets с FPM pools, runtime users и PHP versions, декларации systemd workers/timers, наблюдаемость document roots. Чтение ограничено разрешёнными полями; секреты не выводятся.

Ограничения discovery и последовательность установки: docs/COMMANDS.md и docs/DEPLOYMENT.md. Реальной установки и SSH не выполнялось. Следующее действие: проверить установку/обновление/откат на отдельной тестовой Debian 13 VM, затем собрать read-only отчёт sandbox.test от web и уточнить неподдержанные формы конфигурации. Автоматического импорта нет.

Последние проверки этапа: `bash -n scripts/install.sh scripts/update.sh scripts/uninstall.sh` — успешно; `make check PHP_VERSION=8.4` — PHPUnit 12 тестов/33 assertions, PHPStan level 8 без ошибок, PHP-CS-Fixer без изменений. Установочные сценарии проверены только синтаксически и просмотром кода, не исполнением.
