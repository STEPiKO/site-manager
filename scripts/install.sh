#!/bin/bash
# Установка проверенного снимка; PHP приложения от root не запускается.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
umask 022
[[ $(id -u) == 0 && $(uname -s) == Linux ]] || { echo 'Run as root on Debian 13' >&2; exit 1; }
[[ $(cat /etc/debian_version) == 13* ]] || exit 1
[[ $# == 1 && $1 =~ ^[0-9a-f]{40}$ ]] || { echo 'Usage: install.sh TRUSTED_COMMIT_SHA' >&2; exit 1; }
commit=$1
source=/var/www/web/tools/site-manager
for command in /usr/bin/php8.4 /usr/sbin/runuser /usr/bin/python3 /usr/bin/flock /usr/local/bin/composer; do [[ -f $command && -x $command ]] || exit 1; done
# Родительские каталоги назначения не могут быть доступны на запись другим.
for path in /opt /etc /var/lib /var/log /usr/local /usr/local/bin; do
 [[ ! -L $path && $(stat -c %u "$path") == 0 ]] || exit 1
 mode=$(stat -c %a "$path"); (( (8#$mode & 0022) == 0 )) || exit 1
done
[[ ! -L /opt/.site-manager-install.lock ]] || exit 1
exec 9>/opt/.site-manager-install.lock
flock -n 9 || exit 1
for path in /opt/site-manager /opt/site-manager.previous /etc/site-manager /etc/site-manager/sites /var/lib/site-manager /var/log/site-manager; do
 if [[ -e $path || -L $path ]]; then
  [[ -d $path && ! -L $path && $(stat -c %u "$path") == 0 ]] || exit 1
  mode=$(stat -c %a "$path"); (( (8#$mode & 0022) == 0 )) || exit 1
 fi
done
for name in server site; do
 path=/usr/local/bin/$name
 if [[ -e $path || -L $path ]]; then [[ -L $path && $(readlink "$path") == /opt/site-manager/bin/$name ]] || { echo "Conflicting entrypoint: $path" >&2; exit 1; }; fi
done
stage=$(mktemp -d /opt/.site-manager.XXXXXXXX)
work=$(runuser -u web -- mktemp -d /var/www/web/.site-manager.XXXXXXXX)
cleanup() { rm -rf -- "$stage"; runuser -u web -- rm -rf -- "$work"; }
trap cleanup EXIT
# Снимок только из явно выбранного commit; рабочие незакоммиченные файлы исключены.
runuser -u web -- env SOURCE="$source" WORK="$work" COMMIT="$commit" /bin/bash -eu <<'BUILD'
export PATH=/usr/bin:/bin
[[ $(realpath "$SOURCE") == "$SOURCE" && ! -L "$SOURCE" ]]
[[ $(git -C "$SOURCE" remote get-url origin) =~ ^(git@github.com:STEPiKO/site-manager.git|https://github.com/STEPiKO/site-manager(.git)?)$ ]]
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
rm -rf vendor/bin
[[ -z $(find . -type l -print -quit) ]]
tar -cf "$WORK/bundle.tar" bin src vendor composer.json composer.lock
BUILD
# Копируем поток в root-owned файл, затем проверяем и распаковываем только его.
runuser -u web -- cat "$work/bundle.tar" > "$stage/bundle.tar"
/usr/bin/python3 - "$stage" <<'PY'
import pathlib, sys, tarfile
root = pathlib.Path(sys.argv[1])
with tarfile.open(root/'bundle.tar') as archive:
    members = archive.getmembers()
    for item in members:
        path = pathlib.PurePosixPath(item.name)
        if path.is_absolute() or '..' in path.parts or not (item.isfile() or item.isdir()):
            raise SystemExit('Unsafe archive member')
    for item in members:
        target = root/'app'/item.name
        if item.isdir():
            target.mkdir(parents=True, exist_ok=True)
        else:
            target.parent.mkdir(parents=True, exist_ok=True)
            with archive.extractfile(item) as source, target.open('xb') as output:
                import shutil
                shutil.copyfileobj(source, output)
PY
find "$stage/app" -type d -exec chmod 755 {} +
find "$stage/app" -type f -exec chmod 644 {} +
for name in server site; do
 # Явная версия PHP, без выполнения приложения установщиком.
 sed -i '1c#!/usr/bin/php8.4' "$stage/app/bin/$name"
 chmod 755 "$stage/app/bin/$name"
done
printf '%s\n' "$commit" > "$stage/app/INSTALL_COMMIT"
install -d -m 755 /etc/site-manager /etc/site-manager/sites /var/lib/site-manager
install -d -m 750 /var/log/site-manager
if [[ ! -e /etc/site-manager/config.yaml && ! -L /etc/site-manager/config.yaml ]]; then
 printf 'schema_version: 1\n' > /etc/site-manager/config.yaml
fi
# Предыдущая версия сохраняется; откат при сбое переключения.
[[ ! -d /opt/site-manager.previous || -f /opt/site-manager.previous/INSTALL_COMMIT ]] || exit 1
[[ ! -d /opt/site-manager || -f /opt/site-manager/INSTALL_COMMIT ]] || exit 1
rm -rf /opt/site-manager.previous
if [[ -d /opt/site-manager ]]; then mv /opt/site-manager /opt/site-manager.previous; fi
if ! mv "$stage/app" /opt/site-manager; then
 [[ ! -d /opt/site-manager.previous ]] || mv /opt/site-manager.previous /opt/site-manager
 exit 1
fi
for name in server site; do
 if ! ln -sfn /opt/site-manager/bin/$name /usr/local/bin/$name; then
  rm -rf /opt/site-manager
  [[ ! -d /opt/site-manager.previous ]] || mv /opt/site-manager.previous /opt/site-manager
  exit 1
 fi
done
echo 'Installed read-only Site Manager; previous version: /opt/site-manager.previous'
