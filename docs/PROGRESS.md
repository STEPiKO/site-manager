# Прогресс

Реализован read-only CLI: server info/status/doctor/services/php list и site list/info. Добавлены InspectionResult и SiteConfiguration, строгий YAML repository, метрики памяти/Swap, load average, число CPU, дисковое пространство корневой ФС, состояния systemd и FPM. Monolog пишет структурированные события в stderr без доменов, содержимого конфигураций и ошибок внешних процессов. Системные конфигурации не изменяются.

Проверки: make format check PHP_VERSION=8.4; PHP 8.4.28, PHPUnit: 9 тестов, 24 assertions; PHPStan level 8 и PSR-12 проходят. Подмены MemoryFiles/FakeProcesses не выполняют системные операции.

Ограничения: CPU представлен load average, а не процентом загрузки; метрики отражают окружение процесса (в Docker могут отражать хост), cgroup-квоты не рассчитываются. Диск проверяется для /. Doctor проверяет доступность конфигурации, ОС и основных служб; это не аудит безопасности или проверка nginx -t. PHP-каталоги показывают зарегистрированные версии, FPM проверяется отдельно. Нет сетевых проверок MariaDB/Redis и доступа к секретам. Чтение запрещает symlinks, но не обеспечивает защиту от конкурентной подмены файлов; привилегированный запуск пока не рекомендуется. Полное импортирование sandbox.test и операции изменения относятся к следующим этапам.

Следующий этап: read-only импорт и сверка существующей инфраструктуры sandbox.test, затем планирование изменений с dry-run, locks, backups и rollback.


## Подготовка установки и discovery

Добавлены install/update/uninstall с явным PHP 8.4, сборкой от web, root-owned установкой, сохранением конфигурации и предыдущей версии. Добавлены site discover и site inspect для незарегистрированного sandbox.test; связь Nginx sockets с FPM pools, runtime users и PHP versions, декларации systemd workers/timers, наблюдаемость document roots. Чтение ограничено разрешёнными полями; секреты не выводятся.

Ограничения discovery и последовательность установки: docs/COMMANDS.md и docs/DEPLOYMENT.md. Реальной установки и SSH не выполнялось. Следующее действие: проверить установку/обновление/откат на отдельной тестовой Debian 13 VM, затем собрать read-only отчёт sandbox.test от web и уточнить неподдержанные формы конфигурации. Автоматического импорта нет.

Последние проверки этапа: `bash -n scripts/install.sh scripts/update.sh scripts/uninstall.sh` — успешно; `make check PHP_VERSION=8.4` — PHPUnit 12 тестов/33 assertions, PHPStan level 8 без ошибок, PHP-CS-Fixer без изменений. Установочные сценарии проверены только синтаксически и просмотром кода, не исполнением.

## Ревью установщика

Добавлены releases/current/previous только для утилиты, rollback, общий доверенный модуль, проверка SHA-256 manifest и ограниченный архивный валидатор. Origin переведён на приватный Deploy Key alias. PHP-команды не изменялись. Root execution запрещён в установленных entrypoints; manifest подтверждает целостность, не происхождение сборки.

Проверки: каждый из пяти shell-файлов отдельно через bash -n; Python archive/switch tests — 7 тестов; make check PHP_VERSION=8.4 — 12 PHP-тестов/33 assertions, PHPStan и форматирование успешно. Тесты переключения используют временные каталоги и имитацию ошибки mv; проверка сохранения конфигурации статическая. Полные сценарии неудачной сборки, reboot/crash и uninstall на Debian ещё не испытаны. Реальная установка не запускалась. Следующий шаг — интеграционные проверки на отдельной Debian 13 VM.

## Финальные точечные исправления

Исправлены PATH, pipefail, наследование flock, update без двойной блокировки, проверки типов/маркеров и обязательных файлов. Запрет root перенесён в PHP entrypoints; sed-инъекция удалена. Rollback executable. Retention оставляет current/previous/один дополнительный release, неизвестные объекты не удаляет; uninstall проверяет их заранее. Git ignore Python/PHP-CS-Fixer кешей подтверждён.

Проверки: Python — 11 тестов успешно; каждый scripts/*.sh проверен отдельным bash -n; make check PHP_VERSION=8.4 с macOS Host — 12 тестов/33 assertions, PHPStan и PHP-CS-Fixer успешно. Реальные установка/удаление и аварийные сценарии на Debian VM не выполнялись; это остаётся следующим действием. Manifest не доказывает происхождение кода.

## Исправление production bundle

В Laradock воспроизведена ошибка после установки 17 production-зависимостей из composer.lock во временный каталог. Первый отклонённый объект: `vendor/psr/container/.gitignore`; причиной был общий запрет скрытых компонентов пути. Рабочий vendor не изменялся.

Security policy теперь разрешает обычные скрытые файлы, но запрещает .git, .env*, абсолютные пути, traversal, ссылки, специальные файлы, дубликаты и конфликты file/directory. Сохраняются ограничения корней, размеров и числа записей. Ошибки содержат экранированное имя и причину. Packaging исключает служебные файлы проекта отдельно; vendor/bin и обычные vendor dotfiles сохраняются.

Добавлен `make test-bundle PHP_VERSION=8.4`: реальный composer install --no-dev во временном каталоге, сборка/распаковка, required/record/verify, обе CLI --version и проверка JSON. Проверки: 13 Python-тестов, интеграционный тест успешно, отдельные shell syntax checks успешно, make check PHP_VERSION=8.4 — PHPUnit 12/33, PHPStan и PHP-CS-Fixer успешно. Production не изменялся. Модель доверия manifest неизменна; установка и атомарное переключение на Debian VM остаются отдельной проверкой.
