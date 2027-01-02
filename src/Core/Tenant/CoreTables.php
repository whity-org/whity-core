<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

/**
 * Single source of truth for EVERY table whity-core's own migrations create
 * (WC-723).
 *
 * Why this exists alongside {@see TenantOwnedTables}
 * -------------------------------------------------
 * Those two lists answer different questions and neither substitutes for the
 * other. `TenantOwnedTables` answers "must a query on this table bind a tenant
 * predicate?" and therefore lists only the tables carrying a `tenant_id`
 * column. `SanctionedGlobalTables` answers "is this table a reviewed exception
 * to that rule?".
 *
 * Between them they omit a third group: core tables that are neither — the
 * catalogues (`permissions`, `relationship_types`), the transitively scoped
 * children (`role_permissions`, `backup_codes`) and the tenant registry itself
 * (`tenants`). Those tables are as much core's as `audit_log` is.
 *
 * {@see TableOwnershipRegistry} needs the COMPLETE set, because ownership there
 * is positive: a table nobody has claimed is claimable, and a plugin that
 * claimed `profiles` or `role_permissions` could declare a referential guard
 * over it and count rows it can otherwise not read. Registering only the
 * tenant-owned and sanctioned-global sets would leave exactly that hole.
 *
 * Derivation and drift
 * --------------------
 * The set is DERIVED from database/migrations/ — every `CREATE TABLE` in a
 * forward `up()`, minus every table a later `up()` drops. It is pinned here and
 * re-derived by CoreTablesTest, the same drift alarm TenantOwnedTablesTest
 * provides: add a table in a migration and the test fails until this list is
 * updated. Without that alarm the ownership hole would silently reopen for
 * every new core table.
 *
 * Each entry records the migration that creates it, so provenance is auditable.
 */
final class CoreTables
{
    /**
     * Every table created by whity-core's migrations, keyed by table name with
     * the migration file that creates it.
     *
     * @var array<string, string>
     */
    private const TABLES = [
        // WC-affiliates (migration 154). Listed here so no plugin can CLAIM
        // these and declare a referential guard over money we owe people.
        // Only `affiliate_referrals` is tenant-owned; the other three are about
        // a party outside any tenant, like `plans` and `promotions`.
        'affiliate_commissions' => '154_create_affiliates.php',
        'affiliate_payouts' => '154_create_affiliates.php',
        'affiliate_referrals' => '154_create_affiliates.php',
        'affiliates' => '154_create_affiliates.php',
        'app_settings' => '024_create_app_settings.php',
        // WHIT-1606: the newest and minimum version of each app build, per platform.
        'app_versions' => '440_create_app_versions.php',
        'assistant_tasks' => '450_create_assistant_tasks.php',
        'remote_pair_codes' => '461_create_remote_pairings.php',
        'remote_pairings' => '461_create_remote_pairings.php',
        'remote_frames' => '461_create_remote_pairings.php',
        'audit_log' => '016_create_audit_log.php',
        // WHIT-1339: the audit trail's hash chain. Install-wide, like the chain it seals.
        'audit_log_chain' => '348_make_audit_log_append_only.php',
        'audit_log_seals' => '348_make_audit_log_append_only.php',
        'away_periods' => '251_add_two_admin_resets_and_away.php',
        'backup_codes' => '007_add_two_factor_support.php',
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
        'calendar_bookings' => '248_create_calendar_bookings.php',
        'calendar_events' => '247_create_calendar.php',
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
        'calendar_service_staff' => '248_create_calendar_bookings.php',
        'calendar_services' => '248_create_calendar_bookings.php',
        'calendar_staff' => '247_create_calendar.php',
        'calendar_outside_syncs' => '504_create_calendar_outside_syncs.php',
        'calendar_view_preferences' => '278_create_calendar_view_preferences.php',
        'calendar_event_people' => '284_extend_calendar_events.php',
        // Shared calendars (WHIT-1565, design section 49).
        'calendar_shared_categories' => '422_create_shared_calendars.php',
        'calendar_shared_events' => '422_create_shared_calendars.php',
        'calendar_working_hours' => '247_create_calendar.php',
        'import_job_changes' => '331_create_import_jobs.php',
        'import_jobs' => '331_create_import_jobs.php',
        'import_source_links' => '430_create_import_source_links.php',
        'contacts' => '261_create_contacts.php',
        'customer_consents' => '434_create_platform_customers.php',
        'convening_bodies' => '130_create_convening.php',
        'convening_body_members' => '130_create_convening.php',
        'core_schema_migrations' => '003_create_core_schema_migrations.php',
        'custom_field_definitions' => '263_create_custom_fields.php',
        'custom_field_values' => '263_create_custom_fields.php',
        'dashboard_layout' => '303_create_dashboard_layout.php',
        'data_type_restore_states' => '089_create_data_type_restore_states.php',
        'deployments' => '004_create_deployment_tables.php',
        'desktop_app_releases' => '099_create_desktop_app_releases.php',
        'desktop_plugin_releases' => '097_create_desktop_plugin_releases.php',
        'devices' => '044_create_devices.php',
        'document_artifacts' => '108_create_documents.php',
        'document_print_data' => '530_create_document_print_data.php',
        'document_collection_items' => '114_create_document_collections.php',
        'document_collections' => '114_create_document_collections.php',
        'document_qr_scans' => '122_create_document_qr_tracking.php',
        'document_qr_tokens' => '122_create_document_qr_tracking.php',
        'document_route_edges' => '119_add_route_verdicts_and_branching.php',
        'document_route_effect_attempts' => '139_create_route_step_effects.php',
        'document_route_events' => '112_create_document_routing.php',
        'document_route_recipients' => '112_create_document_routing.php',
        'document_route_step_effects' => '139_create_route_step_effects.php',
        'document_route_steps' => '112_create_document_routing.php',
        'document_route_template_edges' => '120_create_document_route_templates.php',
        'document_route_template_steps' => '120_create_document_route_templates.php',
        'document_route_templates' => '120_create_document_route_templates.php',
        'document_routes' => '112_create_document_routing.php',
        'document_source_files' => '161_create_document_source_files.php',
        'document_source_versions' => '162_create_document_source_versions.php',
        'document_themes' => '170_create_document_themes.php',
        'document_suggestions' => '183_create_document_suggestions.php',
        'document_comment_threads' => '184_create_document_comment_threads.php',
        'document_comments' => '185_create_document_comments.php',
        'document_agent_requests' => '252_create_document_agent_requests.php',
        'push_subscriptions' => '276_create_push_subscriptions.php',
        // The phone app's push tokens, the person's across workspaces (MK10, WHIT-1594).
        'push_devices' => '437_create_push_devices.php',
        'saved_blocks' => '260_create_saved_blocks.php',
        'saved_block_versions' => '260_create_saved_blocks.php',
        'saved_block_uses' => '265_create_saved_block_uses.php',
        'plugin_manifest_versions' => '164_create_tenant_plugin_manifests.php',
        'task_rules_set_by' => '526_create_task_rules_set_by.php',
        'tenant_plugins' => '164_create_tenant_plugin_manifests.php',
        'tenant_plugin_permissions' => '164_create_tenant_plugin_manifests.php',
        'plugin_installs' => '205_create_plugin_installs.php',
        'plugin_records' => '168_create_plugin_records.php',
        'plugin_removals' => '204_create_plugin_removals.php',
        'plugin_version_marks' => '212_create_plugin_version_marks.php',
        'plugin_revocation_state' => '213_create_plugin_revocation_state.php',
        'plugin_role_approvals' => '221_track_plugin_role_grants.php',
        'plugin_core_grants' => '325_create_plugin_core_grants.php',
        'plugin_actors' => '433_create_plugin_actors.php',
        'plugin_document_readers' => '513_create_plugin_document_readers.php',
        'plugin_versions_seen' => '339_create_plugin_versions_seen.php',
        'plugin_agent_context_grants' => '227_create_plugin_agent_context_grants.php',
        'agent_proposals' => '176_create_agent_proposals.php',
        'agent_questions' => '528_create_agent_questions.php',
        // MCP idempotency keys (WHIT-931).
        'mcp_call_keys' => '308_create_mcp_call_keys.php',
        // What Whity asked in an AI app's chat (WHIT-2352).
        'mcp_chat_questions' => '539_create_mcp_chat_questions.php',
        // Accounting (WHIT-1318, design section 32).
        'acc_accounts' => '344_create_accounting_chart.php',
        'acc_allocations' => '350_create_accounting_invoices.php',
        'acc_balances' => '345_create_accounting_ledger.php',
        'acc_books' => '344_create_accounting_chart.php',
        'acc_entries' => '345_create_accounting_ledger.php',
        'acc_fiscal_years' => '344_create_accounting_chart.php',
        'acc_invoice_lines' => '350_create_accounting_invoices.php',
        'acc_invoices' => '350_create_accounting_invoices.php',
        'acc_journals' => '344_create_accounting_chart.php',
        'acc_lines' => '345_create_accounting_ledger.php',
        'acc_manual_entries' => '345_create_accounting_ledger.php',
        'acc_manual_entry_lines' => '345_create_accounting_ledger.php',
        'acc_payments' => '351_create_accounting_payments.php',
        'acc_periods' => '344_create_accounting_chart.php',
        'acc_tax_codes' => '350_create_accounting_invoices.php',
        // The data feed (WHIT-1469, design section 43).
        'feed_deletions' => '383_add_data_feed_change_tracking.php',
        'feed_keys' => '384_create_feed_keys.php',
        'feed_usage_daily' => '385_create_feed_usage_daily.php',
        // API keys (WHIT-1497, design section 46 §3).
        'print_pair_codes' => '516_create_print_computers.php',
        'print_computers' => '516_create_print_computers.php',
        'print_printers' => '516_create_print_computers.php',
        'print_printer_roles' => '516_create_print_computers.php',
        'print_printer_plugins' => '516_create_print_computers.php',
        'print_jobs' => '517_create_print_jobs.php',
        'api_keys' => '393_create_api_keys.php',
        'api_key_usage_daily' => '394_create_api_key_usage_daily.php',
        // Problem reports (WHIT-2180).
        'problem_reports' => '536_create_problem_reports.php',
        'problem_report_answers' => '536_create_problem_reports.php',
        // Customers' payments (WHIT-1518, design section 45 §7.1).
        'pay_events' => '405_create_payment_intents.php',
        'pay_gateways' => '405_create_payment_intents.php',
        'pay_intents' => '405_create_payment_intents.php',
        'pay_refunds' => '405_create_payment_intents.php',
        // Outgoing webhooks (WHIT-1505, design section 46 §4).
        'webhook_deliveries' => '404_create_webhook_deliveries.php',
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
        'webhook_subscriptions' => '403_create_webhook_subscriptions.php',
        // Connections to outside products (WHIT-1583, design section 46 §5, §6.1).
        'connections' => '424_create_connections.php',
        'external_links' => '425_create_external_links.php',
        'connection_sync_jobs' => '426_create_connection_sync.php',
        'connection_sync_log' => '426_create_connection_sync.php',
        'connection_sync_sending' => '502_create_connection_sync_sending.php',
        // Inventory (WHIT-1232, design section 31).
        'inv_barcodes' => '317_create_inventory_items.php',
        'inv_categories' => '317_create_inventory_items.php',
        'inv_item_units' => '317_create_inventory_items.php',
        'inv_items' => '317_create_inventory_items.php',
        'inv_levels' => '318_create_inventory_stock_ledger.php',
        'inv_locations' => '318_create_inventory_stock_ledger.php',
        'inv_moves' => '318_create_inventory_stock_ledger.php',
        'inv_operation_lines' => '320_create_inventory_operations.php',
        'inv_order_lines' => '321_create_inventory_orders.php',
        'inv_orders' => '321_create_inventory_orders.php',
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
        // Loyalty (WHIT-1522, design section 45 §11).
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
        // Company stamps (#1729).
        'company_stamps' => '336_create_company_stamps.php',
        'company_stamp_holders' => '336_create_company_stamps.php',
        'inv_operations' => '320_create_inventory_operations.php',
        'inv_reasons' => '320_create_inventory_operations.php',
        'inv_reorder_rules' => '320_create_inventory_operations.php',
        'inv_supplier_items' => '321_create_inventory_orders.php',
        'inv_costs' => '354_add_stock_costs_and_stock_in_books.php',
        'inv_lots' => '337_create_inventory_lots.php',
        'inv_units' => '317_create_inventory_items.php',
        'inv_variants' => '317_create_inventory_items.php',
        'plugin_secrets' => '187_create_plugin_secrets.php',
        'public_form_keys' => '217_create_public_form_keys.php',
        'workspace_signup_settings' => '222_create_workspace_signup.php',
        'customer_signups' => '222_create_workspace_signup.php',
        'localized_texts' => '225_create_localized_texts.php',
        'plugin_starter_seeds' => '228_create_plugin_starter_seeds.php',
        'document_issue_batches' => '229_create_document_issue_batches.php',
        'document_issue_batch_items' => '229_create_document_issue_batches.php',
        'agents' => '180_create_agents.php',
        'agent_assignments' => '181_create_agent_assignments.php',
        'agent_actions' => '182_create_agent_actions.php',
        'plugin_automation_runs' => '175_create_plugin_automation_runs.php',
        'document_sources' => '160_create_document_sources.php',
        'documents' => '108_create_documents.php',
        'domain_events' => '066_create_domain_events.php',
        'email_sign_in_codes' => '444_create_email_sign_in_codes.php',
        'email_verifications' => '046_create_email_verifications.php',
        'entity_tags' => '063_create_taxonomy_tables.php',
        'error_groups' => '087_create_error_groups.php',
        'event_listener_runs' => '529_create_event_listener_runs.php',
        'event_outbox' => '066_create_domain_events.php',
        'external_identities' => '047_create_external_identities.php',
        'identity_account_events' => '454_create_identity_account_events.php',
        'form_fields' => '127_create_forms.php',
        'form_submissions' => '127_create_forms.php',
        'form_uploads' => '133_create_form_uploads.php',
        'form_draft_reminders' => '476_create_form_draft_reminders.php',
        'form_drafts' => '210_create_form_drafts.php',
        'form_submission_changes' => '511_create_form_submission_changes.php',
        'form_guided_runs' => '463_create_form_guided_test.php',
        'plugin_document_links' => '214_create_plugin_document_links.php',
        'forms' => '127_create_forms.php',
        'health_samples' => '085_create_health_samples.php',
        'identity_providers' => '048_create_identity_providers.php',
        'instance_signing_keys' => '232_add_route_signatures.php',
        'invoice_lines' => '142_create_invoices.php',
        'invoices' => '142_create_invoices.php',
        'invitations' => '096_create_invitations.php',
        'jobs' => '065_create_jobs.php',
        'languages' => '081_create_language_tables.php',
        'mcp_tokens' => '033_create_mcp_tokens.php',
        'meeting_agenda_items' => '130_create_convening.php',
        'meeting_attendees' => '134_create_meeting_attendance.php',
        'meeting_decisions' => '130_create_convening.php',
        'meeting_invitations' => '130_create_convening.php',
        'meetings' => '130_create_convening.php',
        'memberships' => '030_create_memberships.php',
        'migration_rollbacks' => '004_create_deployment_tables.php',
        'native_sign_in_codes' => '357_create_native_sign_in_codes.php',
        'notification_deliveries' => '070_create_notifications.php',
        'notification_templates' => '072_create_notification_templates.php',
        'notifications' => '070_create_notifications.php',
        'organizational_units' => '005_create_organizational_units.php',
        'ou_role_assignments' => '008_create_ou_role_assignments.php',
        'ou_types' => '102_create_ou_types.php',
        'device_activation_codes' => '146_create_licensed_devices.php',
        'device_activation_redemptions' => '146_create_licensed_devices.php',
        'licensed_devices' => '146_create_licensed_devices.php',
        'password_resets' => '076_create_password_resets.php',
        'permission_delegations' => '014_create_permission_delegations.php',
        'payment_methods' => '143_create_payment_transactions.php',
        'payment_transactions' => '143_create_payment_transactions.php',
        'permissions' => '002_create_permissions.php',
        'persons' => '018_create_persons.php',
        'plan_entitlements' => '055_create_plans.php',
        'plan_offers' => '524_create_plan_offers.php',
        'plan_prices' => '140_create_plan_prices.php',
        'platform_applications' => '406_create_platforms.php',
        'platform_categories' => '406_create_platforms.php',
        'platform_plans' => '406_create_platforms.php',
        'platform_customers' => '434_create_platform_customers.php',
        'platform_rules' => '406_create_platforms.php',
        'platform_subscriptions' => '413_create_platform_subscriptions.php',
        'platform_vendors' => '406_create_platforms.php',
        'platforms' => '406_create_platforms.php',
        'plans' => '055_create_plans.php',
        'person_pictures' => '533_create_person_pictures.php',
        'profile_emails' => '029_create_profile_emails.php',
        'promo_redemptions' => '410_create_shop_promotions.php',
        'promo_rules' => '410_create_shop_promotions.php',
        'promotion_plans' => '141_create_promotions.php',
        'promotion_redemptions' => '141_create_promotions.php',
        'promotions' => '141_create_promotions.php',
        'profiles' => '028_create_profiles.php',
        'relations' => '020_create_relations.php',
        'relationship_types' => '019_create_relationship_types.php',
        'resource_role_assignments' => '088_create_resource_role_assignments.php',
        'review_notes' => '489_create_review_notes.php',
        'route_certificates' => '490_create_route_certificates.php',
        'revoked_tokens' => '011_create_revoked_tokens.php',
        'role_permissions' => '002_create_permissions.php',
        'roles' => '001_create_users_roles.php',
        'route_opinion_notes' => '465_create_route_opinions.php',
        'route_opinions' => '465_create_route_opinions.php',
        'route_question_messages' => '520_create_route_questions.php',
        'route_questions' => '520_create_route_questions.php',
        'route_signatures' => '232_add_route_signatures.php',
        'route_finalisations' => '234_add_route_finalise.php',
        'route_subject_versions' => '226_add_route_send_back_and_versions.php',
        'route_step_values' => '267_add_route_step_inputs.php',
        'saved_signatures' => '232_add_route_signatures.php',
        'scheduled_jobs' => '069_create_scheduled_jobs.php',
        'sequence_counters' => '092_create_sequence_counters.php',
        'sessions' => '045_create_sessions.php',
        'shared_store' => '032_create_shared_store.php',
        'sign_in_limits' => '523_create_sign_in_limits.php',
        'signing_challenges' => '232_add_route_signatures.php',
        'tag_groups' => '063_create_taxonomy_tables.php',
        'tags' => '063_create_taxonomy_tables.php',
        'tenant_email_domains' => '031_create_tenant_email_domains.php',
        'tenant_entitlements' => '051_create_tenant_entitlements.php',
        'tenant_monthly_customers' => '242_create_tenant_monthly_customers.php',
        'tenant_notification_settings' => '073_create_tenant_notification_settings.php',
        'tenant_plan' => '055_create_plans.php',
        'tenant_plan_addons' => '241_create_tenant_plan_addons.php',
        'conversations' => '243_create_conversations_and_messages.php',
        'messages' => '243_create_conversations_and_messages.php',
        'conversation_contacts' => '289_one_conversation_per_customer.php',
        'webchat_visitors' => '245_create_webchat_and_messaging_settings.php',
        'chats' => '253_create_team_chat.php',
        'chat_members' => '253_create_team_chat.php',
        // Guests from other workspaces and customers in a conversation on an
        // order or any record (MK10, WHIT-1594). tenant_id is the OWNER; a guest's
        // own list is read by profile (ChatGuests, annotated).
        'chat_participants' => '436_create_chat_participants.php',
        // Core's copy of plugins' lists for private chats (WHIT-1741).
        'chat_lists' => '469_create_chat_lists.php',
        'chat_list_people' => '469_create_chat_lists.php',
        // Which error each reference a person was shown belongs to (WHIT-1761).
        'error_references' => '477_create_error_references.php',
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
        // Splash screens after sign-in, and what each person did with them (WHIT-1802).
        'splashes' => '484_create_splashes.php',
        'splash_roles' => '484_create_splashes.php',
        'splash_answers' => '484_create_splashes.php',
        // The operator compares two looks (WHIT-1819).
        'look_comparisons' => '485_create_look_comparisons.php',
        'look_comparison_people' => '485_create_look_comparisons.php',
        'look_comparison_jobs' => '485_create_look_comparisons.php',
        // The public events the phone and desktop apps pull, kept a week (WHIT-1600).
        'device_events' => '442_create_device_events.php',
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
        // The copies of a workspace its owners asked for (WHIT-1367).
        'workspace_exports' => '473_create_workspace_exports.php',
        // A workspace's earlier @handles (WHIT-1363, design section 36).
        'tenant_handle_history' => '356_create_tenant_handle_history.php',
        'workspace_template_items' => '305_create_workspace_templates.php',
        'workspace_template_runs' => '305_create_workspace_templates.php',
        'workspace_template_parts' => '358_create_workspace_template_parts.php',
        // WHIT-1225: themes a workspace imported or installed from the store.
        'themes' => '323_create_themes.php',
        // WHIT-1225 (TH.25): every version of a workspace's own theme.
        'theme_versions' => '349_create_theme_versions.php',
        // Votes in chat polls (UC.5).
        'chat_poll_votes' => '280_create_chat_poll_votes.php',
        // Bots and blocked senders (UC.4, UC.12).
        'chat_bots' => '283_create_chat_bots_and_blocking.php',
        'chat_blocked_senders' => '283_create_chat_bots_and_blocking.php',
        // Code plugins switched on per workspace (WHIT-1122).
        'tenant_code_plugins' => '287_create_tenant_code_plugins.php',
        // Cash payments for paid plugin plans (WHIT-1153).
        'plugin_cash_payments' => '296_create_plugin_cash_payments.php',
        'code_plugin_access' => '288_create_code_plugin_access.php',
        'tenant_settings' => '025_create_tenant_settings.php',
        'tenant_storage_config' => '053_create_tenant_storage_config.php',
        'tenants' => '001_create_users_roles.php',
        'time_window_state_events' => '126_create_time_windows.php',
        'time_window_types' => '126_create_time_windows.php',
        'time_windows' => '126_create_time_windows.php',
        'translations' => '081_create_language_tables.php',
        'two_factor_policies' => '061_create_two_factor_policies.php',
        'two_factor_recovery_requests' => '077_create_two_factor_recovery_requests.php',
        'two_factor_reminders' => '207_create_two_factor_reminders.php',
        'user_groups' => '116_create_user_groups.php',
        'user_notification_preferences' => '071_create_user_notification_preferences.php',
    ];

    /**
     * Static catalogue only — never instantiated.
     */
    private function __construct()
    {
    }

    /**
     * Every core table name.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::TABLES);
    }

    /**
     * Whether the named table is created by a core migration.
     *
     * Case-insensitive: a declaration spelled `Profiles` claims the same table
     * as `profiles`, and must be refused for the same reason.
     *
     * @param string $table The table name to test.
     */
    public static function isCoreTable(string $table): bool
    {
        return array_key_exists(strtolower($table), self::TABLES);
    }

    /**
     * The migration that creates the named table, or null when it is not a core
     * table.
     *
     * @param string $table The table name to look up.
     */
    public static function migrationFor(string $table): ?string
    {
        return self::TABLES[strtolower($table)] ?? null;
    }
}
