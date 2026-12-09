#!/bin/bash
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
# Проверка доверенного модуля до source.
for p in /root /root/site-manager-installer /root/site-manager-installer/common.sh; do
 [[ ! -L $p && $(stat -c %u "$p") == 0 ]] || exit 1
 m=$(stat -c %a "$p"); (( (8#$m & 0022) == 0 )) || exit 1
done
[[ -d /root && -d /root/site-manager-installer && -f /root/site-manager-installer/common.sh ]] || exit 1
source /root/site-manager-installer/common.sh
preflight
[[ $# == 1 && $1 =~ ^[0-9a-f]{40}$ ]] || exit 1
commit=$1
source=/var/www/web/tools/site-manager
stage=$(mktemp -d /opt/.site-manager.XXXXXXXX)
work=$(runuser -u web 9>&- -- mktemp -d /var/www/web/.site-manager.XXXXXXXX)
trap 'rm -rf -- "$stage"; runuser -u web 9>&- -- rm -rf -- "$work"' EXIT
runuser -u web 9>&- -- env SOURCE="$source" WORK="$work" COMMIT="$commit" /bin/bash -euo pipefail <<'BUILD'
export PATH=/usr/bin:/bin
[[ $(realpath "$SOURCE") == "$SOURCE" && ! -L "$SOURCE" ]]
[[ $(git -C "$SOURCE" remote get-url origin) == git@github-site-manager:STEPiKO/site-manager.git ]]
[[ $(git -C "$SOURCE" rev-parse "$COMMIT^{commit}") == "$COMMIT" ]]
git -C "$SOURCE" archive "$COMMIT" > "$WORK/source.tar"
mkdir "$WORK/app"
tar -xf "$WORK/source.tar" -C "$WORK/app"
[[ -z $(find "$WORK/app" -type l -print -quit) ]]
cd "$WORK/app"
[[ -f composer.lock ]]
/usr/bin/php8.4 /usr/local/bin/composer install --no-dev --prefer-dist --no-interaction --no-plugins --no-scripts --optimize-autoloader
/usr/bin/php8.4 /usr/local/bin/composer check-platform-reqs --no-dev
/usr/bin/php8.4 bin/server --version
# Composer bin proxies не требуются установленному CLI.
# Сохраняем production vendor без удаления bin proxies.
[[ -z $(find . -type l -print -quit) ]]
paths=(bin src vendor composer.json composer.lock)
for optional in resources config; do [[ ! -d $optional ]] || paths+=("$optional"); done
tar --exclude='.git' --exclude='.env*' --exclude='bin/.*' --exclude='src/.*' --exclude='config/.*' --exclude='resources/.*' --exclude='src/tests' --exclude='src/test' --exclude='*/__pycache__' -cf "$WORK/bundle.tar" "${paths[@]}"
BUILD

# Ограниченный снимок потока; доверие к web не заменяется проверкой структуры.
runuser -u web 9>&- -- head -c 536870913 "$work/bundle.tar" > "$stage/bundle.tar"
python3 "$trusted/artifact.py" unpack "$stage/bundle.tar" "$stage/app"
for name in server site; do
 # Защита стандартного PHP entrypoint при прямом запуске через php8.4.
 chmod 755 "$stage/app/bin/$name"
done
printf '%s\n' "$commit" > "$stage/app/INSTALL_COMMIT"
python3 "$trusted/artifact.py" required "$stage/app"
python3 "$trusted/artifact.py" record "$stage/app"
chmod 755 "$stage"
runuser -u web 9>&- -- env APP="$stage/app" /bin/bash -euo pipefail <<'CHECK'
cd "$APP"
/usr/bin/php8.4 /usr/local/bin/composer check-platform-reqs --no-dev
/usr/bin/php8.4 -r 'require "vendor/autoload.php";'
/usr/bin/php8.4 bin/server --version
/usr/bin/php8.4 bin/site --version
/usr/bin/php8.4 bin/server info --json | /usr/bin/php8.4 -r 'json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);'
CHECK
python3 "$trusted/artifact.py" verify "$stage/app"
if [[ ! -d $base ]]; then
 mkdir "$base"; printf 'site-manager-v2\n' > "$base/INSTALLATION"
fi
mkdir -p "$base/releases"
if [[ -e $base/releases/$commit || -L $base/releases/$commit ]]; then
 version "$commit"
 cmp "$stage/app/MANIFEST.json" "$base/releases/$commit/MANIFEST.json"
else
 mv "$stage/app" "$base/releases/$commit"
fi
install -d -m 755 /etc/site-manager /etc/site-manager/sites /var/lib/site-manager
install -d -m 750 /var/log/site-manager
if [[ ! -e /etc/site-manager/config.yaml && ! -L /etc/site-manager/config.yaml ]]; then printf 'schema_version: 1\n' > /etc/site-manager/config.yaml; fi
# Каталоги сайта создаются один раз; существующие чужие пути не исправляются.
for dir in /var/www /var/lib/sites /var/log/sites /run/site-manager; do
 if [[ -e $dir || -L $dir ]]; then
  safe "$dir" && [[ -d $dir ]] || exit 1
 else
  safe "$(dirname "$dir")" || exit 1
  install -d -m 755 "$dir"
 fi
done
# /run очищается при reboot; FPM socket parent восстанавливает systemd-tmpfiles.
safe /etc/tmpfiles.d && [[ -d /etc/tmpfiles.d ]] || exit 1
policy=/etc/tmpfiles.d/site-manager-sites.conf
printf 'd /run/site-manager 0755 root root -\n' > "$stage/sites-tmpfiles.conf"
if [[ -e $policy || -L $policy ]]; then
 safe "$policy" && [[ -f $policy ]] && cmp -s "$stage/sites-tmpfiles.conf" "$policy" || exit 1
else
 install -m 644 "$stage/sites-tmpfiles.conf" "$policy"
fi
for name in server site; do
 [[ -L /usr/local/bin/$name ]] || ln -s "$base/current/bin/$name" /usr/local/bin/$name
done
if [[ -L $base/current ]]; then
 old=$(link_version current)
 [[ $old == "$commit" ]] && exit 0
 atomic_link previous "releases/$old"
fi
atomic_link current "releases/$commit"

retain_releases
