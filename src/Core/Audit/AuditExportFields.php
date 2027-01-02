<?php

declare(strict_types=1);

namespace Whity\Core\Audit;

/**
 * What an exported activity log says about an event beside who, what and when
 * (WHIT-2159). An export leaves Whity, so each event has a fixed list of fields:
 * ids, numbers, dates, versions and the fixed words core itself writes. Names and
 * addresses of people, what somebody typed, and values of settings are never on a
 * list. An event that isn't here, a plugin's own among them, exports none.
 *
 * Add a field only when every value it can ever hold is safe in a file that
 * somebody may pass on.
 */
final class AuditExportFields
{
    /** A code, a version, a host or a time. Anything else is something somebody wrote, whatever its field is called. */
    private const CODE = '~^([A-Za-z0-9_.:/*+-]{1,200}|\d{4}-\d\d-\d\d \d\d:\d\d(:\d\d)?)$~D';

    private const MCP_CALL = ['tool', 'principal_kind', 'plugin', 'outcome', 'split', 'list_of', 'replayed'];
    private const LIMIT = ['refused', 'first_refused_at', 'last_refused_at', 'limit_ended_at'];
    private const PLUGIN = ['plugin', 'version'];
    private const DELIVERY = ['notification_id', 'channel', 'type', 'reason'];
    private const PAYMENT = ['amount_minor', 'currency', 'gateway'];
    private const PRINT = ['job', 'kind', 'copies', 'document', 'plugin'];
    private const PRINTER = ['kind', 'plugins', 'role_ids'];
    private const PROVIDER = ['provider_key'];
    private const OPINION = ['profile_id', 'reviewer_profile_id', 'route_id'];
    private const LIFECYCLE = ['from', 'to', 'record_id'];
    private const MEMBERSHIP = ['membership_id', 'role_id', 'ou_id', 'status', 'granted_at'];
    private const OWNERSHIP = ['offer_id', 'kind'];
    private const TEMPLATE = ['template', 'version', 'plugin'];
    private const SUGGESTION = ['document_id', 'kind', 'bulk', 'suggested_by_kind', 'suggested_by_profile'];

    /** @var array<string, list<string>> */
    public const FIELDS = [
        'accounting.tax_code.archived' => ['code', 'items_moved', 'moved_to_id'],
        'accounting.year.reopened' => ['starts_on', 'ends_on', 'closing_entry_id', 'reversal_entry_id'],
        'agent.action.undone' => ['action_id', 'proposal_id', 'tool'],
        'agent.proposal.approved' => ['tool', 'edited', 'failed', 'identity_check'],
        'agent.proposal.came_back' => ['tool'],
        'agent.proposal.decline_undone' => ['tool'],
        'agent.proposal.declined' => ['tool', 'with_reason'],
        'agent.proposal.held' => ['tool', 'edited', 'runs_after'],
        'agent.proposal.taken_back' => ['tool'],
        'agent.updated' => ['fields'],
        'ai.key.removed' => ['provider', 'scope'],
        'ai.key.rotated' => ['provider', 'scope'],
        'ai.key.set' => ['provider', 'scope'],
        'ai.key.sharing_changed' => ['shared_with_workspaces'],
        'api_key.changed' => ['changes'],
        'api_key.created' => ['kind', 'scopes', 'expiry', 'acts_as_profile_id'],
        'api_key.revoked' => ['acts_as_profile_id'],
        'api_key.used' => ['day'],
        'app_message.changed' => ['app_ids', 'platforms', 'plans', 'style', 'starts_at', 'ends_at'],
        'app_message.created' => ['app_ids', 'platforms', 'plans', 'style', 'starts_at', 'ends_at'],
        'app_version.removed' => ['app_id', 'platform'],
        'app_version.set' => ['app_id', 'platform', 'latest_version', 'minimum_version', 'previous_latest_version', 'previous_minimum_version'],
        'audit.exported' => ['rows'],
        'auth.2fa.verify_failure' => ['reason'],
        'auth.2fa_recovery.approved' => ['identity_check'],
        'auth.2fa_recovery.first_approved' => ['request_id', 'identity_check'],
        'auth.2fa_recovery.forced' => ['request_id', 'identity_check'],
        'auth.device.enrolled' => ['platform'],
        'auth.device.exchange' => ['desktop_login_max_seconds', 'desktop_login_expires_at'],
        'auth.identity.linked' => ['provider_key', 'via'],
        'auth.identity.unlinked' => self::PROVIDER,
        'auth.login.address_limited' => self::LIMIT,
        'auth.login.email_limited' => self::LIMIT,
        'auth.login.failure' => ['reason', 'via'],
        'auth.login.profile_limited' => self::LIMIT,
        'auth.login.success' => ['second_factor'],
        'auth.native.cancelled' => self::PROVIDER,
        'auth.native.code_issued' => self::PROVIDER,
        'auth.native.exchange_refused' => ['reason'],
        'auth.native.exchanged' => ['provider_id', 'status'],
        'auth.operator_link.failed' => ['reason', 'stage'],
        'auth.operator_link.issued' => ['expires_in'],
        'auth.password_reset.approved' => ['identity_check'],
        'auth.refresh.failure' => ['reason'],
        'auth.refresh_answer_lost' => ['outcome', 'in_a_row'],
        'auth.refresh_token_reuse_detected' => ['outcome'],
        'auth.session.revoked_others' => ['revoked'],
        'auth.tenant_switch.failure' => ['reason'],
        'auth.whity_id.checked' => ['status'],
        'auth.whity_id.connected' => ['status'],
        'auth.whity_id.disconnected' => ['switched_off'],
        'away.started' => ['delegate_profile_id', 'starts_on', 'back_on'],
        'billing.access_refreshed' => ['has_access', 'status', 'plan'],
        'billing.cash_payment_recorded' => ['receipt', 'amount_minor', 'currency', 'plan', 'quantity', 'until'],
        'billing.cash_payment_voided' => ['receipt'],
        'billing.plan_changed' => ['from', 'to', 'billing_period', 'takes_effect'],
        'billing.refunded' => ['receipt', 'amount_minor'],
        'calendar.attendance.marked' => ['attendance', 'previous', 'auto'],
        'calendar.deposit.refunded' => ['amount_minor', 'currency', 'outside', 'was'],
        'calendar.desk.staff_late' => ['minutes', 'moved'],
        'calendar.desk.status' => ['status'],
        'calendar.shared_event.changed' => ['ou_id', 'start_date', 'end_date', 'closure'],
        'calendar.shared_event.created' => ['ou_id', 'start_date', 'end_date', 'closure'],
        'calendar.shared_event.deleted' => ['ou_id', 'start_date', 'end_date', 'closure'],
        'calendar.sync.event_added' => ['plugin', 'event_id'],
        'calendar.sync.event_changed' => ['plugin', 'event_id'],
        'calendar.sync.event_removed' => ['plugin', 'event_id'],
        'calendar.sync.own_cancelled' => ['plugin', 'event_id'],
        'calendar.sync.own_changed' => ['plugin', 'event_id'],
        'calendar.visit.file_added' => ['file_id'],
        'calendar.visit.file_read' => ['file_id'],
        'chat.events.changed' => ['added', 'removed'],
        'code_plugin.access_changed' => ['plugin', 'from', 'to', 'freeForAll'],
        'code_plugin.disabled' => ['plugin'],
        'code_plugin.enabled' => ['plugin', 'for'],
        'code_plugin.trial_started' => ['plugin', 'days', 'until'],
        'contact.linked' => ['profile_id', 'previous_profile_id'],
        'contact.unlinked' => ['profile_id', 'previous_profile_id'],
        'customer_area.contact_linked' => ['by'],
        'data_type.delete' => self::LIFECYCLE,
        'data_type.restore' => self::LIFECYCLE,
        'data_type.retire' => self::LIFECYCLE,
        'data_type.trash' => self::LIFECYCLE,
        'document.route.handed_over' => ['profile_id', 'from_profile_id', 'to_profile_id', 'step_id', 'to_themselves'],
        'documents.agent_request.created' => ['document_id'],
        'documents.agent_request.done' => ['document_id'],
        'documents.agent_request.failed' => ['document_id'],
        'documents.agent_request.stopped' => ['document_id'],
        'documents.comment.reopened' => ['document_id'],
        'documents.comment.resolved' => ['document_id'],
        'documents.document.file_added' => ['artifact_id', 'permission'],
        'documents.document.withdrawn' => ['items_closed', 'qr_withdrawn', 'permission'],
        'documents.saved_block.archived' => ['mode', 'sharing', 'used_in', 'forced'],
        'documents.saved_block.created' => ['mode', 'sharing', 'version', 'blocks'],
        'documents.saved_block.updated' => ['mode', 'sharing', 'version'],
        'documents.suggestion.accepted' => self::SUGGESTION,
        'documents.suggestion.created' => ['document_id', 'kind', 'op', 'permission'],
        'documents.suggestion.rejected' => self::SUGGESTION,
        'feed.key.created' => ['datasets', 'expiry'],
        'feed.key.revoked' => ['owner_profile_id'],
        'feed.key.used' => ['day'],
        'form.suggestions_changed' => ['questions'],
        'form_submission.route_moved' => ['from_route_id', 'to_route_id', 'route_template_id'],
        'forms.certificate_dates_set' => ['route_id', 'document_id', 'start_wrote', 'start_printed', 'end_wrote', 'end_printed'],
        'forms.certificate_paper' => ['profile_id', 'route_id', 'printed', 'signed'],
        'forms.certificate_ready' => ['profile_id', 'route_id'],
        'forms.responses_exported' => ['profile_id', 'rows'],
        'forms.submission_withdrawn' => ['document_id', 'profile_id', 'route_id', 'sender_gone'],
        'goal.checked_in' => ['view'],
        'goal.closed' => ['result'],
        'goal.created' => ['level', 'period_from', 'period_to', 'progress_from'],
        'identity.account_closed' => ['source'],
        'identity.account_deleted' => ['source'],
        'identity.account_reopened' => ['source'],
        'kpi.created' => ['source', 'metric', 'cadence', 'target_dates'],
        'kpi.targets_changed' => ['target_dates'],
        'kpi_calendar.created' => ['periods'],
        'kpi_calendar.removed' => ['plugin'],
        'kpi_calendar.synced' => ['plugin', 'periods'],
        'kpi_calendar.updated' => ['periods'],
        'loyalty.name_check.done' => ['entry_id', 'points'],
        'loyalty.program.changed' => ['status'],
        'loyalty.program.created' => ['kind'],
        'loyalty.referral.approved' => ['attribution_id', 'status'],
        'loyalty.referral.attached' => ['attribution_id'],
        'loyalty.referral.declined' => ['attribution_id', 'status'],
        'loyalty.referrals.changed' => ['approval', 'enabled'],
        'loyalty.reward.changed' => ['archived', 'cost', 'cost_before'],
        'loyalty.reward.created' => ['cost'],
        'mcp.app.allowed' => ['how'],
        'mcp.app.ask_first_changed' => ['before', 'after'],
        'mcp.app.revoked' => ['by'],
        'mcp.ask_first_required_changed' => ['before', 'after'],
        'mcp.change.approved_in_chat' => ['name', 'tool', 'way'],
        'mcp.resources.read' => ['plugin'],
        'mcp.token.ask_first_changed' => ['before', 'after'],
        'mcp.tools.call' => self::MCP_CALL,
        'mcp.workspace.chosen' => ['principal_kind'],
        'mcp.workspace.refused' => ['principal_kind', 'meant_for'],
        'membership.contact_email.removed' => ['profile_id', 'reason'],
        'notification.delivery.failed' => self::DELIVERY,
        'notification.delivery.queued' => self::DELIVERY,
        'notification.delivery.sent' => self::DELIVERY,
        'ou.role_assigned' => ['role_id'],
        'ou.role_removed' => ['role_id'],
        'payment.captured' => self::PAYMENT,
        'payment.dealt_with' => ['amount_minor', 'currency', 'gateway', 'problem'],
        'payment.refunded' => ['amount_minor', 'currency', 'gateway', 'outside'],
        'payment.settings_changed' => ['gateway', 'enabled', 'deposits'],
        'plan.addon_granted' => ['plan', 'quantity'],
        'plan.addon_revoked' => ['plan'],
        'plan.subscriber.moved' => ['from_plan_id', 'from_plan_key', 'to_plan_id', 'to_plan_key'],
        'plugin.agent_context.granted' => ['plugin'],
        'plugin.agent_context.refused' => ['plugin', 'reason'],
        'plugin.agent_context.revoked' => ['plugin'],
        'plugin.core_grant_approve' => ['plugin', 'permissions', 'role_tenant_id'],
        'plugin.core_grant_revoke' => ['plugin', 'permissions', 'role_tenant_id'],
        'plugin.enable' => ['plugin', 'result'],
        'plugin.enable.migrate_failed' => ['plugin', 'result'],
        'plugin.installed' => ['plugin', 'version', 'sha256', 'permissions', 'outside_domains'],
        'plugin.mark.granted' => ['plugin', 'version', 'sha256', 'source'],
        'plugin.mark.refused' => ['plugin', 'version', 'reason'],
        'plugin.mark.revoked' => ['plugin', 'version', 'kill'],
        'plugin.purged' => ['plugin', 'version', 'files', 'secrets'],
        'plugin.reinstalled' => self::PLUGIN,
        'plugin.revocations.applied' => ['sequence', 'entries'],
        'plugin.revocations.refused' => ['reason'],
        'plugin.role_approve' => ['plugin', 'result', 'role_tenant_id'],
        'plugin.uninstalled' => ['plugin', 'version', 'kept_days'],
        'plugin.update.refused' => ['plugin', 'version', 'reason'],
        'plugin.update.rejected' => self::PLUGIN,
        'plugin.update.waiting' => ['plugin', 'from', 'to', 'new_permissions', 'new_domains'],
        'plugin.updated' => ['plugin', 'from', 'to', 'sha256', 'permissions', 'outside_domains'],
        'plugin.upload' => ['plugin', 'result', 'size_bytes', 'sha256'],
        'plugin_store.checkout' => ['slug', 'trial'],
        'printing.job_cancelled' => self::PRINT,
        'printing.job_expired' => self::PRINT,
        'printing.job_failed' => self::PRINT,
        'printing.job_sent' => self::PRINT,
        'printing.job_unknown' => self::PRINT,
        'printing.printer_changed' => self::PRINTER,
        'printing.printer_turned_off' => self::PRINTER,
        'printing.printer_turned_on' => self::PRINTER,
        'private_chat.invites_asked' => ['count', 'again'],
        'private_chat.invites_stopped' => ['count'],
        'private_chat.report_decided' => ['outcome'],
        'problem_report.passed_on' => ['picture'],
        'problem_report.status_changed' => ['from', 'to'],
        'route.opinion_answered' => self::OPINION,
        'route.opinion_cancelled' => self::OPINION,
        'route.opinion_note_edited' => self::OPINION,
        'route.opinion_note_kept' => self::OPINION,
        'route.opinion_note_removed' => self::OPINION,
        'route.opinion_requested' => self::OPINION,
        'security.2fa_policy.created' => ['scope_type', 'scope_id', 'grace_period_days'],
        'security.2fa_policy.deleted' => ['scope_type', 'scope_id'],
        'security.2fa_policy.updated' => ['grace_period_days'],
        'settings.changed' => ['changes', 'break_glass'],
        'subscription.ended_elsewhere' => ['status_was'],
        'taxonomy.tag.deleted' => ['group_id', 'associations_deleted', 'forced'],
        'taxonomy.tag_group.deleted' => ['associations_deleted', 'tags_deleted', 'forced'],
        'tenant.invitation.created' => ['kind', 'role_id', 'contact_id'],
        'tenant.invitation.revoked' => ['kind'],
        'tenant.signup.approved' => ['membership_id'],
        'tenant.signup.confirmed' => ['outcome', 'via'],
        'tenant.signup.rejected' => ['membership_id'],
        'tenant.signup.settings_updated' => ['mode', 'previous_mode', 'role_id', 'route_template_id', 'customer_invites', 'invites_per_customer'],
        'tenant_plugin.activated' => ['plugin', 'version', 'hash'],
        'tenant_plugin.automations_switched' => ['plugin', 'enabled'],
        'tenant_plugin.disabled' => self::PLUGIN,
        'tenant_plugin.enabled' => self::PLUGIN,
        'tenant_plugin.installed' => ['plugin', 'version', 'hash', 'permissions'],
        'tenant_plugin.publish_refused' => ['plugin'],
        'tenant_plugin.published' => ['plugin', 'version', 'hash', 'approved_by'],
        'user.made_staff' => ['role_id', 'previous_role_id', 'previous_kind'],
        'user.membership.added' => self::MEMBERSHIP,
        'user.membership.removed' => self::MEMBERSHIP,
        'webhook.changed' => ['events', 'full_record'],
        'webhook.created' => ['events', 'full_record'],
        'workspace.deleted' => ['rows', 'files'],
        'workspace.left' => ['bookings_left', 'conversations_unassigned'],
        'workspace.owner_added' => ['added_by', 'offer_id'],
        'workspace.owner_left' => ['offer_id'],
        'workspace.owner_needed' => ['via'],
        'workspace.owner_promoted' => ['via', 'from_profile_id'],
        'workspace.owner_removed' => ['via', 'offer_id'],
        'workspace.ownership_offer_cancelled' => self::OWNERSHIP,
        'workspace.ownership_offer_declined' => self::OWNERSHIP,
        'workspace.ownership_offered' => self::OWNERSHIP,
        'workspace.ownership_transferred' => ['offer_id', 'from_left'],
        'workspace_template.applied' => self::TEMPLATE,
        'workspace_template.item_adopted' => self::TEMPLATE,
        'workspace_template.plugin_turned_on' => ['plugin'],
    ];

    /**
     * The fields of one entry an export may hold, in the order of its list.
     *
     * @param array<array-key, mixed> $metadata the entry's, with its secrets already covered
     * @return array<string, bool|int|float|string|list<bool|int|float|string>>
     */
    public static function of(string $action, array $metadata): array
    {
        if (isset($metadata['list_of']) && ($metadata['outcome'] ?? null) !== 'waiting') {
            // A list that was refused is recorded under the name the app sent, which may be no operation at all.
            unset($metadata['tool']);
        }
        $out = [];
        foreach (self::FIELDS[$action] ?? [] as $field) {
            $value = $metadata[$field] ?? null;
            if ($field === 'changes') {
                // Which settings, never what they were set to.
                $value = is_array($value) ? array_map(
                    static fn (mixed $change, int|string $name): mixed => is_array($change) ? $change['key'] ?? $name : null,
                    $value,
                    array_keys($value)
                ) : null;
            }
            if (is_array($value)) {
                $value = array_values(array_filter($value, self::isSafe(...)));
            }
            if ($value !== [] && (is_array($value) || self::isSafe($value))) {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    private static function isSafe(mixed $value): bool
    {
        return is_bool($value) || is_int($value) || is_float($value) || (is_string($value) && preg_match(self::CODE, $value) === 1);
    }
}
