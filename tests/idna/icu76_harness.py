#!/usr/bin/env python3
"""Standalone non-root ABI/IDNA experiment. Не является production binding."""
import argparse
import ctypes as c
import json
import os
import pathlib
import platform
import subprocess
import sys

FLAGS = 0x3e


class Info(c.Structure):
    _fields_ = [('size', c.c_int16), ('different', c.c_int8), ('reservedB3', c.c_int8),
               ('errors', c.c_uint32), ('reservedI2', c.c_int32), ('reservedI3', c.c_int32)]


class GuardedInfo(c.Structure):
    _fields_ = [('before', c.c_uint64), ('info', Info), ('after', c.c_uint64)]


def check_layout(report):
    expected = {'header': '76.1', 'runtime': [76, 1, 0, 0], 'unicode': [16, 0, 0, 0],
                'size': c.sizeof(Info), 'alignment': c.alignment(Info),
                'offsets': [getattr(Info, name).offset for name, _ in Info._fields_],
                'widths': [c.sizeof(c.c_int8), c.sizeof(c.c_int32), c.sizeof(c.c_int32), c.sizeof(c.c_void_p)],
                'flags': FLAGS}
    if report != expected or expected['size'] != 16 or expected['offsets'] != [0, 2, 3, 4, 8, 12] or expected['widths'] != [1, 4, 4, 8]:
        raise ValueError('ABI report mismatch')


class Icu76:
    def __init__(self):
        if os.geteuid() == 0:
            raise ValueError('root forbidden')
        architecture = {'aarch64': 'aarch64-linux-gnu', 'x86_64': 'x86_64-linux-gnu'}.get(platform.machine())
        if sys.platform != 'linux' or architecture is None:
            raise ValueError('unsupported platform')
        # Фиксированный путь только для непривилегированного эксперимента.
        # Ни lstat, ни successful dlopen не доказывают trust dependencies/data.
        self.path = f'/usr/lib/{architecture}/libicuuc.so.76'
        self.library = c.CDLL(self.path, mode=os.RTLD_LOCAL | os.RTLD_NOW)
        self.open = self.bind('uidna_openUTS46', c.c_void_p, [c.c_uint32, c.POINTER(c.c_int32)])
        self.close = self.bind('uidna_close', None, [c.c_void_p])
        arguments = [c.c_void_p, c.c_char_p, c.c_int32, c.c_void_p, c.c_int32, c.POINTER(Info), c.POINTER(c.c_int32)]
        self.ascii = self.bind('uidna_nameToASCII_UTF8', c.c_int32, arguments)
        self.unicode = self.bind('uidna_nameToUnicodeUTF8', c.c_int32, arguments)
        self.version = self.get_version('u_getVersion')
        self.unicode_version = self.get_version('u_getUnicodeVersion')
        if self.version != [76, 1, 0, 0] or self.unicode_version != [16, 0, 0, 0]:
            raise ValueError('unsupported ICU/data version')

    def bind(self, name, result, arguments):
        function = getattr(self.library, name + '_76')
        function.restype, function.argtypes = result, arguments
        return function

    def get_version(self, name):
        output = (c.c_uint8 * 4)()
        self.bind(name, None, [c.POINTER(c.c_uint8)])(output)
        return list(output)

    def convert(self, value, to_ascii=True, capacity=4096):
        if type(value) is not str or len(value.encode('utf-8')) > 4096 or not 1 <= capacity <= 4096:
            raise ValueError('input bound')
        raw = value.encode('utf-8')
        error = c.c_int32(0)
        handle = self.open(FLAGS, c.byref(error))
        if error.value > 0 or not handle:
            raise ValueError('ICU open failed')
        try:
            guard = GuardedInfo(0x123456789abcdef0, Info(c.sizeof(Info), 0, 0, 0, 0, 0), 0xfedcba9876543210)
            buffer = (c.c_ubyte * (capacity + 32))(*([0xa5] * (capacity + 32)))
            pointer = c.cast(c.byref(buffer, 16), c.c_void_p)
            length = (self.ascii if to_ascii else self.unicode)(handle, raw, len(raw), pointer, capacity, c.byref(guard.info), c.byref(error))
            if (guard.before != 0x123456789abcdef0 or guard.after != 0xfedcba9876543210
                    or list(buffer[:16]) != [0xa5] * 16 or list(buffer[-16:]) != [0xa5] * 16
                    or guard.info.size != c.sizeof(Info)):
                raise ValueError('ABI canary corruption')
            if error.value > 0 or guard.info.errors:
                return {'ok': False, 'error': error.value, 'idna_errors': guard.info.errors, 'length': length}
            if length < 0 or length >= capacity:
                raise ValueError('invalid result length')
            return {'ok': True, 'value': bytes(buffer[16:16 + length]).decode('utf-8'), 'length': length}
        finally:
            self.close(handle)


def read_json(path):
    with open(path, 'rb') as stream:
        raw = stream.read(65537)
    if len(raw) > 65536:
        raise ValueError('file size limit')
    return json.loads(raw)


def worker(report_path, vectors_path, php_report_path):
    report = read_json(report_path)
    check_layout(report)
    icu = Icu76()
    vectors = read_json(vectors_path)
    if type(vectors) is not list or len(vectors) > 256:
        raise ValueError('vector limit')
    php = read_json(php_report_path)
    expected_php = [{'id': row['id'], 'ascii': row['ascii']} for row in vectors]
    if (php.get('icu') != '76.1' or php.get('icu_data') != '76.1'
            or php.get('unicode') != [16, 0, 0, 0] or php.get('results') != expected_php):
        raise ValueError('PHP ICU/vector parity failed')
    results = []
    for vector in vectors:
        # Raw ICU semantics: application-only URL/control/path policy проверяет PHP/Python отдельно.
        if not vector['icu']:
            continue
        converted = icu.convert(vector['input'])
        expected = vector['ascii']
        if expected is None:
            passed = not converted['ok']
        else:
            passed = converted['ok'] and converted['value'].rstrip('.') == expected
            if converted['ok']:
                decoded = icu.convert(expected, False)
                back = icu.convert(decoded['value']) if decoded['ok'] else {'ok': False}
                passed = passed and decoded['ok'] and back['ok'] and back['value'] == expected
        results.append({'id': vector['id'], 'pass': passed})
    overflow = icu.convert('example.com', capacity=2)
    results.append({'id': 'bounded-buffer-overflow', 'pass': not overflow['ok'] and overflow['error'] == 15})
    # Проверка повторного открытия/закрытия и независимости error/info state.
    for _ in range(100):
        if icu.convert('xn--e1afmkfd.xn--p1ai')['value'] != 'xn--e1afmkfd.xn--p1ai':
            raise ValueError('repeat mismatch')
    result = {'status': 'pass' if all(row['pass'] for row in results) else 'failed',
              'architecture': platform.machine(), 'icu': icu.version, 'unicode': icu.unicode_version,
              'library': icu.path, 'abi_report_matched': True, 'php_parity': True, 'trusted_binding': False, 'results': results}
    print(json.dumps(result, ensure_ascii=True))
    return 0 if result['status'] == 'pass' else 1


def main():
    if os.geteuid() == 0:
        print('{"status":"refused","reason":"root_forbidden"}')
        return 2
    parser = argparse.ArgumentParser()
    parser.add_argument('--abi-report', required=True)
    parser.add_argument('--vectors', default=str(pathlib.Path(__file__).with_name('vectors.json')))
    parser.add_argument('--php-report', required=True)
    parser.add_argument('--worker', action='store_true', help=argparse.SUPPRESS)
    args = parser.parse_args()
    try:
        if args.worker:
            return worker(args.abi_report, args.vectors, args.php_report)
        # Crash/hang native-кода изолированы в непривилегированном subprocess.
        environment = {'PATH': '/usr/bin:/bin', 'LANG': 'C', 'LC_ALL': 'C'}
        process = subprocess.run([sys.executable, '-I', str(pathlib.Path(__file__).resolve()), '--worker',
                                  '--abi-report', str(pathlib.Path(args.abi_report).resolve()),
                                  '--vectors', str(pathlib.Path(args.vectors).resolve()),
                                  '--php-report', str(pathlib.Path(args.php_report).resolve())],
                                 env=environment, cwd='/', capture_output=True, timeout=15, check=False)
        if process.returncode not in (0, 1, 2) or len(process.stdout) > 65536 or len(process.stderr) > 4096:
            raise ValueError('native worker failure')
        sys.stdout.buffer.write(process.stdout)
        return process.returncode
    except (ValueError, OSError, AttributeError, KeyError, TypeError, UnicodeError, subprocess.TimeoutExpired):
        print('{"status":"failed","reason":"abi_icu_or_vector_validation_failed","trusted_binding":false}')
        return 2


if __name__ == '__main__':
    raise SystemExit(main())
