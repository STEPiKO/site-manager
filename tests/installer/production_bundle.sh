#!/bin/bash
# Интеграционная сборка только во временном каталоге от непривилегированного пользователя.
set -euo pipefail
[[ $(id -u) != 0 ]] || exit 1
project=$(pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/app"
cp -R bin src config resources composer.json composer.lock "$work/app/"
cd "$work/app"
php8.4 /usr/local/bin/composer install --no-dev --prefer-dist --no-interaction --no-plugins --no-scripts --optimize-autoloader

paths=(bin src vendor composer.json composer.lock config resources)
tar --exclude='.git' --exclude='.env*' --exclude='bin/.*' --exclude='src/.*' --exclude='config/.*' --exclude='resources/.*' --exclude='src/tests' --exclude='src/test' --exclude='*/__pycache__' -cf "$work/bundle.tar" "${paths[@]}"
python3 "$project/scripts/artifact.py" unpack "$work/bundle.tar" "$work/unpacked"
for operation in required record verify; do python3 "$project/scripts/artifact.py" "$operation" "$work/unpacked"; done
cd "$work/unpacked"
php8.4 bin/server --version
php8.4 bin/site --version
php8.4 bin/server info --json | php8.4 -r 'json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);'
python3 "$project/scripts/artifact.py" verify "$work/unpacked"
