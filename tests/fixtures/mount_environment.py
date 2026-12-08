"""Контролируемая kernel metadata fixture. Не является разрешением OverlayFS в policy."""
from preflight_mounts import MountPolicy


def controlled_mounts(budget):
    return MountPolicy(budget,
                       mountinfo=lambda: b'10 1 8:1 / / rw,relatime - ext4 /dev/test rw\n',
                       descriptor_id=lambda fd: 10, device=lambda fd: (8, 1))
