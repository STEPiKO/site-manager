# DEPLOYMENT

Блок Application Deployment использует один рабочий каталог и git pull --ff-only; атомарность не гарантируется. Действующий CLI и процедура — [APPLICATION_DEPLOYMENT.md](APPLICATION_DEPLOYMENT.md). Composer install требует composer.lock; composer update запрещён. Миграции, build, maintenance, кеширование и restart настраиваются отдельно. Laravel cache:clear/optimize:clear запрещены без проверки Redis ACL: очистка только своего prefix. Locks, sessions, queues используют persistent Redis. Queue worker — отдельный systemd unit, scheduler — timer, PHP в ExecStart указан явно. Runtime /var/lib/sites/<domain>, журналы /var/log/sites/<domain>.


## Установка CLI на Debian 13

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

Старый layout /opt/site-manager без маркера v2 отклоняется, автоматической миграции нет. Неизвестные каталоги не удаляются. Конфигурации Nginx/PHP/БД/SSH/firewall не меняются. Журнал CLI остаётся в stderr. Подтверждённый ниже E2E не проверяет основной production installer и его аварийные сценарии: тестовый PHP release установлен вручную.

Финальные ограничения установщика: общий PATH задаётся до внешних команд, fd блокировки закрыт во всех web-процессах, BUILD/CHECK используют pipefail. Update передаёт управление install без отдельного захвата flock. Проверяются типы и права доверенных файлов, маркеров и обязательные файлы приложения. Запрет root находится непосредственно в bin/server и bin/site; локальные проверки запускаются от laradock.

После успешной новой активации сохраняются current, previous и одна дополнительная проверенная версия (детерминированный выбор по SHA, не по дате). Любой неизвестный объект блокирует очистку; активная и предыдущая версии не удаляются. Uninstall проверяет весь набор объектов до начала удаления. Manifest использует потоковый SHA-256 и исключает только собственный корневой файл. Модель доверия сборки остаётся прежней.

## Независимая установка helper 0.3.0

Не входит в install/update PHP и не активируется ими. Отдельно проверьте исходники `helper/helper.py`, `helper/install-helper.sh`, `helper/sudoers.example`. Из доверенной root-сессии перенесите проверенные helper.py/install-helper.sh в `/root/site-manager-helper-review` (root:root, каталог 0700, файлы 0600/0700). Не запускайте root-скрипт из web рабочей копии. Получите SHA-256 из независимо проверенной копии, а не автоматически доверяйте хешу web.

```sh
# Только администратор, после review:
bash /root/site-manager-helper-review/install-helper.sh VERIFIED_SHA256
# Отдельная проверка sudoers-кандидата, не активация:
/usr/sbin/visudo -cf /root/site-manager-helper-review/sudoers.example
```

Скрипт проверяет владельцев, права, типы, symlinks и SHA-256 до/после копирования; устанавливает helper.py 0644 в root-owned /usr/local/libexec/site-manager и operation.lock 0600. Python helper не исполняется установщиком. Sudoers пример ограничивает ровно `/usr/bin/python3 -I /usr/local/libexec/site-manager/helper.py`, без дополнительных аргументов, с PASSWD/NOSETENV. Установщик не копирует его в /etc/sudoers.d. Администратор самостоятельно рассматривает активацию и валидирует итоговую конфигурацию `visudo -c`; существующие права web сохраняются. NOPASSWD не требуется для установки и автоматически не включается. При отсутствии подходящей авторизации noninteractive gateway возвращает unavailable.

Независимая установка helper и visudo подтверждены на Debian 13.8 ARM64 Lima VM. Не выдавайте sudo-разрешение на PHP CLI или произвольный Python.


### Security hardening 0.3.0

Предыдущий список configtest-операций отменён: доступен только healthcheck. Обновите независимо проверенные helper.py и install-helper.sh; основной PHP installer не менялся. Установщик дополнительно отвергает hardlinked regular files и создаёт проверенный audit-файл /var/log/site-manager/helper-audit.jsonl. Нельзя подменять audit на symlink.

Воспроизводимый сценарий `tests/helper/debian-vm.sh` предназначен исключительно для одноразовой Debian 13 VM. Администратор заранее создаёт отдельного пользователя `sm-helper-test` без sudo-прав, root-owned review-копии в /root/site-manager-helper-review и маркер /root/site-manager-disposable-vm. После review запускается `SITE_MANAGER_DISPOSABLE_VM=YES bash tests/helper/debian-vm.sh` из доверенной копии сценария. Он проверяет install, права/nlink, visudo, healthcheck, запрещённые операции, contention flock, повторное обновление и отказ sudo после удаления временной policy. Только в этой VM создаётся временная NOPASSWD policy отдельного тестового пользователя, удаляемая trap; web и production sudoers не меняются. Соответствующие интеграционные проверки подтверждены пользователем на Debian VM; результаты приведены ниже.

### Audit logrotate и PHP Gateway E2E

Повторите независимый review/install helper с обновлённым install-helper.sh: policy встроена в доверенный скрипт, эталон — helper/logrotate.conf. Установщик требует существующего безопасного /etc/logrotate.d и не устанавливает пакеты. Неизвестная policy приводит к отказу без её перезаписи. Root проверяет на отдельной VM: `/usr/sbin/logrotate -d /etc/logrotate.d/site-manager-helper`; принудительную ротацию тестировать только на VM. daily/maxsize зависят от расписания logrotate. Новый audit создаётся root:root 0600, restart не нужен.

Предыдущий VM-прогон Debian 13.8 ARM64 пользователем подтверждён: installation/reinstallation, visudo/PASSWD/NOPASSWD/cleanup, allowlist, flock, audit correlation, timeout 4755 ms и отказы на missing audit/unsafe permissions/hardlink lock; восстановление успешно.

Минимальный E2E на той же **отдельной VM**, не production: root заранее устанавливает проверенные PHP release/helper и ограниченную PASSWD-policy для непривилегированного тестового пользователя (без иных NOPASSWD-прав). Затем в одном интерактивном терминале от этого пользователя, используя `tests/helper/gateway-vm.php` из проверенной копии:

```sh
export SITE_MANAGER_DISPOSABLE_VM=YES
sudo -K
/usr/bin/php8.4 tests/helper/gateway-vm.php unavailable
sudo -v
/usr/bin/php8.4 tests/helper/gateway-vm.php ok
sudo -K
/usr/bin/php8.4 tests/helper/gateway-vm.php unavailable
```

sudo -v требует успешного интерактивного ввода пароля; gateway всегда вызывает sudo -n. Сохраните тот же TTY (стандартный timestamp_type=tty); при другой sudo timestamp policy задокументируйте её, не ослабляйте автоматически. Проверяйте exit code каждого шага. При отсутствии helper первый отрицательный тест сам по себе недостаточен: обязательна успешная средняя проверка и корреляция audit. Скрипт запрещает root, использует установленный `/opt/site-manager/current/vendor/autoload.php` и настоящий ProcessPrivilegeGateway. Политику тестового пользователя удаляет администратор после теста. Этот E2E успешно пройден пользователем на Debian VM; он использовал вручную установленный root-owned тестовый release, не production installer.

## Историческая VM-проверка v0.3.0 — до production deployment

Результаты интеграции подтверждены пользователем на Debian 13.8 ARM64, Lima VM: PHP 8.4.28, Composer 2.11.3, logrotate 3.22.0.

- Production bundle: 17 dependencies, server/site 0.3.0.
- Независимая установка и повторная установка helper, установка logrotate policy: PASS. Policy идентична helper/logrotate.conf, root:root 0644, nlink=1.
- Реальная принудительная ротация audit: PASS. SHA256 исходного журнала и архива .1 совпадает, сохранены все 5212 байт. Новый audit-файл: root:root 0600, nlink=1. Healthcheck и audit start/finish после ротации: PASS.
- Реальный PHP Gateway E2E через Symfony Process → sudo -n → Python helper: PASS. До sudo -v — unavailable; после sudo -v в том же TTY — ok; после sudo -K — unavailable. Все три exit code = 0, audit correlation ID совпадает.
- Cleanup: временная PASSWD-policy удалена, пароль тестового пользователя заблокирован, visudo -c PASS, sudo-доступ тестового пользователя отсутствует.
- Предыдущие VM-проверки также подтверждены: visudo, PASSWD denial/NOPASSWD authorization/cleanup, allowlist rejection, flock busy, start/finish correlation; stalled stdin — timeout за 4755 ms; missing audit — unavailable; unsafe lock permissions и hardlink lock — invalid. После восстановления ownership/permissions healthcheck успешен.

Границы проверки: конкурентная запись **во время реальной ротации отдельно не тестировалась**. E2E использовал вручную установленный root-owned тестовый release, а не production installer; этот прогон не подтверждает сквозную установку PHP production installer. На момент этого VM-прогона production deployment ещё предстоял; последующее подтверждение приведено ниже.

## v0.3.0 Privilege Management — completed, deployed and verified on production

Подтверждено пользователем на production Debian 13, amd64. Release commit: `db3e6d4235ee129c2f501560b4fbed3570fba25c`.

- server/site 0.3.0 успешно установлены основным installer; previous release v0.2.1 сохранён.
- SHA256 всех четырёх helper-файлов совпали с протестированными. Независимая установка helper и logrotate policy: PASS.
- Права: helper.py root:root 0644, operation.lock root:root 0600, audit root:root 0600.
- Logrotate policy идентична исходнику; debug validation: PASS.
- Production Gateway E2E: unavailable → sudo -v → ok → sudo -K → unavailable.
- Audit correlation: PASS; duration 1 ms.
- Doctor после авторизации: 21 PASS, 1 WARN, 2 SKIP, 0 FAIL.
- Sudoers не изменялся, NOPASSWD не добавлялся. Системные службы без выявленных регрессий.

Предыдущий статус production deployment pending является историческим и заменён настоящим подтверждением. VM E2E использовал вручную установленный root-owned release; отдельно подтверждена production-установка основным installer. Конкурентная запись во время реальной ротации по-прежнему отдельно не тестировалась; production debug validation не подменяет такой тест.

Следующий milestone — **v0.4.0 Site Provisioning**. При фиксации результатов изменена только документация; новые тесты и production-операции не выполнялись.

## Site Manager Lite — установка и ручная проверка

В текущем workflow команды изменения доступны через `bin/site-helper` из той же
root-owned release, которую уже собирает installer. Helper не берётся из web checkout;
Composer остаётся под web и использует существующий lock. Обновить независимо
проверенные `scripts/*` в `/root/site-manager-installer` перед установкой выбранного
commit. Незакоммиченные изменения этим installer не устанавливаются.

```sh
# macOS Host, существующий Laradock workspace84 — запускает разработчик
make verify PHP_VERSION=8.4
# Debian test VM, только после проверки и выбора commit, выполняет администратор
sudo bash /root/site-manager-installer/update.sh REVIEWED_COMMIT_SHA
sudo -v
site create smoke.example.test --driver=php --php=8.4 --dry-run
site create smoke.example.test --driver=php --php=8.4
site php smoke.example.test 8.5
site disable smoke.example.test
site enable smoke.example.test
site logs smoke.example.test --type=error
site remove smoke.example.test --purge --confirm=smoke.example.test
```

Installer создаёт отсутствующие root-owned `/var/lib/sites`, `/var/log/sites`,
`/run/site-manager`, сохраняет чужие объекты отказом, устанавливает точную tmpfiles
policy для socket parent после reboot. Нужны существующие web/www-data/adm,
PHP 8.4 CLI с intl/posix, целевые FPM 8.4/8.5, Nginx, ACL, getent, util-linux,
shadow tools и systemd. Пакеты, sudoers и окружение не создаются автоматически.
Общий `/var/www` должен принадлежать root и не допускать group/other write;
исходники конкретных сайтов будут принадлежать web.

VM acceptance дополнительно: Laravel + Static + IDN; HTTP через локальный Host header;
Nginx читает public, runtime не пишет index.php/.env и чужой site, но пишет Laravel
storage/bootstrap/cache; default ACL новых файлов; native configtest/reload; второй
сайт; конфликт domain/user/path; symlinks; PHP switch rollback; remove keep/purge;
reboot восстанавливает socket parent. Создание/запуск приложений не выполняются root.
Unit tests используют temporary filesystem и fake системные команды, не доказывают
реальные Debian ACL/service semantics. Результаты VM и текущего verify — unavailable.

Ручное восстановление: остановить сторонние изменения, прочитать root-only
`/var/lib/site-manager/sites.pending`, затем `manifest.json` указанного backup.
`files` перечисляет исходные пути и наличие; N-й элемент соответствует `N.bak`,
если `existed=true`. Восстановить содержимое/отсутствие и `enabled_target`, проверить
Nginx/FPM и выполнить нужные reload. Сверить registry и оставшиеся account/directories.
Только после этого убрать pending marker. Не удалять пользовательские данные при
восстановлении вслепую. Автоматический crash recovery и очистка backups отсутствуют.
