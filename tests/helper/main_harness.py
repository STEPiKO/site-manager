"""Непривилегированный harness полного main; не устанавливается с helper."""
import importlib.util
import os
import pathlib
import sys
import time

spec = importlib.util.spec_from_file_location('helper', pathlib.Path(__file__).parents[2]/'helper/helper.py')
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
root = pathlib.Path(sys.argv[1])
mode = sys.argv[2]
h.DEADLINE = 0.5
h.os.geteuid = lambda: 0

def trusted(path, directory=False):
    if mode == 'unsafe':
        raise ValueError('unsafe installed file')


def opened(path, flags):
    if path == h.AUDIT:
        if mode == 'audit-failure':
            raise OSError('audit unavailable')
        return os.open(root/'audit', flags | os.O_CREAT, 0o600)
    return os.open(root/'lock', flags)

h.trusted = trusted
h.open_trusted = opened
if mode == 'slow':
    original = h.execute
    def slow(request):
        (root/'locked').touch()
        time.sleep(0.2)
        return original(request)
    h.execute = slow
sys.argv = ['helper.py']
raise SystemExit(h.main())
