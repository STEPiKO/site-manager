#!/bin/bash
# Только отдельная одноразовая Debian 13 VM, после review root-owned копии.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
umask 077
[[ ${SITE_MANAGER_DISPOSABLE_VM:-} == YES && $(id -u) == 0 ]] || exit 1
safe() {
 [[ ! -L $1 && -e $1 && $(stat -c %u "$1") == 0 ]] || return 1
 local mode; mode=$(stat -c %a "$1"); (( (8#$mode & 0022) == 0 ))
}
for dir in / /root /etc /etc/sudoers.d /root/site-manager-helper-review; do safe "$dir" && [[ -d $dir ]] || exit 1; done
safe /root/site-manager-disposable-vm && [[ -f /root/site-manager-disposable-vm ]] || exit 1
[[ $(cat /etc/debian_version) == 13* ]] || exit 1
id sm-helper-test >/dev/null
review=/root/site-manager-helper-review
for file in helper.py install-helper.sh sudoers.example; do safe "$review/$file" && [[ -f $review/$file && $(stat -c %h "$review/$file") == 1 ]] || exit 1; done
policy=/etc/sudoers.d/site-manager-vm-test
# -L обнаруживает также dangling symlink. Никогда не перезаписываем существующий объект.
[[ ! -e $policy && ! -L $policy ]] || exit 1
stage=''
owned=''
cleanup_policy() {
 if [[ -n $owned && ! -L $policy && -f $policy && $(stat -c '%d:%i' "$policy") == "$owned" ]]; then rm -- "$policy"; fi
 owned=''
}
cleanup() { cleanup_policy; [[ -z $stage ]] || rm -rf -- "$stage"; }
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
stage=$(mktemp -d /etc/sudoers.d/.site-manager-vm.XXXXXXXX)
activate() {
 local candidate=$1
 chmod 440 "$candidate"
 /usr/sbin/visudo -cf "$candidate"
 [[ ! -e $policy && ! -L $policy ]] || return 1
 # Identity сохраняется до link: EXIT cleanup работает и при ошибке сразу после публикации.
 owned=$(stat -c '%d:%i' "$candidate")
 ln -T -- "$candidate" "$policy"  # атомарно, без замены любого существующего объекта
 rm -- "$candidate"
 /usr/sbin/visudo -c
}
sha=$(sha256sum "$review/helper.py" | cut -d ' ' -f1)
bash "$review/install-helper.sh" "$sha"
target=/usr/local/libexec/site-manager
[[ $(stat -c '%u:%a:%h' "$target/helper.py") == 0:644:1 ]]
[[ $(stat -c '%u:%a:%h' "$target/operation.lock") == 0:600:1 ]]
request='{"version":1,"operation":"helper.healthcheck","parameters":{},"dry_run":false}'
call() { runuser -u sm-helper-test -- /usr/bin/sudo -n -- /usr/bin/python3 -I "$target/helper.py"; }
# Production PASSWD policy: тот же пример, только отдельный VM test user вместо web.
( set -o noclobber; sed 's/^web /sm-helper-test /' "$review/sudoers.example" > "$stage/passwd" )
activate "$stage/passwd"
runuser -u sm-helper-test -- /usr/bin/sudo -K
if printf '%s' "$request" | call; then echo 'PASSWD unexpectedly allowed unauthenticated sudo -n' >&2; exit 1; fi
cleanup_policy
# Только VM: временное разрешение для проверки helper, web не меняется.
( set -o noclobber; printf 'sm-helper-test ALL=(root) NOPASSWD: NOSETENV: /usr/bin/python3 -I /usr/local/libexec/site-manager/helper.py\n' > "$stage/nopasswd" )
activate "$stage/nopasswd"
printf '%s' "$request" | call | grep -q '"status": "ok"'
for operation in nginx.configtest php.fpm.configtest 'id;whoami'; do
 printf '{"version":1,"operation":"%s","parameters":{},"dry_run":false}' "$operation" | call | grep -q '"status": "invalid"'
done
exec 8<"$target/operation.lock"
flock -x 8
printf '%s' "$request" | call 8>&- | grep -q '"status": "busy"'
flock -u 8
exec 8<&-
bash "$review/install-helper.sh" "$sha"
printf '%s' "$request" | call | grep -q '"status": "ok"'
cleanup_policy
if printf '%s' "$request" | call; then echo 'Unexpected sudo authorization' >&2; exit 1; fi
echo 'VM integration passed; temporary sudoers removed.'
