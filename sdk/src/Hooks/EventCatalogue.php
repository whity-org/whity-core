<?php

declare(strict_types=1);

namespace Whity\Sdk\Hooks;

/**
 * Every event core publishes, with what a listener can do with it (SDK 1.164,
 * docs/wiki/Plugin-SDK-Streamline-Proposal.md §2.3).
 *
 * ```php
 * $info = \Whity\Sdk\Hooks\EventCatalogue::get(Events::TENANT_HANDLE_CHANGED);
 * $info->kind;      // 'observe'
 * $info->payload;   // ['id', 'old_handle', 'new_handle', 'by_profile_id']
 * $info->async;     // the `.async` twin, or null (none here)
 * $info->since;     // '1.160'
 * ```
 *
 * The kinds:
 *  - `observe`: the host ignores what the listener returns.
 *  - `filter`: the host reads the returned payload; return it, changed or not.
 *  - `veto`: throw {@see HookVetoException} to refuse (the API answers 409).
 *    A filter that may also veto has `vetoable` true.
 *  - `queued`: an `.async` twin, persisted and delivered by the relay after
 *    the change commits.
 *
 * `payload` lists the keys the event documents; empty means none are written
 * down yet, so read the dispatching code before relying on one. `since` is
 * exact from 1.164 on; for older events it was reconstructed from
 * sdk/CHANGELOG.md and the comments in {@see Events}, and may be later than
 * the event really is.
 *
 * docs/wiki/HOOK_SYSTEM.md's event tables are generated from this class by
 * `php scripts/hook-catalogue.php`, and `tests/Sdk/EventCatalogueTest.php`
 * fails when an event in {@see Events} has no entry here, or the page is stale.
 * A new event gets its constant, an entry here and a regenerated page in the
 * same change.
 */
final class EventCatalogue
{
    public const OBSERVE = 'observe';
    public const FILTER = 'filter';
    public const VETO = 'veto';
    public const QUEUED = 'queued';

    /** @var list<string> */
    public const KINDS = [self::OBSERVE, self::FILTER, self::VETO, self::QUEUED];

    /**
     * name => entry. `vetoable`, `payload`, `async` and `notes` are left out
     * when false, empty or null.
     *
     * @var array<string, array{group: string, kind: string, vetoable?: bool, payload?: list<string>, async?: string, since: string, notes?: string}>
     */
    private const EVENTS = [
        'user.creating' => ['group' => 'Users', 'kind' => 'veto', 'since' => '1.70'],
        'user.created' => ['group' => 'Users', 'kind' => 'observe', 'async' => 'user.created.async', 'since' => '1.0'],
        'user.created.async' => ['group' => 'Users', 'kind' => 'queued', 'since' => '1.0'],
        'user.updated' => ['group' => 'Users', 'kind' => 'observe', 'since' => '1.0'],
        'user.deleted' => ['group' => 'Users', 'kind' => 'observe', 'since' => '1.29'],
        'user.membership.added' => ['group' => 'Users', 'kind' => 'observe', 'payload' => ['profile_id', 'tenant_id', 'membership_id', 'role_id', 'role_name', 'ou_id'], 'since' => '1.89', 'notes' => 'Fired after the change, the return value ignored (SDK 1.89). Payload: `profile_id`, `tenant_id`, `membership_id`, `role_id`, `role_name`, `ou_id`. `added` may also carry `status`, `kind`, `via` or `is_primary`; `removed` also carries `status` and `granted_at`.'],
        'user.membership.removed' => ['group' => 'Users', 'kind' => 'observe', 'since' => '1.0'],
        'registration.completed' => ['group' => 'Registration', 'kind' => 'observe', 'payload' => ['email', 'name', 'tenant_name', 'approval_required', 'verification_required'], 'since' => '1.89', 'notes' => 'Fired after the change, the return value ignored. These carry the person\'s address, so treat the payload as personal data. Payload: `email`, `name`, `tenant_name`, `approval_required`, `verification_required`.'],
        'registration.approved' => ['group' => 'Registration', 'kind' => 'observe', 'payload' => ['email', 'name'], 'since' => '1.89', 'notes' => 'Payload: `email`, `name`.'],
        'registration.rejected' => ['group' => 'Registration', 'kind' => 'observe', 'payload' => ['email', 'name'], 'since' => '1.89', 'notes' => 'Payload: `email`, `name`.'],
        'auth.federated.signed_in' => ['group' => 'Federated sign-in', 'kind' => 'observe', 'payload' => ['profile_id', 'email', 'provider_key', 'issuer', 'subject', 'global_trust', 'provider_tenant_id', 'provisioned_tenant_id'], 'since' => '1.89', 'notes' => 'Somebody signed in through a federated provider. Fired after the sign-in, the return value ignored. Payload: `profile_id`, `email`, `provider_key`, `issuer`, `subject`, `global_trust`, `provider_tenant_id`, `provisioned_tenant_id`. Never a token.'],
        'rbac.resource_grant.created' => ['group' => 'Resource grants', 'kind' => 'observe', 'payload' => ['id', 'tenant_id', 'resource_type', 'resource_id', 'role_id', 'profile_id'], 'since' => '1.89', 'notes' => 'After the grant. Payload: `id`, `tenant_id`, `resource_type`, `resource_id`, `role_id`, `profile_id`.'],
        'rbac.resource_grant.revoked' => ['group' => 'Resource grants', 'kind' => 'observe', 'payload' => ['id', 'tenant_id'], 'since' => '1.89', 'notes' => 'After the revoke. Payload: `id`, `tenant_id`.'],
        'rbac.resource_grant.revoked_all' => ['group' => 'Resource grants', 'kind' => 'observe', 'payload' => ['tenant_id', 'resource_type', 'resource_id', 'revoked'], 'since' => '1.89', 'notes' => 'After every grant at one resource is revoked. Payload: `tenant_id`, `resource_type`, `resource_id`, `revoked`.'],
        'rbac.resource_grant.verify_resource' => ['group' => 'Resource grants', 'kind' => 'filter', 'payload' => ['tenant_id', 'resource_type', 'resource_id', 'exists'], 'since' => '1.89', 'notes' => 'A FILTER: the host asks whether a plugin-owned resource exists before granting on it. Payload: `tenant_id`, `resource_type`, `resource_id`, `exists`. Return it with `exists` true for a resource you own. An observe-only listener cannot answer.'],
        'time_window.close_report' => ['group' => 'Time windows', 'kind' => 'filter', 'payload' => ['tenant_id', 'window_id', 'window_type_id', 'starts_on', 'ends_on', 'unfinished'], 'since' => '1.39', 'notes' => 'A FILTER: the host collects what is unfinished before a period closes. Payload: `tenant_id`, `window_id`, `window_type_id`, `starts_on`, `ends_on`, `unfinished`. Append `[\'label\' => string, \'count\' => int, \'source\' => string]` to `unfinished`. An observe-only …'],
        'datatype.lifecycle.changing' => ['group' => 'Data type lifecycle', 'kind' => 'veto', 'since' => '1.89', 'notes' => 'Before a declared data type\'s record changes state. A listener may veto.'],
        'datatype.lifecycle.changed' => ['group' => 'Data type lifecycle', 'kind' => 'observe', 'since' => '1.89', 'notes' => 'After the change, the return value ignored.'],
        'tenant.creating' => ['group' => 'Tenants', 'kind' => 'filter', 'since' => '1.0'],
        'tenant.created' => ['group' => 'Tenants', 'kind' => 'observe', 'async' => 'tenant.created.async', 'since' => '1.0'],
        'tenant.created.async' => ['group' => 'Tenants', 'kind' => 'queued', 'since' => '1.0'],
        'tenant.updating' => ['group' => 'Tenants', 'kind' => 'observe', 'since' => '1.0'],
        'tenant.updated' => ['group' => 'Tenants', 'kind' => 'observe', 'since' => '1.0'],
        'tenant.deleting' => ['group' => 'Tenants', 'kind' => 'veto', 'since' => '1.0'],
        'tenant.deleted' => ['group' => 'Tenants', 'kind' => 'veto', 'async' => 'tenant.deleted.async', 'since' => '1.0'],
        'tenant.deleted.async' => ['group' => 'Tenants', 'kind' => 'queued', 'since' => '1.0'],
        'tenant.handle_changed' => ['group' => 'Tenants', 'kind' => 'observe', 'payload' => ['id', 'old_handle', 'new_handle', 'by_profile_id'], 'since' => '1.160', 'notes' => 'A workspace\'s @handle changed (design section 36, HD.4); the old one still leads to the workspace for 90 days. Payload: `id`, `old_handle` (null when it had none), `new_handle`, `by_profile_id`.'],
        'role.creating' => ['group' => 'Roles', 'kind' => 'filter', 'since' => '1.0'],
        'role.created' => ['group' => 'Roles', 'kind' => 'observe', 'async' => 'role.created.async', 'since' => '1.0'],
        'role.created.async' => ['group' => 'Roles', 'kind' => 'queued', 'since' => '1.0'],
        'role.updating' => ['group' => 'Roles', 'kind' => 'observe', 'since' => '1.0'],
        'role.updated' => ['group' => 'Roles', 'kind' => 'observe', 'since' => '1.0'],
        'role.deleting' => ['group' => 'Roles', 'kind' => 'veto', 'since' => '1.0'],
        'role.deleted' => ['group' => 'Roles', 'kind' => 'veto', 'async' => 'role.deleted.async', 'since' => '1.0'],
        'role.deleted.async' => ['group' => 'Roles', 'kind' => 'queued', 'since' => '1.0'],
        'ou.creating' => ['group' => 'Organizational units', 'kind' => 'filter', 'since' => '1.0'],
        'ou.created' => ['group' => 'Organizational units', 'kind' => 'observe', 'async' => 'ou.created.async', 'since' => '1.0'],
        'ou.created.async' => ['group' => 'Organizational units', 'kind' => 'queued', 'since' => '1.0'],
        'ou.updating' => ['group' => 'Organizational units', 'kind' => 'observe', 'since' => '1.0'],
        'ou.updated' => ['group' => 'Organizational units', 'kind' => 'observe', 'async' => 'ou.updated.async', 'since' => '1.0'],
        'ou.updated.async' => ['group' => 'Organizational units', 'kind' => 'queued', 'since' => '1.0'],
        'ou.deleting' => ['group' => 'Organizational units', 'kind' => 'veto', 'since' => '1.0'],
        'ou.deleted' => ['group' => 'Organizational units', 'kind' => 'veto', 'async' => 'ou.deleted.async', 'since' => '1.0'],
        'ou.deleted.async' => ['group' => 'Organizational units', 'kind' => 'queued', 'since' => '1.0'],
        'ou.role_assigned' => ['group' => 'Organizational units', 'kind' => 'observe', 'since' => '1.0'],
        'ou.role_removed' => ['group' => 'Organizational units', 'kind' => 'observe', 'since' => '1.0'],
        'membership.customer_joined' => ['group' => 'Memberships', 'kind' => 'observe', 'payload' => ['tenant_id', 'profile_id', 'membership_id', 'role_id', 'role_name', 'via', 'approved_by'], 'since' => '1.73', 'notes' => 'Somebody joined a workspace as a CUSTOMER through the workspace\'s own sign-up: at once when sign-up is Open, or when an admin approves them when it is Approval required. Fired after the membership is committed, and the return value is ignored, so a listener …'],
        'membership.customer_inviting' => ['group' => 'Memberships', 'kind' => 'filter', 'vetoable' => true, 'since' => '1.105', 'notes' => 'A customer is about to invite a colleague into the workspace (SDK 1.105, #1872). Customers may invite only when an admin turned it on in Settings > Sign-up, only into their own role, and only as customers. Runs before anything is written. Payload: …'],
        'workspace.owner_added' => ['group' => 'Workspace owners', 'kind' => 'observe', 'payload' => ['tenant_id', 'profile_id', 'added_by', 'offer_id'], 'since' => '1.112', 'notes' => 'Someone became an owner of a workspace: they accepted an offer to take it over or to co-own it, or (1.233) the only owner\'s Whity ID was deleted and they were the longest-serving admin. Payload: `tenant_id`, `profile_id`, `added_by` (the owner who offered; null when promoted), `offer_id` (null when promoted).'],
        'workspace.owner_removed' => ['group' => 'Workspace owners', 'kind' => 'observe', 'payload' => ['tenant_id', 'profile_id', 'removed_by', 'via'], 'since' => '1.112', 'notes' => 'Someone stopped being an owner of a workspace. Payload: `tenant_id`, `profile_id`, `removed_by` (who caused it: the new owner on a hand-over, another owner, or themselves; null when their Whity ID was deleted), `via` (`transfer`, `removed`, `left`, or `account_deleted` since 1.233).'],
        'workspace.ownership_transferred' => ['group' => 'Workspace owners', 'kind' => 'observe', 'payload' => ['tenant_id', 'from_profile_id', 'to_profile_id', 'offer_id', 'from_left'], 'since' => '1.112', 'notes' => 'A workspace was handed over: fired after {@see self::WORKSPACE_OWNER_ADDED} and {@see self::WORKSPACE_OWNER_REMOVED} for the same change. Payload: `tenant_id`, `from_profile_id`, `to_profile_id`, `offer_id`, `from_left` (true when the old owner chose to leave …'],
        'workspace.deletion_scheduled' => ['group' => 'Workspace owners', 'kind' => 'observe', 'payload' => ['tenant_id', 'requested_by', 'purge_at'], 'since' => '1.245', 'notes' => 'An owner asked to delete a workspace. It is closed from now on, and its data is deleted at `purge_at` unless an owner keeps it. Delete nothing yet: that is for `tenant.deleting` and `tenant.deleted`. Payload: `tenant_id`, `requested_by`, `purge_at` (UTC).'],
        'workspace.deletion_cancelled' => ['group' => 'Workspace owners', 'kind' => 'observe', 'payload' => ['tenant_id', 'kept_by'], 'since' => '1.245', 'notes' => 'An owner kept a workspace that was closing: it is open again with everything in it. Payload: `tenant_id`, `kept_by`.'],
        'identity.account_closed' => ['group' => 'Whity ID accounts', 'kind' => 'observe', 'payload' => ['profile_id', 'tenant_ids'], 'since' => '1.233', 'notes' => 'A person closed their Whity ID: signed out here, deleted in 30 days unless reopened. Global (no workspace). Payload: `profile_id`, `tenant_ids` (their workspaces).'],
        'identity.account_deleted' => ['group' => 'Whity ID accounts', 'kind' => 'observe', 'payload' => ['profile_id', 'tenant_ids'], 'since' => '1.233', 'notes' => 'A person\'s Whity ID was deleted: the profile is now "Deleted person" with no email or phone, memberships stay. Stop what would still reach or charge them as a person. Global (no workspace). Payload: `profile_id`, `tenant_ids`.'],
        'document.issuing' => ['group' => 'Documents', 'kind' => 'filter', 'vetoable' => true, 'since' => '1.66', 'notes' => 'Before a document is issued: a listener may veto with HookVetoException, and nothing is written. Payload: tenant_id, source_id, version, record, origin_key, actor — ids only, never field values. SDK 1.66: it also fires for a preflight, with `check_only: …'],
        'document.issued' => ['group' => 'Documents', 'kind' => 'observe', 'async' => 'document.issued.async', 'since' => '1.94', 'notes' => 'A document was issued (its record exists, with its QR code when the tenant has them on). Payload as above, plus id.'],
        'document.issued.async' => ['group' => 'Documents', 'kind' => 'queued', 'since' => '1.94'],
        'document.rendered' => ['group' => 'Documents', 'kind' => 'observe', 'async' => 'document.rendered.async', 'since' => '1.49', 'notes' => 'A PDF was stored for a document, on issue or on a correction. Payload: id, tenant_id, artifact_id, source_id, version.'],
        'document.rendered.async' => ['group' => 'Documents', 'kind' => 'queued', 'since' => '1.49'],
        'document.numbered' => ['group' => 'Documents', 'kind' => 'observe', 'payload' => ['id', 'number', 'route_id', 'actor_profile_id'], 'async' => 'document.numbered.async', 'since' => '1.65', 'notes' => 'SDK 1.65: a number handed out at final approval, once per document. A document numbered at issue carries its number on `document.issued` instead. Payload: `id`, `number`, `route_id`, `actor_profile_id`.'],
        'document.numbered.async' => ['group' => 'Documents', 'kind' => 'queued', 'since' => '1.49'],
        'document.revised' => ['group' => 'Documents', 'kind' => 'observe', 'payload' => ['id', 'supersedes_id', 'reason', 'actor', 'number', 'revision'], 'async' => 'document.revised.async', 'since' => '1.68', 'notes' => 'SDK 1.68: a revision replaced a document. Payload: `id`, `supersedes_id`, `reason`, `actor`, `number`, `revision`. It also fires `document.issued` for the new document.'],
        'document.revised.async' => ['group' => 'Documents', 'kind' => 'queued', 'since' => '1.49'],
        'document.routed' => ['group' => 'Routes and forms', 'kind' => 'observe', 'async' => 'document.routed.async', 'since' => '1.94', 'notes' => 'A route was started on a document or a form submission. Payload also has `action`, `recipients`.'],
        'document.routed.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'document.route_acted' => ['group' => 'Routes and forms', 'kind' => 'observe', 'async' => 'document.route_acted.async', 'since' => '1.94', 'notes' => 'Somebody acted on a route. Payload also has `action`, `verdict`, `decided`, `step_id`, `recipients`.'],
        'document.route_acted.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'route.sent_back' => ['group' => 'Routes and forms', 'kind' => 'observe', 'async' => 'route.sent_back.async', 'since' => '1.94', 'notes' => 'A route was sent back to its author for changes. Payload also has `step_id`, `resume_from`.'],
        'route.sent_back.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'route.resubmitted' => ['group' => 'Routes and forms', 'kind' => 'observe', 'async' => 'route.resubmitted.async', 'since' => '1.94', 'notes' => 'The author sent the changes back in, and the route went on. Payload also has `step_id`.'],
        'route.resubmitted.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'route.completed' => ['group' => 'Routes and forms', 'kind' => 'observe', 'async' => 'route.completed.async', 'since' => '1.94', 'notes' => 'Nothing is left open on a route. Payload also has `outcome`: `approved`, `rejected` or null.'],
        'route.completed.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'route.signed' => ['group' => 'Routes and forms', 'kind' => 'observe', 'async' => 'route.signed.async', 'since' => '1.94', 'notes' => 'Somebody signed on a signing step. Payload also has `step_id`.'],
        'route.signed.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'route.stamped' => ['group' => 'Routes and forms', 'kind' => 'observe', 'async' => 'route.stamped.async', 'since' => '1.153', 'notes' => 'A holder applied a company stamp on a stamp step (#1729). Payload also has `step_id` and `stamp_id`.'],
        'route.stamped.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.153', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'document.finalised' => ['group' => 'Routes and forms', 'kind' => 'observe', 'payload' => ['id', 'document_id', 'route_id', 'subject_type', 'subject_id', 'artifact_id', 'tenant_id'], 'async' => 'document.finalised.async', 'since' => '1.94', 'notes' => 'A route\'s finalise step made its final document. Payload: `id` (the document), `document_id`, `route_id`, `subject_type`, `subject_id`, `artifact_id`, `tenant_id`.'],
        'document.finalised.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'form.submitted' => ['group' => 'Routes and forms', 'kind' => 'observe', 'payload' => ['id', 'form_id', 'tenant_id', 'actor_profile_id', 'route_id'], 'async' => 'form.submitted.async', 'since' => '1.94', 'notes' => 'Somebody sent a form. Payload: `id` (the submission), `form_id`, `tenant_id`, `actor_profile_id` (null when it was anonymous), `route_id` (null when it has none).'],
        'form.submitted.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'submission.reviewed' => ['group' => 'Routes and forms', 'kind' => 'observe', 'payload' => ['id', 'form_id', 'tenant_id', 'actor_profile_id', 'route_id', 'step_id', 'decided'], 'async' => 'submission.reviewed.async', 'since' => '1.94', 'notes' => 'The office recorded its answers on a submission, at a step of its route, after the act committed. Payload: `id`, `form_id`, `tenant_id`, `actor_profile_id`, `route_id`, `step_id`, `decided` (the step\'s outcome, or null while it is still open). Never the answers.'],
        'submission.reviewed.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'submission.withdrawn' => ['group' => 'Routes and forms', 'kind' => 'observe', 'payload' => ['id', 'form_id', 'tenant_id', 'actor_profile_id'], 'async' => 'submission.withdrawn.async', 'since' => '1.94', 'notes' => 'The person who sent a submission withdrew it. Payload: `id`, `form_id`, `tenant_id`, `actor_profile_id`.'],
        'submission.withdrawn.async' => ['group' => 'Routes and forms', 'kind' => 'queued', 'since' => '1.94', 'notes' => 'Fired after the change is saved. Payloads carry ids, never content: read what you need through the API, as the person or plugin you act for. Every route payload has `route_id`, `subject_type`, `subject_id`, `document_id` (null for a form submission with no …'],
        'calendar.event.created' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'async' => 'calendar.event.created.async', 'since' => '1.98', 'notes' => 'Fired after the write commits; the return value is ignored, so a listener cannot refuse or change anything. Each has an `.async` twin on the event spine. Ids only: `id`, `tenant_id`, `profile_id` (the member of staff whose calendar it is), and for bookings …'],
        'calendar.event.created.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.98'],
        'calendar.event.updated' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'async' => 'calendar.event.updated.async', 'since' => '1.98'],
        'calendar.event.updated.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.98'],
        'calendar.event.deleted' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'async' => 'calendar.event.deleted.async', 'since' => '1.98'],
        'calendar.event.deleted.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.98'],
        'booking.created' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'async' => 'booking.created.async', 'since' => '1.98', 'notes' => 'A booking was made: `status` is `confirmed`, or `pending_payment` while a payment step runs.'],
        'booking.created.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.98'],
        'booking.confirmed' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'async' => 'booking.confirmed.async', 'since' => '1.98', 'notes' => 'A booking became confirmed: at once, or when its payment came in.'],
        'booking.confirmed.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.98'],
        'booking.rescheduled' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'async' => 'booking.rescheduled.async', 'since' => '1.98'],
        'booking.rescheduled.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.98'],
        'booking.cancelled' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'async' => 'booking.cancelled.async', 'since' => '1.98'],
        'booking.cancelled.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.98'],
        'calendar.attendance.marked' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'payload' => ['tenant_id', 'id', 'profile_id', 'service_id', 'attendance', 'previous', 'auto', 'acting_profile_id'], 'async' => 'calendar.attendance.marked.async', 'since' => '1.175', 'notes' => 'A booking was marked as came or didn\'t come, or the mark was cleared, by a person or by Whity at the end of the day (WHIT-1427). `attendance` is `attended`, `no_show` or null; `auto` is true and `acting_profile_id` null when Whity marked it.'],
        'calendar.attendance.marked.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.175'],
        'booking.expired' => ['group' => 'Calendar and bookings', 'kind' => 'observe', 'async' => 'booking.expired.async', 'since' => '1.98', 'notes' => 'A payment hold lapsed and the time is free again.'],
        'booking.expired.async' => ['group' => 'Calendar and bookings', 'kind' => 'queued', 'since' => '1.98'],
        'agent.created' => ['group' => 'Agents', 'kind' => 'observe', 'payload' => ['tenant_id', 'agent_id', 'actor_profile_id'], 'since' => '1.75', 'notes' => 'A workspace\'s agent changed. Fired after the change is saved, and the return value is ignored: a listener can\'t refuse or undo it. Payload: `tenant_id`, `agent_id`, `actor_profile_id` (the person who made the change). Ids only: read the agent with {@see …'],
        'agent.updated' => ['group' => 'Agents', 'kind' => 'observe', 'since' => '1.75'],
        'agent.archived' => ['group' => 'Agents', 'kind' => 'observe', 'since' => '1.75'],
        'agent.restored' => ['group' => 'Agents', 'kind' => 'observe', 'since' => '1.75'],
        'agent.paused' => ['group' => 'Agents', 'kind' => 'observe', 'since' => '1.75', 'notes' => 'Paused: refused on every call, and its waiting proposals can\'t run, until resumed.'],
        'agent.resumed' => ['group' => 'Agents', 'kind' => 'observe', 'since' => '1.75'],
        'agent.proposal.created' => ['group' => 'Agent proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'proposal_id', 'agent_assignment_id', 'on_behalf_of_profile_id', 'tool'], 'since' => '1.78', 'notes' => 'Notifications only: each fires after the change is saved, the return value is ignored, and a listener can\'t refuse or change anything. Only the person who granted the agent decides a proposal, never a plugin. Ids and the tool\'s name only, never the call\'s …'],
        'agent.proposal.decided' => ['group' => 'Agent proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'proposal_id', 'decision', 'decided_by_profile_id', 'on_behalf_of_profile_id', 'tool', 'failed'], 'since' => '1.78', 'notes' => 'A proposal stopped waiting. Payload: `tenant_id`, `proposal_id`, `decision` (`approved`, `declined` or `expired`), `decided_by_profile_id` (null when it expired), `on_behalf_of_profile_id`, `tool`, `failed` (it was approved and a check refused it when it ran, …'],
        'agent.action.undone' => ['group' => 'Agent proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'action_id', 'proposal_id', 'on_behalf_of_profile_id', 'tool'], 'since' => '1.78', 'notes' => 'A person undid what an agent did for them. Payload: `tenant_id`, `action_id`, `proposal_id` (null when it ran without asking), `on_behalf_of_profile_id`, `tool`.'],
        'mcp.connection.created' => ['group' => 'AI connections', 'kind' => 'observe', 'payload' => ['tenant_id', 'connection_id', 'profile_id', 'kind'], 'since' => '1.79', 'notes' => 'An app or agent connected over MCP. Fired after the change, the return value ignored. Payload: `tenant_id`, `connection_id` (as {@see \\Whity\\Sdk\\Mcp\\McpConnections} lists it), `profile_id` (whose connection), `kind` (`user` or `ai-agent`), …'],
        'mcp.connection.grant_changed' => ['group' => 'AI connections', 'kind' => 'observe', 'since' => '1.79'],
        'mcp.connection.revoked' => ['group' => 'AI connections', 'kind' => 'observe', 'since' => '1.79', 'notes' => 'Also `by`: `owner`, `admin`, or `agent_removed` (the person stopped using the agent).'],
        'mcp.app.connected' => ['group' => 'AI connections', 'kind' => 'observe', 'payload' => ['tenant_id', 'app_id', 'profile_id', 'name', 'kind'], 'since' => '1.228', 'notes' => 'An AI app used a token in the workspace for the first time, or again after its access was removed. `app_id` is the row {@see \\Whity\\Sdk\\Mcp\\McpConnections::apps()} lists; `name` what the app calls itself.'],
        'mcp.app.revoked' => ['group' => 'AI connections', 'kind' => 'observe', 'payload' => ['tenant_id', 'app_id', 'profile_id', 'name', 'kind', 'actor_profile_id', 'by'], 'since' => '1.228', 'notes' => 'A person removed an AI app\'s access. `by`: `owner` or `admin`.'],
        'plugin.settings.changed' => ['group' => 'AI connections', 'kind' => 'observe', 'payload' => ['tenant_id', 'plugin', 'key', 'actor_profile_id'], 'since' => '1.88', 'notes' => 'A plugin setting changed (SDK 1.88). Fired after the change, the return value ignored. Payload: `tenant_id` (null when the deployment\'s own value changed, which every workspace without its own follows), `plugin` (slug), `key` (bare), `actor_profile_id` (null …'],
        'navigation.register' => ['group' => 'Platform', 'kind' => 'filter', 'since' => '1.0'],
        'permission.registered' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'datatype.registered' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.89', 'notes' => 'Boot-time announcements (SDK 1.89). Each names the `source` that registered and what it registered; the return value is ignored.'],
        'ou_type.registered' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'routing_rule.registered' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'window_type.registered' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'rbac.resource_types.registered' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'health.probes.registered' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'settings.declared' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'tenant.tables.registered' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'worker.boot' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'worker.request.start' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'worker.request.end' => ['group' => 'Platform', 'kind' => 'observe', 'since' => '1.0'],
        'stock.moving' => ['group' => 'Inventory', 'kind' => 'veto', 'payload' => ['tenant_id', 'batch_key', 'source_type', 'source_id', 'reason_code', 'acting_profile_id', 'occurred_at', 'lines'], 'since' => '1.127', 'notes' => 'Before stock moves post, inside their transaction (SDK 1.127). Payload: `tenant_id`, `batch_key`, `source_type`, `source_id`, `reason_code`, `acting_profile_id`, `occurred_at`, `lines` (`variant_id`, `from_location_id`, `to_location_id`, `quantity` in base-unit steps). Throw `HookVetoException` to refuse the whole post.'],
        'stock.moved' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'batch_key', 'source_type', 'source_id', 'acting_profile_id', 'move_ids', 'moves'], 'async' => 'stock.moved.async', 'since' => '1.127', 'notes' => 'Inside the transaction, after the moves and levels are written. Payload: `tenant_id`, `batch_key`, `source_type`, `source_id`, `acting_profile_id`, `move_ids`, `moves`. One event per post.'],
        'stock.moved.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.127'],
        'inventory.item.created' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'item_id', 'variant_ids', 'acting_profile_id'], 'async' => 'inventory.item.created.async', 'since' => '1.127', 'notes' => 'Payload: `tenant_id`, `item_id`, `variant_ids`, `acting_profile_id`.'],
        'inventory.item.created.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.127'],
        'inventory.item.updated' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'item_id', 'changed', 'acting_profile_id'], 'async' => 'inventory.item.updated.async', 'since' => '1.127', 'notes' => 'Payload: `tenant_id`, `item_id`, `changed` (field names), `acting_profile_id`.'],
        'inventory.item.updated.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.127'],
        'inventory.item.archived' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'item_id', 'acting_profile_id'], 'async' => 'inventory.item.archived.async', 'since' => '1.127', 'notes' => 'Payload: `tenant_id`, `item_id`, `acting_profile_id`.'],
        'inventory.item.archived.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.127'],
        'inventory.operation.done' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'operation_id', 'kind', 'number', 'batch_key', 'acting_profile_id'], 'async' => 'inventory.operation.done.async', 'since' => '1.128', 'notes' => 'An adjustment, count or transfer is done: its stock has moved, or for a transfer arrived (SDK 1.128). Payload: `tenant_id`, `operation_id`, `kind`, `number`, `batch_key`, `acting_profile_id`.'],
        'inventory.operation.done.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.128'],
        'inventory.count.differences' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'operation_id', 'number', 'location_id', 'waiting_approval', 'lines'], 'async' => 'inventory.count.differences.async', 'since' => '1.128', 'notes' => 'A finished count found differences, before they post or wait for approval. Payload: `tenant_id`, `operation_id`, `number`, `location_id`, `waiting_approval`, `lines` (`variant_id`, `expected`, `counted`, `difference`, `value_minor`, `currency`).'],
        'inventory.count.differences.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.128'],
        'stock.level.below_reorder' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'rule_id', 'variant_id', 'location_id', 'available', 'min_quantity', 'order_up_to', 'suggested_quantity', 'supplier_contact_id'], 'async' => 'stock.level.below_reorder.async', 'since' => '1.128', 'notes' => 'Available stock at a place went under its reorder level; once, until it comes back. Payload: `tenant_id`, `rule_id`, `variant_id`, `location_id`, `available`, `min_quantity`, `order_up_to`, `suggested_quantity`, `supplier_contact_id`.'],
        'stock.level.below_reorder.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.128'],
        'stock.level.restored' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'rule_id', 'variant_id', 'location_id', 'available', 'min_quantity'], 'async' => 'stock.level.restored.async', 'since' => '1.128', 'notes' => 'Back at or above the reorder level. Payload: `tenant_id`, `rule_id`, `variant_id`, `location_id`, `available`, `min_quantity`.'],
        'stock.level.restored.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.128'],
        'stock.lot.expiring' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'lot_id', 'variant_id', 'item_id', 'code', 'expires_on', 'on_hand'], 'async' => 'stock.lot.expiring.async', 'since' => '1.137', 'notes' => 'A batch with stock expires within the workspace\'s warning window (7 days unless changed); once per batch, from the daily job. Payload: `tenant_id`, `lot_id`, `variant_id`, `item_id`, `code`, `expires_on`, `on_hand`.'],
        'stock.lot.expiring.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.137'],
        'stock.lot.expired' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'stock.lot.expired.async', 'since' => '1.137', 'notes' => 'A batch with stock passed its expiry date; once, the day after. Payload as `stock.lot.expiring`.'],
        'stock.lot.expired.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.137'],
        'inventory.order.submitting' => ['group' => 'Inventory', 'kind' => 'veto', 'payload' => ['tenant_id', 'order_id', 'kind', 'number', 'contact_id', 'location_id', 'currency', 'total_minor', 'acting_profile_id', 'lines'], 'since' => '1.129', 'notes' => 'Before an order goes to its route or is approved (SDK 1.129). Payload: `tenant_id`, `order_id`, `kind`, `number`, `contact_id`, `location_id`, `currency`, `total_minor`, `acting_profile_id`, `lines` (`variant_id`, `quantity`, `price_minor`, `line_total_minor`). Throw `HookVetoException` to refuse it (409 with your reason).'],
        'inventory.order.created' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'inventory.order.created.async', 'since' => '1.129', 'notes' => 'An order was drafted. Every `inventory.order.*` notification carries `tenant_id`, `order_id`, `kind`, `number`, `contact_id`, `status`, `acting_profile_id`.'],
        'inventory.order.created.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.129'],
        'inventory.order.approved' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'inventory.order.approved.async', 'since' => '1.129', 'notes' => 'Approved by its route, or on sending when the workspace has none.'],
        'inventory.order.approved.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.129'],
        'inventory.order.rejected' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'inventory.order.rejected.async', 'since' => '1.129', 'notes' => 'Turned down on its route; back in draft.'],
        'inventory.order.rejected.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.129'],
        'inventory.order.partly_done' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'inventory.order.partly_done.async', 'since' => '1.129', 'notes' => 'Part of it was received. Also `operation_id` (the receipt).'],
        'inventory.order.partly_done.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.129'],
        'inventory.order.done' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'inventory.order.done.async', 'since' => '1.129', 'notes' => 'Every line received or closed. Also `operation_id` when a receipt finished it.'],
        'inventory.order.done.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.129'],
        'inventory.order.cancelled' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'inventory.order.cancelled.async', 'since' => '1.129', 'notes' => 'Cancelled before anything arrived.'],
        'inventory.order.cancelled.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.129'],
        'sales.quote.sending' => ['group' => 'Inventory', 'kind' => 'veto', 'payload' => ['tenant_id', 'quote_id', 'number', 'revision', 'contact_id', 'currency', 'total_minor', 'valid_until', 'acting_profile_id', 'lines'], 'since' => '1.132', 'notes' => 'Before a quote goes to the customer, its first send or a revision (SDK 1.132). Payload: `tenant_id`, `quote_id`, `number`, `revision`, `contact_id`, `currency`, `total_minor`, `valid_until`, `acting_profile_id`, `lines` (`variant_id` or null, `description`, `quantity`, `price_minor`, `line_total_minor`). Throw `HookVetoException` to refuse it (409 with your reason).'],
        'sales.quote.created' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.quote.created.async', 'since' => '1.132', 'notes' => 'A quote or a revision was drafted. Every `sales.quote.*` notification carries `tenant_id`, `quote_id`, `number` (null until sent), `revision`, `contact_id`, `status`, `total_minor`, `currency`, `acting_profile_id` (null when the customer answered online).'],
        'sales.quote.created.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.132'],
        'sales.quote.sent' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.quote.sent.async', 'since' => '1.132', 'notes' => 'Sent to the customer, with its number.'],
        'sales.quote.sent.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.132'],
        'sales.quote.accepted' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.quote.accepted.async', 'since' => '1.132', 'notes' => 'The customer accepted, online or as a person recorded. Also `decided_by_name`, `online`.'],
        'sales.quote.accepted.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.132'],
        'sales.quote.declined' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.quote.declined.async', 'since' => '1.132', 'notes' => 'The customer declined. Also `decided_by_name`, `online`, `reason`.'],
        'sales.quote.declined.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.132'],
        'sales.quote.expired' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.quote.expired.async', 'since' => '1.132', 'notes' => 'Past its valid-until date without an answer.'],
        'sales.quote.expired.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.132'],
        'sales.quote.converted' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.quote.converted.async', 'since' => '1.132', 'notes' => 'Turned into a target. Also `target` (`sales_order`, `invoice`) and `target_id`.'],
        'sales.quote.converted.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.132'],
        'sales.quote.cancelled' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.quote.cancelled.async', 'since' => '1.132', 'notes' => 'Withdrawn before the customer answered.'],
        'sales.quote.cancelled.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.132'],
        'sales.order.created' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.order.created.async', 'payload' => ['tenant_id', 'order_id', 'number', 'contact_id', 'deal_id', 'quote_id', 'status', 'total_minor', 'currency', 'acting_profile_id'], 'since' => '1.218', 'notes' => 'A sales order was taken, from an accepted quote or directly; its goods are reserved (WHIT-1584).'],
        'sales.order.created.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.218'],
        'sales.order.delivered' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.order.delivered.async', 'payload' => ['tenant_id', 'order_id', 'number', 'contact_id', 'deal_id', 'quote_id', 'status', 'total_minor', 'currency', 'acting_profile_id', 'delivery_id', 'delivery_number'], 'since' => '1.218', 'notes' => 'Some or all of it went out with a delivery note; `status` says which.'],
        'sales.order.delivered.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.218'],
        'sales.order.invoiced' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.order.invoiced.async', 'payload' => ['tenant_id', 'order_id', 'number', 'contact_id', 'deal_id', 'quote_id', 'status', 'total_minor', 'currency', 'acting_profile_id', 'invoice_id'], 'since' => '1.218', 'notes' => 'A draft invoice was made from it, for some or all of it.'],
        'sales.order.invoiced.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.218'],
        'sales.order.cancelled' => ['group' => 'Inventory', 'kind' => 'observe', 'async' => 'sales.order.cancelled.async', 'payload' => ['tenant_id', 'order_id', 'number', 'contact_id', 'deal_id', 'quote_id', 'status', 'total_minor', 'currency', 'acting_profile_id'], 'since' => '1.218', 'notes' => 'Cancelled before anything went out or was invoiced; what it held is released.'],
        'sales.order.cancelled.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.218'],
        'crm.deal.stage_changing' => ['group' => 'Sales pipeline', 'kind' => 'veto', 'payload' => ['tenant_id', 'deal_id', 'number', 'pipeline_id', 'from_stage_id', 'to_pipeline_id', 'to_stage_id', 'value_minor', 'currency', 'acting_profile_id'], 'since' => '1.179', 'notes' => 'Before an open deal moves to another stage (SDK 1.179). Throw `HookVetoException` to refuse it ("Proposal sent needs a sent quote"); the caller gets 409 with your reason.'],
        'crm.deal.closing' => ['group' => 'Sales pipeline', 'kind' => 'veto', 'payload' => ['tenant_id', 'deal_id', 'number', 'pipeline_id', 'from_stage_id', 'to_status', 'lost_reason_id', 'value_minor', 'currency', 'acting_profile_id'], 'since' => '1.179', 'notes' => 'Before a deal is marked won or lost (`to_status`). Throw `HookVetoException` to refuse it (409 with your reason).'],
        'crm.deal.created' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'payload' => ['tenant_id', 'deal_id', 'number', 'title', 'pipeline_id', 'stage_id', 'status', 'value_minor', 'currency', 'owner_profile_id', 'contact_id', 'company_id', 'acting_profile_id'], 'async' => 'crm.deal.created.async', 'since' => '1.179', 'notes' => 'A deal was added. Every `crm.deal.*` notification carries this payload.'],
        'crm.deal.created.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.179'],
        'crm.deal.updated' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'async' => 'crm.deal.updated.async', 'since' => '1.179', 'notes' => 'Its title, value, close date, chance or people changed. Also `changed` (the field names).'],
        'crm.deal.updated.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.179'],
        'crm.deal.stage_changed' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'async' => 'crm.deal.stage_changed.async', 'since' => '1.179', 'notes' => 'Moved to another stage or pipeline. Also `from_pipeline_id`, `from_stage_id`.'],
        'crm.deal.stage_changed.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.179'],
        'crm.deal.won' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'async' => 'crm.deal.won.async', 'since' => '1.179', 'notes' => 'Marked won.'],
        'crm.deal.won.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.179'],
        'crm.deal.lost' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'async' => 'crm.deal.lost.async', 'since' => '1.179', 'notes' => 'Marked lost. Also `lost_reason_id`, `lost_note`.'],
        'crm.deal.lost.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.179'],
        'crm.deal.reopened' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'async' => 'crm.deal.reopened.async', 'since' => '1.179', 'notes' => 'A won or lost deal was opened again. Also `from_status`.'],
        'crm.deal.reopened.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.179'],
        'crm.deal.owner_changed' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'async' => 'crm.deal.owner_changed.async', 'since' => '1.179', 'notes' => 'Handed to another person. Also `from_owner_profile_id`.'],
        'crm.deal.owner_changed.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.179'],
        'contacts.contact.created' => ['group' => 'Contacts', 'kind' => 'observe', 'payload' => ['tenant_id', 'contact_id', 'acting_profile_id'], 'async' => 'contacts.contact.created.async', 'since' => '1.192', 'notes' => 'A contact was added by a person, an import, a plugin or a converted lead (SDK 1.192).'],
        'contacts.contact.created.async' => ['group' => 'Contacts', 'kind' => 'queued', 'since' => '1.192'],
        'contacts.contact.updated' => ['group' => 'Contacts', 'kind' => 'observe', 'payload' => ['tenant_id', 'contact_id', 'acting_profile_id'], 'async' => 'contacts.contact.updated.async', 'since' => '1.192', 'notes' => 'A contact was changed, archived or brought back.'],
        'contacts.contact.updated.async' => ['group' => 'Contacts', 'kind' => 'queued', 'since' => '1.192'],
        'learn.item.published' => ['group' => 'Learning', 'kind' => 'observe', 'payload' => ['tenant_id', 'course_id', 'item_id', 'version_id', 'acting_profile_id'], 'async' => 'learn.item.published.async', 'since' => '1.280', 'notes' => 'A question\'s approved version was published to learners (SDK 1.280).'],
        'learn.item.published.async' => ['group' => 'Learning', 'kind' => 'queued', 'since' => '1.280'],
        'learn.session.submitted' => ['group' => 'Learning', 'kind' => 'observe', 'payload' => ['tenant_id', 'course_id', 'session_id', 'mode', 'questions'], 'async' => 'learn.session.submitted.async', 'since' => '1.280', 'notes' => 'A learner submitted a test; never who, and never how well.'],
        'learn.session.submitted.async' => ['group' => 'Learning', 'kind' => 'queued', 'since' => '1.280'],
        'learn.enrolment.created' => ['group' => 'Learning', 'kind' => 'observe', 'payload' => ['tenant_id', 'course_id', 'contact_id', 'group', 'acting_profile_id'], 'async' => 'learn.enrolment.created.async', 'since' => '1.280', 'notes' => 'A contact was enrolled in a course.'],
        'learn.enrolment.created.async' => ['group' => 'Learning', 'kind' => 'queued', 'since' => '1.280'],
        'crm.activity.logged' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'payload' => ['tenant_id', 'activity_id', 'kind', 'deal_id', 'contact_id', 'planned', 'due_at', 'assignee_profile_id', 'acting_profile_id'], 'async' => 'crm.activity.logged.async', 'since' => '1.180', 'notes' => 'An activity was logged or planned on a deal or a contact, or a planned one marked done (SDK 1.180).'],
        'crm.activity.logged.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.180'],
        'crm.lead.converting' => ['group' => 'Sales pipeline', 'kind' => 'veto', 'payload' => ['tenant_id', 'lead_id', 'source', 'owner_profile_id', 'acting_profile_id'], 'since' => '1.181', 'notes' => 'Before a lead is converted; refuse with HookVetoException and the caller gets 409 with your reason (SDK 1.181).'],
        'crm.lead.created' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'payload' => ['tenant_id', 'lead_id', 'source', 'status', 'owner_profile_id', 'contact_id', 'deal_id', 'acting_profile_id'], 'async' => 'crm.lead.created.async', 'since' => '1.181', 'notes' => 'A lead was captured by a person, a form, a plugin or an accepted proposal (SDK 1.181).'],
        'crm.lead.created.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.181'],
        'crm.lead.converted' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'payload' => ['tenant_id', 'lead_id', 'source', 'status', 'owner_profile_id', 'contact_id', 'company_id', 'deal_id', 'acting_profile_id'], 'async' => 'crm.lead.converted.async', 'since' => '1.181', 'notes' => 'A lead became a contact, a company and (unless asked not to) a deal (SDK 1.181).'],
        'crm.lead.converted.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.181'],
        'crm.lead.disqualified' => ['group' => 'Sales pipeline', 'kind' => 'observe', 'payload' => ['tenant_id', 'lead_id', 'source', 'status', 'owner_profile_id', 'contact_id', 'deal_id', 'reason', 'acting_profile_id'], 'async' => 'crm.lead.disqualified.async', 'since' => '1.181', 'notes' => 'A lead was marked not a fit, with a short reason (SDK 1.181).'],
        'crm.lead.disqualified.async' => ['group' => 'Sales pipeline', 'kind' => 'queued', 'since' => '1.181'],
        'catalogue.listing.transitioning' => ['group' => 'Catalogue', 'kind' => 'veto', 'payload' => ['tenant_id', 'id', 'subject', 'from', 'to', 'reason', 'by', 'acting_profile_id', 'agent_id', 'item_id', 'platform_id'], 'since' => '1.196', 'notes' => 'Before something sold changes state (`to`: `live`, `sold_out`, `hidden`, or a plugin\'s). Throw `HookVetoException` to refuse it (409 with your reason).'],
        'catalogue.listing.transitioned' => ['group' => 'Catalogue', 'kind' => 'observe', 'payload' => ['change_id', 'tenant_id', 'id', 'subject', 'from', 'to', 'reason', 'by', 'acting_profile_id', 'agent_id', 'item_id', 'platform_id'], 'async' => 'catalogue.listing.transitioned.async', 'since' => '1.196', 'notes' => 'Its state changed.'],
        'catalogue.listing.transitioned.async' => ['group' => 'Catalogue', 'kind' => 'queued', 'since' => '1.196'],
        'catalogue.listing.published' => ['group' => 'Catalogue', 'kind' => 'observe', 'payload' => ['tenant_id', 'id', 'item_id', 'platform_id', 'acting_profile_id', 'agent_id'], 'async' => 'catalogue.listing.published.async', 'since' => '1.196', 'notes' => 'Something went on sale that wasn\'t on the menu; coming back from sold out isn\'t this.'],
        'catalogue.listing.published.async' => ['group' => 'Catalogue', 'kind' => 'queued', 'since' => '1.196'],
        'loyalty.earned' => ['group' => 'Loyalty', 'kind' => 'observe', 'payload' => ['tenant_id', 'account_id', 'program_id', 'contact_id', 'entry_id', 'points', 'balance', 'lifetime', 'external_ref', 'acting_profile_id'], 'async' => 'loyalty.earned.async', 'since' => '1.212', 'notes' => 'Stamps or points were added, by anyone or any plugin; never told for a repeated `external_ref`. `balance` and `lifetime` are after it; `acting_profile_id` is null for a plugin or job.'],
        'loyalty.earned.async' => ['group' => 'Loyalty', 'kind' => 'queued', 'since' => '1.212'],
        'loyalty.redeemed' => ['group' => 'Loyalty', 'kind' => 'observe', 'payload' => ['tenant_id', 'account_id', 'program_id', 'contact_id', 'entry_id', 'points', 'balance', 'lifetime', 'external_ref', 'acting_profile_id', 'reward_id'], 'async' => 'loyalty.redeemed.async', 'since' => '1.212', 'notes' => 'A reward was handed over; `points` is what it cost, below 0.'],
        'loyalty.redeemed.async' => ['group' => 'Loyalty', 'kind' => 'queued', 'since' => '1.212'],
        'loyalty.reversed' => ['group' => 'Loyalty', 'kind' => 'observe', 'payload' => ['tenant_id', 'account_id', 'program_id', 'contact_id', 'entry_id', 'points', 'balance', 'lifetime', 'external_ref', 'acting_profile_id', 'reverses_entry_id', 'reversed_kind', 'reversed_external_ref'], 'async' => 'loyalty.reversed.async', 'since' => '1.212', 'notes' => 'An entry was undone by a new one.'],
        'loyalty.reversed.async' => ['group' => 'Loyalty', 'kind' => 'queued', 'since' => '1.212'],
        'loyalty.tier.changed' => ['group' => 'Loyalty', 'kind' => 'observe', 'payload' => ['tenant_id', 'account_id', 'program_id', 'contact_id', 'entry_id', 'lifetime', 'tier', 'previous_tier', 'acting_profile_id'], 'async' => 'loyalty.tier.changed.async', 'since' => '1.212', 'notes' => 'What a customer collected over time moved them to another tier, up or down; `tier` and `previous_tier` are `{from, names}` or null.'],
        'loyalty.tier.changed.async' => ['group' => 'Loyalty', 'kind' => 'queued', 'since' => '1.212'],
        'platform.vendor.approving' => ['group' => 'Platforms', 'kind' => 'veto', 'payload' => ['tenant_id', 'platform_id', 'vendor_id', 'acting_profile_id', 'way', 'answers', 'form_submission_id'], 'since' => '1.198', 'notes' => 'Before a vendor is approved, joins an open platform or accepts an invitation; refuse with HookVetoException and your reason is shown (SDK 1.198). Every platform event runs in the workspace that owns the platform.'],
        'platform.vendor.applied' => ['group' => 'Platforms', 'kind' => 'observe', 'payload' => ['tenant_id', 'platform_id', 'vendor_id', 'acting_profile_id'], 'async' => 'platform.vendor.applied.async', 'since' => '1.198', 'notes' => 'A workspace applied to the platform (SDK 1.198).'],
        'platform.vendor.applied.async' => ['group' => 'Platforms', 'kind' => 'queued', 'since' => '1.198'],
        'platform.vendor.approved' => ['group' => 'Platforms', 'kind' => 'observe', 'payload' => ['tenant_id', 'platform_id', 'vendor_id', 'acting_profile_id', 'way'], 'async' => 'platform.vendor.approved.async', 'since' => '1.198', 'notes' => 'A vendor may sell: approved, let in, an invitation accepted, or a suspension ended.'],
        'platform.vendor.approved.async' => ['group' => 'Platforms', 'kind' => 'queued', 'since' => '1.198'],
        'platform.vendor.refused' => ['group' => 'Platforms', 'kind' => 'observe', 'payload' => ['tenant_id', 'platform_id', 'vendor_id', 'acting_profile_id', 'reason'], 'async' => 'platform.vendor.refused.async', 'since' => '1.198', 'notes' => 'An application was refused.'],
        'platform.vendor.refused.async' => ['group' => 'Platforms', 'kind' => 'queued', 'since' => '1.198'],
        'platform.vendor.suspended' => ['group' => 'Platforms', 'kind' => 'observe', 'payload' => ['tenant_id', 'platform_id', 'vendor_id', 'acting_profile_id', 'reason'], 'async' => 'platform.vendor.suspended.async', 'since' => '1.198', 'notes' => 'A vendor can not sell for now.'],
        'platform.vendor.suspended.async' => ['group' => 'Platforms', 'kind' => 'queued', 'since' => '1.198'],
        'platform.vendor.left' => ['group' => 'Platforms', 'kind' => 'observe', 'payload' => ['tenant_id', 'platform_id', 'vendor_id', 'acting_profile_id', 'was', 'removed', 'reason'], 'async' => 'platform.vendor.left.async', 'since' => '1.198', 'notes' => 'A vendor left, or the owner ended its membership.'],
        'platform.vendor.left.async' => ['group' => 'Platforms', 'kind' => 'queued', 'since' => '1.198'],
        'platform.rule.changed' => ['group' => 'Platforms', 'kind' => 'observe', 'payload' => ['tenant_id', 'platform_id', 'key', 'value', 'from', 'acting_profile_id'], 'async' => 'platform.rule.changed.async', 'since' => '1.198', 'notes' => 'A platform rule was set, from a moment on.'],
        'platform.rule.changed.async' => ['group' => 'Platforms', 'kind' => 'queued', 'since' => '1.198'],
        'customer.joined_platform' => ['group' => 'Platforms', 'kind' => 'observe', 'payload' => ['tenant_id', 'platform_id', 'profile_id'], 'async' => 'customer.joined_platform.async', 'since' => '1.220', 'notes' => "A person became a platform's customer, in the owner's workspace."],
        'customer.joined_platform.async' => ['group' => 'Platforms', 'kind' => 'queued', 'since' => '1.220'],
        'customer.consent.changed' => ['group' => 'Platforms', 'kind' => 'observe', 'payload' => ['tenant_id', 'profile_id', 'scope', 'platform_id', 'purpose', 'granted', 'text_version'], 'async' => 'customer.consent.changed.async', 'since' => '1.220', 'notes' => 'A customer gave or took back a consent, in the workspace it was given to.'],
        'customer.consent.changed.async' => ['group' => 'Platforms', 'kind' => 'queued', 'since' => '1.220'],
        'referral.qualified' => ['group' => 'Loyalty', 'kind' => 'observe', 'payload' => ['tenant_id', 'attribution_id', 'referrer_contact_id', 'friend_contact_id', 'source', 'status', 'awaiting_approval', 'subject_type', 'subject_id', 'amount_minor', 'currency'], 'async' => 'referral.qualified.async', 'since' => '1.211', 'notes' => 'A friend a customer invited bought for the first time; core gives the perks or waits for a person.'],
        'referral.qualified.async' => ['group' => 'Loyalty', 'kind' => 'queued', 'since' => '1.211'],
        'time.entry.logged' => ['group' => 'Time log', 'kind' => 'observe', 'payload' => ['tenant_id', 'entry_id', 'profile_id', 'work_date', 'minutes', 'time_code_id', 'billable', 'source', 'acting_profile_id'], 'async' => 'time.entry.logged.async', 'since' => '1.185', 'notes' => 'Someone logged time against a code, or stopped a timer (SDK 1.185).'],
        'time.entry.logged.async' => ['group' => 'Time log', 'kind' => 'queued', 'since' => '1.185'],
        'proposals.option.published' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'catalog_id', 'option_id', 'key', 'version_id', 'version', 'default_minutes', 'acting_profile_id'], 'async' => 'proposals.option.published.async', 'since' => '1.186', 'notes' => 'An option was published as a new version, which never changes again (SDK 1.186).'],
        'proposals.option.published.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.186'],
        'proposals.price.checked' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'entry_id', 'provider', 'price_minor', 'renewal_price_minor', 'currency', 'checked_on', 'acting_profile_id'], 'async' => 'proposals.price.checked.async', 'since' => '1.186', 'notes' => 'A price-book entry was added or its price, renewal price, source or checked day changed (SDK 1.186).'],
        'proposals.price.checked.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.186'],
        'proposals.proposal.sending' => ['group' => 'Proposals', 'kind' => 'veto', 'payload' => ['tenant_id', 'proposal_id', 'title', 'contact_id', 'deal_id', 'currency', 'total_minor', 'valid_until', 'acting_profile_id', 'items'], 'since' => '1.187', 'notes' => 'Before a proposal goes to the customer, or on its approval route (SDK 1.187). `items` are `key`, `minutes` and `price_minor`. Throw `HookVetoException` to refuse it (409 with your reason).'],
        'proposals.proposal.sent' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'proposal_id', 'number', 'title', 'contact_id', 'deal_id', 'currency', 'total_minor', 'valid_until', 'quote_ids', 'acting_profile_id'], 'async' => 'proposals.proposal.sent.async', 'since' => '1.187', 'notes' => 'A proposal went out to the customer, as one quote per phase (SDK 1.187).'],
        'proposals.proposal.sent.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.187'],
        'proposals.phase.accepted' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'proposal_id', 'number', 'phase_id', 'phase', 'quote_id', 'contact_id', 'deal_id', 'total_minor', 'currency', 'decided_by_name', 'acting_profile_id'], 'async' => 'proposals.phase.accepted.async', 'since' => '1.187', 'notes' => 'A phase of a proposal was accepted, online or recorded by a person (SDK 1.187).'],
        'proposals.phase.accepted.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.187'],
        'proposals.phase.declined' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'proposal_id', 'number', 'phase_id', 'phase', 'quote_id', 'contact_id', 'deal_id', 'total_minor', 'currency', 'decided_by_name', 'acting_profile_id', 'reason'], 'async' => 'proposals.phase.declined.async', 'since' => '1.187', 'notes' => 'A phase of a proposal was declined (SDK 1.187).'],
        'proposals.phase.declined.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.187'],
        'proposals.phase.delivered' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'proposal_id', 'number', 'phase_id', 'phase', 'quote_id', 'contact_id', 'deal_id', 'invoice_id', 'acting_profile_id'], 'async' => 'proposals.phase.delivered.async', 'since' => '1.189', 'notes' => 'A person marked an accepted phase of a proposal as delivered (SDK 1.189).'],
        'proposals.phase.delivered.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.189'],
        'proposals.setup.answered' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'setup_id', 'proposal_id', 'template_id', 'contact_id', 'deal_id', 'created_by_profile_id'], 'async' => 'proposals.setup.answered.async', 'since' => '1.190', 'notes' => 'A customer answered a template\'s questions from their link, and the answers made a draft (SDK 1.190).'],
        'proposals.setup.answered.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.190'],
        'proposals.rate.approved' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'catalog_id', 'rate_id', 'rate_minor', 'currency', 'acting_profile_id'], 'async' => 'proposals.rate.approved.async', 'since' => '1.187', 'notes' => 'A person approved a new hourly rate for a proposal catalog (SDK 1.187).'],
        'proposals.rate.approved.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.187'],
        'proposals.rate.proposed' => ['group' => 'Proposals', 'kind' => 'observe', 'payload' => ['tenant_id', 'catalog_id', 'rate_id', 'rate_minor', 'currency', 'current_rate_minor', 'period_from', 'period_to'], 'async' => 'proposals.rate.proposed.async', 'since' => '1.188', 'notes' => 'The monthly look found the hourly rate moved more than 5%, and a new one waits for a person (SDK 1.188).'],
        'proposals.rate.proposed.async' => ['group' => 'Proposals', 'kind' => 'queued', 'since' => '1.188'],
        'payment.authorised' => ['group' => 'Payments', 'kind' => 'observe', 'payload' => ['id', 'tenant_id', 'reference', 'gateway', 'subject_type', 'subject_id', 'currency', 'amount_minor'], 'async' => 'payment.authorised.async', 'since' => '1.193', 'notes' => 'A customer\'s money was reserved, or promised in cash, and not taken yet (SDK 1.193).'],
        'payment.authorised.async' => ['group' => 'Payments', 'kind' => 'queued', 'since' => '1.193'],
        'payment.captured' => ['group' => 'Payments', 'kind' => 'observe', 'payload' => ['id', 'tenant_id', 'reference', 'gateway', 'subject_type', 'subject_id', 'currency', 'amount_minor'], 'async' => 'payment.captured.async', 'since' => '1.193', 'notes' => 'A customer\'s money was taken (SDK 1.193).'],
        'payment.captured.async' => ['group' => 'Payments', 'kind' => 'queued', 'since' => '1.193'],
        'payment.failed' => ['group' => 'Payments', 'kind' => 'observe', 'payload' => ['id', 'tenant_id', 'reference', 'gateway', 'subject_type', 'subject_id', 'currency', 'amount_minor'], 'async' => 'payment.failed.async', 'since' => '1.193', 'notes' => 'A customer didn\'t pay: it failed or ran out. It can still be paid after a failure (SDK 1.193).'],
        'payment.failed.async' => ['group' => 'Payments', 'kind' => 'queued', 'since' => '1.193'],
        'payment.refunded' => ['group' => 'Payments', 'kind' => 'observe', 'payload' => ['id', 'tenant_id', 'reference', 'gateway', 'subject_type', 'subject_id', 'currency', 'amount_minor'], 'async' => 'payment.refunded.async', 'since' => '1.193', 'notes' => 'Money went back to a customer; `amount_minor` is this refund\'s (SDK 1.193).'],
        'payment.refunded.async' => ['group' => 'Payments', 'kind' => 'queued', 'since' => '1.193'],
        'calendar.commission.closed' => ['group' => 'Inventory', 'kind' => 'observe', 'payload' => ['tenant_id', 'close_id', 'from', 'to', 'acting_profile_id', 'lines'], 'async' => 'calendar.commission.closed.async', 'since' => '1.148', 'notes' => 'An owner closed a commission period (WHIT-1334). Carries `tenant_id`, `close_id`, `from`, `to`, `acting_profile_id` and `lines` (`profile_id`, `currency`, `bookings`, `sales_minor`, `commission_minor`).'],
        'calendar.commission.closed.async' => ['group' => 'Inventory', 'kind' => 'queued', 'since' => '1.148'],
        'accounting.entry.posting' => ['group' => 'Accounting', 'kind' => 'veto', 'payload' => ['tenant_id', 'journal', 'date', 'memo', 'source_type', 'source_id', 'acting_profile_id', 'reverses_entry_id', 'lines'], 'since' => '1.154', 'notes' => 'Before a journal entry posts, inside its transaction (SDK 1.154). Payload: `tenant_id`, `journal`, `date`, `memo`, `source_type`, `source_id`, `acting_profile_id`, `reverses_entry_id`, `lines` (`account_id`, `debit_minor`, `credit_minor`, `contact_id`, `ou_id`). Throw `HookVetoException` to refuse the entry.'],
        'accounting.entry.posted' => ['group' => 'Accounting', 'kind' => 'observe', 'payload' => ['tenant_id', 'entry_id', 'number', 'journal', 'date', 'source_type', 'source_id', 'reverses_entry_id', 'total_minor', 'currency', 'acting_profile_id'], 'async' => 'accounting.entry.posted.async', 'since' => '1.154', 'notes' => 'Inside the transaction, after the entry, its lines and the balances are written. Payload: `tenant_id`, `entry_id`, `number`, `journal`, `date`, `source_type`, `source_id`, `reverses_entry_id`, `total_minor`, `currency`, `acting_profile_id`.'],
        'accounting.entry.posted.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.154'],
        'accounting.entry.reversed' => ['group' => 'Accounting', 'kind' => 'observe', 'payload' => ['tenant_id', 'entry_id', 'reversal_entry_id', 'acting_profile_id'], 'async' => 'accounting.entry.reversed.async', 'since' => '1.154', 'notes' => 'Payload: `tenant_id`, `entry_id` (the original), `reversal_entry_id`, `acting_profile_id`.'],
        'accounting.entry.reversed.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.154'],
        'accounting.period.closed' => ['group' => 'Accounting', 'kind' => 'observe', 'payload' => ['tenant_id', 'period_id', 'starts_on', 'ends_on', 'acting_profile_id'], 'async' => 'accounting.period.closed.async', 'since' => '1.154', 'notes' => 'A month was closed. Payload: `tenant_id`, `period_id`, `starts_on`, `ends_on`, `acting_profile_id`.'],
        'accounting.period.closed.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.154'],
        'accounting.period.reopened' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.period.reopened.async', 'since' => '1.154', 'notes' => 'A closed month was reopened. Payload as closed, plus `reason`.'],
        'accounting.period.reopened.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.154'],
        'accounting.year.closed' => ['group' => 'Accounting', 'kind' => 'observe', 'payload' => ['tenant_id', 'fiscal_year_id', 'starts_on', 'ends_on', 'closing_entry_id', 'profit_minor', 'acting_profile_id'], 'async' => 'accounting.year.closed.async', 'since' => '1.178', 'notes' => 'A year was closed: its income and costs moved to Profit kept from past years and its months locked.'],
        'accounting.year.closed.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.178'],
        'accounting.year.reopened' => ['group' => 'Accounting', 'kind' => 'observe', 'payload' => ['tenant_id', 'fiscal_year_id', 'starts_on', 'ends_on', 'closing_entry_id', 'reversal_entry_id', 'reason', 'acting_profile_id'], 'async' => 'accounting.year.reopened.async', 'since' => '1.184', 'notes' => 'An owner reopened a closed year: its closing entry was reversed and the year is open again; its months stay closed.'],
        'accounting.year.reopened.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.184'],
        'accounting.invoice.issuing' => ['group' => 'Accounting', 'kind' => 'veto', 'payload' => ['lines'], 'since' => '1.155', 'notes' => 'Before an invoice or credit note is issued (numbered, frozen and posted) (SDK 1.155). Payload as `accounting.invoice.issued`, plus `lines` (`variant_id`, `description`, `quantity`, `unit_price_minor`, `net_minor`, `tax_code`, `tax_minor`, `total_minor`). Throw `HookVetoException` to refuse it (a credit limit).'],
        'accounting.invoice.issued' => ['group' => 'Accounting', 'kind' => 'observe', 'payload' => ['tenant_id', 'invoice_id', 'kind', 'number', 'contact_id', 'status', 'issue_date', 'due_date', 'currency', 'total_minor', 'tax_minor', 'due_minor', 'credits_invoice_id', 'acting_profile_id'], 'async' => 'accounting.invoice.issued.async', 'since' => '1.155', 'notes' => 'An invoice or credit note was issued. Payload: `tenant_id`, `invoice_id`, `kind` (`sale`, `sale_credit`), `number`, `contact_id`, `status`, `issue_date`, `due_date`, `currency`, `total_minor`, `tax_minor`, `due_minor`, `credits_invoice_id`, `acting_profile_id`.'],
        'accounting.invoice.issued.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.155'],
        'accounting.invoice.credited' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.invoice.credited.async', 'since' => '1.155', 'notes' => 'A credit note settled an invoice. Payload as issued (the invoice), plus `credit_note_id` and `amount_minor`.'],
        'accounting.invoice.credited.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.155'],
        'accounting.invoice.paid' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.invoice.paid.async', 'since' => '1.156', 'notes' => 'Payments settled all of an invoice (SDK 1.156). Payload as `accounting.invoice.issued`.'],
        'accounting.invoice.paid.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.156'],
        'accounting.invoice.partly_paid' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.invoice.partly_paid.async', 'since' => '1.156', 'notes' => 'A payment settled part of an invoice. Payload as `accounting.invoice.issued`.'],
        'accounting.invoice.partly_paid.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.156'],
        'accounting.payment.recorded' => ['group' => 'Accounting', 'kind' => 'observe', 'payload' => ['tenant_id', 'payment_id', 'direction', 'number', 'contact_id', 'paid_on', 'amount_minor', 'currency', 'method', 'status', 'cheque_status', 'unallocated_minor', 'acting_profile_id'], 'async' => 'accounting.payment.recorded.async', 'since' => '1.156', 'notes' => 'A payment was recorded and posted (money received or a transfer). Payload: `tenant_id`, `payment_id`, `direction`, `number`, `contact_id`, `paid_on`, `amount_minor`, `currency`, `method`, `status`, `cheque_status`, `unallocated_minor`, `acting_profile_id`.'],
        'accounting.payment.recorded.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.156'],
        'accounting.payment.allocated' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.payment.allocated.async', 'since' => '1.156', 'notes' => 'A payment settled an invoice. Payload as recorded, plus `invoice_id` and `amount_minor` (the share).'],
        'accounting.payment.allocated.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.156'],
        'accounting.cheque.bounced' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.cheque.bounced.async', 'since' => '1.156', 'notes' => 'A cheque bounced: its entries were reversed and the invoices it paid reopened. Payload as recorded, plus `fee_minor` and `reopened_invoice_ids`.'],
        'accounting.cheque.bounced.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.156'],
        'accounting.bill.posting' => ['group' => 'Accounting', 'kind' => 'veto', 'since' => '1.157', 'notes' => 'Before a supplier bill or credit is posted (SDK 1.157). Payload as `accounting.invoice.issuing`, with `kind` `purchase` or `purchase_credit`. Throw `HookVetoException` to refuse it.'],
        'accounting.bill.posted' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.bill.posted.async', 'since' => '1.157', 'notes' => 'A supplier bill or credit was posted. Payload as `accounting.invoice.issued`.'],
        'accounting.bill.posted.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.157'],
        'accounting.bill.paid' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.bill.paid.async', 'since' => '1.157', 'notes' => 'Payments settled all of a bill. Payload as `accounting.invoice.issued`.'],
        'accounting.bill.paid.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.157'],
        'accounting.expense.claimed' => ['group' => 'Accounting', 'kind' => 'observe', 'async' => 'accounting.expense.claimed.async', 'since' => '1.158', 'notes' => 'A person filed an expense claim (SDK 1.158). Payload as `accounting.invoice.issued` (a `purchase`), plus `claimant_profile_id`.'],
        'accounting.expense.claimed.async' => ['group' => 'Accounting', 'kind' => 'queued', 'since' => '1.158'],
    ];

    private function __construct()
    {
    }

    /** @return array<string, EventInfo> every event, in the order of {@see Events} */
    public static function all(): array
    {
        $all = [];
        foreach (array_keys(self::EVENTS) as $name) {
            $all[$name] = self::build($name);
        }

        return $all;
    }

    /** The event's entry, or null for a name core doesn't publish. */
    public static function get(string $name): ?EventInfo
    {
        return isset(self::EVENTS[$name]) ? self::build($name) : null;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::EVENTS);
    }

    /** @return array{group: string, kind: string, vetoable?: bool, payload?: list<string>, async?: string, since: string, notes?: string} */
    private static function entry(string $name): array
    {
        return self::EVENTS[$name]; // @phpstan-ignore return.type (past 256 events PHPStan loses each one's shape)
    }

    private static function build(string $name): EventInfo
    {
        $entry = self::entry($name);
        $base = str_ends_with($name, '.async') ? substr($name, 0, -6) : null;
        $renamedFrom = self::renamedFrom()[$name] ?? null;

        return new EventInfo(
            $name,
            $entry['group'],
            $entry['kind'],
            $entry['kind'] === self::VETO || ($entry['vetoable'] ?? false) === true,
            $entry['payload'] ?? [],
            $entry['async'] ?? null,
            $base !== null && isset(self::EVENTS[$base]) ? $base : null,
            $entry['since'],
            $entry['notes'] ?? '',
            $renamedFrom,
        );
    }

    /**
     * New name => the name the event had before a rename
     * ({@see EventInfo::$renamedFrom}). Empty: renames wait for 2.0
     * (docs/wiki/Plugin-SDK-2.0-Plan.md), and this is where one is recorded
     * when it comes, without changing the catalogue's format.
     *
     * @return array<string, string>
     */
    private static function renamedFrom(): array
    {
        return [];
    }
}
