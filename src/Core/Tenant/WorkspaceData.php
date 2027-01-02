<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

use Whity\Core\Storage\StoredFiles;

/**
 * Where a workspace's data lives in core's database, and what happens to each
 * part when an owner downloads everything (MW.5) or deletes the workspace
 * (MW.6). Design section 36 and its plan, WHIT-1367 and WHIT-1368.
 *
 * Every table that holds a workspace's rows is in exactly one of two places:
 * exported, with its columns in {@see WorkspaceExportColumns}, or left out here
 * with the reason. WorkspaceDataTest builds the schema from the migrations and
 * fails when a table is in neither, so a new table can't be forgotten.
 *
 * Deleting is the other way round: every table is emptied unless it is in KEPT.
 *
 * Plugin tables are not here. A plugin describes its own.
 */
final class WorkspaceData
{
    /** @var array<string, list<string>> why => the tables an export leaves out for it */
    private const NOT_EXPORTED = [
        'A way in, not a record: keys, tokens, codes and sessions.' => [
            'api_keys', 'calendar_intake_links', 'chat_webhooks', 'device_activation_codes', 'device_activation_redemptions', 'devices',
            'feed_keys', 'mcp_call_keys', 'mcp_chat_questions', 'mcp_connected_apps', 'mcp_tokens', 'mcp_workspace_choices', 'plugin_actors', 'plugin_secrets', 'print_computers', 'print_pair_codes',
            'public_form_keys', 'push_subscriptions', 'remote_frames', 'remote_pair_codes', 'remote_pairings', 'sessions',
            'signing_challenges', 'tenant_storage_config',
        ],
        'Working data that means nothing once it is done.' => [
            'acc_balances', 'calendar_booking_reminders', 'calendar_busy_check_failures', 'calendar_holds', 'chat_link_previews',
            'chat_presence', 'connection_sync_jobs', 'connection_sync_log', 'connection_sync_sending', 'data_type_restore_states', 'deployments', 'device_events',
            'document_agent_requests', 'document_issue_batch_items', 'document_issue_batches', 'document_route_effect_attempts',
            'domain_events', 'event_listener_runs', 'event_outbox', 'feed_deletions', 'import_job_changes', 'import_jobs', 'jobs', 'migration_rollbacks',
            'notification_deliveries', 'plugin_automation_runs', 'plugin_document_links', 'plugin_starter_seeds',
            'print_jobs', 'print_printer_plugins', 'print_printer_roles', 'print_printers', 'route_finalisations',
            'scheduled_jobs', 'sequence_counters', 'webhook_deliveries', 'workspace_exports', 'workspace_template_items', 'workspace_template_parts',
            'workspace_template_runs',
        ],
        "Core's copy of what a plugin holds; the plugin exports its own." => [
            'chat_list_people', 'chat_lists',
        ],
        "Invitations to a plugin's list that waited or went out: a hash of each address. The invitations themselves are exported." => [
            'chat_list_invites',
        ],
        'Which storage each file is in; the files themselves are in the export.' => [
            'stored_file_places',
        ],
        'Counters Whity keeps to run the service.' => [
            'api_key_usage_daily', 'document_qr_scans', 'feed_usage_daily', 'tenant_monthly_customers', 'tenant_storage_usage',
            'usage_ledger',
        ],
        "One person's own, which nobody else in the workspace sees." => [
            'agent_questions', 'assistant_tasks', 'calendar_outside_syncs', 'calendar_view_preferences', 'chat_drafts', 'chat_person_state', 'chat_profile_settings', 'chat_reminders',
            'chat_saved', 'chat_scheduled', 'chat_thread_follows', 'dashboard_layout', 'document_collection_items', 'document_collections',
            'form_draft_reminders', 'form_drafts', 'form_submission_changes', 'notifications', 'plugin_document_readers', 'review_notes', 'saved_signatures', 'two_factor_reminders', 'user_notification_preferences',
        ],
        "What each person did with a splash screen: the workspace sees only totals." => [
            'splash_answers',
        ],
        "Chats with private people: an owner can't read them in Whity either." => [
            'private_chat_people', 'private_chat_settings', 'private_chat_staff', 'private_chat_stopped', 'private_chats',
        ],
        'Reported messages and words kept for a report: for those who handle reports, for a short time.' => [
            'private_chat_kept_words', 'private_chat_report_lines', 'private_chat_reports',
        ],
        "A reviewer's private notes: an owner can't read them in Whity either." => [
            'route_opinion_notes',
        ],
        "What an applicant was asked about their answers, and said: an owner can't read it in Whity either." => [
            'route_question_messages', 'route_questions',
        ],
        "Who last set what done means for a task, with a check value. The rules themselves are in Taskaat." => [
            'task_rules_set_by',
        ],
        "Whity's own, about the installation or its sales, not the workspace's." => [
            'affiliate_referrals', 'app_messages', 'audit_log_seals', 'error_references', 'licensed_devices', 'payment_methods', 'plugin_core_grants',
            'plugin_role_approvals', 'promotion_redemptions', 'tenant_plugin_permissions',
        ],
    ];

    /**
     * Tables that hold rows an owner can't read in Whity, next to rows they
     * can. An export leaves these rows out and says how many (MW.10): an
     * export must not become a way to read them.
     *
     * The condition is true for a row to leave out. `t` is the table; a
     * `{chat:column}`, `{source:column}` or `{block:column}` is replaced by
     * the test for the chat, document or saved block the column names, and
     * `{unused:t}` by the test that no record points at the file.
     *
     * @var array<string, string>
     */
    private const PRIVATE_ROWS = [
        // Every chat but those privateRowSql() names: customers' and the team's public channels.
        'conversations' => '{chat:t.id}',
        'chats' => '{chat:t.conversation_id}',
        'messages' => '{chat:t.conversation_id}',
        'chat_members' => '{chat:t.conversation_id}',
        'chat_participants' => '{chat:t.conversation_id}',
        'chat_attachments' => '{chat:t.conversation_id}',
        'chat_channel_events' => '{chat:t.conversation_id}',
        'chat_message_reactions' => 'EXISTS (SELECT 1 FROM messages pm WHERE pm.id = t.message_id AND pm.tenant_id = t.tenant_id AND {chat:pm.conversation_id})',
        'chat_poll_votes' => 'EXISTS (SELECT 1 FROM messages pm WHERE pm.id = t.message_id AND pm.tenant_id = t.tenant_id AND {chat:pm.conversation_id})',
        // Documents only their author sees.
        'document_sources' => "t.scope = 'personal'",
        'document_source_versions' => '{source:t.source_id}',
        'document_source_files' => '({source:t.source_id} OR {block:t.saved_block_id})',
        'document_comment_threads' => '{source:t.source_id}',
        'document_suggestions' => '{source:t.source_id}',
        'document_comments' => 'EXISTS (SELECT 1 FROM document_comment_threads pt WHERE pt.id = t.thread_id AND pt.tenant_id = t.tenant_id AND {source:pt.source_id})',
        'saved_blocks' => "t.sharing = 'me'",
        'saved_block_versions' => '{block:t.saved_block_id}',
        'saved_block_uses' => '({block:t.saved_block_id} OR {source:t.source_id})',
        // A person's own calendar, synced in: colleagues see only that they are busy.
        'calendar_events' => "t.kind = 'external'",
        'calendar_event_people' => "EXISTS (SELECT 1 FROM calendar_events pe WHERE pe.id = t.event_id AND pe.tenant_id = t.tenant_id AND pe.kind = 'external')",
        // Attached to a form nobody has sent yet.
        'form_uploads' => 't.submission_id IS NULL',
        // The files of all of these, pictures kept for link previews, and what
        // is left of a document or form that was deleted.
        'stored_files' => "(t.kind = 'chat_link_picture'"
            . " OR (t.kind IN ('document_source', 'form_upload', 'form_banner', 'problem_picture') AND {unused:t})"
            . ' OR EXISTS (SELECT 1 FROM form_uploads pu WHERE pu.stored_file_id = t.id AND pu.tenant_id = t.tenant_id AND pu.submission_id IS NULL)'
            . ' OR EXISTS (SELECT 1 FROM chat_attachments pa WHERE pa.stored_file_id = t.id AND pa.tenant_id = t.tenant_id AND {chat:pa.conversation_id})'
            // A file can be in several documents: private only while every one of them is.
            . ' OR (EXISTS (SELECT 1 FROM document_source_files pf WHERE pf.stored_file_id = t.id AND pf.tenant_id = t.tenant_id AND ({source:pf.source_id} OR {block:pf.saved_block_id}))'
            . ' AND NOT EXISTS (SELECT 1 FROM document_source_files pf WHERE pf.stored_file_id = t.id AND pf.tenant_id = t.tenant_id AND NOT ({source:pf.source_id} OR {block:pf.saved_block_id}))))',
    ];

    /** @var array<string, string> table => why its rows stay when a workspace is deleted */
    private const KEPT = [
        'audit_log' => 'Evidence of what was done, sealed in one chain with every other workspace.',
        'audit_log_seals' => 'The seals of that chain; without one, it breaks for everybody.',
        'invoices' => "Whity's own sales records to this customer.",
        'invoice_lines' => "Whity's own sales records to this customer.",
        'payment_transactions' => "Whity's own sales records to this customer.",
        'promotion_redemptions' => "Whity's own sales records to this customer.",
        'affiliate_referrals' => 'Money the operator may owe to somebody else.',
        'licensed_devices' => 'What was sold. The name the workspace gave the device is cleared.',
        'device_activation_codes' => 'What was sold.',
        'device_activation_redemptions' => 'What was sold.',
        'tenant_handle_history' => 'Holds the handle for 90 days, then goes.',
    ];

    /**
     * Columns that name a workspace from a row that isn't its own, or under
     * another name than `tenant_id`. What a deletion does with each.
     *
     * @var array<string, array<string, string>> table => column => what happens
     */
    private const NAMED_ELSEWHERE = [
        'chat_participants' => ['from_tenant_id' => "The person stays in the other workspace's chat; their workspace reads as deleted."],
        'customer_consents' => ['scope_tenant_id' => "A person's consent to this workspace goes with the workspace."],
        'loy_entries' => ['funded_by_tenant_id' => 'The customer keeps the points; the link to who paid for them is cleared.'],
        'native_sign_in_codes' => ['provider_tenant_id' => 'A code that works for minutes; deleted.'],
        'platforms' => ['owner_tenant_id' => 'A workspace that runs a platform must close it first.'],
        'profile_emails' => ['vouched_by_tenant_id' => "The person keeps their address; it still waits until they show it is theirs."],
        'referral_attributions' => ['funded_by_tenant_id' => 'The referral stays; the link to who paid for it is cleared.'],
        'two_factor_recovery_requests' => ['first_approver_tenant_id' => "Belongs to a person's account; the link is cleared."],
    ];

    /** @return array<string, string> table => why an export leaves it out */
    public static function notExported(): array
    {
        $out = [];
        foreach (self::NOT_EXPORTED as $why => $tables) {
            foreach ($tables as $table) {
                $out[$table] = $why;
            }
        }

        return $out;
    }

    /** @return array<string, string> table => why its rows stay after a deletion */
    public static function kept(): array
    {
        return self::KEPT;
    }

    /** @return array<string, array<string, string>> table => column => what a deletion does with it */
    public static function namedElsewhere(): array
    {
        return self::NAMED_ELSEWHERE;
    }

    /** @return list<string> The tables with rows an owner can't read. */
    public static function withPrivateRows(): array
    {
        return array_keys(self::PRIVATE_ROWS);
    }

    /**
     * SQL that is true for a row an export leaves out, for the table under the
     * alias `t`. Null when the whole table is the workspace's to read.
     */
    public static function privateRowSql(string $table): ?string
    {
        $sql = self::PRIVATE_ROWS[$table] ?? null;

        return $sql === null ? null : (string) preg_replace_callback(
            '/\{(chat|source|block|unused):([a-z_.]+)\}/',
            static fn (array $m): string => match ($m[1]) {
                // It says what may leave, so a kind of conversation nobody has decided on stays: with
                // customers, and team channels open to the whole workspace. Not chats with private people.
                'chat' => "NOT EXISTS (SELECT 1 FROM conversations pk WHERE pk.id = {$m[2]} AND pk.tenant_id = t.tenant_id AND (pk.kind = 'customer' OR (pk.kind = 'team'"
                    . " AND EXISTS (SELECT 1 FROM chats pc WHERE pc.conversation_id = pk.id AND pc.tenant_id = pk.tenant_id AND pc.type = 'channel' AND pc.visibility = 'public'))))",
                'source' => "EXISTS (SELECT 1 FROM document_sources ps WHERE ps.id = {$m[2]} AND ps.tenant_id = t.tenant_id AND ps.scope = 'personal')",
                'unused' => 'NOT (' . StoredFiles::inUseSql($m[2]) . ')',
                default => "EXISTS (SELECT 1 FROM saved_blocks pb WHERE pb.id = {$m[2]} AND pb.tenant_id = t.tenant_id AND pb.sharing = 'me')",
            },
            $sql
        );
    }

    /**
     * SQL for the workspace a row belongs to, for the table under the alias
     * `t`: its own column, or its parent's. Null when no workspace owns it.
     */
    public static function ownerSql(string $table): ?string
    {
        return TenantOwnedTables::isTenantOwned($table) ? 't.tenant_id' : IndirectlyScopedTables::ownerSql($table);
    }

    /** @return list<string> Every core table that holds a workspace's rows. */
    public static function tables(): array
    {
        $through = array_values(array_filter(
            array_keys(IndirectlyScopedTables::through()),
            static fn (string $table): bool => IndirectlyScopedTables::ownerSql($table) !== null
        ));

        return [...TenantOwnedTables::all(), ...$through];
    }
}
