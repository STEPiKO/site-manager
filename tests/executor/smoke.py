#!/usr/bin/env python3
"""Непривилегированный contract smoke; все mutations только в памяти."""
import json
import os
import pathlib
import sys

if os.geteuid() == 0:
    raise SystemExit('Run as an unprivileged user')
ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'helper'))
sys.path.insert(0, str(ROOT / 'tests/helper'))
from preflight_protocol import Parameters
from provisioning_executor import Executor, resources
from executor_fake import MemoryAdapter

rows = []
for index, (driver, php, public) in enumerate((('laravel', '8.4', 'public'),
                                             ('php', '8.5', 'htdocs/public'),
                                             ('static', None, 'web'))):
    site = Parameters('xn--e1afmkfd.xn--p1ai', driver, php, public)
    adapter = MemoryAdapter()
    result = Executor(adapter).execute(site, f'{index:032x}')
    assert result.status == 'completed'
    actions = resources(site)
    paths = site.infrastructure()
    rows.append({'driver': driver, 'php_version': php, 'document_root': public,
                 'paths': paths, 'identity': site.identity, 'simulation': True,
                 'registry': next(item.content for item in actions if item.target == paths['registry'])})
print(json.dumps(rows))
