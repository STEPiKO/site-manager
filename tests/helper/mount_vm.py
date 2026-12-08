#!/usr/bin/env python3
"""Read-only Debian VM integration. Ничего не монтирует и не создаёт; запуск non-root."""
import argparse
import json
import os
import pathlib
import sys
sys.path.insert(0, str(pathlib.Path(__file__).parents[2]/'helper'))
from preflight_observers import DescriptorTree, Uncertain


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--expect-unknown', action='store_true')
    args = parser.parse_args()
    if os.geteuid() == 0:
        print('{"status":"refused","reason":"root_forbidden"}')
        return 2
    root = os.open('/', os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    tree = None
    try:
        tree = DescriptorTree(root)
        run = tree.opened(tree.root, 'run', directory=True)
        tree.opened(tree.root, 'etc', directory=True)
        var = tree.opened(tree.root, 'var', directory=True)
        tree.opened(var, 'lib', directory=True)
        tree.opened(var, 'log', directory=True)
        tree.validate()
        print(json.dumps({'status': 'unexpected_clear' if args.expect_unknown else 'pass',
                          'root_filesystem': tree.mounts.covering('/').filesystem,
                          'run_filesystem': tree.mounts.covering('/run').filesystem,
                          'run_descriptor_confirmed': run in tree.mounts.observed,
                          'readiness': 'blocked', 'privileged_binding': False}))
        return 1 if args.expect_unknown else 0
    except (OSError, Uncertain) as error:
        print(json.dumps({'status': 'pass' if args.expect_unknown else 'unknown',
                          'reason': str(error) if isinstance(error, Uncertain) else 'metadata_unavailable',
                          'readiness': 'blocked', 'privileged_binding': False}))
        return 0 if args.expect_unknown else 2
    finally:
        if tree is not None:
            tree.close()
        os.close(root)


if __name__ == '__main__':
    raise SystemExit(main())
