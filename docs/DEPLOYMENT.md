# DEPLOYMENT

Текущий этап ничего не развёртывает. Будущий deploy использует один рабочий каталог и git pull --ff-only; атомарность не гарантируется. Composer install требует composer.lock; composer update запрещён. Миграции, build, maintenance, кеширование и restart настраиваются отдельно. Laravel cache:clear/optimize:clear запрещены без проверки Redis ACL: очистка только своего prefix. Locks, sessions, queues используют persistent Redis. Queue worker — отдельный systemd unit, scheduler — timer, PHP в ExecStart указан явно. Runtime /var/lib/sites/<domain>, журналы /var/log/sites/<domain>.


## Установка read-only версии на Debian 13

Предварительно нужны PHP 8.4 CLI с расширениями зависимостей, Composer `/usr/local/bin/composer`, Git, Python 3, util-linux (flock/runuser), tar. Скрипты пакеты не устанавливают. Рабочая копия принадлежит web. Выберите и проверьте конкретный commit из доверенного репозитория; проверка origin не заменяет проверку кода. Установщик не выполняет Git pull.

От пользователя web:

```sh
mkdir -p /var/www/web/tools
cd /var/www/web/tools
git clone https://github.com/STEPiKO/site-manager.git
cd site-manager
git log -1 --format=%H
```

При существующей рабочей копии пропустите clone. Изменения этого этапа должны быть предварительно закоммичены и доставлены в репозиторий выбранным вами способом. Незакоммиченные файлы не устанавливаются.

Проверьте scripts/install.sh, update.sh, uninstall.sh выбранного commit. Из доверенной root-сессии перенесите проверенные скрипты в root-owned каталог `/root/site-manager-installer` (0755, файлы 0700). Не запускайте sudo непосредственно для изменяемого web скрипта. В командах ниже замените `TRUSTED_40_CHARACTER_COMMIT_SHA` на проверенный SHA:

```sh
# root: после проверки и переноса скриптов
bash /root/site-manager-installer/install.sh TRUSTED_40_CHARACTER_COMMIT_SHA
# web: проверка установленной версии
/usr/local/bin/server info --json
/usr/local/bin/site discover --json
/usr/local/bin/site inspect sandbox.test --json
```

Обновление: web самостоятельно получает нужный commit через Git; root запускает `bash /root/site-manager-installer/update.sh TRUSTED_40_CHARACTER_COMMIT_SHA`. Composer install из lock, без plugins/scripts, выполняется от web. Приложение при сборке проверяется от web, затем переносится в root-owned `/opt/site-manager`. Все файлы архива проверяются: ссылки и специальные файлы запрещены. Предыдущая установка сохраняется в `/opt/site-manager.previous`; переключение двух каталогов имеет короткое окно недоступности и не является атомарным. Ошибка сборки не затрагивает установленную версию.

Конфигурация `/etc/site-manager/config.yaml` создаётся только при отсутствии; существующие конфигурации не переписываются. Runtime `/var/lib/site-manager`, журнал `/var/log/site-manager`. CLI продолжает писать журнал в stderr: автоматическое перенаправление в файл не настраивается.

Удаление: `bash /root/site-manager-installer/uninstall.sh`. Удаляются приложение, предыдущая версия и только принадлежащие установке symlink-точки входа; конфигурации, runtime и журналы сохраняются. Установка и удаление требуют окна обслуживания. Скрипты не запускают приложение от root и не меняют сервисные конфигурации.

Установка проверена статически, но ещё не испытана на отдельной Debian 13 VM. Не считать shell syntax check интеграционным тестом установки. Права web определяют доступность диагностики; не повышайте привилегии CLI автоматически ради чтения закрытых файлов.
