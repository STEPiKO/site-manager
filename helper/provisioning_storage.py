"""Bounded durable storage: только уже доверенный descriptor root-owned каталога."""
import hashlib
import json
import os
import re
import stat
import uuid
from dataclasses import asdict

from preflight_protocol import Parameters, fields, load
from preflight_observers import stamp
from provisioning_executor import Journal, Receipt, resources

LIMIT = 1048576
NAME = re.compile(r'[a-f0-9]{32}\.(?:journal|backup|state)\.json')


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def encode(value):
    raw = json.dumps(value, sort_keys=True, separators=(',', ':'), allow_nan=False).encode()
    if len(raw) > LIMIT:
        raise ValueError('storage_limit')
    return raw


def checked_file(fd, uid, mode=0o600):
    info = os.fstat(fd)
    if not stat.S_ISREG(info.st_mode) or info.st_uid != uid or info.st_nlink != 1 or stat.S_IMODE(info.st_mode) != mode:
        raise ValueError('unsafe_storage_file')
    # Journal/backup не должны иметь named ACL даже с ограничивающим mask.
    if os.listxattr(fd):
        raise ValueError('unexpected_storage_xattr')
    return info


def write_all(fd, raw, budget):
    view = memoryview(raw)
    while view:
        budget.tick()
        count = os.write(fd, view[:65536])
        if count <= 0:
            raise OSError('short_write')
        view = view[count:]


class DurableStore:
    def __init__(self, directory_fd, *, uid=0):
        self.fd = os.dup(directory_fd)
        self.uid = uid
        try:
            self.check_directory()
        except BaseException:
            os.close(self.fd)
            raise

    def close(self):
        os.close(self.fd)

    def check_directory(self):
        info = os.fstat(self.fd)
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != self.uid or stat.S_IMODE(info.st_mode) != 0o700:
            raise ValueError('unsafe_storage_directory')
        if os.listxattr(self.fd):
            raise ValueError('unexpected_storage_acl')

    def names(self, budget):
        self.check_directory()
        result = []
        with os.scandir(self.fd) as entries:
            for entry in entries:
                budget.tick(entries=1)
                if len(result) >= 256 or not NAME.fullmatch(entry.name):
                    # В том числе temp после crash: не удаляется автоматически.
                    raise ValueError('storage_reconciliation_required')
                result.append(entry.name)
        return sorted(result)

    def read(self, name, budget):
        budget.tick()
        if not NAME.fullmatch(name):
            raise ValueError('invalid_storage_name')
        self.check_directory()
        fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC, dir_fd=self.fd)
        try:
            before = checked_file(fd, self.uid)
            chunks = []
            size = 0
            while True:
                budget.tick()
                chunk = os.read(fd, min(65536, LIMIT + 1 - size))
                size += len(chunk)
                budget.tick(size=len(chunk))
                if size > LIMIT:
                    raise ValueError('storage_limit')
                if not chunk:
                    break
                chunks.append(chunk)
            if stamp(before) != stamp(os.fstat(fd)) or stamp(before) != stamp(os.stat(name, dir_fd=self.fd, follow_symlinks=False)):
                raise ValueError('storage_race')
            return b''.join(chunks)
        finally:
            os.close(fd)

    def put(self, name, value, budget, *, expected=None):
        """expected=None — exclusive create. Hash CAS только под общим operation lock."""
        if not NAME.fullmatch(name):
            raise ValueError('invalid_storage_name')
        raw = encode(value)
        budget.tick(size=len(raw))
        self.check_directory()
        if expected is not None and digest(self.read(name, budget)) != expected:
            raise ValueError('storage_drift')
        temporary = '.pending-' + uuid.uuid4().hex
        fd = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW | os.O_CLOEXEC, 0o600, dir_fd=self.fd)
        published = False
        try:
            os.fchmod(fd, 0o600)
            write_all(fd, raw, budget)
            os.fsync(fd)
            checked_file(fd, self.uid)
            if expected is None:
                # link+unlink даёт exclusive publication без rename overwrite.
                os.link(temporary, name, src_dir_fd=self.fd, dst_dir_fd=self.fd, follow_symlinks=False)
                published = True
                os.unlink(temporary, dir_fd=self.fd)
            else:
                if digest(self.read(name, budget)) != expected:
                    raise ValueError('storage_drift')
                os.replace(temporary, name, src_dir_fd=self.fd, dst_dir_fd=self.fd)
                published = True
            os.fsync(self.fd)
            checked_file(fd, self.uid)
            return digest(raw)
        finally:
            os.close(fd)
            if not published:
                # Только собственный temp; существующий target никогда не удаляется.
                os.unlink(temporary, dir_fd=self.fd)
                os.fsync(self.fd)


def journal_value(journal):
    return {'version': 1, **asdict(journal)}


def journal_from(raw):
    value = load(raw, LIMIT)
    fields(value, ('version', 'operation_id', 'site', 'baseline', 'plan_digest', 'status', 'pending',
                   'receipts', 'reload_attempted', 'metadata_pending', 'baseline_pending', 'baseline_after'))
    if type(value['version']) is not int or value.pop('version') != 1:
        raise ValueError('journal_version')
    for key in ('operation_id', 'baseline'):
        if type(value[key]) is not str or not re.fullmatch('[a-f0-9]{32}', value[key]):
            raise ValueError('journal_identifier')
    if value['baseline'] != value['operation_id']:
        raise ValueError('journal_backup_mismatch')
    fields(value['site'], ('domain_ascii', 'driver', 'php_version', 'document_root'))
    value['site'] = Parameters(**value['site'])
    if value['status'] not in ('active', 'committed', 'completed', 'rolled_back'):
        raise ValueError('journal_status')
    for key in ('reload_attempted', 'metadata_pending', 'baseline_pending'):
        if type(value[key]) is not bool:
            raise ValueError('journal_type')
    for key in ('plan_digest', 'baseline_after'):
        if (key == 'plan_digest' or value[key] is not None) and (type(value[key]) is not str or not re.fullmatch('[a-f0-9]{64}', value[key])):
            raise ValueError('journal_digest')
    count = len(resources(value['site']))
    pending = value['pending']
    if pending is not None and (type(pending) is not int or not 0 <= pending < count):
        raise ValueError('journal_pending')
    if type(value['receipts']) is not list or len(value['receipts']) > count:
        raise ValueError('journal_receipts')
    receipts = []
    for index, receipt in enumerate(value['receipts']):
        fields(receipt, ('index', 'identity'))
        if type(receipt['index']) is not int or receipt['index'] != index or type(receipt['identity']) is not str or not re.fullmatch('[a-f0-9]{64}', receipt['identity']):
            raise ValueError('journal_receipt')
        receipts.append(Receipt(**receipt))
    value['receipts'] = receipts
    if pending is not None and pending != len(receipts):
        raise ValueError('journal_order')
    if value['status'] in ('committed', 'completed') and (len(receipts) != count or pending is not None or value['metadata_pending'] or value['baseline_pending'] or value['baseline_after'] is None):
        raise ValueError('journal_incomplete_commit')
    if value['status'] == 'rolled_back' and (receipts or pending is not None or value['metadata_pending'] or value['baseline_pending']):
        raise ValueError('journal_incomplete_rollback')
    return Journal(**value)
