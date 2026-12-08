#!/bin/bash
set -euo pipefail
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
for name in server site; do
 php8.4 "bin/$name" completion bash > "$work/$name.bash"
 php8.4 "bin/$name" completion zsh > "$work/_$name"
 bash -n "$work/$name.bash"
 bash -c 'source "$1"; complete -p "$2"' test "$work/$name.bash" "$name"
done
php8.4 bin/server _complete --shell=bash --input=server --input=ph --current=1 | grep -q php
php8.4 bin/site _complete --shell=zsh --input=site --input=ins --current=1 | grep -q inspect
php8.4 bin/server _complete --shell=bash --input=server --input=php --input=l --current=2 | grep -q list

php8.4 bin/site _complete --shell=bash --input=site --input=cre --current=1 | grep -q create
php8.4 bin/site _complete --shell=zsh --input=site --input=create --input=--driver --input=la --current=3 | grep -q laravel
php8.4 bin/site _complete --shell=bash --input=site --input=create --input=--doc --current=2 | grep -q document-root
