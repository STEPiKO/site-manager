# Доверенный модуль; загружается только из /root/site-manager-installer.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
umask 022
base=/opt/site-manager
trusted=/root/site-manager-installer
safe() {
 [[ ! -L $1 && -e $1 && $(stat -c %u "$1") == 0 ]] || return 1
 local mode; mode=$(stat -c %a "$1"); (( (8#$mode & 0022) == 0 ))
}
version() {
 [[ $1 =~ ^[0-9a-f]{40}$ ]] || return 1
 local dir=$base/releases/$1
 for marker in INSTALL_COMMIT MANIFEST.json; do safe "$dir/$marker" && [[ -f $dir/$marker ]] || return 1; done
 safe "$dir" && [[ -d $dir && -f $dir/INSTALL_COMMIT && $(cat "$dir/INSTALL_COMMIT") == "$1" ]] || return 1
 [[ -z $(find "$dir" \( -type l -o ! -user root -o -perm /022 \) -print -quit) ]] || return 1
 python3 "$trusted/artifact.py" required "$dir" || return 1
 python3 "$trusted/artifact.py" verify "$dir"
}
link_version() {
 local name=$1 target
 [[ -L $base/$name && $(stat -c %u "$base/$name") == 0 ]] || return 1
 target=$(readlink "$base/$name")
 [[ $target == releases/* && $target != */*/* ]] || return 1
 version "${target#releases/}"
 printf '%s' "${target#releases/}"
}
atomic_link() {
 local name=$1 target=$2 tmp
 tmp=$(mktemp -d "$base/.switch.XXXXXXXX")
 ln -s "$target" "$tmp/link"
 if ! mv -Tf "$tmp/link" "$base/$name"; then rmdir "$tmp" 2>/dev/null || true; return 1; fi
 rmdir "$tmp"
}
preflight() {
 [[ $(id -u) == 0 && $(uname -s) == Linux && $(cat /etc/debian_version) == 13* ]] || return 1
 for path in / /root "$trusted" /opt /etc /var /var/lib /var/log /usr /usr/local /usr/local/bin; do safe "$path" && [[ -d $path ]] || return 1; done
 for file in common.sh artifact.py install.sh update.sh rollback.sh uninstall.sh; do safe "$trusted/$file" && [[ -f $trusted/$file ]] || return 1; done
 if [[ -e /opt/.site-manager-install.lock || -L /opt/.site-manager-install.lock ]]; then safe /opt/.site-manager-install.lock && [[ -f /opt/.site-manager-install.lock ]] || return 1; fi
 exec 9>/opt/.site-manager-install.lock
 flock -n 9 || return 1
 for path in "$base" "$base/releases" /etc/site-manager /etc/site-manager/sites /var/lib/site-manager /var/log/site-manager; do
  if [[ -e $path || -L $path ]]; then safe "$path" && [[ -d $path ]] || return 1; fi
 done
 if [[ -d $base ]]; then
  safe "$base/INSTALLATION" && [[ -f $base/INSTALLATION && $(cat "$base/INSTALLATION") == site-manager-v2 ]] || return 1
  for name in current previous; do if [[ -e $base/$name || -L $base/$name ]]; then link_version "$name" >/dev/null || return 1; fi; done
 fi
 for name in server site; do
  path=/usr/local/bin/$name
  if [[ -e $path || -L $path ]]; then [[ -L $path && $(stat -c %u "$path") == 0 && $(readlink "$path") == "$base/current/bin/$name" ]] || return 1; fi
 done
}

# Сначала проверяются все кандидаты; неизвестные объекты блокируют очистку.
known_releases() {
 local entry
 shopt -s nullglob dotglob
 for entry in "$base"/*; do
  case ${entry##*/} in INSTALLATION|releases|current|previous) ;; *) return 1 ;; esac
 done
 for entry in "$base"/releases/*; do version "${entry##*/}" || return 1; done
}
retain_releases() {
 known_releases || { echo 'Unknown objects: retention skipped' >&2; return 0; }
 local current previous entry spare=''
 current=$(link_version current)
 previous=$(link_version previous) || previous=''
 # Дополнительная версия выбирается детерминированно по SHA.
 for entry in "$base"/releases/*; do
  [[ ${entry##*/} != "$current" && ${entry##*/} != "$previous" ]] || continue
  if [[ -z $spare ]]; then spare=$entry; else rm -rf -- "$entry"; fi
 done
}
