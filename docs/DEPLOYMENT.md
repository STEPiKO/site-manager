# DEPLOYMENT

Текущий этап ничего не развёртывает. Будущий deploy использует один рабочий каталог и git pull --ff-only; атомарность не гарантируется. Composer install требует composer.lock; composer update запрещён. Миграции, build, maintenance, кеширование и restart настраиваются отдельно. Laravel cache:clear/optimize:clear запрещены без проверки Redis ACL: очистка только своего prefix. Locks, sessions, queues используют persistent Redis. Queue worker — отдельный systemd unit, scheduler — timer, PHP в ExecStart указан явно. Runtime /var/lib/sites/<domain>, журналы /var/log/sites/<domain>.


## Установка read-only версии на Debian 13

Только утилита использует `/opt/site-manager/releases/<sha>`, `current` и `previous`. Сайты сохраняют один Git working copy. Ссылки переключаются атомарно через rename в /opt/site-manager. Пара current/previous не является единой транзакцией при аварийном завершении процесса.

Приватный репозиторий использует заранее настроенный read-only Deploy Key и SSH alias github-site-manager. Ключи установщик не создаёт. От web:

```sh
mkdir -p /var/www/web/tools
cd /var/www/web/tools
git clone git@github-site-manager:STEPiKO/site-manager.git
cd site-manager
git log -1 --format=%H
```

Существующий origin должен быть ровно `git@github-site-manager:STEPiKO/site-manager.git`. Выберите проверенный 40-символьный commit. Незакоммиченные файлы не устанавливаются. Требуются PHP 8.4 с posix и расширениями зависимостей, Composer /usr/local/bin/composer, Python 3, Git, tar, flock/runuser; пакеты автоматически не устанавливаются.

Из доверенной root-сессии создайте `/root/site-manager-installer` (0755). После независимого просмотра выбранного commit перенесите туда install.sh, update.sh, rollback.sh, uninstall.sh, common.sh и artifact.py. Все файлы должны принадлежать root, быть обычными файлами с режимом 0700. Не выполняйте sudo для скриптов из web working copy. Общий модуль загружается только по фиксированному доверенному пути.

```sh
# root: SHA заменить на выбранный проверенный commit
bash /root/site-manager-installer/install.sh SHA
bash /root/site-manager-installer/update.sh SHA
bash /root/site-manager-installer/rollback.sh
# web
server info --json
site inspect sandbox.test --json
# root: конфигурации, runtime и logs сохраняются
bash /root/site-manager-installer/uninstall.sh
```

Git/Composer и проверки автозагрузчика, двух entrypoints, platform requirements и JSON выполняются от web до активации. Используется PHP 8.4. Ошибка проверки не переключает current. Повторный SHA допустим только при совпадении manifest. Rollback не собирает код и меняет current на проверенную previous, сохраняя обратное переключение. Старые release-каталоги автоматически не очищаются.

Архив ограничен 512 MiB, 50000 записями и 512 MiB распакованных данных. Разрешены bin, src, vendor, resources, config, composer.json и composer.lock; запрещены дубликаты, ссылки, специальные файлы, traversal, конфликты file/directory, .git и .env*. Обычные скрытые файлы vendor разрешены; исключение служебных файлов проекта выполняется при упаковке. Владельцы и права архива не наследуются. Root создаёт SHA-256 manifest после фиксации снимка; дальнейшие проверки обнаруживают изменение файлов. Manifest не является подписью и не доказывает соответствие выбранному commit: web и цепочка Composer остаются доверенными участниками сборки. Независимая аттестация артефакта пока отсутствует.

Запуск установленного PHP от root запрещён политикой, стандартные entrypoints дополнительно проверяют euid. Это не sandbox против вредоносного кода или root, намеренно обходящего entrypoint. Привилегированных операций приложение не предоставляет. Не подключайте vendor/autoload.php установленной сборки в root-процесс.

Старый layout /opt/site-manager без маркера v2 отклоняется, автоматической миграции нет. Неизвестные каталоги не удаляются. Конфигурации Nginx/PHP/БД/SSH/firewall не меняются. Журнал CLI остаётся в stderr. Реальное испытание установки и аварийных сценариев на отдельной Debian 13 VM ещё необходимо.

Финальные ограничения установщика: общий PATH задаётся до внешних команд, fd блокировки закрыт во всех web-процессах, BUILD/CHECK используют pipefail. Update передаёт управление install без отдельного захвата flock. Проверяются типы и права доверенных файлов, маркеров и обязательные файлы приложения. Запрет root находится непосредственно в bin/server и bin/site; локальные проверки запускаются от laradock.

После успешной новой активации сохраняются current, previous и одна дополнительная проверенная версия (детерминированный выбор по SHA, не по дате). Любой неизвестный объект блокирует очистку; активная и предыдущая версии не удаляются. Uninstall проверяет весь набор объектов до начала удаления. Manifest использует потоковый SHA-256 и исключает только собственный корневой файл. Модель доверия сборки остаётся прежней.
