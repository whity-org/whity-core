<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Settings;

use PHPUnit\Framework\TestCase;
use Whity\Core\Settings\SettingsRegistry;

/**
 * Unit tests for {@see SettingsRegistry} (Website Settings).
 *
 * Pins the known-key set, the per-field validation contract (valid + invalid
 * per field), unknown-key rejection, and the hardcoded fallback defaults from
 * the design.
 */
final class SettingsRegistryTest extends TestCase
{
    public function testKnownKeysAreExactlyTheDesignedFields(): void
    {
        self::assertSame(
            ['site_name', 'timezone', 'locale', 'support_email',
             'branding_logo_wide', 'branding_logo_square', 'branding_favicon',
             'branding_logo_wide_dark', 'branding_logo_square_dark', 'branding_logo_wide_size',
             'branding_main_color',
             'branding_theme', 'branding_theme_overrides', 'branding_skin',
             'mcp.enabled',
             'mcp.always_on_plugin_tools',
             'auth.self_registration_enabled', 'auth.registration_approval_required',
             'auth.registration_payment_required',
             'auth.self_password_reset_enabled',
             'maintenance.active', 'maintenance.until',
             'auth.password_reset_approval_required',
             'auth.self_2fa_recovery_enabled',
             'auth.sso_enabled', 'auth.sso_link_only', 'auth.sign_in_order', 'auth.sign_in_note_en', 'auth.sign_in_note_ar', 'auth.sign_in_link_url', 'auth.sign_in_link_en', 'auth.sign_in_link_ar', 'auth.ai_app_email_match', 'auth.ai_app_email_match_who', 'auth.sso_self_provision_workspace',
             'workspaces.self_create_enabled', 'workspaces.max_owned_per_person', 'workspaces.self_delete', 'workspaces.backup_days', 'handles.reserved',
             'workspaces.additional_plan', 'workspaces.additional_trial_days', 'workspaces.first_trial', 'auth.password_sign_in', 'auth.email_code_sign_in', 'auth.app_sign_in',
             'auth.desktop_login_max_hours',
             'storage.driver', 'storage.s3.endpoint', 'storage.s3.region', 'storage.s3.bucket',
             'storage.s3.access_key', 'storage.s3.path_style', 'storage.s3.public_base_url',
             'mail.transport', 'mail.smtp.host', 'mail.smtp.port', 'mail.smtp.encryption',
             'mail.smtp.username', 'mail.smtp.auth_mode', 'mail.oauth.provider', 'mail.oauth.client_id',
             'mail.oauth.microsoft_tenant', 'mail.from_address', 'mail.from_name',
             'mail.events.welcome_enabled', 'mail.events.approval_enabled',
             'mail.events.invitation_enabled', 'mail.events.verification_enabled',
             'mail.events.deletion_enabled', 'mail.events.password_reset_enabled',
             'mail.brand_color', 'mail.footer_text',
             'billing.enforcement_default', 'billing.grace_days',
             'licensing.billing_basis',
             'seats.enforcement', 'seats.count_invited',
             'meters.enforcement',
             // #billing: invoicing. Every one differs per deployment, which is
             // why none is a constant in the invoicing code. Tax defaults to
             // ZERO rather than to any country's rate — charging tax an
             // operator is not registered to collect is worse than not
             // charging it, and a default wrong for everyone outside one
             // jurisdiction ships unnoticed.
             'billing.default_currency', 'billing.default_plan', 'billing.tax_rate_bp',
             'billing.tax_label', 'billing.tax_inclusive',
             'billing.payment_terms_days',
             'company.name', 'company.address',
             'company.tax_id', 'company.phone', 'company.email', 'company.name_ar', 'company.address_ar',
             // Numbering is GLOBAL-ONLY: a per-tenant override would make the
             // (series, number) uniqueness index mean something a tenant admin
             // can change, which is how a sequence starts issuing duplicates.
             'billing.invoice_number_format', 'billing.invoice_number_scope',
             'billing.invoice_number_reset',
             // #billing — the payment rails and the dunning policy. The rails are
             // GLOBAL-ONLY: a tenant able to switch on a rail that settles its
             // own invoices would be the sharpest possible privilege
             // escalation. The dunning policy is per-tenant, because a
             // deployment chases its enterprise customers differently from its
             // self-service ones.
             'payments.mock_enabled', 'billing.local_runs_enabled',
             // Affiliate clawback is global-only for the same reason: the money
             // goes to somebody outside the company, so no tenant decides it.
             'affiliate.clawback_on_refund', 'affiliate.withholding_bp',
             'dunning.retry_schedule_days', 'dunning.lock_after_days',
             'plugins.store_allowed_hosts', 'plugins.store_enabled', 'plugins.mcp_prompts_require_mark', 'plugins.store_allow_unsigned', 'plugins.billing_email_senders',
             'documents.render_enabled', 'documents.theme', 'documents.theme_by_kind', 'documents.slot_bindings', 'documents.background_issuing', 'documents.render_max_rows',
             'documents.render_max_pages', 'documents.render_max_template_bytes',
             'documents.flow_max_blocks', 'documents.flow_max_table_rows',
             'documents.flow_max_bytes',
             // #947 item 1: may a render be STORED as a document record? Gates
             // the storage cost, not the render container, so unlike the master
             // switch above it is tenant-overridable.
             'documents.persist_enabled',
             // #947 item 3 - routing ceilings, tenant-overridable like the render ones.
             'documents.routing_max_steps', 'documents.routing_max_recipients_per_step',
             // #1014: what "this node approved" MEANS when an approval step fans
             // out to many people. Tenant-overridable for the same reason the
             // ceilings are, and NOT governance: it grants nobody anything, it
             // says how many of the people already asked have to say yes.
             'documents.routing_approval_quorum',
             // #1054: which channels a routing notification goes out on. The
             // operator's half of a deliberate split — a route STEP declares
             // that its people are told rather than asked, and how they are
             // reached is configuration, or moving a tenant from in-app to
             // e-mail would mean re-authoring every route that mentions it.
             'documents.routing_notification_channels',
             'documents.qr_enabled', 'documents.qr_public_detail',
             // WHIT-920: whether applicants see who reviewed their form.
             'forms.show_reviewer_names',
             // WHIT-1688: whether people are offered the guided way (beta). Off.
             'forms.guided_mode',
             // WHIT-2151: what the Inbox and a form's responses start with.
             'lists.start_order',
             // WHIT-1874: one email on work days of what waits. Off.
             'documents.waiting_email', 'documents.answer_days', 'documents.whity_credit',
             // WHIT-1812: easy mode's start and question.
             'easy_mode.start', 'easy_mode.ask',
             // #1730: whether the public check names who signed. Off.
             'documents.qr_public_signer_names',
             // #999: how many people a USER GROUP preview SHOWS beside its
             // (always exact) count. Tenant-overridable — see the governance
             // test below for why this one is not operator-only.
             'groups.preview_sample_size',
             // WC-746: the bulk data-type lifecycle batch ceiling.
             'data_types.bulk_max_ids',
             // WC-error-tracking. The DSN is deliberately absent: it is a
             // credential, stored encrypted under a reserved key, never exposed
             // through the settings surface this list describes.
             'error_tracking.enabled', 'error_tracking.provider',
             'error_tracking.environment', 'error_tracking.notify_admins',
             'error_tracking.retention_days',
             // WC-i18n-feature-flag. The master switch for the whole interface
             // language surface; ENABLED by default (see SettingsRegistry).
             'i18n.enabled',
             'auth.invitation_ttl_days',
             // #1068: whether dates and times are shown on screen at all.
             // Tenant-overridable and NOT governance — it grants nobody
             // anything and takes nothing away, it says what the interface
             // volunteers. Appended rather than slotted in beside the other
             // `ui.`-shaped keys because there are none: this opens the
             // namespace, and appending keeps the diff to one line.
             'ui.hide_dates',
             // #1019: how many ids one label-resolution request may name.
             'labels.resolve_max_ids',
             // WHIT-941: calendar and bookings (ADR 0017).
             'calendar.booking_page_enabled',
             'calendar.min_notice_minutes',
             'calendar.max_advance_days',
             'calendar.slot_step_minutes',
             'calendar.reminder_hours_before',
             'calendar.reminders',
             'calendar.payment_hold_minutes',
             'calendar.week_start',
             'calendar.weekend_days',
             'calendar.instant_booking',
             'calendar.multi_service_booking',
             'calendar.walkins_enabled',
             'calendar.no_show_grace_minutes',
             'calendar.auto_no_show',
             'calendar.late_cancel_hours',
             'calendar.no_show_window_months',
             'calendar.no_show_flag_after',
             'calendar.no_show_count_late_cancels',
             'calendar.deposit_policy',
             'calendar.deposit_after_no_shows',
             'calendar.approve_policy',
             'calendar.approve_after_no_shows',
             'calendar.embed_origins',
             'app.installable',
            'navigation.hidden_ids',
            'navigation.home_path',
            'navigation.back_to_product_url',
            'navigation.back_to_product_label',
            'branding.credit_label',
            'branding.credit_url',
             'website.plans',
             'website.contact_workspace', 'website.contact_email', 'website.contact_confirm',
             // WHIT-1035: customer sign-up, moved from workspace_signup_settings.
             'signup.mode', 'signup.role_id', 'signup.allowed_domains', 'signup.unlisted_domains', 'signup.customer_invites',
             // WHIT-1043.
             'signup.invites_per_customer', 'signup.route_template_id', 'messaging.webchat_enabled', 'messaging.webchat_greeting', 'messaging.inbound_email_address',
             // WHIT-1496.
             'chat.channels_admins_only',
             'chat.link_previews',
             // WHIT-1233: inventory approvals and transfers.
             'inventory.approve_adjustments_above', 'inventory.approve_counts_above', 'inventory.adjustment_route_template_id',
             'inventory.count_route_template_id', 'inventory.transfers_one_step',
             // WHIT-1234: purchasing.
             'inventory.purchase_route_template_id', 'inventory.over_receipt_percent',
             // WHIT-1235: batches and expiry.
             'inventory.fefo', 'inventory.expiry_warning_days',
             // WHIT-1321: quotes.
             'sales.quote_valid_days', 'sales.quote_route_template_id',
             // WHIT-1323: the trading emails' switches.
             'sales.email_quote', 'sales.email_invoice', 'sales.email_receipt', 'sales.email_reminder',
             // WHIT-1520: the menu page.
             'catalogue.menu_page_enabled',
             // WHIT-1451: the sales pipeline.
             'crm.own_deals_only',
            'crm.won_route_template_id',
             'accounting.invoice_route_template_id', 'accounting.invoice_payment_terms_days', 'accounting.prices_include_tax',
             // WHIT-1535: how customers see prices.
             'accounting.customer_prices',
             'accounting.bill_route_template_id',
             // WHIT-1988: asking for the name before a loyalty reward.
             'loyalty.redeem_check',
             'feed.enabled',
             'printing.enabled',
             // WHIT-1416: the customer area.
             'customer_area.enabled', 'customer_area.hidden_tabs', 'customer_area.tab_order', 'customer_area.welcome_en', 'customer_area.welcome_ar', 'customer_area.how_to_pay_en', 'customer_area.how_to_pay_ar', 'splash.show_new', 'splash.show_tips', 'splash.show_offers', 'private_chats.outside_contact', 'private_chats.invitations_per_day', 'private_chats.emails_per_day',
             // WHIT-1438: plugin customer screens turned off.
             'customer_area.hidden_screens',
             'desktop.module_defaults',
             // WHIT-1607: whether phone pushes say what they are about.
             'notifications.push_show_content'],
            SettingsRegistry::keys()
        );
    }

    public function testIsKnownRejectsUnknownKeys(): void
    {
        self::assertTrue(SettingsRegistry::isKnown('site_name'));
        self::assertFalse(SettingsRegistry::isKnown('not_a_setting'));
    }

    public function testGovernanceKeysAreGlobalOnlyAndExcludedFromTenantSurface(): void
    {
        self::assertTrue(SettingsRegistry::isGlobalOnly('auth.self_registration_enabled'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('auth.registration_approval_required'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('auth.self_password_reset_enabled'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('auth.password_reset_approval_required'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('auth.self_2fa_recovery_enabled'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('auth.sso_enabled'));
        self::assertFalse(SettingsRegistry::isGlobalOnly('site_name'));

        // The per-tenant surface excludes the global-only governance keys.
        self::assertNotContains('auth.self_registration_enabled', SettingsRegistry::tenantTextKeys());
        self::assertNotContains('auth.registration_approval_required', SettingsRegistry::tenantTextKeys());
        self::assertNotContains('auth.self_password_reset_enabled', SettingsRegistry::tenantTextKeys());
        self::assertNotContains('auth.password_reset_approval_required', SettingsRegistry::tenantTextKeys());
        self::assertNotContains('auth.self_2fa_recovery_enabled', SettingsRegistry::tenantTextKeys());
        self::assertNotContains('auth.sso_enabled', SettingsRegistry::tenantTextKeys());
        self::assertTrue(SettingsRegistry::isGlobalOnly('storage.driver'));
        self::assertNotContains('storage.driver', SettingsRegistry::tenantTextKeys());
        // Only the genuinely tenant-overridable text keys remain: site_name,
        // timezone, locale, support_email, mcp.enabled, the desktop login TTL,
        // the three render batch limits (ADR 0012 — a per-tenant ceiling is
        // meaningful, unlike the render_enabled master switch itself), the
        // bulk lifecycle batch ceiling (WC-746, per-tenant for the same reason)
        // the invitation TTL (WHIT-417 — how long an invite stays valid is
        // a tenant's own onboarding policy, not a platform constant) and
        // documents.persist_enabled (#947 item 1 — whether a render may be
        // stored is about the storage this tenant consumes, so one tenant can
        // be issuing documents while another only previews labels).
        self::assertContains('site_name', SettingsRegistry::tenantTextKeys());
        self::assertContains('data_types.bulk_max_ids', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('data_types.bulk_max_ids'));
        self::assertContains('documents.persist_enabled', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('documents.persist_enabled'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('documents.render_enabled'));
        // 14 since #947 item 3: the two routing ceilings are per-tenant
        // overridable for the same reason the render ceilings are - one tenant
        // circulating institution-wide notices and another routing three-person
        // approvals want genuinely different numbers.
        self::assertContains('documents.routing_max_steps', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('documents.routing_max_steps'));
        self::assertContains('documents.routing_max_recipients_per_step', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('documents.routing_max_recipients_per_step'));
        // 15 since #999: the user-group preview SAMPLE SIZE. Deliberately
        // tenant-overridable rather than operator-only, and this is the
        // assertion that states it.
        //
        // Resolution is LAYERED, not a choice between two surfaces: a call site
        // reads the per-tenant override, else the global value, else the
        // registry default (SettingsService::effective, the same chain the
        // render and routing ceilings use). Shipping it in this list rather
        // than in GLOBAL_ONLY_KEYS means a deployment that never sets a tenant
        // value behaves exactly as if the key were global-only, and a tenant
        // that later needs its own number is an operator decision rather than a
        // schema migration — no call site changes either way.
        //
        // Why a tenant would want its own: ten faces is enough to recognise a
        // departmental group and not enough to recognise a faculty-wide one, so
        // an operator running both must be able to raise one without raising
        // the other. That is the same argument the render and routing ceilings
        // won on, and it is why this key is NOT governance — it tunes how much
        // of an answer a screen shows, and grants nobody anything.
        self::assertContains('groups.preview_sample_size', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('groups.preview_sample_size'));
        self::assertSame('10', SettingsRegistry::defaultFor('groups.preview_sample_size'));

        // #1014's approval quorum is per-tenant overridable too, and its default
        // is the STRICTEST rule rather than the most convenient one: approving
        // with too few people is a silent authority failure found in an audit
        // years later, while requiring too many is a document that visibly stops
        // and a complaint the same afternoon.
        self::assertContains('documents.routing_approval_quorum', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('documents.routing_approval_quorum'));
        self::assertSame('all', SettingsRegistry::defaultFor('documents.routing_approval_quorum'));

        // 17 since #1036: the QR master switch and the public-disclosure level.
        // Both are per-tenant and NEITHER is governance, which is the claim this
        // block exists to make rather than assume.
        //
        // `documents.qr_enabled` is per-tenant for a reason the render master
        // switch is NOT: that one asks whether a Chromium container exists on
        // this machine, which no tenant can answer for itself, while this asks
        // whether an ORGANISATION publishes verifiable documents. A registry
        // issuing certificates and a workshop circulating internal memos want
        // different answers on the same instance.
        //
        // `documents.qr_public_detail` is per-tenant because #1036 says in so
        // many words that what a stranger holding the paper is told is a
        // TENANT'S decision — some institutions want a holder to see where a
        // document sits, and some would consider the same sentence a leak.
        //
        // On by default (the owner's call, 13 Dec 2026), at the minimal
        // disclosure: every issued document can be checked, and the page says
        // nothing the paper does not.
        self::assertContains('documents.qr_enabled', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('documents.qr_enabled'));
        self::assertSame('true', SettingsRegistry::defaultFor('documents.qr_enabled'));
        self::assertContains('documents.qr_public_detail', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('documents.qr_public_detail'));
        self::assertSame('minimal', SettingsRegistry::defaultFor('documents.qr_public_detail'));
        // #1068 added a THIRD level, `undated`, BELOW the default. The pin is
        // here rather than only in the core pin file because this is the
        // assertion that says the default did not move when it was added: a
        // quieter level must not change what an existing tenant discloses.
        self::assertNull(SettingsRegistry::validate('documents.qr_public_detail', 'undated'));
        self::assertSame(
            ['undated', 'minimal', 'stage', 'described', 'signed'],
            SettingsRegistry::optionsFor('documents.qr_public_detail')
        );
        // 18: 16 on develop (#1014's quorum was the sixteenth) plus these two.
        // 19 since #1054 added documents.routing_notification_channels.
        self::assertContains('documents.routing_notification_channels', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('documents.routing_notification_channels'));
        self::assertSame('in_app', SettingsRegistry::defaultFor('documents.routing_notification_channels'));

        // 20 since #1068 added ui.hide_dates. Tenant-overridable rather than
        // global-only, and the distinction is real: it grants nobody anything
        // and takes nothing away — a reader who could see a document before
        // can see it now — so it is a preference, not governance. Two tenants
        // on one instance answer it differently, which is the test every
        // per-tenant key in this list passes.
        //
        // DEFAULT FALSE, so an instance that never sets it renders exactly the
        // dates it renders today.
        self::assertContains('ui.hide_dates', SettingsRegistry::tenantTextKeys());
        self::assertFalse(SettingsRegistry::isGlobalOnly('ui.hide_dates'));
        self::assertSame('false', SettingsRegistry::defaultFor('ui.hide_dates'));
        self::assertSame('bool', SettingsRegistry::typeFor('ui.hide_dates'));
        // NOT a feature flag: that tab is instance-wide capability toggles with
        // no per-tenant surface, and a tenant-overridable key sitting there
        // would give an operator a switch that looks global and is not.
        self::assertFalse(SettingsRegistry::isFeatureFlag('ui.hide_dates'));
        // 23 since #1072: the three documents.flow_max_* ceilings are
        // tenant-overridable on purpose — a tenant issuing hundred-page
        // submissions and one printing two-page receipts should not be held to
        // one number. The instance-wide documents.render_enabled switch above
        // them stays global-only.
        // 31 since #billing: eight of the eleven invoicing keys are
        // tenant-overridable — tax treatment and seller identity both differ
        // per tenant in a white-label deployment. The three numbering keys are
        // not, for the reason given beside their constants.
        // 33 since #billing: the two dunning keys are tenant-overridable.
        // 34 since editor M4: documents.print_color, because each tenant
        // prints in its own colour.
        // 35 since branding_main_color: each workspace has its own main colour (2.8).
        // 36 since editor M4d: documents.print_color became the workspace's
        // default theme, documents.theme, with documents.theme_by_kind beside it.
        // 37 since WHIT-754: mcp.always_on_plugin_tools, each workspace's own
        // choice of plugin tools listed directly to MCP clients.
        // 38 since WHIT-742: documents.slot_bindings, each workspace's own.
        // 40 since WHIT-788: three billing.seller_* out, five company.* in.
        // 41 since WHIT-742 slice 3: documents.background_issuing.
        // 42 since #1019: labels.resolve_max_ids, each workspace's own cap.
        // 43 since WHIT-920: forms.show_reviewer_names, each workspace's choice
        // of whether applicants see who reviewed their form.
        // 51 since WHIT-941: eight calendar.* keys.
        // 52 since WHIT-966: calendar.instant_booking.
        // 54 since design 3.4 (P1): company.name_ar and company.address_ar.
        // 55 since WHIT-1173: calendar.multi_service_booking.
        // 57 since WHIT-1225: branding_theme and branding_theme_overrides,
        // each workspace's own theme (TH.1).
        // 58 since WHIT-1334: calendar.walkins_enabled.
        // 59 since #1730: documents.qr_public_signer_names.
        // 60 since WHIT-1417: calendar.reminders.
        // 66 since WHIT-1427: six calendar.* keys for did they come.
        // 71 since WHIT-1447: Approve their online bookings and its threshold.
        // 72 since WHIT-1553: branding_logo_wide_size.
        // 73 since WHIT-1607: notifications.push_show_content.
        // 74 since WHIT-1688: forms.guided_mode.
        // 75 since WHIT-1722: branding_skin.
        // 77 since WHIT-1812: easy_mode.start and easy_mode.ask.
        // 78 since WHIT-1874: documents.waiting_email.
        // 79 since WHIT-2151: lists.start_order.
        // 80 since WHIT-2133: documents.answer_days.
        // 81 since WHIT-2156: documents.whity_credit.
        self::assertCount(81, SettingsRegistry::tenantTextKeys());

        // The desktop-login TTL is per-tenant overridable (NOT global-only) and a
        // plain numeric string key.
        self::assertFalse(SettingsRegistry::isGlobalOnly('auth.desktop_login_max_hours'));
        self::assertContains('auth.desktop_login_max_hours', SettingsRegistry::tenantTextKeys());
        self::assertSame('string', SettingsRegistry::typeFor('auth.desktop_login_max_hours'));

        // Boolean flags report type 'bool' (clients render a toggle).
        self::assertSame('bool', SettingsRegistry::typeFor('auth.sso_enabled'));
        self::assertSame('bool', SettingsRegistry::typeFor('mcp.enabled'));
        self::assertSame('string', SettingsRegistry::typeFor('site_name'));
    }

    public function testDefaultsMatchTheDesign(): void
    {
        self::assertSame('Whity', SettingsRegistry::defaultFor('site_name'));
        self::assertSame('UTC', SettingsRegistry::defaultFor('timezone'));
        self::assertSame('en', SettingsRegistry::defaultFor('locale'));
        self::assertSame('', SettingsRegistry::defaultFor('support_email'));
    }

    public function testDefaultForUnknownKeyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SettingsRegistry::defaultFor('nope');
    }

    public function testValidateRejectsUnknownKey(): void
    {
        self::assertNotNull(SettingsRegistry::validate('nope', 'x'));
    }

    // ---- site_name ----

    public function testSiteNameAcceptsNonEmptyWithinLimit(): void
    {
        self::assertNull(SettingsRegistry::validate('site_name', 'Acme'));
        self::assertNull(SettingsRegistry::validate('site_name', str_repeat('a', 120)));
    }

    public function testSiteNameRejectsEmptyOrWhitespace(): void
    {
        self::assertNotNull(SettingsRegistry::validate('site_name', ''));
        self::assertNotNull(SettingsRegistry::validate('site_name', '   '));
    }

    public function testSiteNameRejectsOverLimit(): void
    {
        self::assertNotNull(SettingsRegistry::validate('site_name', str_repeat('a', 121)));
    }

    public function testSiteNameAcceptsValueWhoseTrimmedFormIsWithinLimit(): void
    {
        // 120 real chars wrapped in whitespace: the limit applies to the trimmed
        // value (what gets stored), so this is valid even though the raw string
        // is longer than 120.
        self::assertNull(SettingsRegistry::validate('site_name', '  ' . str_repeat('a', 120) . '  '));
        // But 121 real chars (post-trim) is still over the limit.
        self::assertNotNull(SettingsRegistry::validate('site_name', '  ' . str_repeat('a', 121) . '  '));
    }

    public function testNormalizeTrimsSiteName(): void
    {
        self::assertSame('Acme', SettingsRegistry::normalize('site_name', ' Acme '));
        self::assertSame('Acme Co', SettingsRegistry::normalize('site_name', "\tAcme Co\n"));
        // Internal whitespace is preserved; only the surrounding whitespace goes.
        self::assertSame('Acme', SettingsRegistry::normalize('site_name', 'Acme'));
    }

    public function testNormalizeLeavesOtherKeysVerbatim(): void
    {
        self::assertSame('Europe/Berlin', SettingsRegistry::normalize('timezone', 'Europe/Berlin'));
        self::assertSame('en-US', SettingsRegistry::normalize('locale', 'en-US'));
        self::assertSame('help@example.com', SettingsRegistry::normalize('support_email', 'help@example.com'));
    }

    // ---- timezone ----

    public function testTimezoneAcceptsValidIana(): void
    {
        self::assertNull(SettingsRegistry::validate('timezone', 'UTC'));
        self::assertNull(SettingsRegistry::validate('timezone', 'Europe/Berlin'));
    }

    public function testTimezoneRejectsInvalid(): void
    {
        self::assertNotNull(SettingsRegistry::validate('timezone', 'Mars/Phobos'));
        self::assertNotNull(SettingsRegistry::validate('timezone', ''));
    }

    // ---- locale ----

    public function testLocaleAcceptsShortAndRegioned(): void
    {
        self::assertNull(SettingsRegistry::validate('locale', 'en'));
        self::assertNull(SettingsRegistry::validate('locale', 'en-US'));
    }

    public function testLocaleRejectsMalformed(): void
    {
        self::assertNotNull(SettingsRegistry::validate('locale', 'english'));
        self::assertNotNull(SettingsRegistry::validate('locale', 'EN'));
        self::assertNotNull(SettingsRegistry::validate('locale', 'en_US'));
        self::assertNotNull(SettingsRegistry::validate('locale', 'en-us'));
    }

    // ---- support_email ----

    public function testSupportEmailAcceptsValidOrEmpty(): void
    {
        self::assertNull(SettingsRegistry::validate('support_email', ''));
        self::assertNull(SettingsRegistry::validate('support_email', 'help@example.com'));
    }

    public function testSupportEmailRejectsInvalid(): void
    {
        self::assertNotNull(SettingsRegistry::validate('support_email', 'not-an-email'));
    }

    public function testDescribePublishesKeyTypeAndDefault(): void
    {
        $describe = SettingsRegistry::describe();
        // 58 since #1014 added documents.routing_approval_quorum.
        // 60 since #1036 added documents.qr_enabled + documents.qr_public_detail.
        // 61 since #1054 added documents.routing_notification_channels.
        // 62 since #1068 added ui.hide_dates.
        // 65 since #1072 added the three documents.flow_max_* ceilings.
        // 67 since seats added seats.enforcement + seats.count_invited.
        // 81 since the CliQ rail was removed, taking payments.cliq_enabled,
        // _alias, _bank_name and _reference_prefix with it — Whity no longer
        // processes payments against a bank, so there is nothing here for them
        // to configure. The count going DOWN is the notable direction: this
        // assertion exists so a key cannot vanish unnoticed, and a removal has
        // to be argued for rather than absorbed.
        // 82 since per-device pricing added licensing.billing_basis, which
        // decides WHICH devices a per-device price counts. Migration 146 keeps
        // provisioned_at, activated_at and last_seen_at as separate facts so
        // that choice can be a setting rather than a schema decision.
        // 84 since the affiliate programme added affiliate.clawback_on_refund,
        // which decides whether a refunded payment takes its commission back.
        // A commercial choice rather than a technical one, so it is a setting.
        // 85 since affiliate payouts added affiliate.withholding_bp, which is
        // snapshot onto each payout so changing it cannot restate one already
        // made.
        // 86 since auth.sso_self_provision_workspace, which lets a first
        // sign-in through the operator's identity provider create its own
        // workspace instead of bouncing with no_membership.
        // 87 since editor M4's documents.print_color (stage 6, --doc-accent).
        // 88 since branding_main_color, the workspace main colour (2.8).
        // 89 since editor M4d: print_color out, documents.theme and theme_by_kind in.
        // 90 since WHIT-754's mcp.always_on_plugin_tools.
        // 91 since WHIT-742: documents.slot_bindings.
        // 93 since WHIT-788: three billing.seller_* out, five company.* in.
        // 94 since WHIT-742 slice 3: documents.background_issuing.
        // 96 since WHIT-873: maintenance.active and maintenance.until.
        // 100 since WHIT-901: mail.smtp.auth_mode and three mail.oauth.* keys.
        // 101 since #1019: labels.resolve_max_ids.
        // 102 since #1733: app.installable, the instance's install switch.
        // 103 since WHIT-1014: plugins.mcp_prompts_require_mark.
        // 104 since WHIT-920: forms.show_reviewer_names.
        // 106 since WHIT-925: meters.enforcement and billing.default_plan.
        // 114 since WHIT-941: eight calendar.* keys.
        // 117 since WHIT-960: website.plans and website.contact_workspace.
        // 120 since design 3.4 (P1): company.name_ar and company.address_ar.
        // 124 since WHIT-1035: the four signup.* keys; 125 since WHIT-1043.
        // 126 since merge map A4: signup.route_template_id.
        // 129 with migration 294's three messaging.* keys.
        // 131 since WHIT-1169: workspaces.self_create_enabled and max_owned_per_person.
        // 132 since WHIT-1173: calendar.multi_service_booking.
        // 133 since WHIT-1168: auth.password_sign_in.
        // 135 since WHIT-1203: workspaces.additional_plan and additional_trial_days.
        // 137 since WHIT-1225: branding_theme and branding_theme_overrides.
        // 142 since WHIT-1233: five inventory.* keys.
        // 144 since WHIT-1234: purchase route and over-receipt.
        // 145 since WHIT-1308: plugins.store_allow_unsigned.
        // 146 since #2206: billing.local_runs_enabled.
        // 148 since WHIT-1321: sales.quote_valid_days and sales.quote_route_template_id.
        // 152 since WHIT-1323: sales.email_quote, _invoice, _receipt and _reminder.
        // 154 since WHIT-1235: inventory.fefo and inventory.expiry_warning_days.
        // 155 since WHIT-1334: calendar.walkins_enabled.
        // 156 since #1730: documents.qr_public_signer_names.
        // 159 since WHIT-1318 A2a: accounting.invoice_route_template_id, _payment_terms_days and prices_include_tax.
        // 160 since WHIT-1318 A3a: accounting.bill_route_template_id.
        // 161 since #2386: navigation.hidden_ids.
        // 164 since #2386: navigation.home_path and the back-to-product link.
        // 165 since WHIT-1363: handles.reserved.
        // 166 since WHIT-1417: calendar.reminders.
        // 173 since WHIT-1416: the customer area's seven keys.
        // 179 since WHIT-1427: six calendar.* keys for did they come.
        // 180 since WHIT-1438: customer_area.hidden_screens.
        // 185 since WHIT-1447: Approve their online bookings and its threshold.
        // 186 since WHIT-1451: crm.own_deals_only.
        // 187 since WHIT-1459: crm.won_route_template_id.
        // 188 since WHIT-1470: feed.enabled.
        // 189 since WHIT-1496: chat.channels_admins_only.
        // 190 since WHIT-1502: chat.link_previews.
        // 192: branding.credit_label and branding.credit_url.
        // 193 since WHIT-1520: catalogue.menu_page_enabled.
        // 194 since WHIT-1535: accounting.customer_prices.
        // 197 since WHIT-1553: the two dark logos and the wide logo's size.
        // 198 since WHIT-1607: notifications.push_show_content.
        // 199 since WHIT-1611: signup.unlisted_domains.
        // 201: workspaces.first_trial.
        // 202 since WHIT-1688: forms.guided_mode.
        // 203 since WHIT-1699: desktop.module_defaults.
        // 204 since WHIT-1722: branding_skin.
        // 206 since WHIT-1368: workspaces.self_delete and workspaces.backup_days.
        // 207 since WHIT-1744: the outside contact of private chats.
        // 208 since WHIT-1749: private_chats.invitations_per_day.
        // 209 since WHIT-1746: private_chats.emails_per_day.
        // 211 since WHIT-1812: easy_mode.start and easy_mode.ask.
        // 214 since WHIT-1804: the three splash.show_* switches.
        // 215 since WHIT-1874: documents.waiting_email.
        // 216 since WHIT-1988: loyalty.redeem_check.
        // 218 since WHIT-2115: website.contact_email and contact_confirm.
        // 219 since WHIT-2151: lists.start_order.
        // 220 since WHIT-2133: documents.answer_days.
        // 221 since WHIT-2155: printing.enabled.
        // 222 since WHIT-2156: documents.whity_credit.
        // 223 since WHIT-2175: auth.app_sign_in.
        // 224 since WHIT-2339: auth.sso_link_only.
        // 226 since WHIT-2340: auth.ai_app_email_match and its _who.
        // 232 since WHIT-2344: auth.sign_in_order, and the line and link under the buttons.
        self::assertCount(232, $describe);
        self::assertSame(
            ['key' => 'site_name', 'type' => 'string', 'default' => 'Whity'],
            $describe[0]
        );
    }

    // ---- email settings (WC-email) ----

    public function testMailKeysAreGlobalOnly(): void
    {
        foreach (['mail.transport', 'mail.smtp.host', 'mail.smtp.port', 'mail.smtp.encryption',
                  'mail.smtp.username', 'mail.smtp.auth_mode', 'mail.oauth.provider', 'mail.oauth.client_id',
             'mail.oauth.microsoft_tenant', 'mail.from_address', 'mail.from_name',
                  'mail.events.welcome_enabled', 'mail.events.approval_enabled',
                  'mail.events.invitation_enabled', 'mail.events.verification_enabled',
                  'mail.events.deletion_enabled', 'mail.events.password_reset_enabled',
                  'mail.brand_color', 'mail.footer_text'] as $key) {
            self::assertTrue(SettingsRegistry::isGlobalOnly($key), "{$key} must be global-only");
            self::assertNotContains($key, SettingsRegistry::tenantTextKeys());
        }
    }

    public function testMailBrandColorValidation(): void
    {
        self::assertSame('#2B6CD2', SettingsRegistry::defaultFor('mail.brand_color'));
        self::assertNull(SettingsRegistry::validate('mail.brand_color', '#2B6CD2'));
        self::assertNull(SettingsRegistry::validate('mail.brand_color', '#abc123'));
        self::assertNotNull(SettingsRegistry::validate('mail.brand_color', '2B6CD2'));   // no #
        self::assertNotNull(SettingsRegistry::validate('mail.brand_color', '#FFF'));     // shorthand not allowed
        self::assertNotNull(SettingsRegistry::validate('mail.brand_color', 'red'));
        // footer_text is free-form.
        self::assertNull(SettingsRegistry::validate('mail.footer_text', 'Acme Inc · 123 St'));
        self::assertNull(SettingsRegistry::validate('mail.footer_text', ''));
    }

    public function testMailDefaultsAreOffAndSubmissionShaped(): void
    {
        self::assertSame('none', SettingsRegistry::defaultFor('mail.transport'));
        self::assertSame('587', SettingsRegistry::defaultFor('mail.smtp.port'));
        self::assertSame('tls', SettingsRegistry::defaultFor('mail.smtp.encryption'));
        self::assertSame('true', SettingsRegistry::defaultFor('mail.events.welcome_enabled'));
    }

    public function testEnumTypeAndOptionsPublished(): void
    {
        self::assertSame('enum', SettingsRegistry::typeFor('mail.transport'));
        self::assertSame('enum', SettingsRegistry::typeFor('mail.smtp.encryption'));
        self::assertSame(['none', 'log', 'smtp'], SettingsRegistry::optionsFor('mail.transport'));
        self::assertSame(['none', 'tls', 'ssl'], SettingsRegistry::optionsFor('mail.smtp.encryption'));
        self::assertNull(SettingsRegistry::optionsFor('mail.smtp.host'));

        // Enum descriptors carry an options list; non-enum descriptors do not.
        $byKey = [];
        foreach (SettingsRegistry::describe() as $d) {
            $byKey[$d['key']] = $d;
        }
        self::assertSame(['none', 'log', 'smtp'], $byKey['mail.transport']['options'] ?? null);
        self::assertArrayNotHasKey('options', $byKey['site_name']);
    }

    public function testMailTransportValidation(): void
    {
        self::assertNull(SettingsRegistry::validate('mail.transport', 'smtp'));
        self::assertNull(SettingsRegistry::validate('mail.transport', 'none'));
        self::assertNotNull(SettingsRegistry::validate('mail.transport', 'sendmail'));
    }

    public function testMailPortValidation(): void
    {
        self::assertNull(SettingsRegistry::validate('mail.smtp.port', '587'));
        self::assertNull(SettingsRegistry::validate('mail.smtp.port', '1'));
        self::assertNull(SettingsRegistry::validate('mail.smtp.port', '65535'));
        self::assertNotNull(SettingsRegistry::validate('mail.smtp.port', '0'));
        self::assertNotNull(SettingsRegistry::validate('mail.smtp.port', '70000'));
        self::assertNotNull(SettingsRegistry::validate('mail.smtp.port', 'abc'));
        self::assertNotNull(SettingsRegistry::validate('mail.smtp.port', ''));
    }

    public function testMailFromAddressValidation(): void
    {
        self::assertNull(SettingsRegistry::validate('mail.from_address', ''));
        self::assertNull(SettingsRegistry::validate('mail.from_address', 'no-reply@example.com'));
        self::assertNotNull(SettingsRegistry::validate('mail.from_address', 'not-an-email'));
    }

    public function testMailEventTogglesAreBoolean(): void
    {
        self::assertSame('bool', SettingsRegistry::typeFor('mail.events.welcome_enabled'));
        self::assertNull(SettingsRegistry::validate('mail.events.welcome_enabled', 'true'));
        self::assertNotNull(SettingsRegistry::validate('mail.events.welcome_enabled', 'yes'));
    }

    // ---- feature flags (WC-feature-flags-settings-page) ----

    public function testFeatureFlagKeysAreExactlyTheCuratedCapabilityToggles(): void
    {
        // Strong candidates: platform capability toggles an operator would
        // recognise as a "feature flag".
        self::assertTrue(SettingsRegistry::isFeatureFlag('mcp.enabled'));
        self::assertTrue(SettingsRegistry::isFeatureFlag('auth.self_registration_enabled'));
        self::assertTrue(SettingsRegistry::isFeatureFlag('auth.registration_approval_required'));
        // WC-password-reset-2fa-recovery: the three forgotten-password / 2FA-
        // recovery instance-governance toggles are curated the same way as the
        // registration toggles above.
        self::assertTrue(SettingsRegistry::isFeatureFlag('auth.self_password_reset_enabled'));
        self::assertTrue(SettingsRegistry::isFeatureFlag('auth.password_reset_approval_required'));
        self::assertTrue(SettingsRegistry::isFeatureFlag('auth.self_2fa_recovery_enabled'));
        self::assertTrue(SettingsRegistry::isFeatureFlag('auth.sso_enabled'));
        // WC-feature-flags-audit: the plugin-marketplace master switch and the
        // document render tier's master switch are both genuine heavyweight/
        // optional-subsystem toggles, curated the same way as the four above.
        self::assertTrue(SettingsRegistry::isFeatureFlag('plugins.store_enabled'));
        self::assertTrue(SettingsRegistry::isFeatureFlag('documents.render_enabled'));

        // Weak candidates: booleans, but config detail rather than a platform
        // capability — deliberately excluded from the curated set.
        self::assertFalse(SettingsRegistry::isFeatureFlag('storage.s3.path_style'));
        self::assertFalse(SettingsRegistry::isFeatureFlag('mail.events.welcome_enabled'));
        self::assertFalse(SettingsRegistry::isFeatureFlag('mail.events.approval_enabled'));
        self::assertFalse(SettingsRegistry::isFeatureFlag('mail.events.invitation_enabled'));
        self::assertFalse(SettingsRegistry::isFeatureFlag('mail.events.verification_enabled'));
        self::assertFalse(SettingsRegistry::isFeatureFlag('mail.events.deletion_enabled'));
        self::assertFalse(SettingsRegistry::isFeatureFlag('mail.events.password_reset_enabled'));

        // Non-boolean and unknown keys are never feature flags.
        self::assertFalse(SettingsRegistry::isFeatureFlag('site_name'));
        self::assertFalse(SettingsRegistry::isFeatureFlag('not_a_setting'));
    }

    public function testDescriptorMarksFeatureFlagKeysWithIsFlagTrueAndOmitsItOtherwise(): void
    {
        $byKey = [];
        foreach (SettingsRegistry::describe() as $d) {
            $byKey[$d['key']] = $d;
        }

        self::assertTrue($byKey['mcp.enabled']['isFlag'] ?? null);
        self::assertTrue($byKey['auth.sso_enabled']['isFlag'] ?? null);
        self::assertTrue($byKey['plugins.store_enabled']['isFlag'] ?? null);
        self::assertTrue($byKey['documents.render_enabled']['isFlag'] ?? null);

        // Mirrors the `options` field's shape: absent (not `false`) when the
        // key is not a feature flag, including for other boolean keys.
        self::assertArrayNotHasKey('isFlag', $byKey['mail.events.welcome_enabled']);
        self::assertArrayNotHasKey('isFlag', $byKey['storage.s3.path_style']);
        self::assertArrayNotHasKey('isFlag', $byKey['site_name']);

        // Exact-shape check (mirrors testDescribePublishesKeyTypeAndDefault):
        // a flag descriptor is key+type+default+isFlag, nothing more.
        self::assertSame(
            ['key' => 'mcp.enabled', 'type' => 'bool', 'default' => 'false', 'isFlag' => true],
            $byKey['mcp.enabled']
        );
    }

    // ---- mcp.enabled (WC-149b2fc9) ----

    public function testMcpEnabledDefaultIsFalse(): void
    {
        self::assertSame('false', SettingsRegistry::defaultFor('mcp.enabled'));
    }

    public function testMcpEnabledAcceptsTrueAndFalseStrings(): void
    {
        self::assertNull(SettingsRegistry::validate('mcp.enabled', 'true'));
        self::assertNull(SettingsRegistry::validate('mcp.enabled', 'false'));
    }

    public function testMcpEnabledRejectsOtherValues(): void
    {
        self::assertNotNull(SettingsRegistry::validate('mcp.enabled', '1'));
        self::assertNotNull(SettingsRegistry::validate('mcp.enabled', 'yes'));
        self::assertNotNull(SettingsRegistry::validate('mcp.enabled', ''));
    }

    // ---- plugins.store_enabled (WC-feature-flags-audit) ----

    public function testPluginsStoreEnabledIsGlobalOnlyBooleanDefaultTrue(): void
    {
        // Opt-OUT default (unlike documents.render_enabled's opt-in default):
        // the allowlist (plugins.store_allowed_hosts, empty by default) is
        // already the primary off-switch, so this master switch defaults to
        // 'true' to avoid silently disabling an already-configured deployment.
        self::assertSame('true', SettingsRegistry::defaultFor('plugins.store_enabled'));
        self::assertSame('bool', SettingsRegistry::typeFor('plugins.store_enabled'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('plugins.store_enabled'));
        self::assertNotContains('plugins.store_enabled', SettingsRegistry::tenantTextKeys());

        self::assertNull(SettingsRegistry::validate('plugins.store_enabled', 'true'));
        self::assertNull(SettingsRegistry::validate('plugins.store_enabled', 'false'));
        self::assertNotNull(SettingsRegistry::validate('plugins.store_enabled', '1'));
        self::assertNotNull(SettingsRegistry::validate('plugins.store_enabled', ''));
        // WHIT-1014: off by default, boolean, operator-only.
        self::assertSame('false', SettingsRegistry::defaultFor('plugins.mcp_prompts_require_mark'));
        self::assertNull(SettingsRegistry::validate('plugins.mcp_prompts_require_mark', 'true'));
        self::assertNotNull(SettingsRegistry::validate('plugins.mcp_prompts_require_mark', 'yes'));
        // WHIT-1308: unsigned store packages stay refused until the operator says otherwise.
        self::assertSame('false', SettingsRegistry::defaultFor('plugins.store_allow_unsigned'));
        self::assertNotNull(SettingsRegistry::validate('plugins.store_allow_unsigned', 'yes'));
    }

    public function testPluginsStoreAllowedHostsIsGlobalOnlyFreeformDefaultWhityStore(): void
    {
        // The allowlist itself is free-form (validated at fetch time by the
        // handler, not the registry). WHIT-1003: Whity's own store is trusted
        // out of the box; an operator may still clear it, and empty is OFF.
        self::assertSame('app.whity.dev', SettingsRegistry::defaultFor('plugins.store_allowed_hosts'));
        self::assertSame('string', SettingsRegistry::typeFor('plugins.store_allowed_hosts'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('plugins.store_allowed_hosts'));
        self::assertNull(SettingsRegistry::validate('plugins.store_allowed_hosts', 'store.example.com'));
        self::assertNull(SettingsRegistry::validate('plugins.store_allowed_hosts', ''));
    }

    // ---- documents.render_* (ADR 0012 / WC-docdesigner Track 2) ----

    public function testDocumentsRenderEnabledIsGlobalOnlyBooleanDefaultTrue(): void
    {
        // WHIT-1001: on unless switched off. Printing also needs a ready render
        // service, which is what keeps an install without one from printing.
        self::assertSame('true', SettingsRegistry::defaultFor('documents.render_enabled'));
        self::assertSame('bool', SettingsRegistry::typeFor('documents.render_enabled'));
        self::assertTrue(SettingsRegistry::isGlobalOnly('documents.render_enabled'));
        self::assertNotContains('documents.render_enabled', SettingsRegistry::tenantTextKeys());

        self::assertNull(SettingsRegistry::validate('documents.render_enabled', 'true'));
        self::assertNull(SettingsRegistry::validate('documents.render_enabled', 'false'));
        self::assertNotNull(SettingsRegistry::validate('documents.render_enabled', '1'));
    }

    public function testDocumentsRenderLimitsAreTenantOverridableWithSaneDefaults(): void
    {
        foreach (['documents.render_max_rows', 'documents.render_max_pages', 'documents.render_max_template_bytes'] as $key) {
            self::assertFalse(SettingsRegistry::isGlobalOnly($key), "{$key} must be tenant-overridable, not global-only");
            self::assertContains($key, SettingsRegistry::tenantTextKeys());
            self::assertSame('string', SettingsRegistry::typeFor($key));
        }

        self::assertSame('500', SettingsRegistry::defaultFor('documents.render_max_rows'));
        self::assertSame('2000', SettingsRegistry::defaultFor('documents.render_max_pages'));
        self::assertSame('2000000', SettingsRegistry::defaultFor('documents.render_max_template_bytes'));
    }

    public function testDocumentsRenderMaxRowsValidation(): void
    {
        self::assertNull(SettingsRegistry::validate('documents.render_max_rows', '1'));
        self::assertNull(SettingsRegistry::validate('documents.render_max_rows', '100000'));
        self::assertNotNull(SettingsRegistry::validate('documents.render_max_rows', '0'));
        self::assertNotNull(SettingsRegistry::validate('documents.render_max_rows', '100001'));
        self::assertNotNull(SettingsRegistry::validate('documents.render_max_rows', 'abc'));
    }

    public function testDocumentsRenderMaxPagesValidation(): void
    {
        self::assertNull(SettingsRegistry::validate('documents.render_max_pages', '1'));
        self::assertNull(SettingsRegistry::validate('documents.render_max_pages', '1000000'));
        self::assertNotNull(SettingsRegistry::validate('documents.render_max_pages', '0'));
        self::assertNotNull(SettingsRegistry::validate('documents.render_max_pages', '1000001'));
    }

    public function testDocumentsRenderMaxTemplateBytesValidation(): void
    {
        self::assertNull(SettingsRegistry::validate('documents.render_max_template_bytes', '1024'));
        self::assertNull(SettingsRegistry::validate('documents.render_max_template_bytes', (string) (20 * 1024 * 1024)));
        self::assertNotNull(SettingsRegistry::validate('documents.render_max_template_bytes', '1023'));
        self::assertNotNull(SettingsRegistry::validate('documents.render_max_template_bytes', (string) (20 * 1024 * 1024 + 1)));
    }

    public function testSignupKeysHaveTheirOwnScreenAndStayOffTheSettingsApi(): void
    {
        foreach (['signup.mode', 'signup.role_id', 'signup.allowed_domains', 'signup.unlisted_domains', 'signup.customer_invites'] as $key) {
            self::assertTrue(SettingsRegistry::isOwnScreen($key), $key);
            self::assertNotContains($key, SettingsRegistry::textKeys(), $key);
            self::assertNotContains($key, SettingsRegistry::tenantTextKeys(), $key);
            self::assertFalse((new \Whity\Core\Settings\SettingsCatalog())->isAdminVisible($key), $key);
        }
        self::assertFalse(SettingsRegistry::isOwnScreen('company.name'));
    }

    public function testSignupValuesAreChecked(): void
    {
        self::assertSame('off', SettingsRegistry::defaultFor('signup.mode'));
        self::assertSame('enum', SettingsRegistry::typeFor('signup.mode'));
        self::assertSame('bool', SettingsRegistry::typeFor('signup.customer_invites'));
        self::assertNull(SettingsRegistry::validate('signup.mode', 'approval'));
        self::assertNotNull(SettingsRegistry::validate('signup.mode', 'closed'));
        self::assertNull(SettingsRegistry::validate('signup.role_id', '0'));
        self::assertNull(SettingsRegistry::validate('signup.role_id', '42'));
        self::assertNotNull(SettingsRegistry::validate('signup.role_id', '-1'));
        self::assertNotNull(SettingsRegistry::validate('signup.role_id', '07'));
        foreach (['signup.allowed_domains', 'signup.unlisted_domains'] as $key) {
            self::assertSame('[]', SettingsRegistry::defaultFor($key), $key);
            self::assertNull(SettingsRegistry::validate($key, '[]'), $key);
            self::assertNull(SettingsRegistry::validate($key, '["example-bakery.com"]'), $key);
            self::assertNotNull(SettingsRegistry::validate($key, '["Example-Bakery.com"]'), $key . ' is stored normalised');
            self::assertNotNull(SettingsRegistry::validate($key, '["10.0.0.1"]'), $key);
            self::assertStringStartsWith($key . ' ', (string) SettingsRegistry::validate($key, '{"a":"example.com"}'));
        }
        self::assertNull(SettingsRegistry::validate('signup.customer_invites', 'true'));
        self::assertNotNull(SettingsRegistry::validate('signup.customer_invites', '1'));
    }

    /** WHIT-2344: the order, line and link of the sign-in services. */
    #[\PHPUnit\Framework\Attributes\DataProvider('signInServiceValues')]
    public function testTheSignInServiceSettingsTakeOnlyWhatAPageMayShow(string $key, string $value, bool $taken): void
    {
        self::assertSame($taken, SettingsRegistry::validate($key, $value) === null, $key . ' = ' . $value);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function signInServiceValues(): iterable
    {
        yield 'no order' => ['auth.sign_in_order', '', true];
        yield 'an order' => ['auth.sign_in_order', 'whity_id,google', true];
        yield 'one twice' => ['auth.sign_in_order', 'google,google', false];
        yield 'spaces' => ['auth.sign_in_order', 'google, whity_id', false];
        yield 'a line' => ['auth.sign_in_note_en', str_repeat('a', 120), true];
        yield 'an Arabic line' => ['auth.sign_in_note_ar', str_repeat('م', 120), true];
        yield 'a long line' => ['auth.sign_in_note_ar', str_repeat('م', 121), false];
        yield 'two lines' => ['auth.sign_in_note_en', "one\ntwo", false];
        yield 'text that turns round' => ['auth.sign_in_note_en', "a\u{202E}b", false];
        yield 'link words' => ['auth.sign_in_link_ar', str_repeat('م', 60), true];
        yield 'long link words' => ['auth.sign_in_link_en', str_repeat('a', 61), false];
        yield 'no link' => ['auth.sign_in_link_url', '', true];
        yield 'a page here' => ['auth.sign_in_link_url', '/f/help?a=1', true];
        yield 'an https address' => ['auth.sign_in_link_url', 'https://help.example.test/start', true];
        foreach (['http://example.test', '//example.test', '/\\example.test', 'javascript:alert(1)', 'data:text/html,x', 'help', 'https://a:b@example.test', "/x\n", 'https://'] as $address) {
            yield 'refused: ' . trim($address) => ['auth.sign_in_link_url', $address, false];
        }
    }
}
