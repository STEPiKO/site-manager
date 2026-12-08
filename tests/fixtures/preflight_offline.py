"""Тестовый bridge: исключительно offline codec/derived paths."""
import json
import pathlib
import sys
from dataclasses import asdict
sys.path.insert(0, str(pathlib.Path(__file__).parents[2]/'helper'))
import preflight_protocol as p
from preflight_configuration import MANAGED_POOL
params, _ = p.decode_request(sys.stdin.buffer.read(p.INPUT_LIMIT + 1))
print(json.dumps({'identity': params.identity, 'paths': params.infrastructure(),
                  'managed_pool': asdict(MANAGED_POOL),
                  'response': json.loads(p.offline_response(params, 'a'*32))}))
