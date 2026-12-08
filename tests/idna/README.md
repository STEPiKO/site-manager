# ICU 76.1 ABI/IDNA harness (4.3.1B)

Только отдельная Debian 13 VM, непривилегированный пользователь. Не запускать от root или на production. Harness не входит в helper installer, не импортируется рабочим helper и не является доверенным binding. Внешних Python-пакетов и vendor не требует. Нужны уже установленные compiler, pkg-config, ICU development headers 76.1 и PHP 8.4 с intl 76.1. Harness ничего не устанавливает. Если headers/compiler отсутствуют, согласовать их подготовку отдельно; не подменять C report вручную.

Из корня этой рабочей копии выполнить:

```bash
(
    set -eu
    umask 077
    abi_work=$(mktemp -d)
    trap 'rm -rf -- "$abi_work"' EXIT
    /usr/bin/cc -std=c11 -Wall -Wextra -Werror \
        tests/idna/icu_abi_probe.c -o "$abi_work/icu-abi-probe" \
        $(/usr/bin/pkg-config --cflags --libs icu-uc)
    "$abi_work/icu-abi-probe" > "$abi_work/abi.json"
    /usr/bin/php8.4 tests/idna/php_vectors.php > "$abi_work/php.json"
    cat "$abi_work/abi.json"
    /usr/bin/python3 -I tests/idna/icu76_harness.py \
        --abi-report "$abi_work/abi.json" --php-report "$abi_work/php.json"
)
```

Сохранить stdout и exit code для review. Успех: exit 0, status=pass, abi_report_matched=true, php_parity=true, все results.pass=true. `trusted_binding` **всегда false**. Exit 1 — несовпадение IDNA vectors, exit 2 — refusal/ABI/version/worker failure. Unsupported ICU не получает fallback на 74 или Python idna. SIGSEGV/неожиданный exit native worker и timeout считаются ошибкой, не PASS.

C probe независимо измеряет layout по локальным headers: sizeof/alignment UIDNAInfo, offsets всех полей, размеры UBool/UErrorCode/int32/pointer, flags, header/runtime/Unicode versions. Python сравнивает с собственным ctypes layout **до** загрузки ICU. Это сопоставление локальных headers, ctypes и библиотеки, а не криптографическое свидетельство: входные reports не доверенные production-артефакты.

Native worker использует только фиксированный multiarch libicuuc.so.76, шесть symbols с suffix _76, явные restype/argtypes и флаги 0x3e. Проверяет ICU 76.1/Unicode 16.0, ASCII/Unicode round-trip, UErrorCode и UIDNAInfo.errors, guard canaries вокруг структуры и output buffer, маленький output buffer, повторное open/close. Parent запускает worker с очищенным окружением, Python -I, cwd=/ и timeout 15 секунд. Это ограничение непривилегированного эксперимента, не гарантия против kernel uninterruptible sleep.

Общий vectors.json покрывает ASCII/IDN, Unicode/Punycode, регистр, trailing dot, NFC/NFD, BIDI, CONTEXTJ, malformed Punycode, DNS boundaries и malicious application inputs. PHP report проверяет **все** vectors через настоящий DomainName. `icu=false` обозначает application-only policy (например IP/traversal/control); raw ICU не подменяет её. Python offline v2 принимает только canonical ASCII syntax и оставляет A-label validation unknown, пока независимая ICU-валидация не допущена отдельно.

## Границы доказательства

Пользователь подтвердил на Debian 13.8 ARM64: libicu76 76.1-4, libc6 2.41-12+deb13u5, Python 3.13.5, PHP ICU/Data 76.1/Unicode 16.0; dpkg -V без расхождений, шесть symbols доступны, ldd показывает системные зависимости. Эти сведения не доказывают ABI, отсутствие races, безопасность dlopen constructors/dependencies, ACL или источников ICU data. Даже PASS harness не разрешает root loading и не закрывает trust review. На amd64 требуется отдельный прогон; ARM64 результат туда не переносится.

Локально: Laradock ICU 74.2, C probe компилируется и подтверждает ожидаемый layout, но harness обязан завершиться exit 2. Target ICU 76.1 conversions локально не проверены.

## Подтверждённый прогон ICU 76.1 ARM64

**ARM64 ABI/IDNA integration: PASS**, по результатам пользователя на Debian 13.8 ARM64. Запуск выполнен непривилегированным web.

- GCC 14.2.0; libicu-dev/libicu76 76.1-4.
- ICU header/runtime 76.1; Unicode 16.0.
- UIDNAInfo: size=16, alignment=4, offsets=[0,2,3,4,8,12], widths=[1,4,4,8], flags=62.
- Harness exit code 0; status=pass, abi_report_matched=true, php_parity=true.
- Все 25 results.pass=true; trusted_binding=false.

Это подтверждение ARM64 ABI/IDNA integration для указанного окружения. Оно не переносится на amd64, не разрешает privileged binding/root loading и не закрывает отдельный trust review. Локальное ограничение Laradock ICU 74.2 сохраняется. Тесты при фиксации этого отчёта повторно не запускались.
