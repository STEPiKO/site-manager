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
[[ $# == 0 ]] || exit 1
[[ -d $base ]] || exit 0
known_releases || exit 1
# Только известные версии; неизвестные объекты оставляются.
for dir in "$base"/releases/*; do
 [[ -e $dir ]] || continue
 version "${dir##*/}" || exit 1
done
for name in server site; do [[ ! -L /usr/local/bin/$name ]] || rm "/usr/local/bin/$name"; done
for name in current previous; do [[ ! -L $base/$name ]] || rm "$base/$name"; done
for dir in "$base"/releases/*; do [[ ! -d $dir ]] || rm -rf -- "$dir"; done
rmdir "$base/releases"
rm "$base/INSTALLATION"
rmdir "$base"
