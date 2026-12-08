"""Non-root fixture bridge для проверки нового evidence в PHP codec."""
import json
import os
import pathlib
import sys
import tempfile
sys.path.insert(0, str(pathlib.Path(__file__).parents[2]/'helper'))
from preflight_protocol import decode_request
from preflight_observers import DescriptorTree, Budget, observe
from mount_environment import controlled_mounts
from configuration_environment import configuration_files

parameters, _ = decode_request(sys.stdin.buffer.read(8193))
with tempfile.TemporaryDirectory() as tmp:
    root = pathlib.Path(tmp)
    (root/'var/www').mkdir(parents=True)
    # Явные права собственного fixture, независимо от ambient umask.
    (root/'var').chmod(0o755)
    (root/'var/www').chmod(0o755)
    configuration_files(root)
    fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY)
    try:
        budget = Budget()
        tree = DescriptorTree(fd, budget, trusted_uid=os.getuid(), mounts=controlled_mounts(budget))
        try:
            sys.stdout.buffer.write(observe(parameters, 'a'*32, tree))
        finally:
            tree.close()
    finally:
        os.close(fd)
