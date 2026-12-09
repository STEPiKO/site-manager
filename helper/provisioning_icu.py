"""ICU 76.1 binding для approved Debian TCB / authority v2; никогда не импортирует tests/harness от root."""
import re


def binding(authority):
    authority.require()  # До импорта ctypes/libffi и любого dlopen.
    import ctypes as c
    import os

    class Info(c.Structure):
        _fields_ = [('size', c.c_int16), ('different', c.c_int8), ('reservedB3', c.c_int8),
                    ('errors', c.c_uint32), ('reservedI2', c.c_int32), ('reservedI3', c.c_int32)]

    if (c.sizeof(Info), c.alignment(Info), [getattr(Info, n).offset for n, _ in Info._fields_], c.sizeof(c.c_void_p)) != (16, 4, [0, 2, 3, 4, 8, 12], 8):
        raise ValueError('icu_abi_mismatch')
    library = c.CDLL(authority.document['icu_library'], mode=os.RTLD_LOCAL | os.RTLD_NOW)
    def symbol(name, result, arguments):
        function = getattr(library, name + '_76')
        function.restype, function.argtypes = result, arguments
        return function
    for name, expected in (('u_getVersion', [76, 1, 0, 0]), ('u_getUnicodeVersion', [16, 0, 0, 0])):
        value = (c.c_uint8 * 4)()
        symbol(name, None, [c.POINTER(c.c_uint8)])(value)
        if list(value) != expected:
            raise ValueError('icu_version_mismatch')
    open_ = symbol('uidna_openUTS46', c.c_void_p, [c.c_uint32, c.POINTER(c.c_int32)])
    close = symbol('uidna_close', None, [c.c_void_p])
    args = [c.c_void_p, c.c_char_p, c.c_int32, c.c_void_p, c.c_int32, c.POINTER(Info), c.POINTER(c.c_int32)]
    ascii_ = symbol('uidna_nameToASCII_UTF8', c.c_int32, args)
    unicode_ = symbol('uidna_nameToUnicodeUTF8', c.c_int32, args)
    def convert(raw, function):
        error = c.c_int32(0)
        handle = open_(0x3e, c.byref(error))
        if error.value > 0 or not handle:
            raise ValueError('icu_open_failed')
        try:
            info = Info(16, 0, 0, 0, 0, 0)
            output = c.create_string_buffer(4096)
            size = function(handle, raw, len(raw), output, 4096, c.byref(info), c.byref(error))
            if error.value > 0 or info.errors or info.size != 16 or not 0 < size < 4096:
                raise ValueError('invalid_idna')
            return output.raw[:size]
        finally:
            close(handle)
    def canonical(value):
        if type(value) is not str or len(value.encode('utf-8')) > 4096 or re.search(r'[\x00-\x1f\x7f/:\\@*?#]', value):
            raise ValueError('invalid_domain')
        raw = value.strip(' ').encode('utf-8')
        ascii_value = convert(raw, ascii_).decode('ascii').removesuffix('.')
        if len(ascii_value) > 253 or '.' not in ascii_value or re.fullmatch(r'[0-9.]+', ascii_value):
            raise ValueError('invalid_domain')
        if any(not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label) for label in ascii_value.split('.')):
            raise ValueError('invalid_label')
        raw = ascii_value.encode('ascii')
        if convert(convert(raw, unicode_), ascii_) != raw:
            raise ValueError('idna_roundtrip_failed')
        return ascii_value
    return canonical
