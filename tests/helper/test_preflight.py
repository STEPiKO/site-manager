import importlib.util
import json
import pathlib
import sys
import unittest
from unittest.mock import patch

ROOT = pathlib.Path(__file__).parents[2]
def module(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    value = importlib.util.module_from_spec(spec)
    sys.modules[name] = value
    spec.loader.exec_module(value)
    return value

p = module('preflight_offline', ROOT/'helper/preflight_protocol.py')
h = module('icu_experiment', ROOT/'tests/idna/icu76_harness.py')

class PreflightTests(unittest.TestCase):
    def request(self, **params):
        return {'version': 2, 'operation': 'site.preflight', 'dry_run': False,
                'parameters': {'domain_ascii': 'example.com', 'driver': 'static', 'php_version': None,
                               'document_root': 'public'} | params}

    def test_request_and_paths(self):
        params, dry = p.decode_request(json.dumps(self.request()).encode())
        self.assertFalse(dry)
        self.assertEqual('sm_a379a6f6eeafb9a55e378c11', params.identity)
        self.assertEqual('/etc/nginx/sites-available/example.com.conf', params.infrastructure()['nginx'])
        self.assertIsNone(params.infrastructure()['fpm_socket'])
        response = p.decode_response(p.offline_response(params, 'a'*32))
        self.assertEqual('ok', response['status'])
        self.assertEqual('blocked', response['readiness'])
        self.assertIsNone(response['snapshot'])

    def test_invalid_requests(self):
        for change in [{'domain_ascii': 'EXAMPLE.com'}, {'domain_ascii': 'пример.рф'},
                       {'domain_ascii': 'example.com.'}, {'domain_ascii': 'a'*64+'.com'},
                       {'domain_ascii': 'ab--cd.com'}, {'driver': []}, {'driver': 'php', 'php_version': 8.4},
                       {'php_version': '8.4'}, {'document_root': '../public'}, {'document_root': 'public/.env'},
                       {'document_root': 'public/vendor'}, {'document_root': '/public'}, {'document_root': '.'},
                       {'driver': 'laravel', 'php_version': '8.4', 'document_root': 'web'},
                       {'username': 'root'}, {'socket': '/tmp/socket'}]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                p.decode_request(json.dumps(self.request(**change)).encode())
        raw = json.dumps(self.request()).encode()
        for bad in [raw.replace(b'"version": 2', b'"version": 2, "version": 2'),
                    raw.replace(b'"version": 2', b'"version": true'), raw+b' '*8192,
                    b'[]', b'\xff', raw.replace(b'"dry_run": false', b'"dry_run": NaN')]:
            with self.assertRaises(ValueError): p.decode_request(bad)

    def test_vectors_fail_closed(self):
        for vector in json.loads((ROOT/'tests/idna/vectors.json').read_text()):
            value = vector['ascii']
            if value is not None and len(value) <= 250:
                params = p.Parameters(value, 'static', None, 'public')
                self.assertEqual('unknown' if 'xn--' in value else 'clear', params.idna_state())
                self.assertEqual('blocked', json.loads(p.offline_response(params, 'a'*32))['readiness'])
            if vector['input'] != value and (not vector['input'].isascii() or vector['input'].endswith('.')):
                with self.assertRaises(ValueError): p.Parameters(vector['input'], 'static', None, 'public')
        # Лексически корректный, но не подтверждённый A-label не становится clear.
        self.assertEqual('unknown', p.Parameters('xn--a.ru', 'static', None, 'public').idna_state())

    def test_response_schema(self):
        response = json.loads(p.offline_response(p.Parameters('example.com', 'static', None, 'public'), 'a'*32))
        for change in [{'readiness': 'ready'}, {'version': True}, {'checks': {}}, {'snapshot': {}},
                       {'correlation_id': '../secret'}, {'status': []}, {'policy_version': 'other'},
                       {'checks': response['checks'] * 2}, {'extra': 1}]:
            with self.subTest(change=change), self.assertRaises(ValueError):
                p.decode_response(json.dumps(response | change).encode())
        with self.assertRaises(ValueError): p.decode_response(b' '*65537)

    def test_harness_layout_and_no_root_loading(self):
        report = {'header': '76.1', 'runtime': [76,1,0,0], 'unicode': [16,0,0,0], 'size':16,
                  'alignment':4, 'offsets':[0,2,3,4,8,12], 'widths':[1,4,4,8], 'flags':62}
        h.check_layout(report)
        for change in [{'size': 12}, {'header': '74.2'}, {'offsets':[0,1,2,4,8,12]}]:
            with self.assertRaises(ValueError): h.check_layout(report | change)
        with patch.object(h.os, 'geteuid', return_value=0), patch.object(h.c, 'CDLL') as library:
            with self.assertRaises(ValueError): h.Icu76()
            library.assert_not_called()
