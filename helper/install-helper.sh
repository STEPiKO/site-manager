#!/bin/bash
# Запускать только проверенную root-owned копию из /root/site-manager-helper-review.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
umask 077
[[ $(id -u) == 0 && $(uname -s) == Linux ]] || exit 1
[[ $# == 1 && $1 =~ ^[a-f0-9]{64}$ ]] || exit 1
source=/root/site-manager-helper-review/helper.py
target=/usr/local/libexec/site-manager
safe() {
 [[ ! -L $1 && -e $1 && $(stat -c %u "$1") == 0 ]] || return 1
 if [[ -f $1 ]]; then [[ $(stat -c %h "$1") == 1 ]] || return 1; fi
 local mode; mode=$(stat -c %a "$1"); (( (8#$mode & 0022) == 0 ))
}
for dir in / /root /root/site-manager-helper-review /usr /usr/local; do safe "$dir" && [[ -d $dir ]] || exit 1; done
safe "$source" && [[ -f $source ]] || exit 1
[[ $(sha256sum "$source" | cut -d ' ' -f1) == "$1" ]] || exit 1
# Фиксированная policy; неизвестный существующий объект не заменяем.
for dir in /etc /etc/logrotate.d; do safe "$dir" && [[ -d $dir ]] || exit 1; done
rotation=/etc/logrotate.d/site-manager-helper
rotation_stage=$(mktemp /etc/logrotate.d/.site-manager-helper.XXXXXXXX)
stage=''
trap 'rm -f -- "$rotation_stage"; [[ -z $stage ]] || rm -f -- "$stage"' EXIT
cat > "$rotation_stage" <<'POLICY'
# Managed by the independent Site Manager helper installer.
/var/log/site-manager/helper-audit.jsonl {
    daily
    rotate 14
    maxsize 10M
    compress
    delaycompress
    missingok
    notifempty
    create 0600 root root
    su root root
}
POLICY
chmod 644 "$rotation_stage"
if [[ -e $rotation || -L $rotation ]]; then
 safe "$rotation" && [[ -f $rotation ]] || exit 1
 cmp -s "$rotation_stage" "$rotation" || { echo 'Unknown logrotate policy; refusing replacement' >&2; exit 1; }
fi
if [[ ! -e /usr/local/libexec && ! -L /usr/local/libexec ]]; then install -d -m 755 /usr/local/libexec; fi
safe /usr/local/libexec && [[ -d /usr/local/libexec ]] || exit 1
if [[ ! -e $target && ! -L $target ]]; then install -d -m 755 "$target"; fi
safe "$target" && [[ -d $target ]] || exit 1
for file in helper.py operation.lock; do
 if [[ -e $target/$file || -L $target/$file ]]; then safe "$target/$file" && [[ -f $target/$file ]] || exit 1; fi
done
[[ -e $target/operation.lock ]] || install -m 600 /dev/null "$target/operation.lock"
exec 9<"$target/operation.lock"
flock -n -x 9 || exit 1
# Фиксированный audit destination, без пользовательских путей.
for dir in /var /var/log; do safe "$dir" && [[ -d $dir ]] || exit 1; done
if [[ ! -e /var/log/site-manager && ! -L /var/log/site-manager ]]; then install -d -m 750 /var/log/site-manager; fi
safe /var/log/site-manager && [[ -d /var/log/site-manager ]] || exit 1
audit=/var/log/site-manager/helper-audit.jsonl
if [[ -e $audit || -L $audit ]]; then safe "$audit" && [[ -f $audit ]] || exit 1; else install -m 600 /dev/null "$audit"; fi
stage=$(mktemp "$target/.helper.XXXXXXXX")
install -m 644 "$source" "$stage"
[[ $(sha256sum "$stage" | cut -d ' ' -f1) == "$1" ]] || exit 1
mv -Tf "$stage" "$target/helper.py"
if [[ ! -e $rotation && ! -L $rotation ]]; then
 # Создание без перезаписи; hardlink временный, удаляется до завершения.
 ln -T -- "$rotation_stage" "$rotation"
 rm -- "$rotation_stage"
else
 safe "$rotation" && [[ -f $rotation ]] && cmp -s "$rotation_stage" "$rotation" || exit 1
fi
echo 'Helper installed. No sudoers policy activated.'
