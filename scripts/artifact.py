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
            def reject(reason):
                raise ValueError(f'Archive member {ascii(item.name)}: {reason}')
            if path.is_absolute():
                reject('absolute path')
            if '..' in path.parts:
                reject('path traversal')
            if not path.parts or path.parts[0] not in ROOTS:
                reject('root is not allowed')
            if any(x == '.git' or x.startswith('.env') for x in path.parts):
                reject('Git metadata or environment secret')
            if not (item.isfile() or item.isdir()):
                reject('links and special files are forbidden')
            if str(path) in seen:
                reject('duplicate path')
            if item.size < 0:
                reject('negative size')
            if path.parts[0] in {'composer.json', 'composer.lock'}:
                if len(path.parts) != 1 or not item.isfile():
                    reject('root must be a regular file')
            elif len(path.parts) == 1 and not item.isdir():
                reject('root must be a directory')
            seen.add(str(path))
            size += item.size
            members.append(item)
            if len(members) > 50000 or size > LIMIT:
                reject('expanded size or member count limit exceeded')
        # Проверяем весь граф путей до создания первого файла.
        types = {pathlib.PurePosixPath(item.name): item.isdir() for item in members}
        for item in members:
            path = pathlib.PurePosixPath(item.name)
            if any(parent in types and not types[parent] for parent in path.parents):
                raise ValueError(f'Archive member {ascii(item.name)}: parent is a regular file')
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
