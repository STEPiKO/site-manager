"""Local-files account mutations с точным row delta; без NSS module loading."""
from preflight_observers import database, local_policy
from provisioning_executor import Kind

ACCOUNT_PATHS = ('/etc/passwd', '/etc/group', '/etc/shadow', '/etc/gshadow')


def rows(raw):
    text = raw.decode('utf-8')
    if not text.endswith('\n') or '\x00' in text or '\r' in text:
        raise ValueError('account_format')
    result = {}
    for line in text.splitlines(keepends=True):
        name = line.split(':', 1)[0]
        if not name or ':' not in line or name in result:
            raise ValueError('account_ambiguity')
        result[name] = line
    return result


def without(raw, name):
    return ''.join(line for key, line in rows(raw).items() if key != name).encode()


class Accounts:
    def __init__(self, tree_factory, process):
        self.tree_factory = tree_factory
        self.process = process

    def snapshot(self, budget):
        tree = self.tree_factory(budget)
        try:
            local_policy(tree.read('/etc/nsswitch.conf'), budget)
            result = {path: tree.read(path) for path in ACCOUNT_PATHS}
            database(result['/etc/passwd'], 'passwd', budget)
            database(result['/etc/group'], 'group', budget)
            for path, raw in result.items():
                width = {'/etc/passwd': 7, '/etc/group': 4, '/etc/shadow': 9, '/etc/gshadow': 4}[path]
                if any(len(row.rstrip('\n').split(':')) != width for row in rows(raw).values()):
                    raise ValueError('account_format')
            tree.validate()
            return result
        finally:
            tree.close()

    def identity(self, kind, name, budget):
        tree = self.tree_factory(budget)
        try:
            local_policy(tree.read('/etc/nsswitch.conf'), budget)
            source = 'passwd' if kind == 'u' else 'group'
            values = database(tree.read('/etc/' + source), source, budget)
            tree.validate()
            if name not in values:
                raise ValueError('identity_unavailable')
            return values[name][0]
        finally:
            tree.close()

    def create(self, resource, site, budget):
        before = self.snapshot(budget)
        name = site.identity
        affected = ('/etc/passwd', '/etc/shadow') if resource.kind == Kind.USER else ('/etc/group', '/etc/gshadow')
        if any(name in rows(before[path]) for path in affected):
            raise ValueError('identity_conflict')
        self.process.run('user_create' if resource.kind == Kind.USER else 'group_create', site, budget)
        after = self.snapshot(budget)
        changed = {}
        for path in ACCOUNT_PATHS:
            if path in affected:
                record = rows(after[path]).get(name)
                if record is None or without(after[path], name) != before[path]:
                    raise ValueError('account_delta_unverified')
                changed[path] = record
            elif before[path] != after[path]:
                raise ValueError('account_external_drift')
        if resource.kind == Kind.USER:
            entry = changed['/etc/passwd'].rstrip('\n').split(':')
            if (len(entry) != 7 or int(entry[2]) <= 0 or int(entry[3]) != self.identity('g', name, budget)
                    or entry[5:] != [site.infrastructure()['runtime'], '/usr/sbin/nologin']
                    or changed['/etc/shadow'].split(':')[1] not in ('!', '!!', '*')):
                raise ValueError('created_identity_unverified')
        else:
            entry = changed['/etc/group'].rstrip('\n').split(':')
            if len(entry) != 4 or int(entry[2]) <= 0 or entry[3]:
                raise ValueError('created_group_unverified')
        return {'rows': changed}

    def verify(self, record, site, budget):
        current = self.snapshot(budget)
        for path, row in record['rows'].items():
            if rows(current[path]).get(site.identity) != row:
                raise ValueError('owned_identity_changed')
        return current

    def remove(self, resource, record, site, budget):
        before = self.verify(record, site, budget)
        if resource.kind == Kind.USER:
            for path in ('/etc/group', '/etc/gshadow'):
                for name, row in rows(before[path]).items():
                    membership = row.rstrip('\n').split(':')[3:]
                    if path == '/etc/gshadow':
                        membership += row.rstrip('\n').split(':')[2:3]
                    if any(site.identity in field.split(',') for field in membership):
                        raise ValueError('identity_still_referenced')
        if resource.kind == Kind.GROUP:
            gid = int(record['rows']['/etc/group'].split(':')[2])
            if any(int(row.split(':')[3]) == gid for row in rows(before['/etc/passwd']).values()):
                raise ValueError('group_still_referenced')
        self.process.run('user_remove' if resource.kind == Kind.USER else 'group_remove', site, budget)
        after = self.snapshot(budget)
        for path in ACCOUNT_PATHS:
            expected = without(before[path], site.identity) if path in record['rows'] else before[path]
            if after[path] != expected:
                raise ValueError('account_removal_unverified')
