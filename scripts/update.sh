#!/bin/bash
# Обновление использует тот же проверяемый путь установки.
set -euo pipefail
exec /bin/bash "$(dirname "$(realpath "$0")")/install.sh" "$@"
