#!/usr/bin/python3
"""Проверка структуры и целостности, не удостоверение авторства сборки."""
import hashlib
import json
import pathlib
import shutil
import sys
import tarfile

LIMIT = 512 * 1024 * 1024
ROOTS = {'bin', 'src', 'vendor', 'resources', 'config', 'composer.json', 'composer.lock'}


def digest(path):
    value = hashlib.sha256()
    with path.open('rb') as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b''):
            value.update(chunk)
    return value.hexdigest()


def manifest(root):
    return {str(p.relative_to(root)): digest(p) for p in sorted(root.rglob('*')) if p.is_file() and p != root / 'MANIFEST.json'}


def unpack(archive, destination):
    if archive.stat().st_size > LIMIT:
        raise ValueError('Archive too large')
    with tarfile.open(archive, mode='r:') as tar:
        seen, members, size = set(), [], 0
        for item in tar:
            path = pathlib.PurePosixPath(item.name)
            if (not path.parts or path.parts[0] not in ROOTS or path.is_absolute()
                    or '..' in path.parts or any(x.startswith('.') for x in path.parts)
                    or any(x in {'tests', 'test', '__pycache__'} for x in path.parts)
                    or str(path) in seen or not (item.isfile() or item.isdir())):
                raise ValueError('Unsafe archive')
            seen.add(str(path))
            size += item.size
            members.append(item)
            if len(members) > 50000 or size > LIMIT:
                raise ValueError('Expanded archive too large')
        destination.mkdir(mode=0o755)
        for item in members:
            target = destination / item.name
            if item.isdir():
                target.mkdir(parents=True, exist_ok=True)
            else:
                target.parent.mkdir(parents=True, exist_ok=True)
                with tar.extractfile(item) as source, target.open('xb') as output:
                    shutil.copyfileobj(source, output)
                target.chmod(0o644)


def required(root):
    for name in ['bin/server', 'bin/site', 'src/Application/CliFactory.php', 'vendor/autoload.php', 'composer.json', 'composer.lock']:
        path = root / name
        if path.is_symlink() or not path.is_file():
            raise ValueError('Missing required file: ' + name)


if __name__ == '__main__':
    mode, location = sys.argv[1:3]
    root = pathlib.Path(location)
    if mode == 'unpack':
        unpack(root, pathlib.Path(sys.argv[3]))
    elif mode == 'required':
        required(root)
    elif mode == 'record':
        (root / 'MANIFEST.json').write_text(json.dumps(manifest(root), sort_keys=True))
    elif mode == 'verify':
        if json.loads((root / 'MANIFEST.json').read_text()) != manifest(root):
            raise SystemExit('Manifest mismatch')
    else:
        raise SystemExit('Unknown operation')
