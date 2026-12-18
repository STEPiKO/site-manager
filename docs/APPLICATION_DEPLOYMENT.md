# Application Deployment — Site Manager Lite

Блок 2 использует прежний site-helper, sites.lock, SiteParameters/registry и installer.
Все команды ниже запускаются администратором без root UID после `sudo -v`.
Домен принимает Unicode/Punycode. Общие флаги: `--json`, `--dry-run`, `--confirm=DOMAIN`.
Dry-run проверяет контракт и регистрацию, показывает intent, но не запускает
приложение/системные инструменты и не подтверждает доступность внешних сервисов.

## CLI Contract

| Команды | Параметры и результат |
|---|---|
| `site db create/info/password/remove DOMAIN` | Отдельная БД/user; password генерирует новый пароль и обновляет .env |
| `site db import DOMAIN FILE` | Абсолютный файл, доступный runtime UID; необходимо --confirm |
| `site db export DOMAIN` | SQL dump в /var/lib/sites/DOMAIN/database-export-ID.sql, mode 0600, runtime owner |
| `site redis create/info/clear/password/remove DOMAIN` | Оба instances; clear/remove требуют --confirm |
| `site git setup DOMAIN` | --repository=git@host:owner/project.git, --branch=main; интерактивный запрос repository |
| `site git info/pull DOMAIN` | Публичная конфигурация / flat working copy, pull --ff-only |
| `site deploy DOMAIN` | --frontend (npm ci/build), --skip-migrations, --health-path=/health |
| `site env edit DOMAIN` | Editor от вызывающего UID; --file=FILE для автоматизации/JSON |
| `site env check DOMAIN` | Laravel bootstrap от runtime UID, проверка config и подключений без вывода секретов |
| `site dns check DOMAIN` | dig A/AAAA и сравнение с адресами интерфейсов; --address=PUBLIC_IP при NAT |
| `site ssl issue DOMAIN` | --email=EMAIL (интерактивный запрос), --address=PUBLIC_IP при NAT; согласие с CA terms |
| `site ssl info/renew/remove DOMAIN` | Certbot; remove требует --confirm |
| `site queue enable/disable/status/restart/logs DOMAIN` | systemd service, журнал последних 100 строк |
| `site scheduler enable/disable/status/logs DOMAIN` | systemd oneshot + timer каждую минуту |

Новых действий вне этого контракта нет. `db remove/import`, `redis clear/remove`,
`ssl remove`, а также Laravel deploy с миграциями требуют повторить домен либо интерактивно, либо через --confirm.
JSON и non-TTY не запрашивают ввод. Пароли в CLI options не принимаются.
Для editor используется EDITOR как путь к executable без аргументов; временный
файл 0600 удаляется после выхода. Editor может создавать собственные backup/swap
файлы — его локальная конфигурация остаётся ответственностью администратора.

## Предпосылки

На существующем Debian заранее установлены MariaDB с локальной socket-аутентификацией
root, mariadb/mariadb-dump, оба Redis instances, redis-cli, Git/OpenSSH, Composer
(`/usr/local/bin/composer`), dig, curl, Certbot с certbot.timer, systemd и ACL.
PHP берётся из регистрации сайта; `/var/lib/site-manager/php-bin/VERSION/php`
указывает на системный PHP этой версии и добавляется в PATH дочерних процессов.
Это не меняет системные alternatives. npm нужен только с --frontend.
Installer переносит новые bin/src в обычной root-owned release; отдельной установки
application helper и новых sudoers правил нет. Обновить CLI штатным installer из
проверенного commit; незакоммиченные файлы в release не попадут.

Redis должен использовать aclfile с разрешённым ACL SAVE. Если административный
пользователь требует пароль, заранее создать root-owned 0600 файл
`/etc/site-manager/redis-admin.json` с объектами `6379` и `6380`, каждый с полями
`username` и `password`. Не помещать значения в Git, YAML, shell history или argv;
заполнить файл защищённым редактором. При отсутствии файла используется default
без пароля; недоступный admin доступ не обходится. Port 6379 сохраняет существующую
allkeys-lfu policy, 6380 — noeviction/AOF; утилита не перенастраивает instances.

В `/etc/ssh/ssh_known_hosts` должны быть независимо проверенные ключи Git-сервера.
Автоматического доверия ssh-keyscan нет. `git setup` показывает только public key;
его нужно зарегистрировать **read-only deploy key** в Git provider. Утилита не может
принудительно выставить remote permissions через SSH. Private key создаётся от web
в `/var/www/web/.ssh/site-manager-IDENTITY/`, вне source/registry.

## Nuxt

Драйвер `nuxt` поддерживает SSR и API [Nitro node-server](https://nitro.build/deploy/runtimes/node).
На сервере нужен совместимый с проектом системный Node.js с флагом `--env-file`
и npm в /usr/bin. Установку пакетов администратор выполняет отдельно. Репозиторий
должен содержать package.json со скриптом build и package-lock.json в одном каталоге.
Приоритет у корневого package.json. Если его нет, после Git pull деплой выбирает
`frontend/` без симлинков. Другие подкаталоги автоматически не ищутся.
Git и управляемый .env остаются в корне. В frontend скрипт build должен принимать
`--dotenv ../.env` (например, `nuxt build`). После проверки сборки deploy при необходимости
обновляет WorkingDirectory и путь к .env в unit. Пересоздавать сайт не требуется.
Проверить версию по engines проекта, наличие ресурсов для сборки и поддержку
NITRO_UNIX_SOCKET. Сборка выполняется от web, которому доверены все исходники.
Нужен проверенный проект. Приватные значения не включать в NUXT_PUBLIC_*.

После обновления Site Manager штатным installer выполнить от web на Debian.
Заменить URL и ветку на реальные. При ошибке остановиться.

```bash
sudo -v
D=remont.stepanovpavel.xyz
/usr/bin/node --version
/usr/bin/npm --version
site create "$D" --driver=nuxt --dry-run
site create "$D" --driver=nuxt --no-interaction
site git setup "$D" --repository=git@github.com:OWNER/REPO.git --branch=main
# Добавить показанный публичный ключ в репозиторий только для чтения.
# Проверить ключ Git-хоста в /etc/ssh/ssh_known_hosts.
site git pull "$D"
# При необходимости заполнить NUXT_* через site env edit "$D".
site deploy "$D" --health-path=/
site env check "$D"
curl --noproxy '*' --resolve "$D:80:127.0.0.1" -fsS -o /dev/null -w '%{http_code}\n' "http://$D/"
site dns check "$D" --address=45.86.180.41
# После проверки A/AAAA и доступности HTTP извне
site ssl issue "$D" --address=45.86.180.41
curl -fsS -o /dev/null -w '%{http_code}\n' "https://$D/"
```

Создание устанавливает unit без запуска до первой сборки. Nginx проксирует запросы
на Unix-сокет из /run, до старта возможен 502. Для обновлений достаточно `site deploy`
с доменом. После Git pull утилита останавливает службу на время npm ci и npm run build.
Флаг --frontend не нужен. При ошибке служба может остаться остановленной, проверить
sites.pending и резервную копию. Автоматического отката приложения нет.
Node запускает .output/server/index.mjs с .env от runtime UID, лимит памяти 512 МБ.
Изменение env перезапускает активный процесс. Для значений времени сборки повторить deploy.
`site disable` останавливает службу, `site enable` запускает имеющуюся сборку,
`site remove` снимает unit. Диагностика по имени unit из результата deploy.

```bash
UNIT=site-manager-sm_$(printf %s "$D" | sha256sum | cut -c1-24)-nuxt.service
systemctl show "$UNIT" -p ActiveState -p User -p MainPID
sudo journalctl -u "$UNIT" -n 40 --no-pager
```

## Laravel и два Redis connections

Существующий проект должен поддерживать Redis ACL username/password и два соединения.
У типового Laravel оба connection могут по умолчанию читать REDIS_PORT, поэтому
до deploy подготовить в репозитории `config/database.php`:

- `redis.default`: REDIS_HOST, REDIS_PORT, REDIS_USERNAME, REDIS_PASSWORD, database 0;
- `redis.cache`: REDIS_CACHE_HOST, REDIS_CACHE_PORT, REDIS_CACHE_USERNAME,
  REDIS_CACHE_PASSWORD, database 0;
- `redis.options.prefix`: REDIS_PREFIX; не переопределять prefix на уровне connections;
- не использовать URL, который перекрывает host/port/credentials этих connections;
- cache использует cache connection; sessions/queues — persistent default connection.

Утилита задаёт соответствующие .env значения: persistent 6380, cache 6379, отдельные
случайные passwords, общий уникальный `sm_HASH:` key/channel prefix, DB=0.
CACHE_STORE/CACHE_DRIVER=redis, QUEUE_CONNECTION=redis, SESSION_DRIVER=redis.
Channel names приложения также должны включать выделенный prefix; автоматическая
подстановка channel prefix зависит от используемого Redis клиента приложения.
`env check` загружает реальную Laravel configuration **под runtime UID**, проверяет
APP_KEY/debug, DB connection и краткоживущие Redis probe keys в обоих instances.
Проверка может выполнять код bootstrap приложения; это не root execution.

Секреты генерируются в root-only `/var/lib/site-manager/apps/DOMAIN/secrets.json`
и записываются в .env от web с read ACL только runtime UID. Metadata хранится в
state.json рядом, схема существующего YAML registry не расширяется. .env исключается
локальным .git/info/exclude; tracked .env/.env.* (кроме .env.example) блокируют pull.
После rotation обновляются config cache/FPM и работающая queue. Нельзя одновременно
менять .env/deploy из сторонних процессов. Единственный deploy-user web доверен всем
source trees; это не изоляция от скомпрометированного web.

## Порядок развёртывания

```sh
sudo -v
site create example.com --driver=laravel --php=8.4
site git setup example.com --repository=git@github.com:owner/project.git --branch=main
# Зарегистрировать показанный public key read-only, проверить SSH host key.
site git pull example.com
site db create example.com
site redis create example.com
site env edit example.com
site deploy example.com --frontend --health-path=/health --confirm=example.com
site dns check example.com --address=PUBLIC_IP
site ssl issue example.com --email=admin@example.com --address=PUBLIC_IP
site queue enable example.com
site scheduler enable example.com
```

Git/Composer/npm и их hooks работают от web; Artisan — от runtime UID. Перед подтверждением миграций проверить их возможное удаление данных. Composer
использует install и существующий composer.lock, npm — ci и package-lock.json.
Deployment останавливает управляемых consumers, делает fast-forward, Composer/build,
восстанавливает узкие ACL и необходимые Laravel writable directories, config:cache,
env check, migrate --force, route:cache, view:cache, restart queue/timer/FPM и HTTP
healthcheck через loopback с Host/SNI сайта. cache:clear/optimize:clear не вызываются.
APP_KEY генерируется только при отсутствии или пустом значении; существующий ключ
нельзя менять при обычном deploy. Flat working copy не обеспечивает atomic rollback.

TLS выдаётся через Certbot webroot в защищённый `/var/lib/site-manager/acme`, затем
включается HTTPS и HTTP redirect после nginx -t. Certbot timer и фиксированный
root-owned deploy hook выполняют nginx -t/reload после renewal. DNS и доступность
порта 80 из интернета настраиваются вручную. Поддерживается один canonical domain
на сертификат; aliases/wildcards не добавлены. SSL issue принимает условия CA.

Queue/scheduler работают с runtime UID и выбранным PHP; ProtectSystem=strict,
NoNewPrivileges, MemoryMax=256M, CPUQuota=50%, TasksMax=64, writable paths ограничены
runtime/logs/storage/bootstrap/cache. После смены PHP надо сначала отключить units,
затем включить их заново. `disable` останавливает и удаляет управляемые unit files;
чужие или изменённые unit files не перезаписываются.

## Данные и восстановление

DB grants ограничены одной схемой (включая операции миграций, views/triggers),
без global privileges/GRANT OPTION. Импорт идёт от runtime UID с credentials сайта,
--binary-mode и --local-infile=0; не от MariaDB root. Export потоковый, файл 0600;
routines/events не включаются дополнительными dump flags. При ошибке export может
оставить partial dump; при ошибке import данные могут быть изменены частично.

Redis ACL ограничивает keys/channels prefix и запрещает FLUSHDB/FLUSHALL, глобальную
инвентаризацию keys и административные команды. clear использует admin SCAN MATCH
и UNLINK с повторной проверкой каждого prefix в DB 0, никогда не FLUSH.
SELECT разрешён для handshake клиентов; приложение должно использовать проверяемую
конфигурацию DB 0. ACL prefix ограничивает доступ к keys и при выборе другой DB. Для полной очистки
остановить HTTP producers и disable queue/scheduler. remove удаляет ACL credentials,
сохраняя ключи; если требуется удаление ключей — выполнить clear до remove.

Изменяющие операции используют прежний flock и sites.pending. Перед записью создаются
root-only backup state/secrets/.env/configs с operation.json без secrets в metadata.
При partial failure выполнение блокируется до ручной сверки backup и системного
состояния. Не удалять marker вслепую. Автоматического rollback SQL import/migrations,
Git checkout, Redis clear и Certbot side effects нет. Nginx configtest/reload failure
восстанавливает прежний vhost; создание systemd units имеет локальное восстановление.
Системный stderr и вывод приложения не включаются в ошибки/audit, чтобы не раскрыть
credentials. CLI сообщает executable/exit code, если они доступны. Explicit logs
могут содержать данные, записанные самим приложением.

Перед `site remove`: отключить queue/scheduler, удалить SSL, db и Redis credentials.
Root-only backups, private deploy key и metadata после удаления сайта сохраняются
для ручного обслуживания, как и runtime UID из блока 1. Автоматической retention нет.

## Проверка разработчиком

Практический сценарий без внешних credentials: [приёмка на существующей Lima VM](VM_ACCEPTANCE.md).
Он использует локальный Laravel/Git, MariaDB и оба Redis; публичный DNS/HTTPS
отложены до первого production-сайта.

1. macOS Host: `make verify PHP_VERSION=8.4` в существующем Laradock.
2. На существующей VM обновить проверенный commit штатным installer. Не устанавливать
   PHP 8.5 только ради проверки. Предпосылки MariaDB/Redis/Certbot должны быть готовы.
3. Выполнить приведённую цепочку на тестовом Laravel repo/domain с подготовленными
   Redis connections, проверить HTTPS и queue/scheduler status/logs.
4. Проверить DB export/import (import с --confirm), password rotations, Redis probes
   и отказ чужих keys/channels/FLUSHDB; clear не должен затрагивать второй сайт.
5. Проверить dry-run, JSON, отказ без confirmation, dirty/non-fast-forward Git,
   неизвестный host key, failed healthcheck и безопасное восстановление configs.
6. Отключить units, удалить SSL, очистить Redis перед remove credentials, удалить DB
   и тестовый сайт с явными подтверждениями. Production не использовать.

Разработчик подтвердил `make verify PHP_VERSION=8.4` — 6/6 PASS для блока 2.
Функциональная VM-приёмка блока 2 завершена по результатам разработчика:
Laravel/PHP 8.4, DB/Redis, локальный Git, HTTP, Queue/Scheduler, повторный deploy
и поиск literal secrets — PASS. Границы проверки и следующий шаг зафиксированы
в PROGRESS.md; публичный DNS/HTTPS, renewal и внешний deploy key проверяются
на первом production-сайте. Агент команды приёмки не запускал.

Протоколы сверены по первичным источникам: [MariaDB client binary mode](https://mariadb.com/docs/server/clients-and-utilities/mariadb-client/mariadb-command-line-client),
[Redis ACL](https://redis.io/docs/latest/management/security/acl/),
[Certbot webroot/renewal hooks](https://eff-certbot.readthedocs.io/en/stable/using.html).
