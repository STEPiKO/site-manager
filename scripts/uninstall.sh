#!/bin/bash
# Конфигурации, журналы и runtime-данные сохраняются.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
[[ $(id -u) == 0 && $(uname -s) == Linux && $(cat /etc/debian_version) == 13* ]] || exit 1
[[ $# == 0 ]] || exit 1
[[ ! -L /opt && $(stat -c %u /opt) == 0 ]] || exit 1
[[ ! -L /opt/.site-manager-install.lock ]] || exit 1
exec 9>/opt/.site-manager-install.lock
flock -n 9 || exit 1
for path in /opt/site-manager /opt/site-manager.previous; do
 [[ ! -L $path ]] || exit 1
 if [[ -e $path ]]; then [[ $(stat -c %u "$path") == 0 && -f $path/INSTALL_COMMIT ]] || exit 1; fi
done
for name in server site; do
 path=/usr/local/bin/$name
 if [[ -L $path && $(readlink "$path") == /opt/site-manager/bin/$name ]]; then rm "$path"; fi
done
rm -rf /opt/site-manager /opt/site-manager.previous
echo 'Removed application; configuration, data and logs retained'
