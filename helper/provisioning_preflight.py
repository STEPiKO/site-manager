"""Authoritative orchestration существующих observers под общим operation lock."""
from preflight_observers import Observation, State, filesystem, nss, reason, Uncertain
from preflight_configuration import configuration
from preflight_profile import admission, read_profile
from provisioning_executor import Admission
from provisioning_icu import binding


def collect(tree, site, authority):
    trusted = False
    try:
        authority.require()
        canonical = binding(authority)
        if canonical(site.domain_ascii) != site.domain_ascii:
            raise Uncertain('domain_not_canonical')
        tree.canonical_domain = canonical
        trusted = True
    except (ValueError, OSError, Uncertain, PermissionError):
        canonical = None
    checks = filesystem(tree, site) + nss(tree, site) + configuration(tree, site) + admission(tree, site)
    indexed = {check.id: check for check in checks}
    # Доказательство отсутствующего descendant, не blanket parent_missing exception.
    source = indexed.get('fs.source')
    public = indexed.get('fs.document_root')
    if (source is not None and source.state == State.CLEAR and source.reason_code == 'trusted_parent_absent'
            and public is not None and public.state == State.UNKNOWN and public.reason_code == 'parent_missing'):
        indexed['fs.document_root'] = Observation('fs.document_root', State.CLEAR, 'dependent_on_exclusive_source_create', source.evidence)
    if trusted:
        profile = read_profile(tree)
        if profile['php_masters'] != authority.document['php_masters']:
            trusted = False
        else:
            # Меняем только конкретные pending-gate checks после их независимого доказательства.
            for key, pending in (('admission.idn_trust', 'amd64_icu_trust_approval_pending'),
                                 ('admission.configtest_reload', 'security_approval_pending'),
                                 ('admission.execution_gate', 'stage_4_3_5_required'),
                                 ('configuration_coverage', 'runtime_and_binary_trust_pending')):
                if key in indexed and indexed[key].state == State.UNKNOWN and indexed[key].reason_code == pending:
                    indexed[key] = Observation(key, State.CLEAR, 'reviewed_authority_verified')
    indexed['idna'] = Observation('idna', State.CLEAR if trusted else State.UNKNOWN,
                                  'canonical_idna_verified' if trusted else 'icu_trust_approval_pending')
    indexed['authoritative_preflight'] = Observation('authoritative_preflight', State.CLEAR if trusted else State.UNKNOWN,
                                                    'locked_observations_verified' if trusted else 'security_approvals_pending')
    try:
        tree.validate()
    except (OSError, Uncertain):
        trusted = False
        indexed = {key: Observation(key, State.UNKNOWN, 'snapshot_changed') for key in indexed}
    return Admission(tuple(indexed.values()), authoritative=trusted, icu_approved=trusted,
                     configtest_approved=trusted, execution_approved=trusted)
