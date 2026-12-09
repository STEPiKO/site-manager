#!/bin/bash
# Запускается разработчиком только в отдельной VM; activation gate не открывает.
PATH=/usr/sbin:/usr/bin:/sbin:/bin
export PATH
set -euo pipefail
if [[ ${SITE_MANAGER_DISPOSABLE_VM:-} != 1 ]]; then
    printf '%s\n' 'Set SITE_MANAGER_DISPOSABLE_VM=1 on the disposable Debian VM.' >&2
    exit 2
fi
if [[ $(id -u) == 0 ]]; then
    printf '%s\n' 'Run as an unprivileged user.' >&2
    exit 2
fi
cd -- "$(dirname -- "$0")/../.."
python3 -I -B - <<'PY'
import os
import pathlib
import platform
values = dict(line.split('=', 1) for line in pathlib.Path('/etc/os-release').read_text().splitlines() if '=' in line)
assert values.get('ID', '').strip('"') == 'debian'
assert values.get('VERSION_ID', '').strip('"').split('.')[0] == '13'
print('Debian 13', platform.machine(), 'uid=' + str(os.getuid()), 'privileged execution remains disabled')
PY
python3 -B -m unittest discover -s tests/helper -p 'test_system_executor.py'
python3 -B -m unittest discover -s tests/helper -p 'test_executor.py'
python3 -I -B tests/executor/smoke.py
php8.4 vendor/bin/phpunit --filter ExecutorContractTest
