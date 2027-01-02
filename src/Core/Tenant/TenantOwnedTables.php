<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

/**
 * Single source of truth for the platform's TENANT-OWNED tables (WC-192).
 *
 * A tenant-owned table carries a `tenant_id` column and holds rows that belong
 * to exactly one tenant. The platform's #1 isolation invariant is "every
 * SELECT/UPDATE/DELETE on a tenant-owned table binds a `tenant_id` predicate"
 * (see docs/wiki/TENANT_ISOLATION.md). The CI tenant-predicate guard
 * ({@see \Whity\Core\Tenant\TenantPredicateGuard}, wired through
 * scripts/ci-tenant-predicate-guard.php) consumes THIS list to know which
 * tables it must police, and {@see SanctionedGlobalTables} to know which tables
 * are exempt.
 *
 * The set is DERIVED from database/migrations/ — every table whose CREATE TABLE
 * declares a `tenant_id` column. It is pinned here (and by
 * TenantOwnedTablesTest, which re-derives it from the migrations) so the guard
 * cannot silently drift from the schema: add a tenant-owned table in a migration
 * and the test fails until this list is updated.
 *
 * NOT in this list (deliberately):
 *  - `tenants` — the tenant registry itself; its primary key IS the tenant id,
 *    so a `tenant_id` predicate would be meaningless.
 *  - `permissions`, `relationship_types` — platform-global catalogues/vocabulary
 *    with no `tenant_id` column.
 *  - `role_permissions`, `backup_codes` — they carry NO `tenant_id` column and
 *    scope TRANSITIVELY via a parent (`role_permissions` via `roles`,
 *    `backup_codes` via `profiles.profile_id` after migration 038). They are not
 *    directly scannable for a `tenant_id` predicate; isolation for them is enforced
 *    at the parent join / by the owning profile id, not by a column on the row.
 *    Listing them as tenant-owned would force false positives on every correct
 *    `WHERE role_id = ?` / `` access, so they are intentionally excluded and
 *    covered by their parent's scoping instead.
 *  - `revoked_tokens`, `core_schema_migrations` — sanctioned global tables
 *    enumerated in {@see SanctionedGlobalTables}.
 */
final class TenantOwnedTables
{
    /**
     * Tables that carry a `tenant_id` column and are therefore tenant-owned.
     *
     * Keyed by table name with the migration that introduces its `tenant_id`
     * column, so the provenance of every entry is auditable. Re-derived from the
     * migrations by TenantOwnedTablesTest.
     *
     * @var array<string, string>
     */
    private const TABLES = [
        'roles' => '001_create_users_roles.php',
        'deployments' => '004_create_deployment_tables.php',
        'migration_rollbacks' => '004_create_deployment_tables.php',
        'organizational_units' => '005_create_organizational_units.php',
        'ou_role_assignments' => '008_create_ou_role_assignments.php',
        'resource_role_assignments' => '088_create_resource_role_assignments.php',
        'permission_delegations' => '014_create_permission_delegations.php',
        'assistant_tasks' => '450_create_assistant_tasks.php',
        'remote_pair_codes' => '461_create_remote_pairings.php',
        'remote_pairings' => '461_create_remote_pairings.php',
        'remote_frames' => '461_create_remote_pairings.php',
        'audit_log' => '016_create_audit_log.php',
        'away_periods' => '251_add_two_admin_resets_and_away.php',
        'persons' => '018_create_persons.php',
        'relations' => '020_create_relations.php',
        'tenant_settings' => '025_create_tenant_settings.php',

        // ADR 0005 (Phase B) — explicit profile-to-tenant binding (migration 030).
        // Replaces the implicit `users.tenant_id` FK with a lifecycle-managed row
        // (status: active | invited | suspended). Tenant-scoped so the predicate
        // guard must police every SELECT/UPDATE/DELETE against it.
        'memberships' => '030_create_memberships.php',

        // ADR 0005 (Phase B) — tenant email-domain ownership registry (migration 031).
        // When a profile verifies an email on a registered domain the policy service
        // auto-provisions or auto-approves the corresponding membership.
        'tenant_email_domains' => '031_create_tenant_email_domains.php',

        // WC-2686308f (Phase C) — MCP AI-principal token registry (migration 033).
        // Long-lived machine/service tokens scoped to a tenant; tenant isolation
        // is enforced on listing and revocation by binding profile_id + tenant_id
        // (re-keyed from user_id by migration 040).
        'mcp_tokens' => '033_create_mcp_tokens.php',

        // WC-b-device-tokens (Phase B) — registered-device credential registry
        // (migration 044). Native-client enrollments scoped to profile_id +
        // tenant_id; list/revoke bind both, so the predicate guard must police it.
        'devices' => '044_create_devices.php',

        // WC-f-sessions-table (Phase F) — interactive login-session registry
        // (migration 045). Scoped to profile_id + tenant_id; list/revoke bind
        // both, so the predicate guard must police every query against it.
        'sessions' => '045_create_sessions.php',

        // WC-e6287 (Phase F) — per-tenant identity-provider (SSO/OIDC) registry
        // (migration 048). Each tenant configures its own providers; every query
        // binds tenant_id so a tenant can only see/manage its own configs.
        'identity_providers' => '048_create_identity_providers.php',

        // WC-ent — operator-granted per-tenant entitlements (migration 051):
        // capabilities/limits the platform owner sets per tenant to sell tiers.
        // The operator API writes cross-tenant (system gated) but still binds the
        // target tenant_id on every statement, so the predicate guard polices it.
        'tenant_entitlements' => '051_create_tenant_entitlements.php',

        // WC-storage — per-tenant storage backend config (migration 053): an
        // S3-compatible bucket a tenant owns, used only when it also holds the
        // storage.custom_backend entitlement. Every query binds tenant_id.
        'tenant_storage_config' => '053_create_tenant_storage_config.php',

        // WC-plans — which subscription plan a tenant is on (migration 055).
        // tenant_id is the PK; applying a plan materialises its entitlement
        // bundle into tenant_entitlements (ADR 0010). Every query binds tenant_id.
        // (plans / plan_entitlements are global catalogs with no tenant_id,
        // unregistered like `permissions`.)
        'tenant_plan' => '055_create_plans.php',

        // WHIT-932 — add-on packs a workspace holds beside its tier, and the
        // distinct customers it served each month. Every query binds tenant_id.
        'tenant_plan_addons' => '241_create_tenant_plan_addons.php',
        // WHIT-2186: the workspaces a private plan is offered to.
        'plan_offers' => '524_create_plan_offers.php',
        'tenant_monthly_customers' => '242_create_tenant_monthly_customers.php',

        // WHIT-941 — calendar and bookings (ADR 0017). Every query binds
        // tenant_id; the two token lookups (feed, manage link) are reasoned
        // ignores that read the tenant from the row they find.
        'calendar_staff' => '247_create_calendar.php',
        'calendar_working_hours' => '247_create_calendar.php',
        'calendar_events' => '247_create_calendar.php',
        'calendar_services' => '248_create_calendar_bookings.php',
        'calendar_service_staff' => '248_create_calendar_bookings.php',
        'calendar_bookings' => '248_create_calendar_bookings.php',
        // WHIT-1173: the services of a booking of several, back to back.
        'calendar_booking_services' => '302_create_calendar_booking_services.php',
        // WHIT-1334: the walk-in queue at the front desk (design section 35).
        'calendar_walkins' => '338_create_calendar_walkins.php',
        // WHIT-1412: what each live booking holds, kept by triggers (design section 39, AP.11).
        'calendar_holds' => '360_create_calendar_holds.php',
        'calendar_booking_reminders' => '361_create_calendar_booking_reminders.php',
        'calendar_no_show_resets' => '364_add_calendar_attendance.php',
        'calendar_commission_rates' => '340_create_calendar_commission_rates.php',
        'calendar_commission_closes' => '342_create_calendar_commission_closes.php',
        'calendar_commission_close_lines' => '342_create_calendar_commission_closes.php',
        // Design 3.3: rooms a service needs, filtered by branch.
        'calendar_resources' => '365_create_calendar_resources.php',
        'calendar_service_resources' => '365_create_calendar_resources.php',
        'calendar_booking_resources' => '366_create_calendar_booking_resources.php',
        'calendar_busy_check_failures' => '367_add_calendar_staff_and_time.php',
        'calendar_waitlist' => '369_create_calendar_waitlist.php',
        'calendar_waitlist_offers' => '369_create_calendar_waitlist.php',
        'calendar_service_forms' => '370_create_calendar_intake_forms.php',
        'calendar_intake_links' => '370_create_calendar_intake_forms.php',
        'calendar_visit_notes' => '371_create_calendar_visit_records.php',
        'calendar_visit_corrections' => '371_create_calendar_visit_records.php',
        'calendar_visit_files' => '371_create_calendar_visit_records.php',
        'calendar_plans' => '372_create_calendar_plans.php',
        'calendar_plan_steps' => '372_create_calendar_plans.php',
        'calendar_plan_templates' => '372_create_calendar_plans.php',
        // Design 3.5: each person's own calendar view choices (CV.2, CV.4).
        'calendar_outside_syncs' => '504_create_calendar_outside_syncs.php',
        'calendar_view_preferences' => '278_create_calendar_view_preferences.php',
        'calendar_event_people' => '284_extend_calendar_events.php',
        // Shared calendars (WHIT-1565, design section 49). Every query binds tenant_id.
        'calendar_shared_categories' => '422_create_shared_calendars.php',
        'calendar_shared_events' => '422_create_shared_calendars.php',

        // WHIT-953 — contacts and their spreadsheet imports (design 3.3 A8).
        // Every query binds tenant_id.
        'contacts' => '261_create_contacts.php',
        'import_jobs' => '331_create_import_jobs.php',
        'import_job_changes' => '331_create_import_jobs.php',
        // WHIT-1585: what a Bring in from… import already brought in.
        'import_source_links' => '430_create_import_source_links.php',

        // WHIT-954 — the workspace's own fields and their values (A9).
        'custom_field_definitions' => '263_create_custom_fields.php',
        'custom_field_values' => '263_create_custom_fields.php',
        // Messages (ADR 0016, WHIT-938): conversations with customers, their
        // messages, web chat visitors and the per-workspace settings. Every
        // query binds tenant_id. The public chat and inbound webhook routes find
        // the workspace from its slug first, then bind it like any other read.
        'conversations' => '243_create_conversations_and_messages.php',
        'messages' => '243_create_conversations_and_messages.php',
        'conversation_contacts' => '289_one_conversation_per_customer.php',
        'webchat_visitors' => '245_create_webchat_and_messaging_settings.php',
        // Team chat (CH.1, CH.2): a team chat and its people and agents.
        'chats' => '253_create_team_chat.php',
        'chat_members' => '253_create_team_chat.php',
        // Guests from other workspaces and customers in a conversation on an
        // order or any record (MK10, WHIT-1594). tenant_id is the OWNER; a guest's
        // own list is read by profile (ChatGuests, annotated).
        'chat_participants' => '436_create_chat_participants.php',
        // Core's copy of plugins' lists for private chats (WHIT-1741).
        'chat_lists' => '469_create_chat_lists.php',
        'chat_list_people' => '469_create_chat_lists.php',
        // Groups made from those lists, and the workspace's limits (WHIT-1742).
        'private_chats' => '470_create_private_chats.php',
        'private_chat_people' => '470_create_private_chats.php',
        'private_chat_settings' => '470_create_private_chats.php',
        'private_chat_staff' => '471_add_private_direct_chats.php',
        'private_chat_stopped' => '472_add_private_chat_safety.php',
        'private_chat_reports' => '472_add_private_chat_safety.php',
        'private_chat_report_lines' => '472_add_private_chat_safety.php',
        'private_chat_kept_words' => '472_add_private_chat_safety.php',
        'chat_list_invites' => '475_add_chat_list_invites.php',
        // In-app messages for the phone and desktop apps; tenant 0 is the operator's (WHIT-1605).
        'app_messages' => '443_create_app_messages.php',
        'splashes' => '484_create_splashes.php',
        'splash_roles' => '484_create_splashes.php',
        'splash_answers' => '484_create_splashes.php',
        // The public events the phone and desktop apps pull, kept a week (WHIT-1600).
        'device_events' => '442_create_device_events.php',
        // Which error each reference a person was shown belongs to (WHIT-1761); null outside any workspace.
        'error_references' => '477_create_error_references.php',
        // One chat (UC.1): each person's pins and read marks on any conversation.
        'chat_person_state' => '281_create_chat_person_state.php',
        // Reactions on chat messages (UC.9).
        'chat_message_reactions' => '282_add_chat_message_parts.php',
        // Each person's keywords and status in a workspace (WHIT-1499).
        'chat_profile_settings' => '397_add_chat_status_and_quiet_hours.php',
        // What a person put off in Chat: saved messages, messages to send later, drafts (WHIT-1500).
        'chat_saved' => '398_create_chat_later.php',
        'chat_scheduled' => '398_create_chat_later.php',
        'chat_drafts' => '398_create_chat_later.php',
        // The addresses other programs post to a channel with (WHIT-1501).
        'chat_webhooks' => '399_create_chat_webhooks.php',
        // What was found at the links people wrote in Chat (WHIT-1502).
        'chat_link_previews' => '400_create_chat_link_previews.php',
        'chat_reminders' => '401_create_chat_reminders.php',
        // The Whity events each channel posts (WHIT-1504).
        'chat_channel_events' => '402_create_chat_channel_events.php',
        // The workspace a person last chose for an all-workspaces app (WHIT-1532).
        'mcp_workspace_choices' => '414_create_mcp_workspace_choices.php',
        'acc_invoice_sends' => '415_create_accounting_invoice_sends.php',
        // The threads each person follows, and how far they read them (WHIT-1498).
        'chat_thread_follows' => '396_add_chat_threads_and_unread.php',
        // Who has Whity open now (WHIT-1495).
        'chat_presence' => '392_add_live_chat.php',
        // Files, photos and voice sent in Chat (UC.10).
        'chat_attachments' => '279_create_chat_attachments.php',
        'stored_files' => '298_create_stored_files.php',
        'stored_file_places' => '531_keep_where_files_are.php',
        // The usage ledger and stored bytes (section 33 §5, WHIT-1325).
        'usage_ledger' => '332_create_usage_ledger.php',
        'tenant_storage_usage' => '333_create_tenant_storage_usage.php',
        // Who owns each workspace (WHIT-1169).
        'workspace_owners' => '300_create_workspace_owners.php',
        // Offers to hand a workspace over or co-own it (WHIT-1170).
        'workspace_ownership_offers' => '301_create_workspace_ownership_offers.php',
        // Read across workspaces only by the hourly sweep, annotated there (WHIT-1367).
        'workspace_exports' => '473_create_workspace_exports.php',
        // Votes in chat polls (UC.5).
        'chat_poll_votes' => '280_create_chat_poll_votes.php',
        // Bots and blocked senders (UC.4, UC.12).
        'chat_bots' => '283_create_chat_bots_and_blocking.php',
        'chat_blocked_senders' => '283_create_chat_bots_and_blocking.php',
        // Code plugins switched on per workspace (WHIT-1122).
        'tenant_code_plugins' => '287_create_tenant_code_plugins.php',
        // Cash payments for paid plugin plans (WHIT-1153).
        'plugin_cash_payments' => '296_create_plugin_cash_payments.php',

        // WC-affiliates — which workspace an affiliate referred (migration 154).
        // The referral is the only affiliate table carrying a tenant: it says
        // which workspace a referrer brought, which is tenant data. `affiliates`,
        // `affiliate_commissions` and `affiliate_payouts` are about a party
        // outside any tenant and carry no tenant_id, like `plans` and
        // `promotions` — which workspace produced a commission is one join
        // through here, where the predicate belongs.
        'affiliate_referrals' => '154_create_affiliates.php',

        // Promotions — who took which early bird, offer or promo code, and what
        // it was worth (migration 141). The LEDGER is tenant-owned and every
        // query binds tenant_id; `promotions` and `promotion_plans` are global
        // catalogues with no tenant_id, unregistered for the same reason
        // `plans` and `plan_entitlements` are.
        //
        // Registering it is not bookkeeping: this table answers "why is this
        // tenant paying less than list price", and a query that forgot its
        // tenant predicate would answer it with somebody else's commercial
        // terms.
        'promotion_redemptions' => '141_create_promotions.php',

        // Billing records (migrations 142 and 143). Registering these is not
        // bookkeeping — it is the point. `invoices` answers "what does this
        // tenant owe", `payment_transactions` answers "what have they paid",
        // and a query that forgot its tenant predicate would answer either
        // with somebody else's money. The predicate guard is what stops that
        // from being a code-review responsibility.
        //
        // `invoice_lines` and `payment_methods` carry tenant_id DENORMALISED
        // from their parent, so a read of either is policed directly instead
        // of trusting a join — the same trade `document_artifacts`,
        // `notification_deliveries` and `entity_tags` above already make.
        'invoices' => '142_create_invoices.php',
        'invoice_lines' => '142_create_invoices.php',
        'payment_transactions' => '143_create_payment_transactions.php',
        'payment_methods' => '143_create_payment_transactions.php',

        // Per-device licensing (migration 146). NOT `devices` — that name
        // belongs to auth (migration 044: trusted browsers and device
        // credentials). A row here is hardware with a serial that somebody pays
        // for, which is a different thing that happens to share a word.
        //
        // `device_activation_codes` carries tenant_id even though the code
        // itself is globally unique, because a redemption has to resolve the
        // tenant FROM the code rather than be told it: an end user or student
        // may redeem, and a tenant hint accepted from an untrusted caller is
        // how one customer's code gets applied to another's account.
        // `device_activation_redemptions` denormalises tenant_id from its
        // parent for the same reason the invoice tables above do — so a read is
        // policed directly instead of trusting a join.
        'licensed_devices' => '146_create_licensed_devices.php',
        'device_activation_codes' => '146_create_licensed_devices.php',
        'device_activation_redemptions' => '146_create_licensed_devices.php',

        // Editor M2 — written documents for the block editor (migration 160):
        // templates, letters, reports, notes and wiki pages, the draft's blocks
        // stored as the WhityDocument contract's JSON. Visibility columns
        // (scope, required_permission, owner_ou_id) filtered by DocumentAccessPolicy.
        // They replaced the old designer's document_templates and
        // document_blocks, dropped by migration 165.
        'document_sources' => '160_create_document_sources.php',
        // Editor M3: images and files placed in those documents (migration
        // 161). Bound to their document; read only through it.
        'document_source_files' => '161_create_document_source_files.php',
        'document_source_versions' => '162_create_document_source_versions.php',
        // Editor M4d: the workspace's own document themes (migration 170, E.44).
        'document_themes' => '170_create_document_themes.php',
        // Editor M5: suggestions and comment threads on those documents
        // (migrations 183-185, E.4, E.6, E.29). document_comments carries the
        // tenant denormalised from its thread, so a read binds it directly.
        'document_suggestions' => '183_create_document_suggestions.php',
        'document_comment_threads' => '184_create_document_comment_threads.php',
        'document_comments' => '185_create_document_comments.php',
        'document_agent_requests' => '252_create_document_agent_requests.php',
        // Editor M7: saved blocks, their insert-only versions, and which
        // documents use them (migrations 260 and 265, E.21-E.24, E.38).
        'saved_blocks' => '260_create_saved_blocks.php',
        'saved_block_versions' => '260_create_saved_blocks.php',
        'saved_block_uses' => '265_create_saved_block_uses.php',
        // Whity Builder (WHIT-760): a workspace's own plugins as published
        // manifest versions, the live pointer, and the permission slugs they
        // declare (migration 164).
        'plugin_manifest_versions' => '164_create_tenant_plugin_manifests.php',
        'tenant_plugins' => '164_create_tenant_plugin_manifests.php',
        'tenant_plugin_permissions' => '164_create_tenant_plugin_manifests.php',
        'plugin_records' => '168_create_plugin_records.php',
        // WHIT-784: an agent's Ask-first calls, waiting for the person who
        // granted it (migration 176).
        'agent_proposals' => '176_create_agent_proposals.php',
        // WHIT-2274: what an assistant asks the person it acts for (migration 528).
        'agent_questions' => '528_create_agent_questions.php',
        // WHIT-1177: how a person arranged their dashboard, per workspace
        // (migration 303; it replaced home_card_hidden).
        'dashboard_layout' => '303_create_dashboard_layout.php',
        // WHIT-1194: the template a workspace started from and what applying
        // it made, examples marked (migration 305).
        'workspace_template_runs' => '305_create_workspace_templates.php',
        'workspace_template_items' => '305_create_workspace_templates.php',
        // WHIT-1409: the version of each part a template run applied (migration 358).
        'workspace_template_parts' => '358_create_workspace_template_parts.php',
        // WHIT-1225: themes a workspace imported or installed from the store
        // (migration 323). Every query binds tenant_id.
        'themes' => '323_create_themes.php',
        // WHIT-1225 (TH.25): every version of those themes (migration 349).
        // Every query binds tenant_id.
        'theme_versions' => '349_create_theme_versions.php',
        'plugin_core_grants' => '325_create_plugin_core_grants.php',
        // WHIT-1592: who a plugin's jobs act as, per workspace and plugin role.
        'plugin_actors' => '433_create_plugin_actors.php',
        'plugin_document_readers' => '513_create_plugin_document_readers.php',
        // WHIT-838: a plugin's secrets, per workspace (migration 187).
        'plugin_secrets' => '187_create_plugin_secrets.php',

        // WHIT-906: keys that open a plugin's public form. Every query binds tenant_id
        // except PublicFormKeyRepository::findLive(), the anonymous lookup that
        // resolves the tenant from a 256-bit key.
        'public_form_keys' => '217_create_public_form_keys.php',
        // #821: names of workspaces and units in other languages. Every query
        // binds tenant_id; a workspace's own name is stored under its own id.
        'localized_texts' => '225_create_localized_texts.php',
        // WHIT-915: workspace customer sign-up (migration 222). Every query binds
        // tenant_id except the token lookup on the public confirm endpoint, where the
        // 256-bit single-use token is the authority and names its own tenant.
        'workspace_signup_settings' => '222_create_workspace_signup.php',
        'customer_signups' => '222_create_workspace_signup.php',
        // WHIT-995: which plugin starter templates a workspace was seeded with (migration 228).
        'plugin_starter_seeds' => '228_create_plugin_starter_seeds.php',
        // WHIT-997: bulk issuing batches and their items (migration 229).
        'document_issue_batches' => '229_create_document_issue_batches.php',
        'document_issue_batch_items' => '229_create_document_issue_batches.php',
        // WHIT-815: the workspace's agent definitions (migration 180).
        'agents' => '180_create_agents.php',
        // WHIT-816: a person's use of a workspace agent, with their grant (migration 181).
        'agent_assignments' => '181_create_agent_assignments.php',
        // WHIT-812: what an agent did that can still be undone (migration 182).
        'agent_actions' => '182_create_agent_actions.php',
        'plugin_automation_runs' => '175_create_plugin_automation_runs.php',

        // #947 item 1 — issued documents and their stored render output
        // (migration 108). `documents` is the record; `document_artifacts` is
        // the append-only set of immutable rendered files, with the tenant
        // DENORMALISED from the parent document so the predicate guard polices
        // an artifact read directly instead of trusting a join — the same trade
        // `notification_deliveries`, `event_outbox` and `entity_tags` above
        // already make. Every read and write on both binds tenant_id, and the
        // handler additionally row-filters by
        // {@see \Whity\Core\Document\DocumentVisibilityPolicy} (creator, or the
        // tenant-wide documents:read:all grant).
        'documents'          => '108_create_documents.php',
        'document_artifacts' => '108_create_documents.php',
        // What a document's PDF was printed from, beyond its values (#3475).
        'document_print_data' => '530_create_document_print_data.php',

        // #947 item 3 — the document ROUTING engine (migration 112). Four
        // tables, all tenant-owned with an explicit `tenant_id` rather than one
        // inferred through the document: the predicate guard has to be able to
        // police an inbox read and a trail read DIRECTLY, and the inbox query
        // ("my open rows") never joins `documents` at all in its count form.
        // Same trade `notification_deliveries`, `entity_tags` and `event_outbox`
        // above already make.
        //
        // `document_route_events` is the APPEND-ONLY trail
        // ({@see \Whity\Core\Document\Routing\RouteEventRepository} has no
        // update and no delete path), and `document_route_recipients` is the
        // inbox — registered as an #881 source rather than owning a surface of
        // its own.
        'document_routes'            => '112_create_document_routing.php',
        'document_route_steps'       => '112_create_document_routing.php',
        'document_route_events'      => '112_create_document_routing.php',
        'document_route_recipients'  => '112_create_document_routing.php',
        // WHIT-919: the versions of whatever a route travels on.
        'route_subject_versions'     => '226_add_route_send_back_and_versions.php',
        // WHIT-1016: values a person entered at a route step (migration 267).
        'route_step_values'          => '267_add_route_step_inputs.php',
        // WHIT-1712: opinions asked for at a route step, and their notes.
        'route_opinions'             => '465_create_route_opinions.php',
        'route_opinion_notes'        => '465_create_route_opinions.php',
        // WHIT-1862: what a person writes beside the answers while they review.
        'review_notes'               => '489_create_review_notes.php',
        // WHIT-2156: what an applicant is asked about their answers, and says.
        'route_questions'            => '520_create_route_questions.php',
        'route_question_messages'    => '520_create_route_questions.php',
        // WHIT-2200: who last set what "done" means for a task in Taskaat.
        'task_rules_set_by'          => '526_create_task_rules_set_by.php',
        'route_certificates'         => '490_create_route_certificates.php',
        // WHIT-922: signatures, saved drawn signatures and signing confirmations.
        'route_signatures'           => '232_add_route_signatures.php',
        'saved_signatures'           => '232_add_route_signatures.php',
        'signing_challenges'         => '232_add_route_signatures.php',
        // #1729: company stamps and who holds them.
        'company_stamps'             => '336_create_company_stamps.php',
        'company_stamp_holders'      => '336_create_company_stamps.php',
        // WHIT-921: what the engine did when a route reached its finalise step.
        'route_finalisations'        => '234_add_route_finalise.php',

        // #1014 — where a VERDICT sends a document (migration 119). The
        // branching seam migration 112 named and deliberately left unbuilt, keyed
        // by the verdict because that is the condition an editor can draw.
        // Tenant-owned with an explicit `tenant_id` like its four siblings, so
        // the predicate guard polices an edge read directly rather than through
        // a join to the route.
        'document_route_edges'       => '119_add_route_verdicts_and_branching.php',

        // #1032 — what a stage DOES to the world, and every time it tried. Both
        // are tenant-owned and both are read directly (an effect declaration by
        // step, an attempt by document), so the predicate guard polices each on
        // its own rather than through a join to the route.
        'document_route_step_effects'    => '139_create_route_step_effects.php',
        'document_route_effect_attempts' => '139_create_route_step_effects.php',

        // #1027 — reusable, BRANCHING route TEMPLATES (migration 118): the record
        // a node-based flow editor edits, and the two tables that hang off it.
        //
        // The design and the circulation are different records with different
        // lifetimes, exactly as a template (`document_sources`) is a different record from
        // `documents` — so these are three new tables rather than a nullable
        // column on the four above.
        //
        // A template step carries `rule_kind` + `rule_config` and, like
        // `document_route_steps`, has NOWHERE TO PUT A PERSON. That is what makes
        // "one node for a thousand instructors" a property of the schema rather
        // than a convention the editor is trusted to keep: a design authored in
        // March and instantiated in November reaches whoever holds the role in
        // November, because there is no roster to go stale.
        //
        // All three carry `tenant_id` NOT NULL and denormalise it onto the
        // children rather than reaching it through `template_id`, so the
        // predicate guard polices a step and an edge read DIRECTLY instead of
        // trusting a join it cannot see.
        'document_route_templates'      => '120_create_document_route_templates.php',
        'document_route_template_steps' => '120_create_document_route_templates.php',
        'document_route_template_edges' => '120_create_document_route_templates.php',

        // #999 — named USER GROUPS (migration 116). One row per group: a name
        // plus the `rule_kind` + `rule_config` pair that says which people it
        // contains. There is deliberately NO `user_group_members` table beside
        // it: a stored membership list omits the instructor hired last week,
        // still renders, and still reports success, which is the same argument
        // `document_route_steps` above relies on for having nowhere to put a
        // person.
        //
        // Tenant-owned with an explicit `tenant_id` rather than one inferred
        // through anything, so the predicate guard polices a group read
        // DIRECTLY. Every read and write binds it, and a group id from another
        // tenant is reported as absent rather than forbidden — group ids are
        // enumerable integers.
        'user_groups'                => '116_create_user_groups.php',

        // WC-525 — admin-enforced 2FA policy registry (migration 061): tenant/OU/
        // user-scoped rows an admin sets to require 2FA enrollment. Every query
        // binds tenant_id so a policy can never leak across tenants.
        'two_factor_policies' => '061_create_two_factor_policies.php',
        'two_factor_reminders' => '207_create_two_factor_reminders.php',

        // WC-621 — native taxonomy/tagging subsystem (migration 063): tag groups,
        // tags, and polymorphic entity<->tag associations. All three carry
        // tenant_id NOT NULL; every query binds tenant_id so tags never leak
        // across tenants. `entity_tags.tenant_id` is denormalised from the tag's
        // tenant to keep the predicate + reverse-lookup index on one row.
        'tag_groups'  => '063_create_taxonomy_tables.php',
        'tags'        => '063_create_taxonomy_tables.php',
        'entity_tags' => '063_create_taxonomy_tables.php',

        // WC-queue — durable async job queue (migration 065). Each job carries
        // the tenant_id that enqueued it, restored into TenantContext before its
        // handler runs. The QUEUE mechanics (reserve/complete/fail/reclaim) run
        // as system infra across tenants and are annotated @tenant-guard-ignore
        // in JobRepository; the tenant_id column is what makes that restore, and
        // an eventual tenant-scoped jobs API, correct.
        'jobs' => '065_create_jobs.php',

        // WC-event-spine (#154) — durable event spine (migration 066). Both
        // tables carry tenant_id NOT NULL: `domain_events` is the append-only
        // per-tenant log; `event_outbox` denormalises the event's tenant so the
        // relay can scope/keep tenant on one row. The RELAY runs as system infra
        // ACROSS tenants (reserve/mark/reclaim annotated @tenant-guard-ignore in
        // DomainEventStore); append stamps tenant_id from the trusted caller, and
        // each relayed event's origin tenant is restored into TenantContext
        // before any tenant-scoped handler runs — the same model as `jobs`.
        'domain_events' => '066_create_domain_events.php',
        'event_outbox'  => '066_create_domain_events.php',
        // Which listeners are done with an event; the relay's own, like the two above (#3445).
        'event_listener_runs' => '529_create_event_listener_runs.php',

        // WC-scheduler (#a934420e) — the cron-tick scheduled_jobs registry
        // (migration 069). Tenant-scoped CRUD binds tenant_id; the schedule:run
        // tick claims due rows ACROSS tenants (system infra, @tenant-guard-ignore
        // in ScheduledJobRepository) and stamps each enqueue with the row's
        // origin tenant — the same model as `jobs`.
        'scheduled_jobs' => '069_create_scheduled_jobs.php',

        // WC-notifications (#d89dcc2c) — the notification persistence spine
        // (migration 070). `notifications` is the tenant-scoped message/inbox row;
        // `notification_deliveries` is its per-channel attempt log, with the
        // tenant DENORMALISED from the parent notification so the sweep index and
        // predicate guard sit on one row (the same pattern as `event_outbox` /
        // `entity_tags`). Tenant-scoped reads/writes bind tenant_id in
        // NotificationRepository; the eventual relay sweep runs as system infra
        // across tenants (annotated @tenant-guard-ignore in its own slice).
        'notifications'           => '070_create_notifications.php',
        'notification_deliveries' => '070_create_notifications.php',

        // WC-notifications (#c56a6455) — per-user notification preferences
        // (migration 071). One (tenant, profile, type, channel) toggle; every
        // read/write binds tenant_id (+ profile_id for self-scoping). The
        // dispatcher's NotificationPreferenceResolver consults it to filter a
        // recipient's channels (transactional types always bypass).
        'user_notification_preferences' => '071_create_user_notification_preferences.php',

        // WC-notifications (#2aa3411a) — notification templates (migration 072).
        // tenant_id 0 = the global default core set; > 0 = a tenant override.
        // Resolution binds tenant_id (a caller reads its own overrides + the
        // global 0 set); a regular tenant writes only its own rows — the same
        // global-vs-tenant asymmetry as base roles.
        'notification_templates' => '072_create_notification_templates.php',

        // WC-notifications (#d70c6083) — per-tenant sender configuration
        // (migration 073). from/reply-to, transport selection, non-secret config,
        // and the ENCRYPTED provider credentials (write-only over the API). Every
        // read/write binds tenant_id so a tenant only sees/edits its own sender.
        'tenant_notification_settings' => '073_create_tenant_notification_settings.php',

        // WC-723 Door 2 — where a trashed record's PRIOR lifecycle state waits
        // for its restore (migration 089), keyed (tenant_id, data_type,
        // record_id). Core-owned on purpose: a restore that returns a record to
        // the state it actually held must not require every plugin to add a
        // column. `record_id` can carry no FK (the target table varies by data
        // type), so LifecycleStateMemory forgets the row on a hard delete
        // itself. Every read/write binds tenant_id — the key includes a foreign
        // tenant's record ids, so an unscoped lookup would read across tenants.
        'data_type_restore_states' => '089_create_data_type_restore_states.php',

        // The host-owned counters behind Whity\Sdk\Sql\SequenceAllocator
        // (migration 092), keyed (tenant_id, name). Core-owned so a plugin that
        // needs uniquely numbered records ships no table and writes no SQL, and
        // so the read-then-write allocation race is impossible in ONE place
        // rather than avoidable in N. tenant_id is a real column with a real
        // cascade precisely so this guard polices it: one tenant's `invoice`
        // counter must not be advanceable by naming it from another tenant.
        // A platform-wide counter is the system tenant's (id 0) counter, which
        // keeps one storage shape rather than a second, unpoliceable global one.
        'sequence_counters' => '092_create_sequence_counters.php',

        // WC-i18n — per-tenant translation overrides (migration 081).
        // Translations are global-scoped (tenant_id NULL = system defaults) but
        // also support tenant-specific overrides (tenant_id > 0). Every query
        // accessing tenant overrides binds tenant_id so a tenant only sees/edits
        // its own customizations; system defaults are accessible globally.
        'translations' => '081_create_language_tables.php',

        // WHIT-417 — pending invitations into a tenant (migration 096). Unlike
        // `password_resets`, which is global because a credential belongs to a
        // person, an invitation is the ISSUING TENANT'S decision to extend
        // access and carries that tenant's role and OU — so it is tenant-owned
        // and every administrator-facing read/write binds tenant_id. The two
        // token-driven statements run on the public accept endpoint, where
        // there is no tenant context, and carry an explicit guard annotation.
        'invitations' => '096_create_invitations.php',

        // #822 — the tenant's own organizational-unit TYPE vocabulary
        // (migration 102): the campus/faculty/department (or region/branch/team)
        // levels its tree is made of. Tenant-owned precisely because that
        // vocabulary is not universal — a university tenant and a hospital
        // tenant hold different levels in one install — so every read and write
        // binds tenant_id, and the LEFT JOIN the OU list uses to expose a unit's
        // type joins on `ou_types.tenant_id = organizational_units.tenant_id`
        // rather than on the id alone.
        'ou_types' => '102_create_ou_types.php',

        // #978 (#947 item 5) — the document organizer's per-user collections
        // (migration 114). Tenant-owned AND profile-owned: a collection is one
        // person's filing of documents inside ONE tenant, so every read binds
        // tenant_id AND profile_id and the guard polices the first of those.
        // The item table carries its own tenant_id for the same reason
        // `document_artifacts` does — the membership join must be verifiable
        // here, not inferred from the collection it hangs off.
        'document_collections' => '114_create_document_collections.php',
        'document_collection_items' => '114_create_document_collections.php',

        // #1036 — the QR code printed on a document, and the append-only record
        // of it being scanned (migration 122). Tenant-owned like everything else
        // that hangs off `documents`, with ONE statement in the subsystem that
        // arrives without a tenant to bind: the PUBLIC verification lookup, which
        // is entered by an anonymous stranger holding a piece of paper and whose
        // 256-bit token IS the tenant selector. It carries an explicit guard
        // annotation, exactly as `invitations` does above and for the same
        // reason — and every read the handler makes AFTER it binds the tenant_id
        // that lookup returned.
        'document_qr_tokens' => '122_create_document_qr_tracking.php',
        'document_qr_scans' => '122_create_document_qr_tracking.php',

        // #1070 — the tenant's own period vocabulary, the periods themselves,
        // and the append-only record of each being sealed or unsealed
        // (migration 126). All three are tenant-owned without exception: a
        // period vocabulary is the clearest case of tenant data there is (two
        // tenants in one install slice time into words with nothing in common),
        // and there is no public or cross-tenant read anywhere in the subsystem
        // — nothing here is reachable without a bound tenant, so no statement
        // carries a guard annotation.
        'time_window_types' => '126_create_time_windows.php',
        'time_windows' => '126_create_time_windows.php',
        'time_window_state_events' => '126_create_time_windows.php',

        // Tenant-authored FORMS, their fields, and the submissions made against
        // them (migration 127). All three carry `tenant_id` NOT NULL and
        // denormalise it onto the children rather than reaching it through
        // `form_id`, so the predicate guard polices a field read and a submission
        // read DIRECTLY instead of trusting a join it cannot see — the same
        // choice migration 120's three tables make.
        //
        // A submission is the sharpest case in the set. Its `data` column holds
        // whatever a person typed into a form their employer wrote, which is as
        // tenant-private as anything in this schema gets, and the row also points
        // at a `documents` row that carries its own tenant scoping. Two scoping
        // mechanisms that could disagree is exactly one too many, so the
        // submission binds its own `tenant_id` on every read and never infers one
        // from the document it names.
        //
        // ONE EXCEPTION, ADDED BY MIGRATION 132 AND WORTH READING BEFORE THE
        // NEXT ONE IS PROPOSED. `forms` may carry an opt-in PUBLIC SLUG, and
        // {@see \Whity\Core\Form\FormRepository::findByPublicSlug()} reads by
        // that slug with NO tenant predicate. It is not a gap in the scoping —
        // it is the read that ESTABLISHES the tenant, on a path where the caller
        // has no account and therefore no tenant for the middleware to resolve.
        // Every alternative source (an X-Tenant-Id header, a query parameter,
        // the Host header) is a value the anonymous caller chooses, so reading
        // one would let a stranger aim a public form at an organisation that
        // never published a link.
        //
        // It is safe because the slug is 256 random bits under a GLOBAL partial
        // unique index, so it names exactly one row; and it is bounded because
        // it is the ONLY unpredicated statement in the subsystem — everything
        // {@see \Whity\Api\PublicFormsApiHandler} does afterwards binds the
        // tenant_id that lookup returned. It carries an explicit
        // `@tenant-guard-ignore` annotation, exactly as
        // `document_qr_tokens` and `invitations` do for the same shape.
        //
        // `form_fields` and `form_submissions` gain NO exception: the public
        // handler reads fields and writes a submission with the resolved tenant
        // bound like any other caller.
        'forms' => '127_create_forms.php',
        'form_fields' => '127_create_forms.php',
        'form_submissions' => '127_create_forms.php',
        // `form_uploads` (migration 133) — the staging record for a file attached
        // to a `file` answer. Tenant-owned without qualification: the CLAIM that
        // turns an upload into evidence binds `tenant_id`, `form_id`, the
        // uploader and `claimed_at IS NULL` in ONE conditional UPDATE, and that
        // predicate is the reason a storage key naming another tenant's object
        // cannot become a `document_artifacts` row on this tenant's document.
        //
        // ONE EXCEPTION, and it is an operator job rather than a request path.
        // {@see \Whity\Core\Form\FormUploadRepository::sweepUnclaimed()} deletes
        // unclaimed uploads across every tenant, because it is a scheduled job with
        // no session and therefore no tenant to bind; narrowing it would leave
        // every tenant but one accumulating orphaned objects forever. Both of its
        // statements carry `@tenant-guard-ignore` with that reason. What makes it
        // safe is `claimed_at IS NULL AND created_at < cutoff`: a row in that
        // state is unreachable by construction, since the only path that could
        // ever reference it is the claim, which refuses a claimed row.
        'form_uploads' => '133_create_form_uploads.php',
        // `form_drafts` (migration 210) — one person's unsent answers. Every statement
        // binds the tenant and the profile.
        'form_drafts' => '210_create_form_drafts.php',
        // `form_submission_changes` (migration 511) — changes to a returned submission that its
        // sender has not sent yet. Every statement binds the tenant.
        'form_submission_changes' => '511_create_form_submission_changes.php',
        // `form_draft_reminders` (migration 476) — who was reminded about a form they did
        // not finish. The scheduled run and the email's stop link are marked; the rest bind the tenant.
        'form_draft_reminders' => '476_create_form_draft_reminders.php',
        // `form_guided_runs` (migration 463) — who was given which version of a form
        // while it tests the guided way. Every statement binds the tenant.
        'form_guided_runs' => '463_create_form_guided_test.php',
        // `plugin_document_links` (migration 214, SDK 1.63) — which plugin issued
        // each document. Every statement binds `tenant_id` and the plugin slug,
        // so one plugin's tracking never answers for another plugin's document.
        'plugin_document_links' => '214_create_plugin_document_links.php',
        // Convening (migrations 130/131/134) — deliberative bodies, who sits on
        // them, their meetings, the agenda each meeting carries, the decisions
        // taken, who was invited, and who actually turned up. All seven are
        // tenant-owned without exception, and none of them has a public or
        // cross-tenant read anywhere: a body is a tenant's own governance
        // structure, and even the invitation reply — the one act performed by
        // somebody who may hold no permission at all — resolves the invitation
        // through the caller's own bound tenant. No statement in the subsystem
        // carries a guard annotation, which is the property to preserve rather
        // than a coincidence to note.
        'convening_bodies' => '130_create_convening.php',
        'convening_body_members' => '130_create_convening.php',
        'meetings' => '130_create_convening.php',
        'meeting_agenda_items' => '130_create_convening.php',
        'meeting_decisions' => '130_create_convening.php',
        'meeting_invitations' => '130_create_convening.php',
        // Attendance is a SEPARATE table from invitations rather than a column
        // on one, because somebody attends who was never invited and an
        // attendance expressed as an invitation's column has nowhere to put
        // them. Migration 134 carries the full argument. Its one read joins the
        // invitations, and that join binds the tenant on BOTH sides — a
        // profile-only join condition would be satisfiable by another tenant's
        // invitation row.
        'meeting_attendees' => '134_create_meeting_attendance.php',
        // Web push: one browser per person per workspace (WHIT-1073).
        'push_subscriptions' => '276_create_push_subscriptions.php',
        // MCP idempotency keys (WHIT-931). Its one cross-tenant statement is
        // the retention prune, marked for the guard.
        'mcp_call_keys' => '308_create_mcp_call_keys.php',
        // What Whity asked in an AI app's chat (WHIT-2352); pruned the same way.
        'mcp_chat_questions' => '539_create_mcp_chat_questions.php',
        // Inventory (WHIT-1232, design section 31). Every query binds tenant_id;
        // inv_moves is append-only (a trigger refuses UPDATE and DELETE).
        'inv_units' => '317_create_inventory_items.php',
        'inv_categories' => '317_create_inventory_items.php',
        'inv_items' => '317_create_inventory_items.php',
        'inv_variants' => '317_create_inventory_items.php',
        'inv_item_units' => '317_create_inventory_items.php',
        'inv_barcodes' => '317_create_inventory_items.php',
        'inv_locations' => '318_create_inventory_stock_ledger.php',
        'inv_moves' => '318_create_inventory_stock_ledger.php',
        'inv_levels' => '318_create_inventory_stock_ledger.php',
        'inv_reasons' => '320_create_inventory_operations.php',
        'inv_operations' => '320_create_inventory_operations.php',
        'inv_operation_lines' => '320_create_inventory_operations.php',
        'inv_reorder_rules' => '320_create_inventory_operations.php',
        'inv_orders' => '321_create_inventory_orders.php',
        'inv_order_lines' => '321_create_inventory_orders.php',
        'inv_supplier_items' => '321_create_inventory_orders.php',
        'inv_lots' => '337_create_inventory_lots.php',
        'inv_costs' => '354_add_stock_costs_and_stock_in_books.php',
        'sales_quotes' => '330_create_sales_quotes.php',
        'sales_quote_lines' => '330_create_sales_quotes.php',
        'sales_quote_conversions' => '330_create_sales_quotes.php',
        'sales_orders' => '427_create_sales_orders.php',
        'sales_order_lines' => '427_create_sales_orders.php',
        'sales_deliveries' => '428_create_sales_deliveries_and_reservations.php',
        'sales_delivery_lines' => '428_create_sales_deliveries_and_reservations.php',
        'inv_reservations' => '428_create_sales_deliveries_and_reservations.php',
        'sales_order_invoice_lines' => '429_add_sales_order_invoicing.php',
        'crm_pipelines' => '374_create_crm_pipeline.php',
        'crm_stages' => '374_create_crm_pipeline.php',
        'crm_lost_reasons' => '374_create_crm_pipeline.php',
        'crm_deals' => '374_create_crm_pipeline.php',
        'crm_deal_contacts' => '374_create_crm_pipeline.php',
        'crm_deal_moves' => '374_create_crm_pipeline.php',
        'crm_activities' => '376_create_crm_activities.php',
        'crm_leads' => '378_create_crm_leads.php',
        // Loyalty (WHIT-1522, design section 45 §11). ONE unpredicated read, with an
        // explicit `@tenant-guard-ignore`: LoyaltyAccounts::due() lists, for the
        // hourly job, the accounts with something past its last day in any
        // workspace; what it then writes binds each one's own.
        'loy_programs' => '412_create_loyalty.php',
        'loy_rewards' => '412_create_loyalty.php',
        'loy_accounts' => '412_create_loyalty.php',
        'loy_entries' => '412_create_loyalty.php',
        // Referrals (WHIT-1551). Every query binds tenant_id.
        'referral_settings' => '420_create_referrals.php',
        'referral_codes' => '420_create_referrals.php',
        'referral_attributions' => '420_create_referrals.php',
        'referral_events' => '420_create_referrals.php',
        // Time log (WHIT-1466, design section 44 §6). Every query binds tenant_id.
        'time_codes' => '381_create_time_log.php',
        'time_entries' => '381_create_time_log.php',
        // KPIs (WHIT-1511, design section 48 §7). Every query binds tenant_id,
        // except the nightly count's list of workspaces to count.
        'kpis' => '446_create_kpis.php',
        'kpi_targets' => '446_create_kpis.php',
        'kpi_values' => '446_create_kpis.php',
        // Goals (WHIT-1512, design section 48 §3, §7). Every query binds tenant_id,
        // except the daily snapshot's list of workspaces with open goals.
        'goals' => '458_create_goals.php',
        'goal_updates' => '458_create_goals.php',
        'goal_snapshots' => '459_create_goal_snapshots.php',
        // KPI period calendars (#2863). Every query binds tenant_id.
        'kpi_period_calendars' => '448_add_kpi_period_calendars_and_ou_scope.php',
        'kpi_periods' => '448_add_kpi_period_calendars_and_ou_scope.php',
        // AI model usage (WHIT-1631). Every query binds tenant_id.
        'ai_usage' => '447_create_ai_usage.php',
        // AI apps people connected over MCP (WHIT-1670). Every query binds tenant_id.
        'mcp_connected_apps' => '460_create_mcp_connected_apps.php',
        // Proposals (WHIT-1472, design section 44 §4, §9). Every query binds tenant_id;
        // published option versions and price checks never change (triggers).
        'prop_catalogs' => '382_create_proposal_catalog.php',
        'prop_groups' => '382_create_proposal_catalog.php',
        'prop_options' => '382_create_proposal_catalog.php',
        'prop_option_versions' => '382_create_proposal_catalog.php',
        'prop_option_links' => '382_create_proposal_catalog.php',
        'prop_templates' => '382_create_proposal_catalog.php',
        'prop_price_entries' => '386_create_proposal_price_book.php',
        'prop_price_checks' => '386_create_proposal_price_book.php',
        'prop_option_costs' => '386_create_proposal_price_book.php',
        'prop_rates' => '387_create_proposals.php',
        'prop_proposals' => '387_create_proposals.php',
        'prop_phase_quotes' => '387_create_proposals.php',
        'prop_proposal_items' => '387_create_proposals.php',
        'prop_credit_uses' => '387_create_proposals.php',
        'prop_hour_suggestions' => '389_add_proposal_rate_working.php',
        'prop_setup_links' => '391_add_proposal_guided_setup.php',
        // Accounting (WHIT-1318, design section 32). Every query binds tenant_id;
        // acc_entries and acc_lines are append-only (a trigger refuses UPDATE and DELETE).
        'acc_books' => '344_create_accounting_chart.php',
        'acc_accounts' => '344_create_accounting_chart.php',
        'acc_journals' => '344_create_accounting_chart.php',
        'acc_fiscal_years' => '344_create_accounting_chart.php',
        'acc_periods' => '344_create_accounting_chart.php',
        'acc_entries' => '345_create_accounting_ledger.php',
        'acc_lines' => '345_create_accounting_ledger.php',
        'acc_balances' => '345_create_accounting_ledger.php',
        'acc_manual_entries' => '345_create_accounting_ledger.php',
        'acc_manual_entry_lines' => '345_create_accounting_ledger.php',
        'acc_tax_codes' => '350_create_accounting_invoices.php',
        'acc_invoices' => '350_create_accounting_invoices.php',
        'acc_invoice_lines' => '350_create_accounting_invoices.php',
        'acc_allocations' => '350_create_accounting_invoices.php',
        'acc_payments' => '351_create_accounting_payments.php',
        // The data feed's deleted rows, kept 90 days (WHIT-1469, design section 43 §5.3).
        'feed_deletions' => '383_add_data_feed_change_tracking.php',
        // Feed keys and their daily use (WHIT-1470, design section 43 §6.1). ONE
        // unpredicated read: FeedKeys::findBySecret() finds a key by its hash
        // before any workspace is known, the key's row naming it; it carries an
        // explicit `@tenant-guard-ignore` annotation.
        'feed_keys' => '384_create_feed_keys.php',
        'feed_usage_daily' => '385_create_feed_usage_daily.php',
        // API keys and their daily use (WHIT-1497, design section 46 §3). ONE
        // unpredicated read, ApiKeys::findBySecret(), for the same reason as
        // the feed's: the key's own row names the workspace.
        'print_pair_codes' => '516_create_print_computers.php',
        'print_computers' => '516_create_print_computers.php',
        'print_printers' => '516_create_print_computers.php',
        'print_printer_roles' => '516_create_print_computers.php',
        'print_printer_plugins' => '516_create_print_computers.php',
        'print_jobs' => '517_create_print_jobs.php',
        'api_keys' => '393_create_api_keys.php',
        'api_key_usage_daily' => '394_create_api_key_usage_daily.php',
        // Problem reports (WHIT-2180). Each read or delete across workspaces has an
        // explicit `@tenant-guard-ignore`: what was passed on to the platform
        // administrators, a deleted person's own, and the clean-up.
        'problem_reports' => '536_create_problem_reports.php',
        'problem_report_answers' => '536_create_problem_reports.php',
        // Customers' payments (WHIT-1518, design section 45 §7.1). TWO
        // unpredicated statements, each with an explicit `@tenant-guard-ignore`:
        // Gateways::workspaceFor() finds the workspace a provider's notification
        // is for, and PaymentStore::needingAttention() finds the sweep's work in
        // every workspace, as the job queue does.
        'pay_gateways' => '405_create_payment_intents.php',
        'pay_intents' => '405_create_payment_intents.php',
        'pay_events' => '405_create_payment_intents.php',
        'pay_refunds' => '405_create_payment_intents.php',
        // Outgoing webhooks and what they were sent (WHIT-1505, design section 46
        // §4). TWO unpredicated statements, each with an explicit
        // `@tenant-guard-ignore`: WebhookStore::claim() takes the next webhook
        // with something to send in any workspace, as the job queue does, and
        // prune() deletes log rows older than 30 days everywhere.
        'webhook_subscriptions' => '403_create_webhook_subscriptions.php',
        'webhook_deliveries' => '404_create_webhook_deliveries.php',
        // Connections to outside products, their links, jobs and log (WHIT-1583,
        // design section 46 §5, §6.1). TWO unpredicated statements, each with an
        // explicit `@tenant-guard-ignore`: ConnectionStore::due() finds the sync
        // jobs due in any workspace, as the job queue does, and prune() deletes
        // log rows older than 30 days everywhere.
        'connections' => '424_create_connections.php',
        'external_links' => '425_create_external_links.php',
        'connection_sync_jobs' => '426_create_connection_sync.php',
        'connection_sync_log' => '426_create_connection_sync.php',
        'connection_sync_sending' => '502_create_connection_sync_sending.php',
        // A vendor's place on a platform and its applications (WHIT-1519, design
        // section 45 §4). Its own `tenant_id`, and the `platform_id` the
        // platform's owner reads it by: see PlatformSharedTables.
        'platform_vendors' => '406_create_platforms.php',
        'platform_applications' => '406_create_platforms.php',
        'platform_subscriptions' => '413_create_platform_subscriptions.php',
        // The history of every record that goes through states (WHIT-1520, MK.10).
        'state_changes' => '408_create_state_changes.php',
        // What a business sells and when it is open (WHIT-1520, design section 45 §6.1).
        'cat_addon_groups' => '409_create_catalogue.php',
        'cat_addons' => '409_create_catalogue.php',
        'cat_categories' => '409_create_catalogue.php',
        'cat_listing_groups' => '409_create_catalogue.php',
        'cat_listings' => '409_create_catalogue.php',
        'cat_media' => '409_create_catalogue.php',
        'opening_hours' => '409_create_catalogue.php',

        // WHIT-1520: coupons and offers on what a workspace sells, and who used
        // them. The operator's `promotions` above are something else.
        'promo_rules' => '410_create_shop_promotions.php',
        'promo_redemptions' => '410_create_shop_promotions.php',
        // A workspace's earlier @handles, held 90 days (design section 36,
        // HD.4). ONE unpredicated read: Handles::heldBy() resolves an old
        // handle to the workspace still holding it, the same shape as the
        // tenants registry lookup by slug it extends, and returns an id only;
        // it carries an explicit `@tenant-guard-ignore` annotation.
        'tenant_handle_history' => '356_create_tenant_handle_history.php',
    ];

    /**
     * The tenant-owned table names.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::TABLES);
    }

    /**
     * Whether the given table carries a `tenant_id` column and must therefore
     * bind a tenant predicate on every SELECT/UPDATE/DELETE.
     */
    public static function isTenantOwned(string $table): bool
    {
        return array_key_exists(strtolower($table), self::TABLES);
    }
}
