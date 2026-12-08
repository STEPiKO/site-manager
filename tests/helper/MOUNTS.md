# Debian VM integration: filesystem/mount policy

Запускать только на отдельной Debian VM от непривилегированного пользователя. Script read-only: не создаёт fixtures, не выполняет mounts/unshare, не использует sudo, не меняет mount namespace. Kernel proc metadata берётся реально, без test adapters.

```bash
python3 tests/helper/mount_vm.py
```

Для текущего профиля ожидается root ext4 и `/run` на отдельной tmpfs либо том же root ext4. Проверяются root, `/run`, `/etc`, `/var/lib`, `/var/log`, привязка каждого fd к mnt_id и итоговая неизменность mountinfo. PASS не означает READY/privileged binding.

Негативный прогон в отдельном заранее подготовленном окружении с unsupported root FS, bind mounts на проверяемых путях или неожиданным mount transition:

```bash
python3 tests/helper/mount_vm.py --expect-unknown
```

Script требует unknown; unexpected clear завершает тест с exit 1. Причину необходимо сверять с ожидаемой причиной сценария: иной отказ не подтверждает тест именно bind mount. Подготовка namespace/mounts администратором и Debian VM прогоны в этой сессии не выполнялись. В Laradock/OverlayFS положительный тест должен быть rejected, negative test — PASS с filesystem_unsupported; policy ради него не изменяется.

Unit matrix с контролируемой kernel metadata: ext4 root, tmpfs `/run`, unknown FS; subtree/full-filesystem bind с повторным device и отдельным mnt_id; отдельная ext4 под `/var/www` без допуска policy; tmpfs в persistent path; неверный mount parent; неизвестный fd mnt_id/device mismatch; stacked mounts; namespace/mnt_id race; malformed/duplicate mountinfo, missing/duplicate fdinfo mnt_id, size/entry limits, noacl; проверка, что ENODATA не используется до mount trust. Metadata adapters находятся только в tests/fixtures и не доступны через protocol request.
