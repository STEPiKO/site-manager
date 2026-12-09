# Блок 2: функциональная приёмка на существующей Lima VM

Только `site-manager-test`, Debian 13 / PHP 8.4. Команды выполняет разработчик;
агент их не запускал. Не восстанавливать VM из старого backup: текущий блок 1 уже
принят. На ошибке остановиться, сохранить вывод, не удалять `sites.pending`.
Не включать `set -x`, не печатать .env/secrets.json/private keys.

Сценарий использует минимальный Laravel 12, штатные MariaDB/Redis и локальный bare
Git. CLI принимает только SSH URL: репозиторий доступен через существующий sshd
VM, с отдельным read-only ключом, без GitHub и внешних credentials. HTTPS/публичный
DNS, внешние deploy keys и frontend build сюда не входят. Доступ к пакетным
репозиториям и Packagist нужен. Никаких новых VM/Docker/test frameworks.

## 1. Обновить установленный Site Manager

**macOS, корень Site Manager.** Installer собирает только commit. Сначала самостоятельно
сохранить прошедшие 6/6 PASS изменения в commit; незакоммиченные файлы не переносить
как release. Следующий блок намеренно откажется при грязном рабочем дереве.

```bash
(
set -eu
[ "$(git branch --show-current)" = feature/site-manager-lite ]
[ -z "$(git status --porcelain)" ]
SHA=$(git rev-parse HEAD)
STAGE=$(mktemp -d /tmp/site-manager-block2.XXXXXX)
git bundle create "$STAGE/source.bundle" feature/site-manager-lite
git archive --format=tar --output="$STAGE/installer.tar" "$SHA" \
  scripts/install.sh scripts/update.sh scripts/rollback.sh \
  scripts/uninstall.sh scripts/common.sh scripts/artifact.py
printf '%s\n' "$SHA" > "$STAGE/COMMIT"
chmod 755 "$STAGE"
chmod 644 "$STAGE/"*
limactl shell site-manager-test -- mkdir -p /tmp/site-manager-block2
limactl copy "$STAGE/source.bundle" "$STAGE/installer.tar" "$STAGE/COMMIT" \
  site-manager-test:/tmp/site-manager-block2/
)
```

**VM, обычный администратор.** Каждый блок ниже выполняется в отдельной subshell
с `set -Eeuo pipefail`, без запуска вложенного интерактивного `bash`. Копировать
блок целиком, дождаться результата. При первой ошибке остановиться: не выполнять
следующие блоки, не повторять создание ресурсов. После частичного выполнения
нужна диагностика текущего состояния, а не повтор всего сценария.

```bash
(
set -Eeuo pipefail
umask 077
cd /tmp
sudo -v
TRANSFER=/tmp/site-manager-block2
REPO=/var/www/web/tools/site-manager
SHA=$(cat "$TRANSFER/COMMIT")
sudo test ! -e /var/lib/site-manager/sites.pending
sudo -u web git -C "$REPO" fetch "$TRANSFER/source.bundle" feature/site-manager-lite
sudo -u web git -C "$REPO" cat-file -e "$SHA^{commit}"
tar -xf "$TRANSFER/installer.tar" -C "$TRANSFER"
sudo install -d -m 700 /root/site-manager-installer
for f in install.sh update.sh rollback.sh uninstall.sh common.sh artifact.py; do
  sudo install -o root -g root -m 700 "$TRANSFER/scripts/$f" /root/site-manager-installer/
done
sudo bash /root/site-manager-installer/install.sh "$SHA"
test "$(cat /opt/site-manager/current/INSTALL_COMMIT)" = "$SHA"
site deploy --help >/dev/null
)
```

## 2. Пакеты и два Redis instances

**VM, тот же администратор.** Рассчитано на ранее отсутствовавшие MariaDB/Redis.
Остановиться, если уже есть пользователь `git`, указанные acceptance-каталоги или
управляемые Redis-конфиги. Не перезаписывать существующие настройки сервисов.
Default Redis admin без пароля разрешён **только для этой одноадминистраторской VM**,
оба порта слушают исключительно loopback. Это не production-рецепт аутентификации.

```bash
(
set -Eeuo pipefail
umask 077
cd /tmp
sudo -v
if getent passwd git >/dev/null; then echo "Existing git user: stop" >&2; exit 1; fi
sudo test ! -e /etc/redis/cache.conf
sudo test ! -e /etc/redis/redis-persistent.conf
sudo test ! -e /etc/site-manager/redis-admin.json
sudo test ! -e /var/tmp/sm-laravel-source
sudo test ! -e /var/lib/sm-acceptance-git
sudo apt-get update
sudo apt-get install -y mariadb-server mariadb-client redis-server redis-tools \
  php8.4-mysql php8.4-redis php8.4-mbstring php8.4-xml php8.4-curl \
  php8.4-zip php8.4-bcmath php8.4-intl git openssh-client acl curl unzip
sudo systemctl enable --now mariadb
sudo mariadb --batch --skip-column-names -e 'SELECT VERSION();'
sudo systemctl stop redis-server
sudo cp -a /etc/redis/redis.conf /etc/redis/redis.conf.before-sm-acceptance
sudo install -d -o redis -g redis -m 750 /etc/redis/sm-acceptance /var/lib/redis-persistent
printf 'user default on nopass ~* &* +@all\n' | sudo tee /etc/redis/sm-acceptance/cache.acl >/dev/null
printf 'user default on nopass ~* &* +@all\n' | sudo tee /etc/redis/sm-acceptance/persistent.acl >/dev/null
sudo chown redis:redis /etc/redis/sm-acceptance/cache.acl /etc/redis/sm-acceptance/persistent.acl
sudo chmod 600 /etc/redis/sm-acceptance/cache.acl /etc/redis/sm-acceptance/persistent.acl
sudo tee /etc/redis/cache.conf >/dev/null <<'CONF'
bind 127.0.0.1
port 6379
protected-mode yes
maxmemory 128mb
maxmemory-policy allkeys-lfu
save ""
appendonly no
aclfile /etc/redis/sm-acceptance/cache.acl
CONF
printf '\ninclude /etc/redis/cache.conf\n' | sudo tee -a /etc/redis/redis.conf >/dev/null
sudo tee /etc/redis/redis-persistent.conf >/dev/null <<'CONF'
bind 127.0.0.1
port 6380
protected-mode yes
daemonize no
supervised systemd
logfile ""
dir /var/lib/redis-persistent
maxmemory 128mb
maxmemory-policy noeviction
save ""
appendonly yes
appendfsync everysec
aclfile /etc/redis/sm-acceptance/persistent.acl
CONF
sudo chown root:redis /etc/redis/cache.conf /etc/redis/redis-persistent.conf
sudo chmod 640 /etc/redis/cache.conf /etc/redis/redis-persistent.conf
# Штатный template разрешает /var/lib/redis, но не отдельный persistent dir.
sudo install -d -o root -g root -m 755 /etc/systemd/system/redis-server@persistent.service.d
sudo test ! -e /etc/systemd/system/redis-server@persistent.service.d/site-manager-acceptance.conf
printf '[Service]\nReadWritePaths=/var/lib/redis-persistent\n' |
  sudo tee /etc/systemd/system/redis-server@persistent.service.d/site-manager-acceptance.conf >/dev/null
sudo chmod 644 /etc/systemd/system/redis-server@persistent.service.d/site-manager-acceptance.conf
sudo systemctl daemon-reload
sudo systemctl enable --now redis-server redis-server@persistent
sudo systemctl restart php8.4-fpm
for port in 6379 6380; do
  test "$(redis-cli -h 127.0.0.1 -p "$port" ping)" = PONG
  test "$(redis-cli -h 127.0.0.1 -p "$port" ACL SAVE)" = OK
  redis-cli -p "$port" CONFIG GET bind maxmemory maxmemory-policy appendonly
 done
sudo ss -lntp '( sport = :3306 or sport = :6379 or sport = :6380 )'
)
```

Убедиться: MariaDB и Redis не слушают внешние интерфейсы; Redis показывает
128 MB, allkeys-lfu/no persistence и noeviction/AOF соответственно. При отказе
systemd изучить `sudo journalctl -u redis-server@persistent -n 40 --no-pager`;
не продолжать без обоих PONG и ACL SAVE=OK.

## 3. Минимальный Laravel и локальный Git

**VM.** Fixture создаётся от web; в приложении только две дополнительные пробы:
job и scheduled callback записывают свой UID в storage. Корневой процесс не
запускает Composer, Git или PHP приложения. Git commit ниже выполняет разработчик
в отдельном тестовом репозитории VM, не в репозитории Site Manager.

```bash
(
set -Eeuo pipefail
umask 077
cd /tmp
sudo -v
site deploy --help >/dev/null
for port in 6379 6380; do
  test "$(redis-cli -p "$port" ping)" = PONG
done
D=app-acceptance.test
SRC=/var/www/$D
RUNTIME=/var/lib/sites/$D
U=$(printf '%s' "$D" | sha256sum | cut -c1-24)
U=sm_$U
SEED=/var/tmp/sm-laravel-source
sudo install -d -o web -g web -m 755 "$SEED"
sudo -u web /usr/bin/php8.4 /usr/local/bin/composer create-project \
  --no-interaction --no-scripts --prefer-dist 'laravel/laravel:^12.0' "$SEED"
sudo -u web python3 - "$SEED" <<'PY'
import pathlib, sys
p = pathlib.Path(sys.argv[1])
f = p/'config/database.php'
s = f.read_text()
head, tail = s.split("'cache' => [", 1)
for name in ['HOST', 'PORT', 'USERNAME', 'PASSWORD']:
    tail = tail.replace("env('REDIS_"+name+"'", "env('REDIS_CACHE_"+name+"'")
f.write_text(head + "'cache' => [" + tail)
(p/'app/Jobs').mkdir(exist_ok=True)
(p/'app/Jobs/AcceptanceProbe.php').write_text('''<?php
namespace App\\Jobs;
final class AcceptanceProbe implements \\Illuminate\\Contracts\\Queue\\ShouldQueue
{
    public function handle(): void
    {
        file_put_contents(storage_path('app/acceptance-queue'), (string) posix_geteuid());
    }
}
''')
with (p/'routes/console.php').open('a') as f:
    f.write("\n\\Illuminate\\Support\\Facades\\Schedule::call(function () { file_put_contents(storage_path('app/acceptance-scheduler'), (string) posix_geteuid()); })->everyMinute();\n")
PY
sudo -u web git -C "$SEED" init -b main
sudo -u web git -C "$SEED" add .
sudo -u web git -C "$SEED" -c user.name='VM Acceptance' -c user.email='acceptance@localhost' commit -m 'Laravel acceptance fixture'
sudo useradd --system --create-home --home-dir /var/lib/sm-acceptance-git --shell /usr/bin/git-shell git
sudo -u git git init --bare -b main /var/lib/sm-acceptance-git/repo.git
BUNDLE=$(mktemp /tmp/sm-fixture.XXXXXX)
chmod 644 "$BUNDLE"
sudo -u web git -C "$SEED" bundle create - main > "$BUNDLE"
sudo -u git git -C /var/lib/sm-acceptance-git/repo.git fetch "$BUNDLE" main:main
rm "$BUNDLE"
site create "$D" --driver=laravel --php=8.4 --no-interaction
site git setup "$D" --repository=git@127.0.0.1:repo.git --branch=main
PUB=/var/www/web/.ssh/site-manager-$U/id_ed25519.pub
sudo install -d -o git -g git -m 700 /var/lib/sm-acceptance-git/.ssh
{ printf "restrict,command=\"git-upload-pack '/var/lib/sm-acceptance-git/repo.git'\" "; sudo cat "$PUB"; } |
  sudo tee /var/lib/sm-acceptance-git/.ssh/authorized_keys >/dev/null
sudo chown git:git /var/lib/sm-acceptance-git/.ssh/authorized_keys
sudo chmod 600 /var/lib/sm-acceptance-git/.ssh/authorized_keys
# Доверяем прочитанному локальному public host key, не результату сетевого keyscan.
{ printf '127.0.0.1 '; sudo cat /etc/ssh/ssh_host_ed25519_key.pub; } |
  sudo tee -a /etc/ssh/ssh_known_hosts >/dev/null
sudo chown root:root /etc/ssh/ssh_known_hosts
sudo chmod 644 /etc/ssh/ssh_known_hosts
site git pull "$D"
site git info "$D" --json
ENVFILE=$(mktemp /tmp/sm-env.XXXXXX)
sudo -u web cat "$SRC/.env.example" > "$ENVFILE"
site env edit "$D" --file="$ENVFILE"
rm "$ENVFILE"
site db create "$D"
site redis create "$D"
site deploy "$D" --health-path=/up --confirm="$D"
site env check "$D" --json
HTTP=$(curl --noproxy '*' -sS -o /dev/null -w '%{http_code}' --resolve "$D:80:127.0.0.1" "http://$D/up")
test "$HTTP" = 200
)
```

## 4. БД, Redis и изоляция

**VM.** SQL импортируем только в созданную тестовую БД. Вывод credentials не нужен:
`env check` уже проверил подключение сайта к БД и обоим Redis. Следующая проба
дополнительно проверяет данные и фактический отказ чужих keys/channels. FLUSH не
исполняется: проверяется через штатный ACL DRYRUN.

```bash
(
set -Eeuo pipefail
umask 077
cd /tmp
sudo -v
D=app-acceptance.test
SRC=/var/www/$D
RUNTIME=/var/lib/sites/$D
U=sm_$(printf %s "$D" | sha256sum | cut -c1-24)
SEED=/var/tmp/sm-laravel-source
site deploy --help >/dev/null
for port in 6379 6380; do
  test "$(redis-cli -p "$port" ping)" = PONG
done
SQL=$(mktemp /tmp/sm-import.XXXXXX)
printf "CREATE TABLE sm_acceptance (id INT PRIMARY KEY, value VARCHAR(16)); INSERT INTO sm_acceptance VALUES (1,'roundtrip');\n" > "$SQL"
setfacl -m "u:$U:r--" "$SQL"
site db import "$D" "$SQL" --confirm="$D"
rm "$SQL"
DUMP=$(site db export "$D" --json | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["details"]["file"])')
sudo -u "$U" test -s "$DUMP"
SQL=$(mktemp /tmp/sm-roundtrip.XXXXXX)
sudo -u "$U" cat "$DUMP" > "$SQL"
setfacl -m "u:$U:r--" "$SQL"
site db import "$D" "$SQL" --confirm="$D"
rm "$SQL"
site db info "$D" --json
site redis info "$D" --json
sudo -u "$U" /usr/bin/php8.4 -r "$(cat <<'PHP'
try {
    chdir($argv[1]);
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (posix_geteuid() === 0) throw new Exception();
    $db = $app->make('db')->connection();
    if ($db->selectOne('SELECT value FROM sm_acceptance WHERE id=1')->value !== 'roundtrip') throw new Exception();
    foreach (['default', 'cache'] as $name) {
        $c = config('database.redis.'.$name);
        $r = new Redis();
        $r->connect($c['host'], (int)$c['port']);
        $r->auth([$c['username'], $c['password']]);
        $key = $argv[2].':acceptance';
        $r->set($key, 'ok');
        if ($r->get($key) !== 'ok') throw new Exception();
        foreach ([['get', 'foreign:acceptance'], ['publish', 'foreign:channel', 'probe']] as $args) {
            $command = array_shift($args);
            try { $r->$command(...$args); throw new Exception('Access allowed'); }
            catch (RedisException $e) { if (!str_contains($e->getMessage(), 'NOPERM')) throw new Exception(); }
        }
        $r->close();
    }
    echo "PASS: DB roundtrip; Redis login, own keys and foreign-key/channel denial\n";
} catch (Throwable) { fwrite(STDERR, "FAIL: DB/Redis probe (details withheld)\n"); exit(1); }
PHP
)" "$SRC" "$U"
for port in 6379 6380; do
  for command in FLUSHDB FLUSHALL; do
    result=$(redis-cli -p "$port" ACL DRYRUN "$U" "$command")
    [[ "$result" == *'no permissions'* ]]
  done
  test "$(redis-cli -p "$port" SET foreign:acceptance untouched)" = OK
done
site disable "$D"
site redis clear "$D" --confirm="$D"
for port in 6379 6380; do
  test "$(redis-cli -p "$port" GET foreign:acceptance)" = untouched
  test "$(redis-cli -p "$port" EXISTS "$U:acceptance")" = 0
  redis-cli -p "$port" DEL foreign:acceptance >/dev/null
done
site enable "$D"
site env check "$D"
)
```

## 5. Queue, Scheduler и повторный deploy

**VM.** Проверяются реальные side effects job и timer, а не только ActiveState.
Ожидание ограничено 90 секундами. Если timer не сработал, это FAIL; вручную
создавать маркеры или подменять результат нельзя.

```bash
(
set -Eeuo pipefail
umask 077
cd /tmp
sudo -v
D=app-acceptance.test
SRC=/var/www/$D
RUNTIME=/var/lib/sites/$D
U=sm_$(printf %s "$D" | sha256sum | cut -c1-24)
SEED=/var/tmp/sm-laravel-source
site deploy --help >/dev/null
for port in 6379 6380; do
  test "$(redis-cli -p "$port" ping)" = PONG
done
site queue enable "$D"
site scheduler enable "$D"
sudo -u "$U" /usr/bin/php8.4 -r "$(cat <<'PHP'
try {
    chdir($argv[1]);
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $app->make(Illuminate\Contracts\Bus\Dispatcher::class)->dispatch(new App\Jobs\AcceptanceProbe());
} catch (Throwable) { fwrite(STDERR, "FAIL: queue dispatch\n"); exit(1); }
PHP
)" "$SRC"
for n in $(seq 1 45); do
  if sudo -u "$U" test -f "$SRC/storage/app/acceptance-queue" &&
     sudo -u "$U" test -f "$SRC/storage/app/acceptance-scheduler"; then break; fi
  sleep 2
done
for name in queue scheduler; do
  test "$(sudo -u "$U" cat "$SRC/storage/app/acceptance-$name")" = "$(id -u "$U")"
  test "$(sudo stat -c %U "$SRC/storage/app/acceptance-$name")" = "$U"
done
site queue status "$D" --json
site scheduler status "$D" --json
site queue restart "$D"
# Изменение только в локальном fixture, затем обычный fast-forward через Site Manager.
sudo -u web touch "$SEED/public/acceptance-revision.txt"
sudo -u web git -C "$SEED" add public/acceptance-revision.txt
sudo -u web git -C "$SEED" -c user.name='VM Acceptance' -c user.email='acceptance@localhost' commit -m 'Acceptance fast-forward'
BUNDLE=$(mktemp /tmp/sm-fixture.XXXXXX)
chmod 644 "$BUNDLE"
sudo -u web git -C "$SEED" bundle create - main > "$BUNDLE"
sudo -u git git -C /var/lib/sm-acceptance-git/repo.git fetch "$BUNDLE" main:main
rm "$BUNDLE"
site deploy "$D" --health-path=/up --confirm="$D"
sudo -u web test -f "$SRC/public/acceptance-revision.txt"
site env check "$D"
sudo systemctl is-active "site-manager-$U-queue.service" "site-manager-$U-scheduler.timer"
PID=$(sudo systemctl show "site-manager-$U-queue.service" -p MainPID --value)
test "$PID" -gt 0
test "$(ps -o uid= -p "$PID" | tr -d ' ')" = "$(id -u "$U")"
sudo systemctl show "site-manager-$U-queue.service" "site-manager-$U-scheduler.service" \
  -p User -p ExecStart -p NoNewPrivileges -p ProtectSystem -p MemoryMax -p CPUQuotaPerSecUSec
sudo -u "$U" test ! -w "$SRC/composer.json"
sudo -u "$U" test -w "$SRC/storage"
sudo -u "$U" test -w "$SRC/bootstrap/cache"
sudo -u www-data test ! -r "$SRC/.env"
test "$(sudo stat -c %U "$SRC/vendor/autoload.php")" = web
)
```

## 6. Секреты и результат

**VM.** Сканер читает файлы как данные, не исполняет приложение от root. Проверяет
секреты БД/Redis и private key в текущих tracked-файлах, registry, логах и argv.
.env, config cache, root-only secrets/backups — разрешённые места хранения, их не
печатать. Сканирование не доказывает отсутствие любых возможных утечек/кодировок
и не восстанавливает UID уже завершившихся коротких процессов: для них остаются
проверки argv/runuser в прошедшем PHPUnit. Наблюдаемые worker/job/scheduler UID и
владение артефактами проверяются выше.

```bash
(
set -Eeuo pipefail
umask 077
cd /tmp
sudo -v
D=app-acceptance.test
SRC=/var/www/$D
RUNTIME=/var/lib/sites/$D
U=sm_$(printf %s "$D" | sha256sum | cut -c1-24)
SEED=/var/tmp/sm-laravel-source
site deploy --help >/dev/null
for port in 6379 6380; do
  test "$(redis-cli -p "$port" ping)" = PONG
done
REPORT=$(mktemp -d /tmp/sm-acceptance-report.XXXXXX)
site db info "$D" --json > "$REPORT/db.json"
site redis info "$D" --json > "$REPORT/redis.json"
site env check "$D" --json > "$REPORT/env.json"
site queue logs "$D" --json > "$REPORT/queue.json"
site scheduler logs "$D" --json > "$REPORT/scheduler.json"
sudo python3 - "$D" "$U" "$SRC" "$REPORT" <<'PY'
import json, pathlib, subprocess, sys
D, U, src, report = sys.argv[1:]
root = pathlib.Path(src)
secret_file = pathlib.Path('/var/lib/site-manager/apps')/D/'secrets.json'
assert secret_file.stat().st_uid == 0 and secret_file.stat().st_mode & 0o077 == 0
values = [v.encode() for v in json.loads(secret_file.read_text()).values() if isinstance(v, str) and v]
for line in (root/'.env').read_bytes().splitlines():
    if line.startswith(b'APP_KEY='):
        value = line.partition(b'=')[2].strip().strip(bytes([34, 39]))
        if value: values.append(value)
key = pathlib.Path('/var/www/web/.ssh')/('site-manager-'+U)/'id_ed25519'
assert key.stat().st_mode & 0o077 == 0
values += [line for line in key.read_bytes().splitlines() if len(line) > 40 and not line.startswith(b'-----')]
def check(data):
    if any(v in data for v in values):
        raise SystemExit('FAIL: secret detected; values withheld')
tracked = subprocess.check_output(['runuser','-u','web','--','git','-C',src,'ls-files','-z']).split(b'\0')
for rel in filter(None, tracked):
    path = root / rel.decode()
    if path.is_file() and not path.is_symlink(): check(path.read_bytes())
for base in [pathlib.Path('/etc/site-manager/sites'), pathlib.Path('/var/log/site-manager'),
             pathlib.Path('/var/log/sites')/D, root/'storage/logs', pathlib.Path(report)]:
    for path in base.rglob('*'):
        if path.is_file() and not path.is_symlink(): check(path.read_bytes())
for path in pathlib.Path('/proc').glob('[0-9]*/cmdline'):
    try: check(path.read_bytes())
    except (FileNotFoundError, ProcessLookupError): pass
print('PASS: protected secrets; no literal secrets in inspected Git/registry/logs/argv')
PY
sudo test ! -e /var/lib/site-manager/sites.pending
printf '%s\n' 'Secret inspection completed; assess all acceptance sections before declaring PASS.'
)
```

Общий PASS не печатается автоматически: подтвердить его только по успешным
результатам разделов 1–6. Последний успешный раздел не отменяет предыдущие ошибки. Логи при ошибке
передавать после проверки на секреты. Пока не объявлять production acceptance:
публичный DNS, реальный Let's Encrypt/renewal и внешний read-only deploy key
проверяются на первом production-сайте. Блок 3 не начинать.

## 7. Удаление тестовых данных (после сохранения результата)

**VM.** Необратимо удаляет только созданный `app-acceptance.test`; сначала проверить
значение D. Сервисы MariaDB/Redis и локальный fixture оставить для повторной
диагностики. Root-only backups, deploy key и runtime UID сохраняются штатно.

```bash
(
set -Eeuo pipefail
umask 077
cd /tmp
sudo -v
D=app-acceptance.test
SRC=/var/www/$D
RUNTIME=/var/lib/sites/$D
U=sm_$(printf %s "$D" | sha256sum | cut -c1-24)
SEED=/var/tmp/sm-laravel-source
test "$D" = app-acceptance.test
site queue disable "$D"
site scheduler disable "$D"
site disable "$D"
site redis clear "$D" --confirm="$D"
site redis remove "$D" --confirm="$D"
site db remove "$D" --confirm="$D"
site remove "$D" --purge --confirm="$D"
site list
)
```
