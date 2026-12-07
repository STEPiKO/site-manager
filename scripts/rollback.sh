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
[[ -L $base/previous ]] || { echo 'No previous version' >&2; exit 1; }
old=$(link_version current)
next=$(link_version previous)
atomic_link current "releases/$next"
atomic_link previous "releases/$old"
