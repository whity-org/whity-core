<?php

declare(strict_types=1);

namespace Whity\Core\Settings;

use DateTimeZone;
use Whity\Core\Document\Routing\RouteQuorum;
use Whity\Core\Document\Slots\BackgroundIssuing;
use Whity\Core\Document\Slots\SlotBindings;
use Whity\Core\Document\Theme\DocumentThemeRef;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Plan\PlanService;
use Whity\Core\Plan\PlanValidationException;
use Whity\Http\Validation\Field;

/**
 * The code registry of known website-settings keys (Website Settings feature).
 *
 * This class is the single source of truth for which setting keys exist, how
 * each value is validated, and the hardcoded fallback default used when neither
 * a per-tenant override nor a global default is stored. Values are persisted as
 * TEXT in the `app_settings` (global) and `tenant_settings` (per-tenant) tables;
 * the registry — not the schema — defines the typed contract, so a new key is
 * added here WITHOUT a migration.
 *
 * Known keys and their contracts:
 *  - `site_name`     non-empty string, <= 120 chars                 default "Whity"
 *  - `timezone`      a valid IANA tz id (DateTimeZone::listIdentifiers) default "UTC"
 *  - `locale`        BCP-47-ish short code `^[a-z]{2}(-[A-Z]{2})?$`  default "en"
 *  - `support_email` an RFC-valid email, OR empty to unset          default ""
 *
 * An unknown key is rejected (the service surfaces a 422). Validation never
 * throws on bad input — it returns a human-readable reason string the API layer
 * relays as a field detail.
 *
 * Stateless and side-effect free: safe to call from a FrankenPHP worker; holds
 * no request state.
 */
final class SettingsRegistry
{
    public const SITE_NAME = 'site_name';
    public const TIMEZONE = 'timezone';
    public const LOCALE = 'locale';
    public const SUPPORT_EMAIL = 'support_email';

    public const BRANDING_LOGO_WIDE = 'branding_logo_wide';
    public const BRANDING_LOGO_SQUARE = 'branding_logo_square';
    public const BRANDING_FAVICON = 'branding_favicon';
    // WHIT-1553: the logos for dark mode and dark surfaces, each falling back
    // to its light logo, and how tall the wide logo shows on sign-in
    // (`standard`, `large` or `larger`, size tokens in web/app/globals.css).
    public const BRANDING_LOGO_WIDE_DARK = 'branding_logo_wide_dark';
    public const BRANDING_LOGO_SQUARE_DARK = 'branding_logo_square_dark';
    public const BRANDING_LOGO_WIDE_SIZE = 'branding_logo_wide_size';
    public const LOGO_WIDE_SIZES = ['standard', 'large', 'larger'];

    // The workspace's one main colour (decision 2.8): a #RRGGBB hex, or empty
    // for Whity Blue. Branding derives the light and dark token sets from it
    // (TenantTheme). Tenant-overridable: each workspace is its own brand.
    public const BRANDING_MAIN_COLOR = 'branding_main_color';

    // WHIT-1225 (TH.1-TH.14): the workspace's chosen theme, by id ('' for the
    // installation's, which is Whity's own unless the operator chose one), and
    // the colour roles it set by hand on top, as JSON
    // `{"light": {role: "#rrggbb"}, "dark": {...}}`. The main colour above is
    // the theme's primary seed. Tenant-overridable; the global value is the
    // installation theme (30-themes.md section 5).
    public const BRANDING_THEME = 'branding_theme';
    public const BRANDING_THEME_OVERRIDES = 'branding_theme_overrides';
    // WHIT-1722 (SK.1-SK.7): the skin in use, by id ('' for none: Whity's own
    // look, and today's behaviour). The global value is the installation's, and
    // `skin` in product.json its default. A workspace may choose another; the
    // shell and the menus stay the installation's (50-skins section 7).
    public const BRANDING_SKIN = 'branding_skin';

    // MCP feature flag (WC-149b2fc9). Value is the literal string 'true' or
    // 'false'; an admin sets it per-tenant to enable the MCP endpoint.
    public const MCP_ENABLED = 'mcp.enabled';

    // WHIT-754: the plugin MCP tools this workspace's admin turned on as
    // always-on (listed directly next to search and call). Comma-separated tool
    // names; empty by default, so a plugin's request alone lists nothing
    // (owner decision 5). Edited from the MCP admin page.
    public const MCP_ALWAYS_ON_PLUGIN_TOOLS = 'mcp.always_on_plugin_tools';

    // Instance-governance flags (WC-696206d8). Global/operator-level: control
    // self-service signup for the whole instance. Literal 'true'/'false'.
    //   - self_registration_enabled: is the public POST /api/register open at all?
    //     Default 'false' (CLOSED) — a sovereign instance is operator-provisioned;
    //     the operator opens signup explicitly via instance settings.
    //   - registration_approval_required: when signup IS open, is a new owner
    //     membership created 'invited' (pending admin approval) instead of active?
    //     Default 'true' (approval required).
    public const SELF_REGISTRATION_ENABLED = 'auth.self_registration_enabled';
    public const REGISTRATION_APPROVAL_REQUIRED = 'auth.registration_approval_required';
    // Whether a self-provisioned workspace must be paid for before it does
    // anything. Off by default: turning it on is a commercial decision, and a
    // sovereign instance that sells nothing has no billing service to pay.
    public const REGISTRATION_PAYMENT_REQUIRED = 'auth.registration_payment_required';

    // Forgotten-password + 2FA-recovery instance governance
    // (WC-password-reset-2fa-recovery). Same two-toggle model as self-service
    // registration above, but with different secure-by-default choices: unlike
    // signing up (opt-in, closed by default), FORGETTING a password is routine
    // and expected, so self-service reset defaults OPEN; approval is an opt-in
    // extra gate for high-security tenants, so it defaults OFF (frictionless by
    // default).
    //   - self_password_reset_enabled: is POST /api/v1/auth/password/forgot open
    //     at all? Default 'true' (OPEN).
    //   - password_reset_approval_required: when a reset IS completed via a
    //     valid token, must an admin approve it before the new password takes
    //     effect? Default 'false' (frictionless).
    public const SELF_PASSWORD_RESET_ENABLED = 'auth.self_password_reset_enabled';

    /**
     * A maintenance window the operator announces (TplSystemStates). A signal for
     * the status page and the web app, not a gate: the API keeps answering, so an
     * operator is never locked out of turning it off.
     */
    public const MAINTENANCE_ACTIVE = 'maintenance.active';
    /** When it's expected to end, as ISO 8601; empty when nobody can say. */
    public const MAINTENANCE_UNTIL = 'maintenance.until';
    public const PASSWORD_RESET_APPROVAL_REQUIRED = 'auth.password_reset_approval_required';

    // How long a tenant invitation stays usable (WHIT-417). Deliberately NOT
    // global-only: a consultancy handing links to clients and a bank onboarding
    // staff want different windows, and the tenant that issues the invitation is
    // the one that knows which. Far longer than a password reset's hour because
    // the two answer different questions — a reset is a recovery the requester
    // is waiting on, an invitation is a decision the invitee may not act on
    // until they are back at a desk.
    public const INVITATION_TTL_DAYS = 'auth.invitation_ttl_days';

    // "I lost my 2FA device" recovery-REQUEST master switch
    // (WC-password-reset-2fa-recovery). Gates POST /api/v1/auth/2fa-recovery/request
    // (and its confirm step) — whether a locked-out user (lost BOTH password and
    // 2FA) may even SUBMIT a recovery request at all. There is no equivalent
    // "approval required" toggle here: unlike password reset, this flow is
    // ALREADY unconditionally approval-gated (see TwoFactorRecoveryService) —
    // there is no instant self-service version, since that would defeat the
    // point of a second factor. Default 'true' (permissive): without it a user
    // who loses both factors has no path back into their account short of an
    // out-of-band admin contact, and the built-in approval gate is the safety
    // net that makes a permissive default reasonable.
    public const SELF_2FA_RECOVERY_ENABLED = 'auth.self_2fa_recovery_enabled';

    // Instance SSO kill-switch (WC-28fb2e19). Global/operator-level: when 'false',
    // federated sign-in is disabled instance-wide (both operator and tenant IdPs).
    // Default 'true' — SSO is available where a provider is configured.
    public const SSO_ENABLED = 'auth.sso_enabled';

    // Linking without signing in (WHIT-2339). Global/operator-level, and read
    // only while `auth.sso_enabled` is 'false': signed-in people may still link
    // their account at the operator's provider, so AI apps that sign in there
    // can work for them. The provider does nothing else: no sign-in, joining,
    // invitation, form, app or confirmation. Default 'false'.
    // See Api\SsoAuthHandler.
    public const SSO_LINK_ONLY = 'auth.sso_link_only';

    // The sign-in services beside each other (WHIT-2344). Global/operator-level.
    //   - order: provider keys with commas between them, first one first. One
    //     that isn't named comes after those that are, by its key, so an empty
    //     order is the order there always was.
    //   - note_*: a short plain line under the buttons, in English and Arabic.
    // See Core\Identity\SignInServices.
    public const SIGN_IN_ORDER = 'auth.sign_in_order';
    public const SIGN_IN_NOTE_EN = 'auth.sign_in_note_en';
    public const SIGN_IN_NOTE_AR = 'auth.sign_in_note_ar';
    public const SIGN_IN_NOTE_MAX = 120;
    //   - link_*: one link beside that line, a page on this site or an https
    //     address, with its own words. Shown only with an address and words.
    public const SIGN_IN_LINK_URL = 'auth.sign_in_link_url';
    public const SIGN_IN_LINK_EN = 'auth.sign_in_link_en';
    public const SIGN_IN_LINK_AR = 'auth.sign_in_link_ar';
    public const SIGN_IN_LINK_MAX = 60;
    // Matching people by email for their AI apps (WHIT-2340). Global/operator-level.
    // When 'true', the operator's sign-in provider may read who belongs to a
    // workspace here (name, email and language), and an AI app somebody allows
    // there works for them without linking first when both sides have proved the
    // same address. Never for administrators, people with two-step or the System
    // workspace. Default 'false'. See Core\Identity\AiAppMatch.
    public const AI_APP_EMAIL_MATCH = 'auth.ai_app_email_match';

    // Whose people that covers: 'members' (default) or 'members_customers'.
    // Anything else that is stored means members only.
    public const AI_APP_EMAIL_MATCH_WHO = 'auth.ai_app_email_match_who';

    // Self-service workspace on a first federated sign-in. Global/operator-level.
    // When 'true', a person who signs in through an OPERATOR (global-trust,
    // tenant 0) identity provider and holds no membership anywhere gets a new
    // workspace of their own, as its owner, instead of bouncing with
    // `no_membership`. It is the federated twin of self-registration: the
    // identity provider has already verified the address, so no password and
    // no approval queue is involved. Tenant-trust providers never trigger it.
    // Default 'false': a sovereign instance is operator-provisioned.
    public const SSO_SELF_PROVISION_WORKSPACE = 'auth.sso_self_provision_workspace';

    // Creating more workspaces while signed in (WHIT-1169). Global/operator-level.
    // When 'true', any signed-in person may create another workspace from the
    // workspace switcher or Ctrl+K and becomes its owner; it starts on the
    // default plan, behind the payment gate when registration requires payment.
    // Default 'false': a sovereign instance is operator-provisioned. On
    // app.whity.dev the operator turns it on.
    public const WORKSPACES_SELF_CREATE_ENABLED = 'workspaces.self_create_enabled';

    // How many workspaces one person may own (WHIT-1169). Global/operator-level.
    // Counted over workspace_owners, so co-owned workspaces count for each owner,
    // without the paid ones (WHIT-1817): free, trial, lapsed and closing ones count.
    // '0' means no limit (the self-hosted default); app.whity.dev uses 3.
    public const WORKSPACES_MAX_OWNED_PER_PERSON = 'workspaces.max_owned_per_person';

    // Whether owners may delete their workspaces (WHIT-1368, MW.13). Global/
    // operator-level. 'auto' follows workspaces.self_create_enabled: where
    // people can't create a workspace, deleting one could delete the whole site.
    // Off until the operator chooses, for as long as deletion is new.
    public const WORKSPACES_SELF_DELETE = 'workspaces.self_delete';

    // After how many days no backup of this installation holds a deleted
    // workspace any more (WHIT-1368). Global/operator-level. Whity can't know
    // it, so '0' (the default) says nothing about days to the owner.
    public const WORKSPACES_BACKUP_DAYS = 'workspaces.backup_days';

    // Handles no workspace may take, besides Whity's own reserved words
    // (design section 36, HD.2; WHIT-1363). Global/operator-level: one
    // handle per line or comma, for local brands and words the operator
    // doesn't want used. Doesn't move a handle already in use.
    public const HANDLES_RESERVED = 'handles.reserved';

    // The plan a person's second and later OWNED workspaces start on (WHIT-1203).
    // Global/operator-level. A person's first owned workspace starts on
    // `billing.default_plan` (Free on app.whity.dev); every further one they
    // create starts on this plan in a trial, then read-only until paid, so
    // owning more than one workspace is paid ("each new workspace pays"). Once
    // an unpaid trial ends the workspace is read-only (block_writes), never
    // closed, and nothing is deleted (owner 2026-11-17).
    // Being invited into workspaces is never counted. '' (the default) means
    // "same as the default plan": a self-hosted install pays only for paid
    // plugins (BM.3) and is unchanged.
    public const WORKSPACES_ADDITIONAL_PLAN = 'workspaces.additional_plan';

    // How long that trial lasts, in days (WHIT-1203). Global/operator-level.
    // Default '30' (owner 2026-11-17). '0' means no trial: the workspace is
    // read-only until it is paid. Read only when `workspaces.additional_plan` is set.
    public const WORKSPACES_ADDITIONAL_TRIAL_DAYS = 'workspaces.additional_trial_days';

    // Whether a person's FIRST owned workspace also starts on
    // `workspaces.additional_plan` in its trial. Global/operator-level.
    // For a deployment that sells one product with no free tier: a new
    // customer tries it first and is asked to pay when the trial ends,
    // instead of paying before they have seen it. Covers both ways a
    // workspace is made (creating one while signed in, and the "no
    // workspace yet" step after a federated sign-in). Default 'false':
    // the first workspace starts on `billing.default_plan`, as before.
    // Read only when `workspaces.additional_plan` is set.
    public const WORKSPACES_FIRST_TRIAL = 'workspaces.first_trial';
    // Password sign-in on this server (WHIT-1168). Global/operator-level. When
    // 'false', people sign in and sign up only through the operator's identity
    // provider (app.whity.dev: Whity ID): password sign-in, reset, registration
    // with a password and local two-step set-up refuse. Default 'true': a
    // self-hosted core keeps its own sign-in (ADR 0019). Break-glass:
    // WHITY_PASSWORD_SIGN_IN=force, see Core\Identity\PasswordSignIn.
    public const PASSWORD_SIGN_IN = 'auth.password_sign_in';

    // Sign-in with a six-digit code sent by email, with no password
    // (WHIT-1617). Global/operator-level. A form that asks for sign-in then
    // asks only for an email address, and its workspace's sign-up rules decide
    // who may join. Default 'false'. See Auth\EmailSignInCodes.
    public const EMAIL_CODE_SIGN_IN = 'auth.email_code_sign_in';

    // Signing in to an app on somebody's device, such as Whity Desktop, through
    // this server's pages in the browser (WHIT-2175). Global/operator-level.
    // Default 'true': every server takes its own apps without setting anything
    // up (ADR 0019). When 'false', /auth/app/start, an app's sign-in through a
    // provider and the exchange of its code all refuse. See Api\AppStartHandler.
    public const APP_SIGN_IN = 'auth.app_sign_in';

    // Desktop-client login TTL (WC-desktop-ttl). The maximum wall-clock a
    // native/desktop client's cached login (its device credential) stays valid
    // before the app must re-authenticate ONLINE — even offline, the client
    // hard-locks once this elapses since its last successful online auth. A whole
    // number of HOURS; per-tenant overridable (NOT global-only), capped at 2160h
    // (= 90 days, the device-credential ceiling in DeviceCredentialService), so it
    // can only ever SHORTEN that lifetime. Enforced server-side by capping the
    // issued credential + exchanged session, and echoed on the device-token
    // exchange so the client learns its offline window without needing settings:read.
    public const AUTH_DESKTOP_LOGIN_MAX_HOURS = 'auth.desktop_login_max_hours';

    // Storage backend selection + S3-compatible config (WC-b8c5a271 / WC-28fb2e19).
    // Global/operator-level. `storage.driver` selects local (default) or s3; the
    // s3.* keys configure the bucket. The S3 SECRET KEY is NOT a setting — it is
    // sourced from the STORAGE_S3_SECRET_KEY env (deployment secret), never stored
    // in app_settings nor exposed on the settings API.
    public const STORAGE_DRIVER = 'storage.driver';
    public const STORAGE_S3_ENDPOINT = 'storage.s3.endpoint';
    public const STORAGE_S3_REGION = 'storage.s3.region';
    public const STORAGE_S3_BUCKET = 'storage.s3.bucket';
    public const STORAGE_S3_ACCESS_KEY = 'storage.s3.access_key';
    public const STORAGE_S3_PATH_STYLE = 'storage.s3.path_style';
    public const STORAGE_S3_PUBLIC_BASE_URL = 'storage.s3.public_base_url';

    // Email transport + notification settings (WC-email). Global/operator-level:
    // mail is configured once for the whole instance. `mail.transport` selects
    // the backend (none/log/smtp); the smtp.* keys configure the server. The
    // SMTP PASSWORD is deliberately NOT a registry setting — it is stored
    // write-only and encrypted at rest ({@see \Whity\Core\Security\EncryptedSecretStore})
    // under the app_settings key `mail.smtp.password_encrypted`, never exposed on
    // the settings API. The events.* toggles gate the individual customer
    // notifications dispatched from platform hooks.
    public const MAIL_TRANSPORT = 'mail.transport';
    public const MAIL_SMTP_HOST = 'mail.smtp.host';
    public const MAIL_SMTP_PORT = 'mail.smtp.port';
    public const MAIL_SMTP_ENCRYPTION = 'mail.smtp.encryption';
    public const MAIL_SMTP_USERNAME = 'mail.smtp.username';
    // WHIT-901: how SMTP signs in, 'password' or 'oauth2'. The default keeps every
    // existing install on its password. The client secret and refresh token, like
    // the password, are not registry settings: see Mail\OAuth\SmtpOAuthStore.
    public const MAIL_SMTP_AUTH_MODE = 'mail.smtp.auth_mode';
    public const MAIL_OAUTH_PROVIDER = 'mail.oauth.provider';
    public const MAIL_OAUTH_CLIENT_ID = 'mail.oauth.client_id';
    public const MAIL_OAUTH_MICROSOFT_TENANT = 'mail.oauth.microsoft_tenant';
    public const MAIL_FROM_ADDRESS = 'mail.from_address';
    public const MAIL_FROM_NAME = 'mail.from_name';
    public const MAIL_EVENT_WELCOME = 'mail.events.welcome_enabled';
    public const MAIL_EVENT_APPROVAL = 'mail.events.approval_enabled';
    public const MAIL_EVENT_INVITATION = 'mail.events.invitation_enabled';
    public const MAIL_EVENT_VERIFICATION = 'mail.events.verification_enabled';
    // Account/tenant removal notices — the friendly "sorry to see you go" farewell
    // and the terms-of-service termination notice (both fire on membership removal).
    public const MAIL_EVENT_DELETION = 'mail.events.deletion_enabled';
    // Forgotten-password emails (WC-password-reset-2fa-recovery): the reset-link
    // sent on POST /api/v1/auth/password/forgot, and the courtesy "your reset was
    // approved" notice sent when an admin-approved reset is applied. Also reused
    // by the 2FA-recovery-approval path's follow-up reset link (same underlying
    // password-reset primitive).
    public const MAIL_EVENT_PASSWORD_RESET = 'mail.events.password_reset_enabled';
    // Email TEMPLATE branding (WC-email): the customisation surface for the
    // transactional email layout. brand_color is a #RRGGBB hex; footer_text is a
    // free-form line shown in every message footer.
    public const MAIL_BRAND_COLOR = 'mail.brand_color';
    public const MAIL_FOOTER_TEXT = 'mail.footer_text';

    // Billing / payment-wall governance (WC-billing). Operator-global defaults the
    // per-tenant subscription state falls back to.
    public const BILLING_ENFORCEMENT_DEFAULT = 'billing.enforcement_default';
    public const BILLING_GRACE_DAYS = 'billing.grace_days';

    // SEATS (#seats). A tenant buys seats for its people; `members.max` (an
    // ENTITLEMENT, so a plan sets it per tenant) is how many. These two say how
    // the instance treats that number, because instances differ on both:
    //
    //   - seats.enforcement: what happens when the tenant is at its limit.
    //     'off' does not count at all, 'warn' counts and reports but never
    //     refuses, 'block' refuses the addition. Per-tenant overridable.
    //   - seats.count_invited: does an outstanding INVITATION hold a seat?
    //     True is the honest default — an invitation is a seat somebody has
    //     been promised, and not counting it lets a tenant invite a thousand
    //     people past a limit of ten and reach it the moment they accept.
    //     Instances that treat a seat as "someone actually working" set it off.
    // WHICH DEVICES A PER-DEVICE PRICE COUNTS. "Per device" is at least three
    // billing models and they produce different invoices from identical facts:
    //
    //   activated         — billed from the moment a code was redeemed and the
    //                       unit entered service. The default, because it is
    //                       what a customer intuitively thinks they pay for and
    //                       it does not bill them for stock in a cupboard.
    //   provisioned       — billed from the moment a serial was imported.
    //   active_in_period  — billed only if the unit was seen during the period.
    //
    // Migration 146 records provisioned_at, activated_at and last_seen_at as
    // SEPARATE facts precisely so this can be a setting rather than a schema
    // decision: a deployment that changes its mind changes a value here instead
    // of migrating historical invoices.
    public const LICENSING_BILLING_BASIS = 'licensing.billing_basis';

    public const SEATS_ENFORCEMENT = 'seats.enforcement';
    public const SEATS_COUNT_INVITED = 'seats.count_invited';

    // METERED LIMITS (documents rendered per day or month). 'warn', the
    // default since the business model (BM.17), counts and lets the action go
    // ahead; 'block' refuses past the limit, for an operator who opts in.
    // Global-only for the same reason as seats.enforcement.
    public const METERS_ENFORCEMENT = 'meters.enforcement';

    // INVOICING (#billing). Every one of these differs per deployment, which
    // is exactly why none of them is a constant in the invoicing code.
    //
    // Tax is a RATE IN BASIS POINTS: 16% is 1600 and 7.5% is 750, so a rate
    // is an integer and never a float. It defaults to ZERO rather than to any
    // country's rate, because charging tax an operator is not registered to
    // collect is a worse failure than not charging it, and a default that is
    // wrong for everyone outside one jurisdiction gets shipped unnoticed.
    // `tax_label` is what the invoice calls it ('VAT', 'GST', 'Sales Tax').
    //
    // `tax_inclusive` says whether quoted prices already contain the tax.
    // Either way the invoice stores its subtotal NET, so the arithmetic
    // invariant holds; this only decides how a price is decomposed.
    //
    // The seller an invoice is from is the workspace's company (COMPANY_*).
    //
    // `default_currency` is THE WORKSPACE'S CURRENCY (CU.4): what new prices,
    // services and documents start in, and what Money shows when a screen has
    // no row of its own. USD since design 3.5.1; workspaces that existed before
    // were pinned to the currency they had (migration 277), and every stored
    // amount keeps its own row's currency whatever this says.
    public const BILLING_DEFAULT_CURRENCY = 'billing.default_currency';
    // The plan_key a new workspace is put on. Empty means none, which is every
    // install that does not sell plans. Global-only: a workspace does not get to
    // choose what the operator gives new workspaces.
    public const BILLING_DEFAULT_PLAN = 'billing.default_plan';
    public const BILLING_TAX_RATE_BP = 'billing.tax_rate_bp';
    public const BILLING_TAX_LABEL = 'billing.tax_label';
    public const BILLING_TAX_INCLUSIVE = 'billing.tax_inclusive';
    public const BILLING_PAYMENT_TERMS_DAYS = 'billing.payment_terms_days';

    // THE COMPANY (WHIT-788, #1439): the workspace's own facts, which documents,
    // letterheads and invoices all read. Per-tenant overridable, so in a
    // white-label deployment each tenant prints and invoices as itself. Moved
    // from billing.seller_*, which said billing about something that isn't.
    // The logo is branding's (BRANDING_LOGO_*). Arabic names come with WHIT-780.
    public const COMPANY_NAME = 'company.name';
    public const COMPANY_ADDRESS = 'company.address';
    public const COMPANY_TAX_ID = 'company.tax_id';
    public const COMPANY_PHONE = 'company.phone';
    public const COMPANY_EMAIL = 'company.email';
    /**
     * The company's name and address in Arabic, for a letterhead printed in
     * English and Arabic (design 3.4, `letterhead.layout: bilingual`).
     */
    public const COMPANY_NAME_AR = 'company.name_ar';
    public const COMPANY_ADDRESS_AR = 'company.address_ar';

    // THE WEBSITE (WS.5, WS.19): what whity.dev reads from this instance.
    // Global-only: the operator's own marketing site, not any workspace's.
    /**
     * The plans page's marketing layer as JSON: per plan key the Arabic name,
     * tagline, features shown, highlight and the link, plus the currency and the
     * dedicated-hosting "from" price. Prices, limits, order and visibility come
     * from the plans themselves. Read by {@see \Whity\Core\Plan\WebsitePlans}.
     */
    public const WEBSITE_PLANS = 'website.plans';
    /**
     * The slug of the workspace whose inbox receives the website's contact form.
     * Empty turns the form off ({@see \Whity\Api\PublicContactApiHandler}).
     */
    public const WEBSITE_CONTACT_WORKSPACE = 'website.contact_workspace';
    /** Where each request from that form is emailed at once (WHIT-2115). Empty sends none. */
    public const WEBSITE_CONTACT_EMAIL = 'website.contact_email';
    /** Whether the visitor gets a short confirmation email (WHIT-2115). */
    public const WEBSITE_CONTACT_CONFIRM = 'website.contact_confirm';

    // NUMBERING is GLOBAL-ONLY, unlike everything above. A per-tenant
    // override would make the meaning of the (series, number) uniqueness
    // index depend on a setting a tenant admin can change, which is how a
    // sequence quietly starts issuing duplicates.
    //
    //   format : placeholders {YYYY}, {YY}, {MM} and {SEQ:n} (zero-padded
    //            to n digits). Anything else is literal.
    //   scope  : 'shared'     — one sequence for the whole platform, which
    //                           is correct when the operator is the seller.
    //            'per_tenant' — one per tenant, for resale deployments where
    //                           each tenant issues as its own legal seller.
    //   reset  : when the counter restarts. Most tax authorities expect a
    //            yearly sequence; 'never' is the safest and least common.
    public const BILLING_INVOICE_NUMBER_FORMAT = 'billing.invoice_number_format';
    public const BILLING_INVOICE_NUMBER_SCOPE = 'billing.invoice_number_scope';
    public const BILLING_INVOICE_NUMBER_RESET = 'billing.invoice_number_reset';

    // PAYMENT RAILS (#billing). Which rails this instance offers.
    //
    // WHITY NO LONGER PROCESSES PAYMENTS ITSELF. The CliQ rail that used to
    // live here — alias, bank name, reference prefix, and the semi-automatic
    // reconciliation around them — has been removed: taking money against a
    // bank moved to a separate payment service, and a second implementation
    // inside the application would be a second place for money to go wrong.
    //
    // What remains is the SEAM. Whity still records what it is owed and what
    // has been paid; a rail is whatever tells it money arrived, and the
    // adapter interface is where the payment service will plug in.
    //
    // A RAIL'S SHARED SECRET IS NOT A REGISTRY KEY, deliberately, and that
    // outlives any particular rail. It follows the SMTP password's pattern —
    // an `app_settings` key that is NOT registered here, encrypted at rest,
    // and therefore never surfaced by GET /settings, which only iterates
    // registry keys. See {@see \Whity\Core\Payment\PaymentSecrets}.
    //
    // `payments.mock_enabled` exists so a deployment can exercise the whole
    // lifecycle without any real rail at all. It defaults OFF and is
    // global-only: a tenant able to turn on a rail that settles its own
    // invoices for free is the sharpest possible privilege escalation.
    public const PAYMENTS_MOCK_ENABLED = 'payments.mock_enabled';

    // #2206: whether `schedule:run` starts the local billing run (issues
    // invoices for subscriptions core bills itself) and the dunning sweep
    // (locks tenants with overdue invoices). OFF and global-only: a
    // deployment whose subscriptions belong to the billing service (Whity
    // Pay) must not start invoicing or locking anyone because it upgraded.
    public const BILLING_LOCAL_RUNS_ENABLED = 'billing.local_runs_enabled';

    // DUNNING (#billing). One setting says the whole retry policy: a list of
    // day offsets FROM THE DUE DATE, so "1,3,7" is three attempts on days 1,
    // 3 and 7 rather than 1, 4 and 11. Locking is separate from the last
    // retry because running out of attempts and losing access are different
    // events, and the gap between them is where a human still has time to
    // pay. Both are per-tenant overridable: a deployment will want to chase
    // its enterprise customers differently from its self-service ones.
    public const DUNNING_RETRY_SCHEDULE_DAYS = 'dunning.retry_schedule_days';
    public const DUNNING_LOCK_AFTER_DAYS = 'dunning.lock_after_days';

    // AFFILIATE PROGRAMME. Whether a refunded payment claws its commission
    // back, and it is a COMMERCIAL decision rather than a technical one —
    // which is exactly why it is a setting and not a constant.
    //
    // Clawing back is correct: the revenue did not happen, so the share of it
    // did not either. It is also the term affiliates like least, and a company
    // that can afford to absorb refunds may choose to as a selling point. The
    // default claws back, because absorbing it is a promise to pay out of
    // money nobody collected, and that is a decision somebody should make
    // deliberately rather than inherit.
    //
    // GLOBAL-ONLY. The payer is the platform, not the tenant: a per-tenant
    // override would mean a referred customer's own settings decided what
    // their referrer is paid.
    public const AFFILIATE_CLAWBACK_ON_REFUND = 'affiliate.clawback_on_refund';

    // What is kept back from an affiliate payout and remitted on their behalf,
    // in BASIS POINTS (500 = 5%). Zero means none is withheld.
    //
    // ZERO BY DEFAULT, AND THAT IS THE RISKY DIRECTION. Withholding money
    // nobody instructed us to withhold is worse than not withholding — it
    // takes cash from somebody who then has to reclaim it from a tax
    // authority — so it starts off and an operator turns it on. The danger is
    // the familiar one of a zero nobody notices, which is mitigated by making
    // it VISIBLE rather than implicit: the rate is snapshot onto every payout
    // row, returned by the API, and stated on the screen even when it is zero.
    //
    // GLOBAL-ONLY. It is a fact about the paying company's obligations, not
    // about any tenant.
    public const AFFILIATE_WITHHOLDING_BP = 'affiliate.withholding_bp';

    // Plugin marketplace (WC plugin-store): comma-separated allowlist of trusted
    // store HOSTS the install-from-store endpoint may fetch packages from. The
    // default is Whity's own store, app.whity.dev (WHIT-1003); EMPTY = the feature
    // is OFF — no store is trusted. This is the PRIMARY SSRF control for
    // server-side package fetches.
    public const PLUGINS_STORE_ALLOWED_HOSTS = 'plugins.store_allowed_hosts';

    // Plugin marketplace MASTER switch (WC-feature-flags-audit). A sovereign
    // deployment may want to instantly kill every outbound call the store
    // integration makes (install-from-store + the catalogue browser) without
    // losing its configured `plugins.store_allowed_hosts` list — mirrors
    // SSO_ENABLED's shape (an additional global kill-switch layered on top of
    // per-feature configuration, not a replacement for it). Checked FIRST, before
    // the allowlist, in InstallFromStoreApiHandler. Defaults 'true' (opt-OUT) —
    // NOT 'true' because network calls are safe by default, but because the
    // allowlist emptiness is already the PRIMARY off-switch (empty by default on
    // a fresh install); defaulting this to 'true' avoids silently breaking an
    // existing deployment that already configured trusted hosts before this flag
    // shipped.
    public const PLUGINS_STORE_ENABLED = 'plugins.store_enabled';

    // Serve a code plugin's MCP prompts only while it carries a live Verified mark from the
    // Whity store (WHIT-1014, VERIFIED-PLUGINS-SECURITY.md 4.1). Off by default, so nothing
    // changes until the operator turns it on; mounted and uploaded plugins have no mark, so
    // their prompts stop with it on. GLOBAL-ONLY: code plugins are install-wide. Tools are not
    // gated by this; they keep their own permission checks.
    public const PLUGINS_MCP_PROMPTS_REQUIRE_MARK = 'plugins.mcp_prompts_require_mark';

    // WHIT-1308 (#2189): let a code plugin from a trusted store install without a valid
    // Whity attestation. OFF by default, so an unsigned package is refused. A temporary
    // override, owner decision 2026-11-20, until Whity signs store packages; turning it on
    // or off and every unsigned install it lets through are in the audit log. GLOBAL-ONLY:
    // code plugins are install-wide, and only the operator installs them.
    public const PLUGINS_STORE_ALLOW_UNSIGNED = 'plugins.store_allow_unsigned';

    // SDK 1.102 (WHIT-985): the code plugins the operator lets send Whity's own billing
    // emails (receipts, failed payments) to a workspace's payers, in the INSTANCE's brand
    // (Mail\BillingEmails). Comma-separated plugin names; EMPTY by default, so nothing can
    // send them until the operator names a plugin. GLOBAL-ONLY: mail in the instance's
    // brand to any workspace is a phishing path, and code plugins are install-wide.
    public const PLUGINS_BILLING_EMAIL_SENDERS = 'plugins.billing_email_senders';

    // Document/label designer server-side render tier (ADR 0012 / WC-docdesigner
    // Track 2). GLOBAL-ONLY operator switch: the render endpoint calls out to the
    // separate `whity_render` Docker service (headless-Chromium + Puppeteer), a
    // heavyweight OPTIONAL add-on not every sovereign deployment wants running.
    //
    // Default 'true' since WHIT-1001, and that does NOT make rendering opt-out:
    // printing also needs a READY render service (RenderServiceClient::
    // readiness(): configured with a >= 32-char shared secret, reachable, built
    // for this core release, accepting the secret). Running that service is the
    // opt-in; this setting is the operator's way to switch printing off while it
    // runs. When either half says no, the route returns a clean 503 naming why
    // (never a raw exception), and when the switch is off it never makes the
    // internal HTTP call.
    public const DOCUMENTS_RENDER_ENABLED = 'documents.render_enabled';

    // The workspace's default document theme (editor M4d, E.44): a theme ref,
    // `whity.standard` or `tenant.<key>`. A document that names no theme of its
    // own uses the default for its kind (DOCUMENTS_THEME_BY_KIND), then this.
    // Replaces documents.print_color, which migration 173 moved into the
    // workspace theme. Tenant-overridable; written with documents:themes.
    public const DOCUMENTS_THEME = 'documents.theme';
    // Per-kind defaults over DOCUMENTS_THEME: a JSON object of document kind
    // => theme ref, e.g. {"label":"tenant.labels"}. Empty for none.
    public const DOCUMENTS_THEME_BY_KIND = 'documents.theme_by_kind';
    // The workspace's template slot bindings (WHIT-742, DOCUMENT-AUTOMATION
    // 3.2): a JSON object of slot key => template id. Written only through
    // PUT /api/document-template-slots/{key} (documents:publish), which checks
    // the template fits the slot; the settings PATCH refuses it. Empty for none.
    public const DOCUMENTS_SLOT_BINDINGS = 'documents.slot_bindings';
    // Which plugins may issue documents with no person (WHIT-742 slice 3,
    // DOCUMENT-AUTOMATION 3.7): a JSON list of plugin names. Off for every
    // plugin until a documents:publish holder allows it with
    // PUT /api/document-background-issuing/{plugin}; the settings PATCH
    // refuses it. Empty for none.
    public const DOCUMENTS_BACKGROUND_ISSUING = 'documents.background_issuing';

    // Render batch limits (ADR 0012): per-tenant-overridable ceilings so an
    // operator can tune them without a code deploy, "no hardcoded values" per
    // convention. Resolution is tenant override -> global default -> this
    // registry default (same precedence as every other SettingsService::effective()
    // key) — unlike DOCUMENTS_RENDER_ENABLED, these are ordinary tenant-overridable
    // keys (a per-tenant ceiling is meaningful; the master on/off switch is not).
    //   - render_max_rows: max dataset rows accepted in one render request.
    //   - render_max_pages: max TOTAL render units (dataRows x template pages,
    //     counted BEFORE any N-up sheet tiling collapses them onto fewer physical
    //     sheet pages) accepted in one render request.
    //   - render_max_template_bytes: max size (bytes, JSON-encoded) of the
    //     template payload sent to the render service.
    public const DOCUMENTS_RENDER_MAX_ROWS = 'documents.render_max_rows';
    public const DOCUMENTS_RENDER_MAX_PAGES = 'documents.render_max_pages';
    public const DOCUMENTS_RENDER_MAX_TEMPLATE_BYTES = 'documents.render_max_template_bytes';

    // FLOWING-mode ceilings (#1072). The three keys above bound a fixed-canvas
    // render, where one template page is one PDF page and the total is therefore
    // known before anything is sent. A flowing document is defined by NOT having
    // that property: how many pages a content tree becomes is decided by the
    // paginator, at render time, from the content. There is consequently no
    // honest pre-flight page ceiling to enforce, and a post-hoc one would refuse
    // work already paid for in full — so these bound the INPUT, which is what
    // can actually be measured in advance.
    //
    //   - flow_max_blocks: how many content blocks one tree may carry.
    //   - flow_max_table_rows: the largest single table in it.
    //   - flow_max_bytes: the JSON-encoded size of the whole payload.
    //
    // The render service enforces its own HARD versions of all three
    // (RENDER_FLOW_MAX_* in render-service/src/flow/document.js) and these
    // default to the same numbers, which means core adds no ceiling of its own
    // until an operator sets one. That is the intended resting state: the point
    // of these keys is that a ceiling can be lowered FOR ONE TENANT — a tenant
    // issuing hundred-page submissions and a tenant printing two-page receipts
    // should not be held to one number — which the service, having no idea
    // tenants exist, cannot do.
    //
    // Raising one ABOVE the service's hard limit is allowed and is not a trap:
    // the service answers 422 naming the limit, and {@see
    // \Whity\Core\Document\Render\RenderServiceClient} relays that as a 422
    // rather than an outage.
    public const DOCUMENTS_FLOW_MAX_BLOCKS = 'documents.flow_max_blocks';
    public const DOCUMENTS_FLOW_MAX_TABLE_ROWS = 'documents.flow_max_table_rows';
    public const DOCUMENTS_FLOW_MAX_BYTES = 'documents.flow_max_bytes';

    // Whether a render may be PERSISTED as a document record + a stored
    // artifact (#947 item 1). Distinct from DOCUMENTS_RENDER_ENABLED above,
    // which asks whether the render CONTAINER exists at all; this asks whether
    // the output may be written to the tenant's storage, which is the part that
    // consumes space without bound.
    //
    // Tenant-overridable, unlike the master switch, and for the same reason the
    // render ceilings are: on a multi-tenant instance one tenant can be issuing
    // documents while another is only previewing labels, and an operator should
    // be able to hold back the second without turning off the first.
    //
    // Default TRUE — deliberately opt-OUT, like the master switch since
    // WHIT-1001. Rendering is off until a render service is running, so an
    // instance that reaches this key has deliberately set one up; an off-by-default gate
    // would make a correctly-documented `persist: true` answer 503 on a
    // correctly-configured deployment, discoverable only by reading this file.
    // That is precisely the complaint #947 records about the master switch
    // being silently global-only, and it should not be reproduced one key down.
    public const DOCUMENTS_PERSIST_ENABLED = 'documents.persist_enabled';

    // Routing ceilings (#947 item 3). Both resolve per-tenant, then global, then
    // the registry default — the ordinary SettingsService::effective() chain, so
    // neither number is ever written into the engine.
    //
    //   - routing_max_steps: how many steps one route may declare. Bounds
    //     AUTHORING: a route is created complete, in one transaction, so the
    //     step count is the size of that transaction.
    //   - routing_max_recipients_per_step: how many people one step may resolve
    //     to. Bounds DELIVERY, which is the unbounded one — a `role` rule
    //     against a tenant-wide role fans out to however many people hold it,
    //     and every one of them is an inbox row written inside the acting
    //     person's request.
    //
    // Exceeding either is a 422 that NAMES the number, never a truncation.
    // Delivering to the first 500 of 900 and reporting success is the
    // stored-recipient-list failure #947 exists to prevent, reached by a
    // different route: the run looks fine and a whole group never hears about
    // the document. Tenant-overridable for the reason the render ceilings are —
    // one tenant circulating institution-wide notices and another routing
    // three-person approvals want genuinely different numbers.
    public const DOCUMENTS_ROUTING_MAX_STEPS = 'documents.routing_max_steps';
    public const DOCUMENTS_ROUTING_MAX_RECIPIENTS_PER_STEP = 'documents.routing_max_recipients_per_step';

    // What "this node approved" MEANS when the node resolves to a thousand
    // people (#1014). A route step names a RULE, never a person, so an approval
    // step can fan out — and the rule for how many of them have to say yes is
    // the single most consequential value in the feature, because getting it
    // wrong is INVISIBLE: a document approved by one instructor out of a
    // thousand looks in every screen and in the trail exactly like a document
    // that was properly authorised.
    //
    // So it is explicit rather than an implicit "any", and it resolves through
    // the ordinary chain with one extra layer on top: the STEP's own override,
    // then per-tenant, then global, then the default below. A deployment that
    // configures nothing gets `all`; a tenant that changes its mind changes every
    // step at once without a row being rewritten.
    //
    // {@see \Whity\Core\Document\Routing\RouteQuorum} carries the argument for
    // the default, in short: the two ways of being wrong are not symmetric. Too
    // few approvals is a silent authority failure discovered in an audit years
    // later; too many is a document that visibly stops and a complaint the same
    // afternoon. A default protects the deployment where nobody thought about
    // this, so it is the loud one — and for the ordinary single-approver step
    // (`the dean signs off`) `all` and `any` are the same rule anyway, so the
    // default only differs from `any` exactly where `any` is dangerous.
    public const DOCUMENTS_ROUTING_APPROVAL_QUORUM = 'documents.routing_approval_quorum';

    // HOW a routing event reaches the people it named (#1054) — a
    // comma-separated list of notification channels, e.g. `in_app,email`.
    //
    // THIS IS THE OPERATOR'S HALF OF A DELIBERATE SPLIT, and the split is the
    // whole reason the key exists rather than a `"delivery": "email"` field on a
    // route step. A step declares INTENT — *these people are told, and are not
    // asked to act* — which is a property of the route DESIGN and has to travel
    // with the template. The CHANNEL is not: it is a fact about how this
    // organisation reaches its people, and putting it on the step would mean
    // re-authoring every route in the tenant to move from e-mail to in-app.
    // Platform declares capability, operator decides presentation.
    //
    // TENANT-OVERRIDABLE, because it is exactly the kind of question two tenants
    // on one instance answer differently: a faculty circulating notices to
    // instructors who never open the app needs e-mail, and a workshop whose
    // technicians live in the app does not want the mail volume.
    //
    // EMPTY IS A LEGITIMATE VALUE and means "notify nobody" — an operator turning
    // routing notifications off entirely. That reading is safe in a way that an
    // empty CEILING would not be (see `positiveSetting()`, where "0" must never
    // silently mean "no limit"): the failure mode here is a missed notification,
    // and the trail, the inbox and every folder are unaffected, because none of
    // them is derived from a notification.
    public const DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS = 'documents.routing_notification_channels';
    // The switch for QR verification codes on documents (#1036). Since the old
    // designer went (editor M4c) it is the only one: the code is automatic and
    // printed at the end of every document issued while it is on. See
    // {@see \Whity\Core\Document\Qr\DocumentQrPolicy}.
    //
    // TENANT-OVERRIDABLE, unlike DOCUMENTS_RENDER_ENABLED above, and the
    // difference is real rather than a preference: the render switch asks
    // whether a Chromium container exists on this machine, which no tenant can
    // answer for itself. This one asks whether an ORGANISATION publishes
    // verifiable documents, which is exactly a per-tenant decision — a registry
    // issuing certificates and a workshop circulating internal memos want
    // different answers on the same instance.
    //
    // Default TRUE (the owner's call, 13 Dec 2026): every workspace needs paper
    // a stranger can check. It publishes an UNAUTHENTICATED verification surface
    // for that tenant's documents: anyone holding a printed sheet learns that
    // the organisation issued a document on a date, which the paper already
    // says. A tenant or an operator that wants no public page switches it off.
    //
    // Not a FEATURE_FLAG_KEY, deliberately. That tab is instance-wide capability
    // toggles with no per-tenant surface, and putting a tenant-overridable key
    // there would give an operator a switch that looks global and is not.
    public const DOCUMENTS_QR_ENABLED = 'documents.qr_enabled';

    // What the PUBLIC verification page discloses (#1036). The whole vocabulary
    // and the argument for where it stops are in
    // {@see \Whity\Core\Document\Qr\VerificationPresenter}.
    //
    //   undated — `minimal` with the date removed and nothing else changed:
    //             genuine or not, the issuing ORGANISATION, and the reference.
    //             Added by #1068 so a tenant that wants no date on the public
    //             page can SAY so, rather than acquiring it as a side effect of
    //             `ui.hide_dates` — which governs its own staff's screens and
    //             deliberately does not reach here, because a stranger holding
    //             a printed sheet is a different audience and for them the date
    //             is doing real work.
    //   minimal — the default: genuine or not, the issuing ORGANISATION, the
    //             date, and the reference printed on the paper. Nothing else,
    //             and every way a code can fail collapses to one answer, so the
    //             endpoint cannot be asked "does this document exist".
    //   stage   — adds the current routing verb and its date, and tells a
    //             withdrawn or superseded code apart from an unrecognised one.
    //   described — adds what kind of document it is (the template's public
    //             name, never its title), its revision letter and page count,
    //             and which revision replaced a revised one (#1627). Never a
    //             price, a name, a subject or the document's number.
    //   signed  — adds the signatures and company stamps on it, as capacities
    //             with dates (never names unless the next key says so), and
    //             whether its trail's chain is intact (#1730).
    //
    // Tenant-overridable because #1036 is explicit that this is a tenant's
    // decision: some institutions want a holder to see where a document sits,
    // and some would consider the same sentence a leak. Defaulting to `minimal`
    // is defaulting to the version that cannot leak.
    public const DOCUMENTS_QR_PUBLIC_DETAIL = 'documents.qr_public_detail';

    // WHIT-920 (#1724, A9). Whether the person who sent a form sees WHO reviewed
    // it, or only the stages and their outcomes. Off: an applicant sees "Head of
    // department: approved", not the name of the person who approved. A
    // workspace that wants its applicants to know who is handling their request
    // turns it on. Tenant-overridable, because it is a decision about how an
    // organisation speaks to the people it serves.
    public const FORMS_SHOW_REVIEWER_NAMES = 'forms.show_reviewer_names';

    // WHIT-1688 (beta). Whether people filling this workspace's forms are offered
    // the guided way: one question per screen with large choices. Off by default,
    // and tenant-overridable: a workspace's admins try it on their own forms. It
    // only adds an offer; the normal form stays, and both share one draft.
    public const FORMS_GUIDED_MODE = 'forms.guided_mode';

    // WHIT-2151. What the Inbox's To do and a form's responses start with, for
    // people who haven't chosen: `newest` (M.43) or `oldest`, for an office that
    // answers in the order people applied.
    public const LISTS_START_ORDER = 'lists.start_order';

    // WHIT-1874. One email on work days to each person with a request or document
    // waiting for them: how many, and how long the oldest has waited. Off until an
    // admin turns it on, because it emails people who never asked for it.
    public const DOCUMENTS_WAITING_EMAIL = 'documents.waiting_email';

    // WHIT-2133. Working days somebody has to answer what waits for their approval,
    // where the step says nothing itself. After that it is shown as late, and the
    // person and the administrators are told once. 0 turns it off.
    public const DOCUMENTS_ANSWER_DAYS = 'documents.answer_days';

    // WHIT-2156. The small "whity.dev" at the foot of everything printed: `auto`
    // shows it unless the workspace's plan removes "Built on Whity" (BM.6), and
    // `on` or `off` say it whatever the plan.
    public const DOCUMENTS_WHITY_CREDIT = 'documents.whity_credit';

    // WHIT-1812 (design section 53 §8). What people here start with until they
    // choose: `full`, `easy`, or `roles:` and the role ids that start with easy
    // mode; and whether they are asked after they sign in. Full and not asked,
    // so an update changes nothing for anybody.
    public const EASY_MODE_START = 'easy_mode.start';
    public const EASY_MODE_ASK = 'easy_mode.ask';

    // #1730. At the `signed` level of `documents.qr_public_detail`, whether the
    // public check also names who signed. Off: a holder reads "Director, signed
    // 21 Nov 2026", not the director's name. Tenant-overridable: the workspace
    // decides what its paper says about its people.
    public const DOCUMENTS_QR_PUBLIC_SIGNER_NAMES = 'documents.qr_public_signer_names';

    // How many people a USER GROUP preview SHOWS (#999). Not a ceiling on
    // resolution — the count a preview reports is always exact — but the size of
    // the sample beside it.
    //
    // A preview answers "does this rule mean who I think it means" with a number
    // and a handful of faces: "resolves to 1,043 people right now, including
    // these ten". It deliberately CANNOT be paged. A surface that renders 1,043
    // rows has rebuilt the thousand-node problem the whole design exists to
    // avoid, and offering `?page=2` over a group's members would be exactly that
    // surface with a scrollbar. A client that needs a person-by-person list is
    // asking a different question — "who holds this role" — and the users API
    // already answers it, filtered and paginated, with its own permission on it.
    //
    // Tenant-overridable rather than global-only, for the reason the render and
    // routing ceilings are: ten faces is enough to recognise a departmental group
    // and not enough to recognise a faculty-wide one, and an operator running
    // both should be able to raise one without raising the other.
    public const GROUPS_PREVIEW_SAMPLE_SIZE = 'groups.preview_sample_size';

    // Bulk data-type lifecycle batch ceiling (WC-746). The largest number of ids
    // `POST /api/data-types/{type}/bulk` accepts in one request. An unbounded id
    // list is a denial-of-service with a polite name: every id costs a
    // transaction, a hook dispatch and an audit row, and the request holds a
    // worker for all of them.
    //
    // Tenant-overridable rather than global-only, for the same reason the render
    // ceilings above are: an operator running one tenant with a 40,000-row trash
    // and another with forty should be able to raise one without raising both.
    // Resolution is the standard tenant override -> global default -> registry
    // default, so a deployment that never touches it still has a bound.
    //
    // Exceeding it is a clean 422 refusal naming the limit, never a silent
    // truncation: a client that asked to clear 900 records and was quietly given
    // 500 has no way to notice the other 400 are still there.
    public const DATA_TYPES_BULK_MAX_IDS = 'data_types.bulk_max_ids';

    /**
     * Error tracking (WC-error-tracking). Operator-only, deployment-wide: one
     * process serves every tenant, and a boot/queue/cron failure belongs to no
     * tenant, so these are global-only.
     *
     * The DSN is NOT here — it is a credential, stored encrypted and write-only
     * via PUT /api/v1/settings/error-tracking/dsn, exactly as the SMTP password
     * is. A secret in the settings registry would be readable through the plain
     * settings API.
     */
    public const ERROR_TRACKING_ENABLED = 'error_tracking.enabled';
    public const ERROR_TRACKING_PROVIDER = 'error_tracking.provider';
    public const ERROR_TRACKING_ENVIRONMENT = 'error_tracking.environment';
    public const ERROR_TRACKING_NOTIFY_ADMINS = 'error_tracking.notify_admins';
    public const ERROR_TRACKING_RETENTION_DAYS = 'error_tracking.retention_days';

    /**
     * Interface internationalisation MASTER switch (WC-i18n-feature-flag).
     *
     * When 'false', the product presents itself as a single-language,
     * left-to-right English application: every user resolves to the default
     * language whatever their profile says, `<html dir>` is 'ltr', and the
     * end-user language switcher is not rendered at all — the whole point being
     * that a deployment which is not ready to ship a second language shows no
     * affordance suggesting it could.
     *
     * GLOBAL-ONLY. The catalogue it governs (`languages`) has no `tenant_id`
     * column, the sign-in screen is pre-tenant, and direction is applied to the
     * document element — a per-tenant value would be inert and misleading.
     *
     * Default 'true' (ENABLED), and deliberately so: i18n already shipped, so an
     * upgrade must not silently switch a live feature off underneath a
     * deployment already using it. Turning it off is an operator's runtime
     * decision (one setting), not a code default — same reasoning that made
     * PLUGINS_STORE_ENABLED default 'true'.
     *
     * DISABLING IS NEVER A DATA MIGRATION. `profiles.language_code` keeps its
     * stored value and translation rows keep theirs; the flag only changes what
     * is RESOLVED and what is OFFERED. Re-enabling restores every user's
     * previous language exactly, which is what makes the switch safe to flip
     * while investigating a problem.
     */
    public const I18N_ENABLED = 'i18n.enabled';

    /**
     * Whether dates and times are shown on screen at all (#1068).
     *
     * A DISPLAY decision and nothing else. Every timestamp keeps being written,
     * keeps being queryable, keeps its place in the audit trail and keeps
     * travelling on the wire in the API responses this key does not touch. The
     * screen simply stops printing it. Turning the setting off again brings
     * every date back, because nothing was ever lost.
     *
     * WHY AN INSTITUTION ASKS FOR THIS. Timestamps on ordinary administrative
     * work invite scrutiny that helps nobody do the job — "why did this sit for
     * three days" — and the organisations that asked would rather their people
     * were not answering that question about a form that was simply waiting its
     * turn. It is a posture about what the interface volunteers, not a claim
     * that the record does not exist.
     *
     * TENANT-OVERRIDABLE, and not governance. It grants nobody anything and
     * takes nothing away: a reader who could see a document before can see it
     * now, and one who could not, still cannot. It is exactly the kind of
     * question two tenants on one instance answer differently — a registry that
     * wants its clerks judged on throughput and a ministry office that does
     * not — so it resolves per-tenant ?? global ?? the default below, like every
     * other tunable here.
     *
     * DEFAULT FALSE. An instance that never sets it behaves exactly as it does
     * today, which is the only default an existing deployment can be upgraded
     * onto without anybody noticing.
     *
     * NOT A FEATURE_FLAG_KEY, deliberately, and for the reason
     * {@see DOCUMENTS_QR_ENABLED} is not: that tab is instance-wide capability
     * toggles with no per-tenant surface, and a tenant-overridable key sitting
     * there would give an operator a switch that looks global and is not.
     *
     * IT DOES NOT REACH THE PUBLIC VERIFICATION PAGE. That page has its own
     * disclosure control, `documents.qr_public_detail`, because a stranger
     * holding a printed sheet is a different audience from this tenant's staff
     * and the date is doing real work for them. A tenant that wants no date
     * there says so with the `undated` level on that key — explicitly, rather
     * than as a side effect of a preference about its own screens. See
     * {@see \Whity\Core\Document\Qr\VerificationPresenter}.
     */
    public const UI_HIDE_DATES = 'ui.hide_dates';

    /**
     * WHIT-1607: whether a push to the Whity phone apps (FCM, Apple) says what
     * the notification is about. Off, the phone gets only the kind, the id
     * and a plain "You have something new", so no chat preview or name passes
     * through Google or Apple, and the app fetches the rest once it is
     * unlocked. For clinics and other sensitive workspaces. Web push is
     * encrypted for the browser end to end and is not affected. See
     * {@see \Whity\Core\Notification\Push\PushTransport}.
     */
    public const NOTIFICATIONS_PUSH_SHOW_CONTENT = 'notifications.push_show_content';

    /**
     * How many ids one `POST /api/labels/resolve` may name, across all kinds
     * (#1019). The endpoint answers "what are these few units and roles called"
     * for a screen that holds their ids; a cap keeps it from becoming a way to
     * read the directory out a page at a time. 100 covers a long trail page and
     * a full library page. Tenant-overridable, 1 to 500.
     */
    public const LABELS_RESOLVE_MAX_IDS = 'labels.resolve_max_ids';

    /**
     * Calendar and bookings (WHIT-941, ADR 0017). Tenant-overridable.
     * The booking page is off until a workspace turns it on. Notice is the
     * least time between booking and start; the window is how many days
     * ahead a booking may be; slots are offered every step minutes; one
     * reminder goes out this many hours before (0 = none); a payment step
     * holds a slot this many minutes. Week start and weekend days record the
     * design register's rule (Saturday first, Friday and Saturday off) as
     * settings a workspace can change.
     */
    public const CALENDAR_BOOKING_PAGE_ENABLED = 'calendar.booking_page_enabled';
    public const CALENDAR_MIN_NOTICE_MINUTES = 'calendar.min_notice_minutes';
    public const CALENDAR_MAX_ADVANCE_DAYS = 'calendar.max_advance_days';
    public const CALENDAR_SLOT_STEP_MINUTES = 'calendar.slot_step_minutes';
    /** Replaced by {@see self::CALENDAR_REMINDERS} (migration 361); nothing reads it any more. */
    public const CALENDAR_REMINDER_HOURS_BEFORE = 'calendar.reminder_hours_before';
    /**
     * WHIT-1417 (design section 39, AP.15): the reminders before each booking,
     * as hours before the start, comma separated, at most three ("24,2" by
     * default; empty = no reminders).
     */
    public const CALENDAR_REMINDERS = 'calendar.reminders';
    public const CALENDAR_PAYMENT_HOLD_MINUTES = 'calendar.payment_hold_minutes';
    public const CALENDAR_WEEK_START = 'calendar.week_start';
    public const CALENDAR_WEEKEND_DAYS = 'calendar.weekend_days';
    /** Design 3.3: off turns every booking from the booking page into a request staff accept. */
    public const CALENDAR_INSTANT_BOOKING = 'calendar.instant_booking';
    /**
     * WHIT-1173: on lets one booking hold several services back to back
     * (a haircut, a colour and a blow-dry), on the booking page and at the
     * desk. Off by default; the Salons plugin turns it on.
     */
    public const CALENDAR_MULTI_SERVICE_BOOKING = 'calendar.multi_service_booking';
    /**
     * WHIT-1334 (design section 35, SL.3): the walk-in queue at the front
     * desk. Off by default; the salon workspace template turns it on.
     */
    public const CALENDAR_WALKINS_ENABLED = 'calendar.walkins_enabled';
    /**
     * WHIT-1427 (design section 39 §4, AP.3–AP.5, AP.10): did they come.
     * A booking joins the desk's Did they come? list this many minutes after
     * its start; end-of-day marking turns what is still unmarked into Didn't
     * come (off by default, Q2); a cancel by or for the customer within this
     * many hours of the start is late. The flag on a customer counts misses
     * over this many months, from this many misses, late cancels included
     * unless turned off.
     */
    public const CALENDAR_NO_SHOW_GRACE_MINUTES = 'calendar.no_show_grace_minutes';
    public const CALENDAR_AUTO_NO_SHOW = 'calendar.auto_no_show';
    public const CALENDAR_LATE_CANCEL_HOURS = 'calendar.late_cancel_hours';
    public const CALENDAR_NO_SHOW_WINDOW_MONTHS = 'calendar.no_show_window_months';
    public const CALENDAR_NO_SHOW_FLAG_AFTER = 'calendar.no_show_flag_after';
    public const CALENDAR_NO_SHOW_COUNT_LATE_CANCELS = 'calendar.no_show_count_late_cancels';
    /**
     * WHIT-1445 (design section 39 §4.4 and §9, AP.10, AP.24, AP.26): Ask for
     * a deposit, off by default, from this many misses in the window; and
     * Your website, the https origins that may show the booking page in their
     * own pages (comma separated, none by default; see Calendar\EmbedOrigins).
     */
    public const CALENDAR_DEPOSIT_POLICY = 'calendar.deposit_policy';
    public const CALENDAR_DEPOSIT_AFTER_NO_SHOWS = 'calendar.deposit_after_no_shows';
    /** WHIT-1447 (AP.10, §4.4): Approve their online bookings, from how many misses (off by default). */
    public const CALENDAR_APPROVE_POLICY = 'calendar.approve_policy';
    public const CALENDAR_APPROVE_AFTER_NO_SHOWS = 'calendar.approve_after_no_shows';
    public const CALENDAR_EMBED_ORIGINS = 'calendar.embed_origins';

    /**
     * Whether the web app offers itself as an installable app (#1733): the web
     * manifest, the service worker and the offline page. GLOBAL-ONLY — it is
     * a question about the whole installation, not one workspace.
     *
     * On by default, which is what app.whity.dev wants. A self-hosted operator
     * turns it off here, or with the `PWA_ENABLED` environment variable, which
     * decides only while nobody has stored a value here (an explicit choice on
     * the settings screen wins). Off removes the manifest link, serves no
     * service worker, and unregisters a worker a browser installed earlier.
     * See {@see \Whity\Core\Branding\BrandingService::installableFrom()}.
     */
    public const APP_INSTALLABLE = 'app.installable';

    /**
     * Menu items and Settings pages hidden on this instance (#2386): a
     * comma-separated list of stable ids, `settings.<id>` for a Settings page.
     * GLOBAL-ONLY: a product running Whity beside its own app decides this for
     * the whole installation. Joined with the WHITY_HIDDEN_NAV_IDS environment
     * variable; see {@see \Whity\Core\Navigation\HiddenNavIds}.
     */
    public const NAVIGATION_HIDDEN_IDS = 'navigation.hidden_ids';

    /**
     * Where people land after signing in and where every home link goes, a
     * path on this site (#2386). Empty: WHITY_HOME_PATH, else /dashboard.
     * GLOBAL-ONLY. See {@see \Whity\Core\Navigation\HomeLinks}.
     */
    public const NAVIGATION_HOME_PATH = 'navigation.home_path';

    /**
     * An optional link at the top of the sidebar back to the product Whity
     * runs beside (#2386): a path on this site or an https address, and its
     * label. Empty: WHITY_BACK_TO_PRODUCT_URL / _LABEL, else no link.
     */
    public const NAVIGATION_BACK_TO_PRODUCT_URL = 'navigation.back_to_product_url';
    public const NAVIGATION_BACK_TO_PRODUCT_LABEL = 'navigation.back_to_product_label';

    /**
     * The operator's credit beside "Built on Whity" on public pages, such as
     * "Enabled by Example Partner", and an optional https address it links
     * to. Empty: WHITY_CREDIT_LABEL / _URL, else no credit. GLOBAL-ONLY. See
     * {@see \Whity\Core\Branding\OperatorCredit}.
     */
    public const BRANDING_CREDIT_LABEL = 'branding.credit_label';
    public const BRANDING_CREDIT_URL = 'branding.credit_url';

    // Customer sign-up for one workspace (WHIT-915, #1872), kept in the
    // workspace_signup_settings table until WHIT-1035 folded it in here. Set on
    // the workspace's own Customer sign-up screen (signup:manage), which checks
    // the starting role is customer-safe, so these are OWN-SCREEN keys: never
    // published or writable on the generic settings API. Per workspace only;
    // the global layer is just the default.
    //   - mode: off, approval (an admin approves each request) or open.
    //   - role_id: the starting role; 0 is "not chosen", which refuses sign-ups.
    //   - allowed_domains: a JSON list of email domains; [] allows every address.
    //   - unlisted_domains: a JSON list of domains that may sign up too but
    //     are never shown publicly; means nothing while allowed_domains is []
    //     (WHIT-1611).
    //   - customer_invites: whether customers may invite colleagues.
    public const SIGNUP_MODE = 'signup.mode';
    public const SIGNUP_ROLE_ID = 'signup.role_id';
    public const SIGNUP_ALLOWED_DOMAINS = 'signup.allowed_domains';
    public const SIGNUP_UNLISTED_DOMAINS = 'signup.unlisted_domains';
    public const SIGNUP_CUSTOMER_INVITES = 'signup.customer_invites';
    //   - invites_per_customer: how many people one customer may invite (open,
    //     accepted and not sent count); 0 is no limit (WHIT-1043, SC.11).
    public const SIGNUP_INVITES_PER_CUSTOMER = 'signup.invites_per_customer';
    //   - route_template_id: the route a join request travels on (merge map
    //     A4); 0 is the default, one step for everyone with signup:manage.
    public const SIGNUP_ROUTE_TEMPLATE_ID = 'signup.route_template_id';

    // A workspace's Messages settings (ADR 0016 §4-5), kept in the
    // messaging_settings table until migration 294 folded them in here (merge
    // map, plumbing). Set on the workspace's own Messages screen, so these are
    // OWN-SCREEN keys too. The inbound email secret is not a setting: it is
    // kept encrypted under an unregistered key, so no settings read returns it
    // ({@see \Whity\Core\Messaging\MessagingSettings}).
    //   - webchat_enabled: whether the web chat bubble is on.
    //   - webchat_greeting: the line it opens with; '' for none.
    //   - inbound_email_address: where replies to email come back; '' for none.
    public const MESSAGING_WEBCHAT_ENABLED = 'messaging.webchat_enabled';
    public const MESSAGING_WEBCHAT_GREETING = 'messaging.webchat_greeting';
    public const MESSAGING_INBOUND_EMAIL_ADDRESS = 'messaging.inbound_email_address';

    // Whether only admins make channels in Chat (WC.3, WHIT-1496). Set on
    // Settings > Chat, so an OWN-SCREEN key. Per workspace.
    public const CHAT_CHANNELS_ADMINS_ONLY = 'chat.channels_admins_only';

    // Whether links in Chat show what they are about (WHIT-1502). Also there.
    public const CHAT_LINK_PREVIEWS = 'chat.link_previews';

    // A workspace's inventory settings (WHIT-1233, design 31 §3.2, register
    // IV.14-IV.16). Set on Inventory's own settings with inventory:settings, so
    // these are OWN-SCREEN keys. Per workspace only.
    //   - approve_adjustments_above: an adjustment line worth more than this, in
    //     the item's currency at its buying price, waits for approval (N5: 25
    //     a line). Empty never asks.
    //   - approve_counts_above: the same for a count's differences (IV.15).
    //   - adjustment_route_template_id / count_route_template_id: the route
    //     they travel on; 0 is one step for everyone with inventory:settings.
    //   - transfers_one_step: a transfer arrives as it is sent, with no time
    //     "on the way" (IV.16).
    public const INVENTORY_APPROVE_ADJUSTMENTS_ABOVE = 'inventory.approve_adjustments_above';
    public const INVENTORY_APPROVE_COUNTS_ABOVE = 'inventory.approve_counts_above';
    public const INVENTORY_ADJUSTMENT_ROUTE_TEMPLATE_ID = 'inventory.adjustment_route_template_id';
    public const INVENTORY_COUNT_ROUTE_TEMPLATE_ID = 'inventory.count_route_template_id';
    public const INVENTORY_TRANSFERS_ONE_STEP = 'inventory.transfers_one_step';
    //   - purchase_route_template_id: the route a purchase order travels before
    //     it is approved (WHIT-1234, IV.12); 0 approves on sending.
    //   - over_receipt_percent: how far past the order a receipt may go before
    //     it asks (IV.12: 0 by default, so anything over asks).
    public const INVENTORY_PURCHASE_ROUTE_TEMPLATE_ID = 'inventory.purchase_route_template_id';
    public const INVENTORY_OVER_RECEIPT_PERCENT = 'inventory.over_receipt_percent';
    //   - fefo: stock leaving a place takes the batch that expires first
    //     (IN.1, design 31 §3.5); off takes the oldest batch (WHIT-1235).
    //   - expiry_warning_days: how many days before its expiry a batch is
    //     "expiring soon" (IN.1: 7).
    public const INVENTORY_FEFO = 'inventory.fefo';
    public const INVENTORY_EXPIRY_WARNING_DAYS = 'inventory.expiry_warning_days';

    // ---- Quotes to customers (WHIT-1321, design section 34 §3, QT.4) ----
    //   - quote_valid_days: how long a new quote is valid, 1 to 365 days (30).
    //   - quote_route_template_id: the route a quote travels before it can be
    //     sent; 0 means none, and a person with quotes:write marks it ready.
    public const SALES_QUOTE_VALID_DAYS = 'sales.quote_valid_days';
    public const SALES_QUOTE_ROUTE_TEMPLATE_ID = 'sales.quote_route_template_id';
    //   - email_*: whether the workspace emails its customers a quote, an
    //     invoice, a receipt or a payment reminder (WHIT-1323, TR.3); all on.
    public const SALES_EMAIL_QUOTE = 'sales.email_quote';
    public const SALES_EMAIL_INVOICE = 'sales.email_invoice';
    public const SALES_EMAIL_RECEIPT = 'sales.email_receipt';
    public const SALES_EMAIL_REMINDER = 'sales.email_reminder';
    /**
     * The sales pipeline (WHIT-1451, design section 42 §10.1, CR.16): when
     * true, people without `deals:manage` see and change only the deals they
     * own or were added to. Off by default: small teams share.
     */
    public const CRM_OWN_DEALS_ONLY = 'crm.own_deals_only';
    /**
     * The route a win travels before the deal counts as won (WHIT-1459,
     * design section 42 §10.1, route subject `crm.deal_won`): conditions such
     * as "value above $5,000.00" live in the template's own rules. 0 means
     * none, and a win counts at once.
     */
    public const CRM_WON_ROUTE_TEMPLATE_ID = 'crm.won_route_template_id';

    // ---- Sales invoices (WHIT-1318 A2a, design section 32 §5.2, AC.11) ----
    //   - invoice_route_template_id: the route an invoice travels before it is
    //     issued; 0 means none, and a person with invoices:write issues it.
    //   - invoice_payment_terms_days: days from issue to due on a new invoice,
    //     0 to 365 (0: due on issue).
    //   - prices_include_tax: whether a new invoice's prices include tax.
    public const ACCOUNTING_INVOICE_ROUTE_TEMPLATE_ID = 'accounting.invoice_route_template_id';
    public const ACCOUNTING_INVOICE_PAYMENT_TERMS_DAYS = 'accounting.invoice_payment_terms_days';
    public const ACCOUNTING_PRICES_INCLUDE_TAX = 'accounting.prices_include_tax';
    //   - customer_prices (WHIT-1535, owner 6 Dec 2026): how prices SHOW to
    //     customers on the booking page and in the customer area: `plus_tax`
    //     ("$28.00 plus tax") or `include_tax` ($32.48). Display only; what is
    //     stored and how invoices work out tax don't change.
    public const ACCOUNTING_CUSTOMER_PRICES = 'accounting.customer_prices';
    //   - bill_route_template_id: the route a supplier bill travels before it
    //     is posted (WHIT-1318 A3a); 0 means none.
    public const ACCOUNTING_BILL_ROUTE_TEMPLATE_ID = 'accounting.bill_route_template_id';

    /** The settings that choose an approval route; a route chosen by one is not deleted. */
    public const APPROVAL_ROUTE_KEYS = [
        self::SIGNUP_ROUTE_TEMPLATE_ID,
        self::INVENTORY_ADJUSTMENT_ROUTE_TEMPLATE_ID,
        self::INVENTORY_COUNT_ROUTE_TEMPLATE_ID,
        self::INVENTORY_PURCHASE_ROUTE_TEMPLATE_ID,
        self::SALES_QUOTE_ROUTE_TEMPLATE_ID,
        self::CRM_WON_ROUTE_TEMPLATE_ID,
        self::ACCOUNTING_INVOICE_ROUTE_TEMPLATE_ID,
        self::ACCOUNTING_BILL_ROUTE_TEMPLATE_ID,
    ];

    // ---- Loyalty (WHIT-1988) ----
    //   - loyalty.redeem_check: whether staff ask a customer their name before
    //     they hand over a reward: `name` (the default) or `off`. Its own
    //     endpoint needs a person with loyalty:manage and records the change.
    //     Only the workspace's own value counts, never the installation's.
    public const LOYALTY_REDEEM_CHECK = 'loyalty.redeem_check';

    // ---- The data feed (WHIT-1470, design section 43 §6.4) ----
    //   - feed.enabled: whether this workspace's feed keys work. On by
    //     default; turning it off stops every key at once without deleting
    //     them. Changed on Settings › Connect a tool. FEED_ENABLED=false in
    //     the environment turns the feed off for the whole deployment.
    public const FEED_ENABLED = 'feed.enabled';

    // ---- Printing from the browser (WHIT-2155, whity-desktop ADR 0011) ----
    //   - printing.enabled: whether computers connected to this workspace may
    //     print for it. Off until someone with printers:manage turns it on under
    //     Settings › Printers. Turning it off there cancels what waits.
    public const PRINTING_ENABLED = 'printing.enabled';

    /** WHIT-1520 (section 45): whether anyone can read the menu at /menu/ and the workspace's handle. Off until turned on. */
    public const CATALOGUE_MENU_PAGE_ENABLED = 'catalogue.menu_page_enabled';

    // ---- The customer area (WHIT-1416, design section 41, CA.22) ----
    //   - enabled: whether the workspace's customers can sign in to their own
    //     area at /@handle (on, Q2).
    //   - hidden_tabs: a JSON list of the core tabs the workspace hides, from
    //     bookings, bills and messages; Home and Account always show.
    //   - tab_order: a JSON list of those tabs in the order the workspace
    //     wants them between Home and Account; empty keeps the default.
    //   - welcome_*: a line on Home, in English and Arabic.
    //   - how_to_pay_*: how a customer pays an invoice by hand, in English and
    //     Arabic, shown when no payment plugin takes the money (CA.15).
    public const CUSTOMER_AREA_ENABLED = 'customer_area.enabled';
    public const CUSTOMER_AREA_HIDDEN_TABS = 'customer_area.hidden_tabs';
    public const CUSTOMER_AREA_TAB_ORDER = 'customer_area.tab_order';
    public const CUSTOMER_AREA_WELCOME_EN = 'customer_area.welcome_en';
    public const CUSTOMER_AREA_WELCOME_AR = 'customer_area.welcome_ar';
    public const CUSTOMER_AREA_HOW_TO_PAY_EN = 'customer_area.how_to_pay_en';
    public const CUSTOMER_AREA_HOW_TO_PAY_AR = 'customer_area.how_to_pay_ar';
    // WHIT-1804 (section 52 §3): the operator's splash screens this workspace
    // shows; {@see \Whity\Core\Splash\OperatorKinds} decides with the plan.
    public const SPLASH_SHOW_NEW = 'splash.show_new';
    public const SPLASH_SHOW_TIPS = 'splash.show_tips';
    public const SPLASH_SHOW_OFFERS = 'splash.show_offers';
    // WHIT-1744 (section 51 §8): who outside the workspace a person can turn to
    // when nobody inside can handle what they report.
    public const PRIVATE_CHATS_OUTSIDE_CONTACT = 'private_chats.outside_contact';
    public const PRIVATE_CHATS_OUTSIDE_CONTACT_MAX = 200;
    // WHIT-1749 (section 51 §11): invitations from plugins' lists that the whole
    // installation sends in 24 hours, so sign-in mail always finds room. 0 stops them.
    public const PRIVATE_CHATS_INVITATIONS_PER_DAY = 'private_chats.invitations_per_day';
    // WHIT-1746 (section 51 §9): emails about announcements nobody read that the whole
    // installation sends in a day, from the same mailbox. 0 stops them.
    public const PRIVATE_CHATS_EMAILS_PER_DAY = 'private_chats.emails_per_day';
    // WHIT-1438 (Q8): plugin customer screens the workspace turned off, by
    // screen id. A screen not listed is on (it still shows only to customers
    // who hold its permission).
    public const CUSTOMER_AREA_HIDDEN_SCREENS = 'customer_area.hidden_screens';
    // WHIT-1699: where each desktop module starts on people's computers, before
    // they choose for themselves: a JSON object, plugin name => one of
    // {@see DESKTOP_MODULE_STARTS}. A module not listed starts at the app's own
    // default. A name no longer installed is kept and ignored, so turning the
    // plugin back on keeps the choice.
    public const DESKTOP_MODULE_DEFAULTS = 'desktop.module_defaults';
    /** Off, Ask first or Allowed, in the words Whity Desktop stores. */
    public const DESKTOP_MODULE_STARTS = ['off', 'ask_first', 'allowed'];
    /** The core tabs a workspace may hide or order (CA.13). */
    public const CUSTOMER_AREA_TABS = ['bookings', 'bills', 'loyalty', 'messages'];

    /**
     * Keys a dedicated screen and endpoint manage, with checks the generic
     * settings API cannot make (a customer-safe role, a permission other than
     * settings:write). Stored and resolved like every other key, but left out
     * of {@see textKeys()} and refused by the generic settings write.
     *
     * @var list<string>
     */
    private const OWN_SCREEN_KEYS = [
        self::SIGNUP_MODE,
        self::SIGNUP_ROLE_ID,
        self::SIGNUP_ALLOWED_DOMAINS,
        self::SIGNUP_UNLISTED_DOMAINS,
        self::SIGNUP_CUSTOMER_INVITES,
        self::SIGNUP_INVITES_PER_CUSTOMER,
        self::SIGNUP_ROUTE_TEMPLATE_ID,
        self::MESSAGING_WEBCHAT_ENABLED,
        self::MESSAGING_WEBCHAT_GREETING,
        self::MESSAGING_INBOUND_EMAIL_ADDRESS,
        self::CHAT_CHANNELS_ADMINS_ONLY,
        self::CHAT_LINK_PREVIEWS,
        self::INVENTORY_APPROVE_ADJUSTMENTS_ABOVE,
        self::INVENTORY_APPROVE_COUNTS_ABOVE,
        self::INVENTORY_ADJUSTMENT_ROUTE_TEMPLATE_ID,
        self::INVENTORY_COUNT_ROUTE_TEMPLATE_ID,
        self::INVENTORY_TRANSFERS_ONE_STEP,
        self::INVENTORY_PURCHASE_ROUTE_TEMPLATE_ID,
        self::INVENTORY_OVER_RECEIPT_PERCENT,
        self::INVENTORY_FEFO,
        self::INVENTORY_EXPIRY_WARNING_DAYS,
        self::SALES_QUOTE_VALID_DAYS,
        self::SALES_QUOTE_ROUTE_TEMPLATE_ID,
        self::SALES_EMAIL_QUOTE,
        self::SALES_EMAIL_INVOICE,
        self::SALES_EMAIL_RECEIPT,
        self::SALES_EMAIL_REMINDER,
        self::CATALOGUE_MENU_PAGE_ENABLED,
        self::CRM_OWN_DEALS_ONLY,
        self::CRM_WON_ROUTE_TEMPLATE_ID,
        self::ACCOUNTING_INVOICE_ROUTE_TEMPLATE_ID,
        self::ACCOUNTING_INVOICE_PAYMENT_TERMS_DAYS,
        self::ACCOUNTING_PRICES_INCLUDE_TAX,
        self::ACCOUNTING_CUSTOMER_PRICES,
        self::ACCOUNTING_BILL_ROUTE_TEMPLATE_ID,
        self::LOYALTY_REDEEM_CHECK,
        self::FEED_ENABLED,
        self::PRINTING_ENABLED,
        self::CUSTOMER_AREA_ENABLED,
        self::CUSTOMER_AREA_HIDDEN_TABS,
        self::CUSTOMER_AREA_TAB_ORDER,
        self::CUSTOMER_AREA_WELCOME_EN,
        self::CUSTOMER_AREA_WELCOME_AR,
        self::CUSTOMER_AREA_HOW_TO_PAY_EN,
        self::CUSTOMER_AREA_HOW_TO_PAY_AR,
        self::SPLASH_SHOW_NEW,
        self::SPLASH_SHOW_TIPS,
        self::SPLASH_SHOW_OFFERS,
        self::PRIVATE_CHATS_OUTSIDE_CONTACT,
        self::PRIVATE_CHATS_INVITATIONS_PER_DAY,
        self::PRIVATE_CHATS_EMAILS_PER_DAY,
        self::CUSTOMER_AREA_HIDDEN_SCREENS,
        self::DESKTOP_MODULE_DEFAULTS,
    ];

    /**
     * The asset-kind keys (Tenant Branding). Their stored value is a storage
     * key (or '' when unset). They are NEVER writable via the text PATCH path —
     * uploads go through BrandingService and the binary endpoints.
     *
     * @var list<string>
     */
    private const ASSET_KEYS = [
        self::BRANDING_LOGO_WIDE,
        self::BRANDING_LOGO_SQUARE,
        self::BRANDING_FAVICON,
        self::BRANDING_LOGO_WIDE_DARK,
        self::BRANDING_LOGO_SQUARE_DARK,
    ];

    /**
     * GLOBAL-ONLY keys (WC-696206d8 / instance governance): operator-level flags
     * that have meaning ONLY at the global layer and are enforced from it. They
     * are NOT per-tenant-overridable — a tenant admin must never set them (a
     * per-tenant value would be inert and misleading). Exposed + writable ONLY on
     * the global settings surface (/api/settings/global, SETTINGS_MANAGE), and
     * excluded from the per-tenant settings surface.
     *
     * @var list<string>
     */
    private const GLOBAL_ONLY_KEYS = [
        self::MAINTENANCE_ACTIVE,
        self::MAINTENANCE_UNTIL,
        self::ERROR_TRACKING_ENABLED,
        self::ERROR_TRACKING_PROVIDER,
        self::ERROR_TRACKING_ENVIRONMENT,
        self::ERROR_TRACKING_NOTIFY_ADMINS,
        self::ERROR_TRACKING_RETENTION_DAYS,
        self::SELF_REGISTRATION_ENABLED,
        self::REGISTRATION_APPROVAL_REQUIRED,
        self::REGISTRATION_PAYMENT_REQUIRED,
        self::SELF_PASSWORD_RESET_ENABLED,
        self::PASSWORD_RESET_APPROVAL_REQUIRED,
        self::SELF_2FA_RECOVERY_ENABLED,
        self::SSO_ENABLED,
        self::SSO_LINK_ONLY,
        self::SIGN_IN_ORDER,
        self::SIGN_IN_NOTE_EN,
        self::SIGN_IN_NOTE_AR,
        self::SIGN_IN_LINK_URL,
        self::SIGN_IN_LINK_EN,
        self::SIGN_IN_LINK_AR,
        self::AI_APP_EMAIL_MATCH,
        self::AI_APP_EMAIL_MATCH_WHO,
        self::SSO_SELF_PROVISION_WORKSPACE,
        self::WORKSPACES_SELF_CREATE_ENABLED,
        self::PRIVATE_CHATS_INVITATIONS_PER_DAY,
        self::PRIVATE_CHATS_EMAILS_PER_DAY,
        self::WORKSPACES_MAX_OWNED_PER_PERSON,
        self::WORKSPACES_SELF_DELETE,
        self::WORKSPACES_BACKUP_DAYS,
        self::HANDLES_RESERVED,
        self::WORKSPACES_ADDITIONAL_PLAN,
        self::WORKSPACES_ADDITIONAL_TRIAL_DAYS,
        self::WORKSPACES_FIRST_TRIAL,
        self::PASSWORD_SIGN_IN,
        self::EMAIL_CODE_SIGN_IN,
        self::APP_SIGN_IN,
        self::STORAGE_DRIVER,
        self::STORAGE_S3_ENDPOINT,
        self::STORAGE_S3_REGION,
        self::STORAGE_S3_BUCKET,
        self::STORAGE_S3_ACCESS_KEY,
        self::STORAGE_S3_PATH_STYLE,
        self::STORAGE_S3_PUBLIC_BASE_URL,
        self::MAIL_TRANSPORT,
        self::MAIL_SMTP_HOST,
        self::MAIL_SMTP_PORT,
        self::MAIL_SMTP_ENCRYPTION,
        self::MAIL_SMTP_USERNAME,
        self::MAIL_SMTP_AUTH_MODE,
        self::MAIL_OAUTH_PROVIDER,
        self::MAIL_OAUTH_CLIENT_ID,
        self::MAIL_OAUTH_MICROSOFT_TENANT,
        self::MAIL_FROM_ADDRESS,
        self::MAIL_FROM_NAME,
        self::MAIL_EVENT_WELCOME,
        self::MAIL_EVENT_APPROVAL,
        self::MAIL_EVENT_INVITATION,
        self::MAIL_EVENT_VERIFICATION,
        self::MAIL_EVENT_DELETION,
        self::MAIL_EVENT_PASSWORD_RESET,
        self::MAIL_BRAND_COLOR,
        self::MAIL_FOOTER_TEXT,
        self::BILLING_ENFORCEMENT_DEFAULT,
        self::BILLING_GRACE_DAYS,
        self::BILLING_INVOICE_NUMBER_FORMAT,
        self::BILLING_INVOICE_NUMBER_SCOPE,
        self::BILLING_INVOICE_NUMBER_RESET,
        self::PAYMENTS_MOCK_ENABLED,
        self::BILLING_LOCAL_RUNS_ENABLED,
        self::AFFILIATE_CLAWBACK_ON_REFUND,
        self::AFFILIATE_WITHHOLDING_BP,
        self::LICENSING_BILLING_BASIS,
        self::SEATS_ENFORCEMENT,
        self::SEATS_COUNT_INVITED,
        self::METERS_ENFORCEMENT,
        self::BILLING_DEFAULT_PLAN,
        self::PLUGINS_STORE_ALLOWED_HOSTS,
        self::PLUGINS_STORE_ENABLED,
        self::PLUGINS_MCP_PROMPTS_REQUIRE_MARK,
        self::PLUGINS_STORE_ALLOW_UNSIGNED,
        self::PLUGINS_BILLING_EMAIL_SENDERS,
        // Master on/off switch for the render tier: infrastructure-level (is the
        // whole optional subsystem available on this instance), not a per-tenant
        // preference — a per-tenant override would be inert/misleading. The
        // render LIMITS below are deliberately NOT in this list (they ARE
        // meaningfully tenant-overridable).
        self::DOCUMENTS_RENDER_ENABLED,
        // Languages are a PLATFORM catalogue (no tenant_id column) and the
        // sign-in screen resolves a language before any tenant is known, so
        // "does this instance offer more than one language" is an instance
        // question, not a tenant one.
        self::I18N_ENABLED,
        // Installing the web app is a property of the installation, and the
        // service worker it controls is per origin, not per workspace.
        self::APP_INSTALLABLE,
        // Hidden pages are the installation's shape, not one workspace's (#2386).
        self::NAVIGATION_HIDDEN_IDS,
        // Where home is, and the way back to the product (#2386).
        self::NAVIGATION_HOME_PATH,
        self::NAVIGATION_BACK_TO_PRODUCT_URL,
        self::NAVIGATION_BACK_TO_PRODUCT_LABEL,
        // Who runs this installation, credited on its public pages.
        self::BRANDING_CREDIT_LABEL,
        self::BRANDING_CREDIT_URL,
        // The operator's own website; no workspace has one of these.
        self::WEBSITE_PLANS,
        self::WEBSITE_CONTACT_WORKSPACE,
        self::WEBSITE_CONTACT_EMAIL,
        self::WEBSITE_CONTACT_CONFIRM,
    ];

    /**
     * Boolean-valued keys (literal 'true'/'false'). Reported with type 'bool' so
     * clients render a toggle instead of a text input.
     *
     * @var list<string>
     */
    private const BOOL_KEYS = [
        self::WEBSITE_CONTACT_CONFIRM,
        self::SIGNUP_CUSTOMER_INVITES,
        self::SPLASH_SHOW_NEW,
        self::SPLASH_SHOW_TIPS,
        self::SPLASH_SHOW_OFFERS,
        self::CUSTOMER_AREA_ENABLED,
        self::MESSAGING_WEBCHAT_ENABLED,
        self::CHAT_CHANNELS_ADMINS_ONLY,
        self::CHAT_LINK_PREVIEWS,
        self::INVENTORY_TRANSFERS_ONE_STEP,
        self::INVENTORY_FEFO,
        self::MAINTENANCE_ACTIVE,
        self::ERROR_TRACKING_ENABLED,
        self::ERROR_TRACKING_NOTIFY_ADMINS,
        self::MCP_ENABLED,
        self::SELF_REGISTRATION_ENABLED,
        self::REGISTRATION_APPROVAL_REQUIRED,
        self::REGISTRATION_PAYMENT_REQUIRED,
        self::SELF_PASSWORD_RESET_ENABLED,
        self::PASSWORD_RESET_APPROVAL_REQUIRED,
        self::SELF_2FA_RECOVERY_ENABLED,
        self::SSO_ENABLED,
        self::SSO_LINK_ONLY,
        self::AI_APP_EMAIL_MATCH,
        self::SSO_SELF_PROVISION_WORKSPACE,
        self::WORKSPACES_SELF_CREATE_ENABLED,
        self::PASSWORD_SIGN_IN,
        self::EMAIL_CODE_SIGN_IN,
        self::APP_SIGN_IN,
        self::STORAGE_S3_PATH_STYLE,
        self::MAIL_EVENT_WELCOME,
        self::MAIL_EVENT_APPROVAL,
        self::MAIL_EVENT_INVITATION,
        self::MAIL_EVENT_VERIFICATION,
        self::MAIL_EVENT_DELETION,
        self::MAIL_EVENT_PASSWORD_RESET,
        self::PLUGINS_STORE_ENABLED,
        self::PLUGINS_MCP_PROMPTS_REQUIRE_MARK,
        self::PLUGINS_STORE_ALLOW_UNSIGNED,
        self::DOCUMENTS_RENDER_ENABLED,
        self::DOCUMENTS_PERSIST_ENABLED,
        self::DOCUMENTS_QR_ENABLED,
        self::FORMS_SHOW_REVIEWER_NAMES,
        self::FORMS_GUIDED_MODE,
        self::LISTS_START_ORDER,
        self::DOCUMENTS_WAITING_EMAIL,
        self::EASY_MODE_ASK,
        self::DOCUMENTS_QR_PUBLIC_SIGNER_NAMES,
        self::I18N_ENABLED,
        self::UI_HIDE_DATES,
        self::NOTIFICATIONS_PUSH_SHOW_CONTENT,
        self::CALENDAR_BOOKING_PAGE_ENABLED,
        self::CATALOGUE_MENU_PAGE_ENABLED,
        self::CALENDAR_INSTANT_BOOKING,
        self::CALENDAR_MULTI_SERVICE_BOOKING,
        self::CALENDAR_WALKINS_ENABLED,
        self::CALENDAR_AUTO_NO_SHOW,
        self::CALENDAR_NO_SHOW_COUNT_LATE_CANCELS,
        self::CALENDAR_DEPOSIT_POLICY,
        self::CALENDAR_APPROVE_POLICY,
        self::BILLING_TAX_INCLUSIVE,
        self::PAYMENTS_MOCK_ENABLED,
        self::BILLING_LOCAL_RUNS_ENABLED,
        self::AFFILIATE_CLAWBACK_ON_REFUND,
        self::APP_INSTALLABLE,
    ];

    /**
     * FEATURE-FLAG keys (WC-feature-flags-settings-page): the curated subset of
     * {@see BOOL_KEYS} that reads as a platform CAPABILITY toggle an operator
     * would think of as a "feature flag" — something you casually switch on/off
     * for the whole instance — rather than a technical config detail of some
     * other feature. Drives the admin "Feature Flags" settings tab, which is a
     * generic, registry-driven surface over these EXISTING boolean settings
     * only (no new storage, no per-tenant overrides, no plugin-facing
     * declaration system — that broader effort is tracked separately as
     * GitHub issue #326, "Platform-level feature-flags registry", and is
     * explicitly out of scope here).
     *
     * Deliberately excluded, even though they are booleans: the `mail.events.*`
     * toggles (per-notification config, not a platform capability) and
     * `storage.s3.path_style` (an S3-compatibility detail, not something an
     * operator thinks of as a "feature").
     *
     * WC-feature-flags-audit added `PLUGINS_STORE_ENABLED` (the plugin
     * marketplace's kill-switch) and `DOCUMENTS_RENDER_ENABLED` (the document
     * render tier, added earlier in the same effort) to this curated set — both
     * are genuine capability toggles that gate a heavyweight/optional subsystem
     * FIRST, before any other work, exactly like the four flags below.
     *
     * WC-password-reset-2fa-recovery added `SELF_PASSWORD_RESET_ENABLED`,
     * `PASSWORD_RESET_APPROVAL_REQUIRED`, and `SELF_2FA_RECOVERY_ENABLED` — each
     * an instance-governance on/off switch an operator would recognise as a
     * "feature flag", exactly like `SELF_REGISTRATION_ENABLED` /
     * `REGISTRATION_APPROVAL_REQUIRED` above. `MAIL_EVENT_PASSWORD_RESET` is
     * deliberately EXCLUDED, same reasoning as the other `mail.events.*` keys.
     *
     * WC-i18n-feature-flag added `I18N_ENABLED`: whether this instance presents
     * itself as multilingual at all is exactly the kind of whole-instance
     * capability an operator switches on the Feature Flags tab, and it is the
     * only one here whose OFF state is also visible to end users (the language
     * switcher disappears with it).
     *
     * @var list<string>
     */
    private const FEATURE_FLAG_KEYS = [
        self::MAINTENANCE_ACTIVE,
        self::ERROR_TRACKING_ENABLED,
        self::MCP_ENABLED,
        self::SELF_REGISTRATION_ENABLED,
        self::REGISTRATION_APPROVAL_REQUIRED,
        self::REGISTRATION_PAYMENT_REQUIRED,
        self::SELF_PASSWORD_RESET_ENABLED,
        self::PASSWORD_RESET_APPROVAL_REQUIRED,
        self::SELF_2FA_RECOVERY_ENABLED,
        self::SSO_ENABLED,
        self::SSO_SELF_PROVISION_WORKSPACE,
        self::WORKSPACES_SELF_CREATE_ENABLED,
        self::PLUGINS_STORE_ENABLED,
        self::DOCUMENTS_RENDER_ENABLED,
        self::I18N_ENABLED,
        self::APP_INSTALLABLE,
    ];

    /**
     * Enum-valued keys and their allowed values. Reported with type 'enum' and an
     * `options` list so clients render a fixed-choice selector.
     *
     * @var array<string, list<string>>
     */
    private const ENUM_OPTIONS = [
        self::AI_APP_EMAIL_MATCH_WHO => ['members', 'members_customers'],
        self::WORKSPACES_SELF_DELETE => ['auto', 'on', 'off'],
        self::DOCUMENTS_WHITY_CREDIT => ['auto', 'on', 'off'],
        self::ACCOUNTING_CUSTOMER_PRICES => ['plus_tax', 'include_tax'],
        self::LOYALTY_REDEEM_CHECK => ['name', 'off'],
        self::SIGNUP_MODE => ['off', 'approval', 'open'],
        self::MAIL_TRANSPORT => ['none', 'log', 'smtp'],
        self::BRANDING_LOGO_WIDE_SIZE => self::LOGO_WIDE_SIZES,
        self::MAIL_SMTP_ENCRYPTION => ['none', 'tls', 'ssl'],
        self::MAIL_SMTP_AUTH_MODE => ['password', 'oauth2'],
        self::MAIL_OAUTH_PROVIDER => ['google', 'microsoft'],
        // Payment-wall strictness the wall applies to a LAPSED tenant. 'warn' is
        // the safe global default (never blocks); the operator raises it globally
        // or per-tenant. Kept in sync with SubscriptionService enforcement modes.
        self::BILLING_ENFORCEMENT_DEFAULT => ['off', 'warn', 'block_writes', 'block_all'],
        // Seat strictness. Three levels rather than the wall's four: a seat
        // limit is only ever consulted when something is being ADDED, so
        // "block writes" and "block everything" would be the same rule.
        self::LICENSING_BILLING_BASIS => ['activated', 'provisioned', 'active_in_period'],
        self::SEATS_ENFORCEMENT => ['off', 'warn', 'block'],
        self::METERS_ENFORCEMENT => ['block', 'warn'],
        self::BILLING_INVOICE_NUMBER_SCOPE => ['shared', 'per_tenant'],
        self::BILLING_INVOICE_NUMBER_RESET => ['never', 'yearly', 'monthly'],
        // What a STRANGER holding a printed document is told when they scan it
        // (#1036). Two levels rather than a boolean because the second one adds
        // two distinct disclosures — the routing verb, and telling a withdrawn
        // code apart from an unrecognised one — and a tenant choosing between
        // them is choosing a posture, not toggling a field. The vocabulary and
        // the argument for where it stops are in
        // {@see \Whity\Core\Document\Qr\VerificationPresenter}.
        // Listed in ascending order of disclosure, which is not where the
        // DEFAULT sits: `minimal` is the middle value and stays the default,
        // because it is what shipped and adding a quieter level must not change
        // what any existing tenant discloses.
        self::LISTS_START_ORDER => ['newest', 'oldest'],
        self::DOCUMENTS_QR_PUBLIC_DETAIL => ['undated', 'minimal', 'stage', 'described', 'signed'],
        // 'internal' stores errors in this deployment's own database (no extra
        // infrastructure); 'sentry' ships them to any Sentry-PROTOCOL backend —
        // hosted Sentry, or a self-hosted GlitchTip/Bugsink — via the encrypted
        // DSN. Switching is a settings change, not a code change.
        self::ERROR_TRACKING_PROVIDER => ['internal', 'sentry'],
        self::CALENDAR_WEEK_START => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
    ];

    /**
     * Maximum length of the site name, in characters.
     */
    private const SITE_NAME_MAX = 120;

    /**
     * Hardcoded fallback defaults, keyed by setting key.
     *
     * @var array<string, string>
     */
    private const DEFAULTS = [
        self::SITE_NAME => 'Whity',
        self::TIMEZONE => 'UTC',
        self::LOCALE => 'en',
        self::SUPPORT_EMAIL => '',
        self::BRANDING_LOGO_WIDE => '',
        self::BRANDING_LOGO_SQUARE => '',
        self::BRANDING_FAVICON => '',
        self::BRANDING_LOGO_WIDE_DARK => '',
        self::BRANDING_LOGO_SQUARE_DARK => '',
        self::BRANDING_LOGO_WIDE_SIZE => 'standard',
        self::BRANDING_MAIN_COLOR => '',
        self::BRANDING_THEME => '',
        self::BRANDING_THEME_OVERRIDES => '',
        self::BRANDING_SKIN => '',
        self::MCP_ENABLED => 'false',
        self::MCP_ALWAYS_ON_PLUGIN_TOOLS => '',
        // Secure-by-default: signup CLOSED, approval REQUIRED when opened.
        self::SELF_REGISTRATION_ENABLED => 'false',
        self::REGISTRATION_APPROVAL_REQUIRED => 'true',
        self::REGISTRATION_PAYMENT_REQUIRED => 'false',
        // Opposite defaults from signup above: forgetting a password is routine
        // and expected (OPEN by default), and approval is an opt-in extra gate
        // (OFF by default — frictionless self-service unless a tenant opts in).
        self::SELF_PASSWORD_RESET_ENABLED => 'true',
        self::MAINTENANCE_ACTIVE => 'false',
        self::MAINTENANCE_UNTIL => '',
        self::PASSWORD_RESET_APPROVAL_REQUIRED => 'false',
        // Permissive by default: the flow is already unconditionally
        // approval-gated (see TwoFactorRecoveryService), so a locked-out user
        // always has a path back in without an extra operator opt-in.
        self::SELF_2FA_RECOVERY_ENABLED => 'true',
        self::SSO_ENABLED => 'true',
        self::SSO_LINK_ONLY => 'false',
        self::SIGN_IN_ORDER => '',
        self::SIGN_IN_NOTE_EN => '',
        self::SIGN_IN_NOTE_AR => '',
        self::SIGN_IN_LINK_URL => '',
        self::SIGN_IN_LINK_EN => '',
        self::SIGN_IN_LINK_AR => '',
        self::AI_APP_EMAIL_MATCH => 'false',
        self::AI_APP_EMAIL_MATCH_WHO => 'members',
        self::SSO_SELF_PROVISION_WORKSPACE => 'false',
        self::WORKSPACES_SELF_CREATE_ENABLED => 'false',
        self::WORKSPACES_MAX_OWNED_PER_PERSON => '0',
        self::WORKSPACES_SELF_DELETE => 'off',
        self::WORKSPACES_BACKUP_DAYS => '0',
        self::HANDLES_RESERVED => '',
        self::WORKSPACES_ADDITIONAL_PLAN => '',
        self::WORKSPACES_ADDITIONAL_TRIAL_DAYS => '30',
        self::WORKSPACES_FIRST_TRIAL => 'false',
        self::PASSWORD_SIGN_IN => 'true',
        self::EMAIL_CODE_SIGN_IN => 'false',
        self::APP_SIGN_IN => 'true',
        // 72 hours (3 days). A native client offline longer than this must
        // re-authenticate online before it will work again.
        self::AUTH_DESKTOP_LOGIN_MAX_HOURS => '72',
        self::STORAGE_DRIVER => 'local',
        self::STORAGE_S3_ENDPOINT => '',
        self::STORAGE_S3_REGION => '',
        self::STORAGE_S3_BUCKET => '',
        self::STORAGE_S3_ACCESS_KEY => '',
        self::STORAGE_S3_PATH_STYLE => 'true',
        self::STORAGE_S3_PUBLIC_BASE_URL => '',
        // Email off by default (no transport) — the operator configures SMTP and
        // opts in explicitly. STARTTLS on port 587 is the submission default.
        self::MAIL_TRANSPORT => 'none',
        self::MAIL_SMTP_HOST => '',
        self::MAIL_SMTP_PORT => '587',
        self::MAIL_SMTP_ENCRYPTION => 'tls',
        self::MAIL_SMTP_USERNAME => '',
        self::MAIL_SMTP_AUTH_MODE => 'password',
        self::MAIL_OAUTH_PROVIDER => 'google',
        self::MAIL_OAUTH_CLIENT_ID => '',
        self::MAIL_OAUTH_MICROSOFT_TENANT => 'common',
        self::MAIL_FROM_ADDRESS => '',
        self::MAIL_FROM_NAME => '',
        // Notification toggles default ON: once a transport is configured, the
        // standard customer emails fire. (With transport 'none' nothing is sent
        // regardless, so this is safe.)
        self::MAIL_EVENT_WELCOME => 'true',
        self::MAIL_EVENT_APPROVAL => 'true',
        self::MAIL_EVENT_INVITATION => 'true',
        self::MAIL_EVENT_VERIFICATION => 'true',
        self::MAIL_EVENT_DELETION => 'true',
        self::MAIL_EVENT_PASSWORD_RESET => 'true',
        // Email template branding: on-brand default; operator-overridable.
        self::MAIL_BRAND_COLOR => '#2B6CD2',
        self::MAIL_FOOTER_TEXT => '',
        // Payment wall defaults SAFE: 'warn' never blocks (a fresh/sovereign
        // deploy is never locked out); the operator opts into blocking globally or
        // per-tenant. A past_due tenant keeps access for grace_days days.
        self::BILLING_ENFORCEMENT_DEFAULT => 'warn',
        self::BILLING_GRACE_DAYS => '7',
        // Seats default SAFE, for the reason the payment wall does: an instance
        // that never sold a seat must not start refusing members because a
        // limit it never set has a default. 'warn' counts and reports without
        // refusing; an operator opts into 'block'.
        self::LICENSING_BILLING_BASIS => 'activated',
        self::SEATS_ENFORCEMENT => 'warn',
        self::SEATS_COUNT_INVITED => 'true',
        // Warn by default (BM.4, BM.17): a limit counts and tells the people
        // who can change the plan, and nobody is ever locked out. 'block' is
        // still there for an operator who chooses it.
        self::METERS_ENFORCEMENT => 'warn',
        // Zero tax until an operator says otherwise — see the constant.
        self::BILLING_DEFAULT_CURRENCY => 'USD',
        self::BILLING_DEFAULT_PLAN => '',
        self::BILLING_TAX_RATE_BP => '0',
        self::BILLING_TAX_LABEL => '',
        self::BILLING_TAX_INCLUSIVE => 'false',
        // Two weeks, the commonest commercial term. Zero means due on issue.
        self::BILLING_PAYMENT_TERMS_DAYS => '14',
        self::COMPANY_NAME => '',
        self::COMPANY_ADDRESS => '',
        self::COMPANY_TAX_ID => '',
        self::COMPANY_PHONE => '',
        self::COMPANY_EMAIL => '',
        self::COMPANY_NAME_AR => '',
        self::COMPANY_ADDRESS_AR => '',
        self::BILLING_INVOICE_NUMBER_FORMAT => 'INV-{YYYY}-{SEQ:5}',
        self::BILLING_INVOICE_NUMBER_SCOPE => 'shared',
        self::BILLING_INVOICE_NUMBER_RESET => 'yearly',
        // Every rail OFF until an operator configures one. A payment rail
        // that is on by default is one that can take money before anybody
        // decided it should.
        self::PAYMENTS_MOCK_ENABLED => 'false',
        // Off until the operator decides core bills its own subscriptions.
        self::BILLING_LOCAL_RUNS_ENABLED => 'false',
        // Claws back by default. See the constant for why absorbing a refund
        // is a decision rather than a default.
        self::AFFILIATE_CLAWBACK_ON_REFUND => 'true',
        // Nothing withheld until somebody decides what the obligation is.
        self::AFFILIATE_WITHHOLDING_BP => '0',
        self::DUNNING_RETRY_SCHEDULE_DAYS => '1,3,7',
        self::DUNNING_LOCK_AFTER_DAYS => '14',
        // Empty = install-from-store OFF (no trusted store); operator opts in.
        // WHIT-1003: Whity's own store, app.whity.dev, is trusted out of the box. Operators may
        // remove it or add their own; an empty list still turns the store off.
        self::PLUGINS_STORE_ALLOWED_HOSTS => 'app.whity.dev',
        // Master switch default TRUE (opt-out): the allowlist above is already
        // the primary off-switch (empty by default), so this only needs to
        // FLIP OFF an already-configured deployment; defaulting it false would
        // silently disable the store for every instance that configured hosts
        // before this flag existed.
        self::PLUGINS_STORE_ENABLED => 'true',
        self::PLUGINS_MCP_PROMPTS_REQUIRE_MARK => 'false',
        self::PLUGINS_STORE_ALLOW_UNSIGNED => 'false',
        self::PLUGINS_BILLING_EMAIL_SENDERS => '',
        // Heavyweight optional add-on (a whole separate Chromium-bearing
        // container) — opt-in, not opt-out. A sovereign deploy that never runs
        // the `render` compose profile stays disabled here regardless.
        self::DOCUMENTS_RENDER_ENABLED => 'true',
        self::DOCUMENTS_THEME => 'whity.standard',
        self::DOCUMENTS_THEME_BY_KIND => '',
        self::DOCUMENTS_SLOT_BINDINGS => '',
        self::DOCUMENTS_BACKGROUND_ISSUING => '',
        self::DOCUMENTS_RENDER_MAX_ROWS => '500',
        self::DOCUMENTS_RENDER_MAX_PAGES => '2000',
        // 2 MiB.
        self::DOCUMENTS_RENDER_MAX_TEMPLATE_BYTES => '2000000',
        // The render service's own hard limits, mirrored — see the constants'
        // note for why matching rather than undercutting is the right default.
        // These three numbers have a twin in render-service/src/flow/document.js
        // and DocumentFlowLimitsAgreeTest pins them together, because a ceiling
        // that drifted apart from the one actually enforced would be discovered
        // as an unexplained 422 on a payload core had already approved.
        self::DOCUMENTS_FLOW_MAX_BLOCKS => '20000',
        self::DOCUMENTS_FLOW_MAX_TABLE_ROWS => '5000',
        // 20 MiB, and deliberately under express's 25 MiB body limit for the
        // same reason the service's copy is: a caller over the line should be
        // told which part of its document was too much, by a layer that knows
        // what a figure is.
        self::DOCUMENTS_FLOW_MAX_BYTES => '20971520',
        // Opt-OUT, not opt-in — see the constant's own note.
        self::DOCUMENTS_PERSIST_ENABLED => 'true',
        // 20 steps. Well past the longest real approval chain anybody described
        // (raise -> unit head -> faculty -> registry -> archive is five), and low
        // enough that a client looping over a step builder cannot commission a
        // thousand-step transaction.
        self::DOCUMENTS_ROUTING_MAX_STEPS => '20',
        // 500 recipients per step — the same number the render row ceiling uses,
        // deliberately: it is the point at which "this is a distribution" stops
        // being a plausible reading of a single step, and an author who really
        // means to reach a thousand people should say so by raising the limit.
        self::DOCUMENTS_ROUTING_MAX_RECIPIENTS_PER_STEP => '500',
        // `all`, and the constant above says why at length. It is not a guess at
        // what most tenants want; it is the reading that fails loudly when it is
        // wrong, on a value whose other reading fails silently.
        self::DOCUMENTS_ROUTING_APPROVAL_QUORUM => 'all',
        // `in_app` alone, and the omission of `email` is the considered half.
        //
        // Routing sent no notifications at all before #1054, so whatever goes
        // here starts happening on every existing route on every deployment the
        // day it upgrades. An in-app row is free, is read by the person when they
        // next look, and is the only trace a DELIVERY step's recipient gets at
        // all — their inbox item is closed the moment it exists. An e-mail is a
        // send: it costs money, it reaches people outside the app, and switching
        // it on for every routing act everywhere is not a decision this default
        // gets to make for an operator who has not read the release note.
        //
        // A tenant that wants it — the motivating case for #1054 is precisely a
        // faculty whose instructors never log in — writes `in_app,email` once,
        // and every route in that tenant honours it without a single step being
        // rewritten. Which is the point of the setting.
        self::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS => 'in_app',
        // On, so every issued document can be checked by whoever holds it. A
        // tenant may switch its public page off — see the constant.
        self::DOCUMENTS_QR_ENABLED => 'true',
        // The minimum that satisfies verification. See the constant, and
        // VerificationPresenter for what each level does and does not say.
        self::DOCUMENTS_QR_PUBLIC_DETAIL => 'minimal',
        // Off: applicants see stages and outcomes, not reviewers. See the constant.
        self::FORMS_SHOW_REVIEWER_NAMES => 'false',
        self::FORMS_GUIDED_MODE => 'false',
        self::LISTS_START_ORDER => 'newest',
        self::DOCUMENTS_WAITING_EMAIL => 'false',
        self::DOCUMENTS_ANSWER_DAYS => '3',
        self::DOCUMENTS_WHITY_CREDIT => 'auto',
        self::EASY_MODE_START => 'full',
        self::EASY_MODE_ASK => 'false',
        self::DOCUMENTS_QR_PUBLIC_SIGNER_NAMES => 'false',
        // Ten faces. Enough to recognise a group at a glance — "yes, those are
        // the instructors" — and small enough that nobody mistakes the sample
        // for the list. The COUNT beside it is exact and unbounded, which is
        // where the real information is.
        self::GROUPS_PREVIEW_SAMPLE_SIZE => '10',
        // 500 ids per bulk lifecycle request. Chosen to cover the motivating
        // screens — "empty the trash", "retire this selection" — in a single
        // call, while still bounding the work one request can commission. Each
        // id is its own transaction, so this is a ceiling on duration and lock
        // churn, not on a single long-held lock.
        self::DATA_TYPES_BULK_MAX_IDS => '500',
        self::ERROR_TRACKING_ENABLED => 'false',
        self::ERROR_TRACKING_PROVIDER => 'internal',
        self::ERROR_TRACKING_ENVIRONMENT => '',
        self::ERROR_TRACKING_NOTIFY_ADMINS => 'true',
        self::ERROR_TRACKING_RETENTION_DAYS => '90',
        // ENABLED by default: i18n already shipped, and an upgrade must not
        // switch a live feature off underneath a deployment using it.
        self::I18N_ENABLED => 'true',
        // A week: long enough to survive a weekend and a missed inbox, short
        // enough that a forwarded link does not stay live for a quarter.
        self::INVITATION_TTL_DAYS => '7',
        // #1068. OFF: an instance that never sets it renders exactly the dates
        // it renders today. The opposite default would blank every timestamp on
        // every screen of every deployment at upgrade time, for a preference
        // most of them have not expressed.
        self::UI_HIDE_DATES => 'false',
        self::LABELS_RESOLVE_MAX_IDS => '100',
        self::CALENDAR_BOOKING_PAGE_ENABLED => 'false',
        self::CALENDAR_MIN_NOTICE_MINUTES => '120',
        self::CALENDAR_MAX_ADVANCE_DAYS => '60',
        self::CALENDAR_SLOT_STEP_MINUTES => '15',
        self::CALENDAR_REMINDER_HOURS_BEFORE => '24',
        self::CALENDAR_REMINDERS => '24,2',
        self::CALENDAR_PAYMENT_HOLD_MINUTES => '15',
        self::CALENDAR_WEEK_START => 'saturday',
        self::CALENDAR_WEEKEND_DAYS => 'friday,saturday',
        self::CALENDAR_INSTANT_BOOKING => 'true',
        self::CALENDAR_MULTI_SERVICE_BOOKING => 'false',
        self::CALENDAR_WALKINS_ENABLED => 'false',
        self::CALENDAR_NO_SHOW_GRACE_MINUTES => '15',
        self::CALENDAR_AUTO_NO_SHOW => 'false',
        self::CALENDAR_LATE_CANCEL_HOURS => '24',
        self::CALENDAR_NO_SHOW_WINDOW_MONTHS => '12',
        self::CALENDAR_NO_SHOW_FLAG_AFTER => '2',
        self::CALENDAR_NO_SHOW_COUNT_LATE_CANCELS => 'true',
        self::CALENDAR_DEPOSIT_POLICY => 'false',
        self::CALENDAR_DEPOSIT_AFTER_NO_SHOWS => '2',
        self::CALENDAR_APPROVE_POLICY => 'false',
        self::CALENDAR_APPROVE_AFTER_NO_SHOWS => '2',
        self::CALENDAR_EMBED_ORIGINS => '',
        // On: app.whity.dev installs as a phone app. See APP_INSTALLABLE.
        self::APP_INSTALLABLE => 'true',
        // Empty: every page is in the menus. See NAVIGATION_HIDDEN_IDS.
        self::NAVIGATION_HIDDEN_IDS => '',
        // Empty: the environment, else /dashboard and no back link. See HomeLinks.
        self::NAVIGATION_HOME_PATH => '',
        self::NAVIGATION_BACK_TO_PRODUCT_URL => '',
        self::NAVIGATION_BACK_TO_PRODUCT_LABEL => '',
        // Empty: the environment, else no operator credit. See OperatorCredit.
        self::BRANDING_CREDIT_LABEL => '',
        self::BRANDING_CREDIT_URL => '',
        // Empty: the plans page shows the active plans as they are, and the
        // contact form is off until a workspace is named.
        self::WEBSITE_PLANS => '',
        self::WEBSITE_CONTACT_WORKSPACE => '',
        self::WEBSITE_CONTACT_EMAIL => '',
        self::WEBSITE_CONTACT_CONFIRM => 'false',
        // Off with no starting role and no domain limit: a workspace that never
        // opened sign-up takes nobody.
        self::SIGNUP_MODE => 'off',
        self::SIGNUP_ROLE_ID => '0',
        self::SIGNUP_ALLOWED_DOMAINS => '[]',
        self::SIGNUP_UNLISTED_DOMAINS => '[]',
        self::SIGNUP_CUSTOMER_INVITES => 'false',
        // No limit, as before the setting existed.
        self::SIGNUP_INVITES_PER_CUSTOMER => '0',
        self::SIGNUP_ROUTE_TEMPLATE_ID => '0',
        self::MESSAGING_WEBCHAT_ENABLED => 'false',
        self::MESSAGING_WEBCHAT_GREETING => '',
        self::MESSAGING_INBOUND_EMAIL_ADDRESS => '',
        self::CHAT_CHANNELS_ADMINS_ONLY => 'false',
        self::CHAT_LINK_PREVIEWS => 'true',
        self::INVENTORY_APPROVE_ADJUSTMENTS_ABOVE => '25',
        self::INVENTORY_APPROVE_COUNTS_ABOVE => '25',
        self::INVENTORY_ADJUSTMENT_ROUTE_TEMPLATE_ID => '0',
        self::INVENTORY_COUNT_ROUTE_TEMPLATE_ID => '0',
        self::INVENTORY_TRANSFERS_ONE_STEP => 'false',
        self::INVENTORY_PURCHASE_ROUTE_TEMPLATE_ID => '0',
        self::INVENTORY_OVER_RECEIPT_PERCENT => '0',
        self::INVENTORY_FEFO => 'true',
        self::INVENTORY_EXPIRY_WARNING_DAYS => '7',
        self::SALES_QUOTE_VALID_DAYS => '30',
        self::SALES_QUOTE_ROUTE_TEMPLATE_ID => '0',
        self::SALES_EMAIL_QUOTE => 'true',
        self::SALES_EMAIL_INVOICE => 'true',
        self::SALES_EMAIL_RECEIPT => 'true',
        self::SALES_EMAIL_REMINDER => 'true',
        self::CATALOGUE_MENU_PAGE_ENABLED => 'false',
        self::CRM_OWN_DEALS_ONLY => 'false',
        self::CRM_WON_ROUTE_TEMPLATE_ID => '0',
        self::ACCOUNTING_INVOICE_ROUTE_TEMPLATE_ID => '0',
        self::ACCOUNTING_INVOICE_PAYMENT_TERMS_DAYS => '0',
        self::ACCOUNTING_PRICES_INCLUDE_TAX => 'false',
        self::ACCOUNTING_CUSTOMER_PRICES => 'plus_tax',
        self::ACCOUNTING_BILL_ROUTE_TEMPLATE_ID => '0',
        self::LOYALTY_REDEEM_CHECK => 'name',
        self::FEED_ENABLED => 'true',
        self::PRINTING_ENABLED => 'false',
        self::CUSTOMER_AREA_ENABLED => 'true',
        self::CUSTOMER_AREA_HIDDEN_TABS => '[]',
        self::CUSTOMER_AREA_TAB_ORDER => '[]',
        self::CUSTOMER_AREA_WELCOME_EN => '',
        self::CUSTOMER_AREA_WELCOME_AR => '',
        self::CUSTOMER_AREA_HOW_TO_PAY_EN => '',
        self::CUSTOMER_AREA_HOW_TO_PAY_AR => '',
        self::SPLASH_SHOW_NEW => 'true',
        self::SPLASH_SHOW_TIPS => 'true',
        self::SPLASH_SHOW_OFFERS => 'true',
        self::PRIVATE_CHATS_OUTSIDE_CONTACT => '',
        self::PRIVATE_CHATS_INVITATIONS_PER_DAY => '1000',
        self::PRIVATE_CHATS_EMAILS_PER_DAY => '500',
        self::CUSTOMER_AREA_HIDDEN_SCREENS => '[]',
        self::DESKTOP_MODULE_DEFAULTS => '{}',
        // WHIT-1607: on keeps what every workspace had before the switch existed.
        self::NOTIFICATIONS_PUSH_SHOW_CONTENT => 'true',
    ];

    /**
     * Static catalogue only — never instantiated.
     */
    private function __construct()
    {
    }

    /**
     * The known setting keys, in declared order.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::DEFAULTS);
    }

    /**
     * The text-kind setting keys only (excludes asset-kind keys).
     *
     * Use this when building the settings API surface so that branding asset
     * keys — managed via the branding endpoints — are never exposed on the
     * text settings endpoints.
     *
     * @return list<string>
     */
    public static function textKeys(): array
    {
        return array_values(array_filter(
            self::keys(),
            static fn (string $k): bool => !in_array($k, self::ASSET_KEYS, true)
                && !in_array($k, self::OWN_SCREEN_KEYS, true)
        ));
    }

    /**
     * Whether the key is managed only on its own screen and endpoint, never on
     * the generic settings API. See {@see OWN_SCREEN_KEYS}.
     */
    public static function isOwnScreen(string $key): bool
    {
        return in_array($key, self::OWN_SCREEN_KEYS, true);
    }

    // ── Notification senders (WHIT-1036) ────────────────────────────────────
    //
    // A workspace's sender for each notification channel, kept in the
    // tenant_notification_settings table until WHIT-1036 folded it in here.
    // Channels come and go with plugins, so these are a key FAMILY, not fixed
    // keys: `notifications.<channel>.<field>`, the channel `[a-z0-9_]{1,64}`.
    // They live per workspace in tenant_settings, are written only through
    // {@see \Whity\Core\Notification\TenantNotificationSettingsRepository} (the
    // notification-settings screen, notifications:manage), and are never on the
    // generic settings API, which knows only the fixed keys above.
    //
    // `credentials_encrypted` holds the provider secret as EncryptedSecretStore
    // wrote it; like mail.smtp.password_encrypted it is never returned by any
    // read that leaves the server.

    public const NOTIFICATIONS_PREFIX = 'notifications.';

    /** @var list<string> */
    public const NOTIFICATION_FIELDS = ['enabled', 'transport', 'from_address', 'from_name', 'reply_to', 'config', 'credentials_encrypted'];

    /** `enabled` when a workspace never set it: a channel is on until turned off. */
    public const NOTIFICATION_ENABLED_DEFAULT = 'true';

    /** The tenant_settings key of one field of one channel's sender. */
    public static function notificationKey(string $channel, string $field): string
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/i', $channel) !== 1 || !in_array($field, self::NOTIFICATION_FIELDS, true)) {
            throw new \InvalidArgumentException("Not a notification setting: {$channel}.{$field}");
        }

        return self::NOTIFICATIONS_PREFIX . $channel . '.' . $field;
    }

    /**
     * The channel and field a key names, or null when it isn't one.
     *
     * @return array{channel: string, field: string}|null
     */
    public static function parseNotificationKey(string $key): ?array
    {
        if (preg_match('/^notifications\.([a-z0-9_]{1,64})\.([a-z_]+)$/i', $key, $m) !== 1
            || !in_array($m[2], self::NOTIFICATION_FIELDS, true)) {
            return null;
        }

        return ['channel' => $m[1], 'field' => $m[2]];
    }

    /** Why a value can't be stored for a notification field, or null when it can. */
    public static function validateNotificationValue(string $field, string $value): ?string
    {
        return match ($field) {
            'enabled' => self::validateBoolean($value, 'enabled'),
            'transport' => preg_match('/^[a-z0-9_.-]{1,64}$/i', $value) === 1 ? null : 'transport must be a transport name.',
            'from_address', 'reply_to' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? null : "{$field} must be an email address.",
            'from_name' => mb_strlen($value) <= 255 ? null : 'from_name must be at most 255 characters.',
            'config' => self::isJsonObject($value) ? null : 'config must be a JSON object.',
            'credentials_encrypted' => $value !== '' ? null : 'credentials_encrypted must not be empty.',
            default => "Not a notification setting: {$field}",
        };
    }

    /** `{}` or an object with keys; a list or a scalar is not one. */
    private static function isJsonObject(string $value): bool
    {
        $decoded = json_decode($value);

        return $decoded instanceof \stdClass;
    }

    /**
     * Like {@see describe()} but restricted to text-kind keys only.
     *
     * Intended for the settings API handler so asset-kind keys are not published
     * on the GET /api/v1/settings surface.
     *
     * @return list<array{key: string, type: string, default: string, options?: list<string>, isFlag?: bool, levantMonthZones?: list<string>}>
     */
    public static function describeText(): array
    {
        return array_map([self::class, 'descriptorFor'], self::textKeys());
    }

    /**
     * Build the API descriptor for a single key: key + type + default, plus an
     * `options` list for enum-type keys and an `isFlag` marker for feature-flag
     * keys.
     *
     * @return array{key: string, type: string, default: string, options?: list<string>, isFlag?: bool, levantMonthZones?: list<string>}
     */
    private static function descriptorFor(string $key): array
    {
        $descriptor = [
            'key' => $key,
            'type' => self::typeFor($key),
            'default' => self::defaultFor($key),
        ];

        $options = self::optionsFor($key);
        if ($options !== null) {
            $descriptor['options'] = $options;
        }

        // WHIT-1837: the zones whose Arabic month names are كانون الثاني …, so
        // the screen can say beside the setting which names a zone brings.
        if ($key === self::TIMEZONE) {
            $descriptor['levantMonthZones'] = WorkspaceCountry::levantZones();
        }

        // Mirrors `options`: only present (and only ever `true`) for keys the
        // registry curates as feature flags, so the client can filter the
        // Feature Flags tab from ONE field instead of a hardcoded key list —
        // adding a key to FEATURE_FLAG_KEYS is then the only change needed for
        // it to appear there.
        if (self::isFeatureFlag($key)) {
            $descriptor['isFlag'] = true;
        }

        return $descriptor;
    }

    /**
     * Whether the given key is a known setting key.
     */
    public static function isKnown(string $key): bool
    {
        return array_key_exists($key, self::DEFAULTS);
    }

    /**
     * Whether the key is GLOBAL-ONLY (operator governance): settable only on the
     * global settings surface, never as a per-tenant override.
     */
    public static function isGlobalOnly(string $key): bool
    {
        return in_array($key, self::GLOBAL_ONLY_KEYS, true);
    }

    /**
     * The curated feature-flag keys, in registry order.
     *
     * Exposed so a caller can enumerate the flags rather than only ask about one
     * at a time. {@see \Whity\Core\Feature\FeatureService} composes this list
     * with the tenant's entitlements; without an accessor it would have to keep
     * its own copy, and a second list of the same thing is a list that drifts.
     *
     * @return list<string>
     */
    public static function featureFlagKeys(): array
    {
        return self::FEATURE_FLAG_KEYS;
    }

    /**
     * Whether the key is a curated FEATURE FLAG — a capability toggle an
     * operator would recognise as a "feature flag" (see {@see FEATURE_FLAG_KEYS}
     * for the selection rationale). Drives the admin Feature Flags settings tab;
     * NOT every boolean setting qualifies (see {@see BOOL_KEYS} for the full
     * boolean set).
     */
    public static function isFeatureFlag(string $key): bool
    {
        return in_array($key, self::FEATURE_FLAG_KEYS, true);
    }

    /**
     * The text-kind keys that a TENANT may override — text keys minus the
     * global-only governance keys. Drives the per-tenant settings surface.
     *
     * @return list<string>
     */
    public static function tenantTextKeys(): array
    {
        return array_values(array_filter(
            self::textKeys(),
            static fn (string $k): bool => !self::isGlobalOnly($k)
        ));
    }

    /**
     * Like {@see describeText()} but restricted to the tenant-overridable keys
     * (excludes global-only governance keys) for the per-tenant settings API.
     *
     * @return list<array{key: string, type: string, default: string, options?: list<string>, isFlag?: bool, levantMonthZones?: list<string>}>
     */
    public static function describeTenantText(): array
    {
        return array_map([self::class, 'descriptorFor'], self::tenantTextKeys());
    }

    /**
     * The default for a known key: the product's, when this installation has a
     * product file that sets it ({@see ProductFile}), else Whity's own.
     *
     * @throws \InvalidArgumentException When the key is unknown.
     */
    public static function defaultFor(string $key): string
    {
        if (!self::isKnown($key)) {
            throw new \InvalidArgumentException("Unknown setting key: {$key}");
        }

        // An uploaded logo is a storage key, never a line in a file.
        return self::kindFor($key) === 'asset'
            ? self::DEFAULTS[$key]
            : ProductFile::valid($key, self::DEFAULTS[$key], static fn (string $value): ?string => self::validate($key, $value));
    }

    /**
     * The full map of defaults (key => default value).
     *
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        $defaults = [];
        foreach (self::keys() as $key) {
            $defaults[$key] = self::defaultFor($key);
        }

        return $defaults;
    }

    /**
     * The kind of a known key: 'asset' for the branding logo/favicon keys
     * (binary, set only via BrandingService), 'text' for everything else.
     *
     * @throws \InvalidArgumentException When the key is unknown.
     */
    public static function kindFor(string $key): string
    {
        if (!self::isKnown($key)) {
            throw new \InvalidArgumentException("Unknown setting key: {$key}");
        }

        return in_array($key, self::ASSET_KEYS, true) ? 'asset' : 'text';
    }

    /**
     * The simple value-type of a known key: 'asset' for branding binary keys,
     * 'string' for text keys. Exposed so the API can publish the registry
     * shape to the client.
     *
     * @throws \InvalidArgumentException When the key is unknown.
     */
    public static function typeFor(string $key): string
    {
        if (self::kindFor($key) === 'asset') {
            return 'asset';
        }
        // Fixed-choice keys report 'enum' (with options in the descriptor).
        if (array_key_exists($key, self::ENUM_OPTIONS)) {
            return 'enum';
        }
        // Boolean flags report 'bool' so clients render a toggle, not a text field.
        return in_array($key, self::BOOL_KEYS, true) ? 'bool' : 'string';
    }

    /**
     * The allowed values for an enum-type key, or null when the key is not an
     * enum. Published in the API descriptor so clients render a fixed selector.
     *
     * @return list<string>|null
     */
    public static function optionsFor(string $key): ?array
    {
        return self::ENUM_OPTIONS[$key] ?? null;
    }

    /**
     * The registry descriptor list the API publishes alongside effective values:
     * one entry per key with its type and default (plus `options` for enums).
     *
     * @return list<array{key: string, type: string, default: string, options?: list<string>, isFlag?: bool, levantMonthZones?: list<string>}>
     */
    public static function describe(): array
    {
        return array_map([self::class, 'descriptorFor'], self::keys());
    }

    /**
     * Validate a value for a known key.
     *
     * Returns null when valid, or a human-readable reason string when invalid.
     * An unknown key is itself a validation failure.
     *
     * @param string $key   The setting key.
     * @param string $value The candidate value (TEXT; the caller stringifies).
     * @return string|null Null when valid; otherwise the failure reason.
     */
    public static function validate(string $key, string $value): ?string
    {
        if (self::isKnown($key) && self::kindFor($key) === 'asset') {
            return "{$key} is an uploaded asset and cannot be set as text; use the branding upload endpoint.";
        }

        return match ($key) {
            self::SITE_NAME => self::validateSiteName($value),
            self::TIMEZONE => self::validateTimezone($value),
            self::LOCALE => self::validateLocale($value),
            self::SUPPORT_EMAIL => self::validateSupportEmail($value),
            self::BRANDING_MAIN_COLOR => $value === '' ? null : self::validateHexColor($value, self::BRANDING_MAIN_COLOR),
            self::BRANDING_LOGO_WIDE_SIZE => in_array($value, self::LOGO_WIDE_SIZES, true)
                ? null
                : 'The logo size must be one of: ' . implode(', ', self::LOGO_WIDE_SIZES) . '.',
            self::BRANDING_THEME => $value === '' || preg_match(\Whity\Core\Theme\ThemeValidator::ID_RE, $value) === 1
                ? null
                : 'branding_theme must be a theme id like vendor.name, or empty for the installation\'s theme.',
            self::BRANDING_THEME_OVERRIDES => self::validateThemeOverrides($value),
            self::BRANDING_SKIN => $value === '' || preg_match(\Whity\Core\Theme\ThemeValidator::ID_RE, $value) === 1
                ? null
                : 'branding_skin must be a skin id like vendor.name, or empty for none.',
            self::MCP_ENABLED => self::validateMcpEnabled($value),
            self::MCP_ALWAYS_ON_PLUGIN_TOOLS => self::validateToolNameList($value, self::MCP_ALWAYS_ON_PLUGIN_TOOLS),
            self::SELF_REGISTRATION_ENABLED => self::validateBoolean($value, self::SELF_REGISTRATION_ENABLED),
            self::REGISTRATION_APPROVAL_REQUIRED => self::validateBoolean($value, self::REGISTRATION_APPROVAL_REQUIRED),
            self::REGISTRATION_PAYMENT_REQUIRED => self::validateBoolean($value, self::REGISTRATION_PAYMENT_REQUIRED),
            self::SELF_PASSWORD_RESET_ENABLED => self::validateBoolean($value, self::SELF_PASSWORD_RESET_ENABLED),
            self::MAINTENANCE_ACTIVE => self::validateBoolean($value, self::MAINTENANCE_ACTIVE),
            self::MAINTENANCE_UNTIL => self::validateMaintenanceUntil($value),
            self::PASSWORD_RESET_APPROVAL_REQUIRED => self::validateBoolean($value, self::PASSWORD_RESET_APPROVAL_REQUIRED),
            self::SELF_2FA_RECOVERY_ENABLED => self::validateBoolean($value, self::SELF_2FA_RECOVERY_ENABLED),
            self::SSO_ENABLED => self::validateBoolean($value, self::SSO_ENABLED),
            self::SSO_LINK_ONLY => self::validateBoolean($value, self::SSO_LINK_ONLY),
            self::SIGN_IN_ORDER => self::validateSignInOrder($value),
            self::SIGN_IN_NOTE_EN, self::SIGN_IN_NOTE_AR => self::validateSignInLine($value, $key, self::SIGN_IN_NOTE_MAX),
            self::SIGN_IN_LINK_EN, self::SIGN_IN_LINK_AR => self::validateSignInLine($value, $key, self::SIGN_IN_LINK_MAX),
            self::SIGN_IN_LINK_URL => \Whity\Core\Identity\SignInServices::isLinkAddress($value) || $value === ''
                ? null
                : self::SIGN_IN_LINK_URL . ' must be a path on this site that starts with /, or an https:// address.',
            self::AI_APP_EMAIL_MATCH => self::validateBoolean($value, self::AI_APP_EMAIL_MATCH),
            self::AI_APP_EMAIL_MATCH_WHO => self::validateEnum($key, $value),
            self::SSO_SELF_PROVISION_WORKSPACE => self::validateBoolean($value, self::SSO_SELF_PROVISION_WORKSPACE),
            self::WORKSPACES_SELF_CREATE_ENABLED => self::validateBoolean($value, self::WORKSPACES_SELF_CREATE_ENABLED),
            self::PRIVATE_CHATS_INVITATIONS_PER_DAY => self::validateWholeNumberBetween($value, self::PRIVATE_CHATS_INVITATIONS_PER_DAY, 0, 100000),
            self::PRIVATE_CHATS_EMAILS_PER_DAY => self::validateWholeNumberBetween($value, self::PRIVATE_CHATS_EMAILS_PER_DAY, 0, 100000),
            self::WORKSPACES_MAX_OWNED_PER_PERSON => self::validateWholeNumberBetween($value, self::WORKSPACES_MAX_OWNED_PER_PERSON, 0, 1000),
            self::WORKSPACES_BACKUP_DAYS => self::validateWholeNumberBetween($value, self::WORKSPACES_BACKUP_DAYS, 0, 3650),
            self::WORKSPACES_SELF_DELETE => in_array($value, self::ENUM_OPTIONS[self::WORKSPACES_SELF_DELETE], true) ? null : "workspaces.self_delete must be 'auto', 'on' or 'off'.",
            self::HANDLES_RESERVED => self::validateReservedHandles($value),
            self::WORKSPACES_ADDITIONAL_PLAN => self::validatePlanKey($value),
            self::WORKSPACES_ADDITIONAL_TRIAL_DAYS => self::validateWholeNumberBetween($value, self::WORKSPACES_ADDITIONAL_TRIAL_DAYS, 0, 90),
            self::WORKSPACES_FIRST_TRIAL => self::validateBoolean($value, self::WORKSPACES_FIRST_TRIAL),
            self::PASSWORD_SIGN_IN => self::validateBoolean($value, self::PASSWORD_SIGN_IN),
            self::EMAIL_CODE_SIGN_IN => self::validateBoolean($value, self::EMAIL_CODE_SIGN_IN),
            self::APP_SIGN_IN => self::validateBoolean($value, self::APP_SIGN_IN),
            self::AUTH_DESKTOP_LOGIN_MAX_HOURS => self::validateDesktopLoginMaxHours($value),
            self::STORAGE_DRIVER => self::validateStorageDriver($value),
            self::STORAGE_S3_PATH_STYLE => self::validateBoolean($value, self::STORAGE_S3_PATH_STYLE),
            // #1622: the endpoint is checked HERE, at save, because the driver is
            // built while every worker boots — an endpoint the driver cannot
            // parse used to be accepted and then take the whole instance down.
            self::STORAGE_S3_ENDPOINT => self::validateS3Url($value, self::STORAGE_S3_ENDPOINT, false),
            self::STORAGE_S3_PUBLIC_BASE_URL => self::validateS3Url($value, self::STORAGE_S3_PUBLIC_BASE_URL, true),
            self::STORAGE_S3_REGION,
            self::STORAGE_S3_BUCKET,
            self::STORAGE_S3_ACCESS_KEY => null, // free-form strings
            self::MAIL_TRANSPORT,
            self::MAIL_SMTP_ENCRYPTION,
            self::MAIL_SMTP_AUTH_MODE,
            self::MAIL_OAUTH_PROVIDER => self::validateEnum($key, $value),
            self::MAIL_OAUTH_MICROSOFT_TENANT => \Whity\Core\Mail\OAuth\SmtpOAuthProvider::isValidMicrosoftTenant($value)
                ? null
                : self::MAIL_OAUTH_MICROSOFT_TENANT . ' must be a directory ID, or common, organizations or consumers.',
            self::MAIL_SMTP_PORT => self::validatePort($value),
            self::MAIL_FROM_ADDRESS => self::validateFromAddress($value),
            self::MAIL_EVENT_WELCOME,
            self::MAIL_EVENT_APPROVAL,
            self::MAIL_EVENT_INVITATION,
            self::MAIL_EVENT_VERIFICATION,
            self::MAIL_EVENT_DELETION,
            self::MAIL_EVENT_PASSWORD_RESET => self::validateBoolean($value, $key),
            self::BILLING_ENFORCEMENT_DEFAULT => self::validateEnum($key, $value),
            self::BILLING_GRACE_DAYS => self::validateGraceDays($value),
            self::SEATS_ENFORCEMENT => self::validateEnum($key, $value),
            self::METERS_ENFORCEMENT => self::validateEnum($key, $value),
            self::BILLING_DEFAULT_CURRENCY => self::validateCurrencyCode($value),
            self::BILLING_DEFAULT_PLAN => self::validatePlanKey($value),
            self::BILLING_TAX_RATE_BP => self::validateTaxRateBasisPoints($value),
            self::BILLING_TAX_INCLUSIVE => self::validateBoolean($value, self::BILLING_TAX_INCLUSIVE),
            self::BILLING_PAYMENT_TERMS_DAYS => self::validatePaymentTermsDays($value),
            self::BILLING_INVOICE_NUMBER_FORMAT => self::validateInvoiceNumberFormat($value),
            self::BILLING_INVOICE_NUMBER_SCOPE => self::validateEnum($key, $value),
            self::BILLING_INVOICE_NUMBER_RESET => self::validateEnum($key, $value),
            self::PAYMENTS_MOCK_ENABLED => self::validateBoolean($value, self::PAYMENTS_MOCK_ENABLED),
            self::BILLING_LOCAL_RUNS_ENABLED => self::validateBoolean($value, self::BILLING_LOCAL_RUNS_ENABLED),
            self::DUNNING_RETRY_SCHEDULE_DAYS => \Whity\Core\Billing\DunningSchedule::parseProblem($value),
            self::DUNNING_LOCK_AFTER_DAYS => self::validateLockAfterDays($value),
            self::AFFILIATE_CLAWBACK_ON_REFUND => self::validateBoolean($value, self::AFFILIATE_CLAWBACK_ON_REFUND),
            self::AFFILIATE_WITHHOLDING_BP => self::validateWithholdingBasisPoints($value),
            self::LICENSING_BILLING_BASIS => self::validateEnum($key, $value),
            self::SEATS_COUNT_INVITED => self::validateBoolean($value, self::SEATS_COUNT_INVITED),
            self::MAIL_BRAND_COLOR => self::validateHexColor($value),
            self::DOCUMENTS_THEME => DocumentThemeRef::isValid($value) ? null : self::DOCUMENTS_THEME . ' must be a theme ref such as whity.standard or tenant.<key>.',
            self::DOCUMENTS_THEME_BY_KIND => $value === '' ? null : DocumentThemeRef::validateByKind($value),
            self::DOCUMENTS_SLOT_BINDINGS => SlotBindings::validate($value),
            self::DOCUMENTS_BACKGROUND_ISSUING => BackgroundIssuing::validate($value),
            self::MAIL_SMTP_HOST,
            self::MAIL_SMTP_USERNAME,
            self::MAIL_OAUTH_CLIENT_ID,
            self::MAIL_FROM_NAME,
            self::MAIL_FOOTER_TEXT,
            self::PLUGINS_STORE_ALLOWED_HOSTS => null, // free-form strings
            self::PLUGINS_STORE_ENABLED => self::validateBoolean($value, self::PLUGINS_STORE_ENABLED),
            self::PLUGINS_MCP_PROMPTS_REQUIRE_MARK => self::validateBoolean($value, self::PLUGINS_MCP_PROMPTS_REQUIRE_MARK),
            self::PLUGINS_STORE_ALLOW_UNSIGNED => self::validateBoolean($value, self::PLUGINS_STORE_ALLOW_UNSIGNED),
            self::PLUGINS_BILLING_EMAIL_SENDERS => self::validatePluginNameList($value, self::PLUGINS_BILLING_EMAIL_SENDERS),
            self::DOCUMENTS_RENDER_ENABLED => self::validateBoolean($value, self::DOCUMENTS_RENDER_ENABLED),
            self::DOCUMENTS_RENDER_MAX_ROWS => self::validateRenderMaxRows($value),
            self::DOCUMENTS_RENDER_MAX_PAGES => self::validateRenderMaxPages($value),
            self::DOCUMENTS_RENDER_MAX_TEMPLATE_BYTES => self::validateRenderMaxTemplateBytes($value),
            // Sanity bounds on the admin-set value, not the enforced ceiling.
            // The upper ones are an order of magnitude past the service's hard
            // limits so an operator raising a ceiling is not blocked here by a
            // second, undocumented one; the lower ones stop a ceiling being set
            // to zero, which would refuse every render with a message about a
            // limit nobody meant to impose.
            self::DOCUMENTS_FLOW_MAX_BLOCKS => self::validateFlowCeiling($key, $value, 1, 200000),
            self::DOCUMENTS_FLOW_MAX_TABLE_ROWS => self::validateFlowCeiling($key, $value, 1, 100000),
            self::DOCUMENTS_FLOW_MAX_BYTES => self::validateFlowCeiling($key, $value, 1024, 25 * 1024 * 1024),
            self::DOCUMENTS_PERSIST_ENABLED => self::validateBoolean($value, self::DOCUMENTS_PERSIST_ENABLED),
            self::DOCUMENTS_ROUTING_MAX_STEPS => self::validateRoutingMaxSteps($value),
            self::DOCUMENTS_ROUTING_MAX_RECIPIENTS_PER_STEP => self::validateRoutingMaxRecipients($value),
            self::DOCUMENTS_ROUTING_APPROVAL_QUORUM => self::validateRoutingApprovalQuorum($value),
            self::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS => self::validateRoutingNotificationChannels($value),
            self::DOCUMENTS_QR_ENABLED => self::validateBoolean($value, self::DOCUMENTS_QR_ENABLED),
            self::DOCUMENTS_QR_PUBLIC_DETAIL, self::LISTS_START_ORDER, self::DOCUMENTS_WHITY_CREDIT => self::validateEnum($key, $value),
            self::FORMS_SHOW_REVIEWER_NAMES => self::validateBoolean($value, self::FORMS_SHOW_REVIEWER_NAMES),
            self::FORMS_GUIDED_MODE => self::validateBoolean($value, self::FORMS_GUIDED_MODE),
            self::DOCUMENTS_WAITING_EMAIL => self::validateBoolean($value, self::DOCUMENTS_WAITING_EMAIL),
            self::DOCUMENTS_ANSWER_DAYS => preg_match('/^(0|[1-9][0-9]?)$/D', $value) === 1 && (int) $value <= 90
                ? null
                : 'documents.answer_days must be a whole number from 0 to 90.',
            self::EASY_MODE_START => preg_match('/^(full|easy|roles:[1-9][0-9]{0,17}(,[1-9][0-9]{0,17}){0,99})$/D', $value) === 1
                ? null
                : 'easy_mode.start must be full, easy, or roles: and at least one role.',
            self::EASY_MODE_ASK => self::validateBoolean($value, self::EASY_MODE_ASK),
            self::DOCUMENTS_QR_PUBLIC_SIGNER_NAMES => self::validateBoolean($value, self::DOCUMENTS_QR_PUBLIC_SIGNER_NAMES),
            self::GROUPS_PREVIEW_SAMPLE_SIZE => self::validateGroupsPreviewSampleSize($value),
            self::DATA_TYPES_BULK_MAX_IDS => self::validateBulkMaxIds($value),
            // Error tracking. These five were declared with defaults, types,
            // enum options and a global-only marking, but never given a
            // validate() arm — so every one of them fell through to `default`
            // below and the admin Error-tracking tab's PATCH was refused as
            // "Unknown setting key" for keys the registry plainly knows.
            // Found by the catalogue pin added with #713 item 1.
            self::ERROR_TRACKING_ENABLED,
            self::ERROR_TRACKING_NOTIFY_ADMINS => self::validateBoolean($value, $key),
            self::ERROR_TRACKING_PROVIDER => self::validateEnum($key, $value),
            // Free-form deployment label ('production', 'staging'); empty leaves
            // it unset, exactly like the other optional string settings above.
            self::ERROR_TRACKING_ENVIRONMENT => null,
            self::ERROR_TRACKING_RETENTION_DAYS => self::validateRetentionDays($value),
            self::I18N_ENABLED => self::validateBoolean($value, self::I18N_ENABLED),
            self::INVITATION_TTL_DAYS => self::validateInvitationTtlDays($value),
            self::UI_HIDE_DATES => self::validateBoolean($value, self::UI_HIDE_DATES),
            self::NOTIFICATIONS_PUSH_SHOW_CONTENT => self::validateBoolean($value, self::NOTIFICATIONS_PUSH_SHOW_CONTENT),
            self::LABELS_RESOLVE_MAX_IDS => self::validateLabelsResolveMaxIds($value),
            self::CALENDAR_BOOKING_PAGE_ENABLED => self::validateBoolean($value, self::CALENDAR_BOOKING_PAGE_ENABLED),
            self::CALENDAR_MIN_NOTICE_MINUTES => self::validateWholeNumberBetween($value, self::CALENDAR_MIN_NOTICE_MINUTES, 0, 43200),
            self::CALENDAR_MAX_ADVANCE_DAYS => self::validateWholeNumberBetween($value, self::CALENDAR_MAX_ADVANCE_DAYS, 1, 730),
            self::CALENDAR_SLOT_STEP_MINUTES => self::validateWholeNumberBetween($value, self::CALENDAR_SLOT_STEP_MINUTES, 5, 240),
            self::CALENDAR_REMINDER_HOURS_BEFORE => self::validateWholeNumberBetween($value, self::CALENDAR_REMINDER_HOURS_BEFORE, 0, 168),
            self::CALENDAR_REMINDERS => self::validateReminderHours($value),
            self::CALENDAR_PAYMENT_HOLD_MINUTES => self::validateWholeNumberBetween($value, self::CALENDAR_PAYMENT_HOLD_MINUTES, 1, 1440),
            self::CALENDAR_WEEK_START => in_array($value, self::ENUM_OPTIONS[self::CALENDAR_WEEK_START], true) ? null : 'calendar.week_start must be a day of the week.',
            self::CALENDAR_WEEKEND_DAYS => self::validateWeekdayList($value),
            self::CALENDAR_INSTANT_BOOKING => self::validateBoolean($value, self::CALENDAR_INSTANT_BOOKING),
            self::CALENDAR_MULTI_SERVICE_BOOKING => self::validateBoolean($value, self::CALENDAR_MULTI_SERVICE_BOOKING),
            self::CALENDAR_WALKINS_ENABLED => self::validateBoolean($value, self::CALENDAR_WALKINS_ENABLED),
            self::CALENDAR_NO_SHOW_GRACE_MINUTES => self::validateWholeNumberBetween($value, self::CALENDAR_NO_SHOW_GRACE_MINUTES, 0, 240),
            self::CALENDAR_AUTO_NO_SHOW => self::validateBoolean($value, self::CALENDAR_AUTO_NO_SHOW),
            self::CALENDAR_LATE_CANCEL_HOURS => self::validateWholeNumberBetween($value, self::CALENDAR_LATE_CANCEL_HOURS, 0, 168),
            self::CALENDAR_NO_SHOW_WINDOW_MONTHS => self::validateWholeNumberBetween($value, self::CALENDAR_NO_SHOW_WINDOW_MONTHS, 1, 36),
            self::CALENDAR_NO_SHOW_FLAG_AFTER => self::validateWholeNumberBetween($value, self::CALENDAR_NO_SHOW_FLAG_AFTER, 0, 20),
            self::CALENDAR_NO_SHOW_COUNT_LATE_CANCELS => self::validateBoolean($value, self::CALENDAR_NO_SHOW_COUNT_LATE_CANCELS),
            self::CALENDAR_DEPOSIT_POLICY => self::validateBoolean($value, self::CALENDAR_DEPOSIT_POLICY),
            self::CALENDAR_DEPOSIT_AFTER_NO_SHOWS => self::validateWholeNumberBetween($value, self::CALENDAR_DEPOSIT_AFTER_NO_SHOWS, 1, 20),
            self::CALENDAR_APPROVE_POLICY => self::validateBoolean($value, self::CALENDAR_APPROVE_POLICY),
            self::CALENDAR_APPROVE_AFTER_NO_SHOWS => self::validateWholeNumberBetween($value, self::CALENDAR_APPROVE_AFTER_NO_SHOWS, 1, 20),
            self::CALENDAR_EMBED_ORIGINS => \Whity\Core\Calendar\EmbedOrigins::validate($value),
            self::APP_INSTALLABLE => self::validateBoolean($value, self::APP_INSTALLABLE),
            self::NAVIGATION_HIDDEN_IDS => \Whity\Core\Navigation\HiddenNavIds::validate($value),
            self::NAVIGATION_HOME_PATH => \Whity\Core\Navigation\HomeLinks::validateHomePath($value),
            self::NAVIGATION_BACK_TO_PRODUCT_URL => \Whity\Core\Navigation\HomeLinks::validateBackUrl($value),
            self::NAVIGATION_BACK_TO_PRODUCT_LABEL => \Whity\Core\Navigation\HomeLinks::validateBackLabel($value),
            self::BRANDING_CREDIT_LABEL => \Whity\Core\Branding\OperatorCredit::validateLabel($value),
            self::BRANDING_CREDIT_URL => \Whity\Core\Branding\OperatorCredit::validateUrl($value),
            // #billing free-text. Declared with defaults and no validate() arm,
            // these fell straight through to `default` below — so six keys the
            // registry plainly knows were refused as "Unknown setting key" and
            // could never be saved. That is the identical defect the error
            // tracking comment above records, reintroduced two hundred lines
            // later, which is why `SettingsRegistryValidationArmTest` now
            // asserts every key can validate its own default.
            //
            // Null means "any string is acceptable": a company name, a postal
            // address and a tax registration are all free-form by nature, and the
            // only thing worth refusing would be a length the column cannot hold.
            self::BILLING_TAX_LABEL,
            self::COMPANY_NAME,
            self::COMPANY_ADDRESS,
            self::COMPANY_TAX_ID,
            self::COMPANY_PHONE,
            self::COMPANY_NAME_AR,
            self::COMPANY_ADDRESS_AR => null,
            self::COMPANY_EMAIL => $value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) !== false
                ? null
                : self::COMPANY_EMAIL . ' must be an email address.',
            self::WEBSITE_PLANS => \Whity\Core\Plan\WebsitePlans::problem($value),
            self::WEBSITE_CONTACT_EMAIL => $value === '' || Field::isEmail($value)
                ? null
                : self::WEBSITE_CONTACT_EMAIL . ' must be a valid email address (or empty).',
            self::WEBSITE_CONTACT_CONFIRM => self::validateBoolean($value, self::WEBSITE_CONTACT_CONFIRM),
            self::WEBSITE_CONTACT_WORKSPACE => $value === '' || preg_match('/^[a-z0-9][a-z0-9-]{0,254}$/', $value) === 1
                ? null
                : self::WEBSITE_CONTACT_WORKSPACE . ' must be a workspace slug (lowercase letters, digits and hyphens).',
            self::SIGNUP_MODE => self::validateEnum(self::SIGNUP_MODE, $value),
            self::SIGNUP_ROLE_ID => preg_match('/^(0|[1-9][0-9]{0,9})$/', $value) === 1
                ? null
                : self::SIGNUP_ROLE_ID . ' must be a role id, or 0 for none.',
            self::SIGNUP_ALLOWED_DOMAINS, self::SIGNUP_UNLISTED_DOMAINS => self::validateSignupDomains($value, $key),
            self::SIGNUP_CUSTOMER_INVITES => self::validateBoolean($value, self::SIGNUP_CUSTOMER_INVITES),
            self::SIGNUP_INVITES_PER_CUSTOMER => self::validateWholeNumberBetween($value, self::SIGNUP_INVITES_PER_CUSTOMER, 0, 1000),
            self::SIGNUP_ROUTE_TEMPLATE_ID => preg_match('/^(0|[1-9][0-9]{0,18})$/', $value) === 1
                ? null
                : self::SIGNUP_ROUTE_TEMPLATE_ID . ' must be a route template id, or 0 for the default.',
            self::MESSAGING_WEBCHAT_ENABLED => self::validateBoolean($value, self::MESSAGING_WEBCHAT_ENABLED),
            self::CHAT_CHANNELS_ADMINS_ONLY => self::validateBoolean($value, self::CHAT_CHANNELS_ADMINS_ONLY),
            self::CHAT_LINK_PREVIEWS => self::validateBoolean($value, self::CHAT_LINK_PREVIEWS),
            self::MESSAGING_WEBCHAT_GREETING => mb_strlen($value) <= 500
                ? null
                : self::MESSAGING_WEBCHAT_GREETING . ' must be 500 characters or fewer.',
            self::MESSAGING_INBOUND_EMAIL_ADDRESS => $value === '' || (strlen($value) <= 320 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false)
                ? null
                : self::MESSAGING_INBOUND_EMAIL_ADDRESS . ' must be an email address, or empty for none.',
            self::INVENTORY_APPROVE_ADJUSTMENTS_ABOVE, self::INVENTORY_APPROVE_COUNTS_ABOVE => $value === '' || preg_match('/^\d{1,12}(\.\d{1,3})?$/', $value) === 1
                ? null
                : $key . ' must be an amount such as 25 or 25.500, or empty to never ask.',
            self::INVENTORY_ADJUSTMENT_ROUTE_TEMPLATE_ID, self::INVENTORY_COUNT_ROUTE_TEMPLATE_ID, self::INVENTORY_PURCHASE_ROUTE_TEMPLATE_ID => preg_match('/^(0|[1-9][0-9]{0,18})$/', $value) === 1
                ? null
                : $key . ' must be a route template id, or 0 for the default.',
            self::INVENTORY_TRANSFERS_ONE_STEP => self::validateBoolean($value, self::INVENTORY_TRANSFERS_ONE_STEP),
            self::INVENTORY_OVER_RECEIPT_PERCENT => self::validateWholeNumberBetween($value, self::INVENTORY_OVER_RECEIPT_PERCENT, 0, 100),
            self::INVENTORY_FEFO => self::validateBoolean($value, self::INVENTORY_FEFO),
            self::INVENTORY_EXPIRY_WARNING_DAYS => self::validateWholeNumberBetween($value, self::INVENTORY_EXPIRY_WARNING_DAYS, 1, 365),
            self::SALES_QUOTE_VALID_DAYS => self::validateWholeNumberBetween($value, self::SALES_QUOTE_VALID_DAYS, 1, 365),
            self::SALES_QUOTE_ROUTE_TEMPLATE_ID => preg_match('/^(0|[1-9][0-9]{0,18})$/', $value) === 1
                ? null
                : $key . ' must be a route template id, or 0 for none.',
            self::SALES_EMAIL_QUOTE, self::SALES_EMAIL_INVOICE, self::SALES_EMAIL_RECEIPT, self::SALES_EMAIL_REMINDER => self::validateBoolean($value, $key),
            self::CATALOGUE_MENU_PAGE_ENABLED => self::validateBoolean($value, $key),
            self::CRM_OWN_DEALS_ONLY => self::validateBoolean($value, $key),
            self::CRM_WON_ROUTE_TEMPLATE_ID => preg_match('/^(0|[1-9][0-9]{0,18})$/', $value) === 1
                ? null
                : $key . ' must be a route template id, or 0 for none.',
            self::ACCOUNTING_INVOICE_ROUTE_TEMPLATE_ID, self::ACCOUNTING_BILL_ROUTE_TEMPLATE_ID => preg_match('/^(0|[1-9][0-9]{0,18})$/', $value) === 1
                ? null
                : $key . ' must be a route template id, or 0 for none.',
            self::ACCOUNTING_INVOICE_PAYMENT_TERMS_DAYS => self::validateWholeNumberBetween($value, $key, 0, 365),
            self::ACCOUNTING_PRICES_INCLUDE_TAX => self::validateBoolean($value, $key),
            self::ACCOUNTING_CUSTOMER_PRICES, self::LOYALTY_REDEEM_CHECK => self::validateEnum($key, $value),
            self::FEED_ENABLED, self::PRINTING_ENABLED => self::validateBoolean($value, $key),
            self::CUSTOMER_AREA_ENABLED, self::SPLASH_SHOW_NEW, self::SPLASH_SHOW_TIPS, self::SPLASH_SHOW_OFFERS => self::validateBoolean($value, $key),
            self::CUSTOMER_AREA_HIDDEN_TABS, self::CUSTOMER_AREA_TAB_ORDER => self::validateCustomerAreaTabs($value, $key),
            self::CUSTOMER_AREA_WELCOME_EN, self::CUSTOMER_AREA_WELCOME_AR => mb_strlen($value) <= 300
                ? null
                : $key . ' must be at most 300 characters.',
            self::PRIVATE_CHATS_OUTSIDE_CONTACT => mb_strlen($value) <= self::PRIVATE_CHATS_OUTSIDE_CONTACT_MAX
                ? null
                : $key . ' must be at most ' . self::PRIVATE_CHATS_OUTSIDE_CONTACT_MAX . ' characters.',
            self::CUSTOMER_AREA_HOW_TO_PAY_EN, self::CUSTOMER_AREA_HOW_TO_PAY_AR => mb_strlen($value) <= 2000
                ? null
                : $key . ' must be at most 2000 characters.',
            self::CUSTOMER_AREA_HIDDEN_SCREENS => self::validateScreenIds($value, $key),
            self::DESKTOP_MODULE_DEFAULTS => self::validateDesktopModuleDefaults($value, $key),
            default => "Unknown setting key: {$key}",
        };
    }

    /**
     * A JSON list of distinct plugin screen ids (WHIT-1438). Ids of screens no
     * longer installed are kept: turning the plugin back on keeps the choice.
     */
    private static function validateScreenIds(string $value, string $key): ?string
    {
        $list = json_decode($value, true);
        if (!is_array($list) || !array_is_list($list) || count($list) > 200) {
            return $key . ' must be a JSON list of at most 200 screen ids.';
        }
        foreach ($list as $id) {
            if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{0,63}$/', $id) !== 1) {
                return $key . ' may list only screen ids.';
            }
        }

        return count(array_unique($list)) === count($list) ? null : $key . ' must not list a screen twice.';
    }

    /** A JSON object, plugin name => one of {@see DESKTOP_MODULE_STARTS}. */
    private static function validateDesktopModuleDefaults(string $value, string $key): ?string
    {
        if (!self::isJsonObject($value)) {
            return $key . ' must be a JSON object.';
        }
        $starts = (array) json_decode($value, true);
        if (count($starts) > 500) {
            return $key . ' may list at most 500 modules.';
        }
        foreach ($starts as $name => $start) {
            if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', (string) $name) !== 1) {
                return $key . ' may list only plugin names.';
            }
            if (!in_array($start, self::DESKTOP_MODULE_STARTS, true)) {
                return $key . ' may use only off, ask_first and allowed.';
            }
        }

        return null;
    }

    /** A JSON list of distinct core tab ids from {@see CUSTOMER_AREA_TABS}. */
    /** Provider keys with commas between them, each once; empty for the order without a choice (WHIT-2344). */
    private static function validateSignInOrder(string $value): ?string
    {
        $keys = $value === '' ? [] : explode(',', $value);

        return preg_match('/^(?:[a-z0-9_]{1,64}(?:,[a-z0-9_]{1,64}){0,19})?$/D', $value) === 1 && count(array_unique($keys)) === count($keys)
            ? null
            : self::SIGN_IN_ORDER . ' must match the pattern google,microsoft with each provider once.';
    }

    /** One short line of text: shown as it is written, never as HTML (WHIT-2344). */
    private static function validateSignInLine(string $value, string $key, int $max): ?string
    {
        if (mb_strlen($value) > $max) {
            return $key . ' must be at most ' . $max . ' characters.';
        }

        return preg_match('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value) === 0
            ? null
            : $key . ' must match the pattern of one line of plain text.';
    }

    private static function validateCustomerAreaTabs(string $value, string $key): ?string
    {
        $list = json_decode($value, true);
        if (!is_array($list) || !array_is_list($list)) {
            return $key . ' must be a JSON list of tabs.';
        }
        foreach ($list as $tab) {
            if (!is_string($tab) || !in_array($tab, self::CUSTOMER_AREA_TABS, true)) {
                return $key . ' may list only bookings, bills and messages.';
            }
        }

        return count(array_unique($list)) === count($list) ? null : $key . ' must not list a tab twice.';
    }

    /**
     * A JSON list of plain email domains, already normalised, at most
     * {@see \Whity\Core\Signup\WorkspaceSignupSettings::MAX_DOMAINS}.
     */
    private static function validateSignupDomains(string $value, string $key): ?string
    {
        $list = json_decode($value, true);
        $normalised = is_array($list) && array_is_list($list)
            ? \Whity\Core\Signup\WorkspaceSignupSettings::normaliseDomains($list)
            : null;

        return $normalised !== null && $normalised === $list
            ? null
            : $key . ' must be a JSON list of lowercase email domains.';
    }

    /**
     * Validate a #RRGGBB hex colour.
     */
    private static function validateHexColor(string $value, string $key = self::MAIL_BRAND_COLOR): ?string
    {
        if (preg_match('/^#[0-9A-Fa-f]{6}$/', $value) !== 1) {
            return "{$key} must be a #RRGGBB hex colour (e.g. #2B6CD2).";
        }

        return null;
    }

    /**
     * Validate a value against a key's fixed enum options.
     */
    private static function validateEnum(string $key, string $value): ?string
    {
        $options = self::ENUM_OPTIONS[$key] ?? [];
        if (!in_array($value, $options, true)) {
            return "{$key} must be one of: " . implode(', ', $options) . '.';
        }

        return null;
    }

    /**
     * Validate an SMTP TCP port (1–65535).
     */
    private static function validatePort(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'mail.smtp.port must be a whole number.';
        }
        $port = (int) $value;
        if ($port < 1 || $port > 65535) {
            return 'mail.smtp.port must be between 1 and 65535.';
        }

        return null;
    }

    /**
     * How long captured error groups are retained: a whole number of days, at
     * least 1, capped at 3650 (10 years) — the same sanity ceiling
     * {@see validateGraceDays()} applies.
     *
     * At least 1 rather than 0: zero would mean the pruner deletes every group
     * on its next pass, which is indistinguishable from error tracking being
     * broken. An operator who wants that turns the feature off.
     */
    private static function validateRetentionDays(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'error_tracking.retention_days must be a whole number of days.';
        }
        $days = (int) $value;
        if ($days < 1) {
            return 'error_tracking.retention_days must be at least 1.';
        }
        if ($days > 3650) {
            return 'error_tracking.retention_days must be 3650 or fewer.';
        }

        return null;
    }

    /**
     * Bounds mirror {@see \Whity\Core\Identity\InvitationService}'s clamp, so a
     * value the settings API accepts is one the service will actually honour
     * rather than silently narrow.
     */
    private static function validateInvitationTtlDays(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'auth.invitation_ttl_days must be a whole number of days.';
        }
        $days = (int) $value;
        if ($days < InvitationService::MIN_TTL_DAYS) {
            return 'auth.invitation_ttl_days must be at least ' . InvitationService::MIN_TTL_DAYS . '.';
        }
        if ($days > InvitationService::MAX_TTL_DAYS) {
            return 'auth.invitation_ttl_days must be ' . InvitationService::MAX_TTL_DAYS . ' or fewer.';
        }

        return null;
    }

    private static function validateGraceDays(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'billing.grace_days must be a whole number of days (0 or more).';
        }
        if ((int) $value > 3650) {
            return 'billing.grace_days must be 3650 or fewer.';
        }

        return null;
    }

    /**
     * Validate the desktop-client login TTL: a whole number of HOURS, at least 1,
     * capped at 2160 (= 90 days, the DeviceCredentialService credential ceiling).
     * The setting can only shorten that lifetime, never extend it, so a value
     * above the ceiling is rejected rather than silently clamped.
     */
    private static function validateWholeNumberBetween(string $value, string $key, int $min, int $max): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return "{$key} must be a whole number.";
        }
        if ((int) $value < $min || (int) $value > $max) {
            return "{$key} must be between {$min} and {$max}.";
        }

        return null;
    }

    /** Up to three different hours before a booking, 1 to 168, comma separated; empty means none. */
    private static function validateReminderHours(string $value): ?string
    {
        if (trim($value) === '') {
            return null;
        }
        $hours = array_map('trim', explode(',', $value));
        if (count($hours) > 3) {
            return 'calendar.reminders can hold at most three reminders.';
        }
        foreach ($hours as $hour) {
            if (preg_match('/^\d+$/', $hour) !== 1 || (int) $hour < 1 || (int) $hour > 168) {
                return 'calendar.reminders must be hours between 1 and 168, comma separated.';
            }
        }
        if (count(array_unique(array_map('intval', $hours))) !== count($hours)) {
            return 'calendar.reminders must not repeat an hour.';
        }

        return null;
    }

    /** Comma-separated day names, each at most once; empty means no weekend. */
    private static function validateWeekdayList(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $seen = [];
        foreach (explode(',', $value) as $day) {
            if (!in_array($day, self::ENUM_OPTIONS[self::CALENDAR_WEEK_START], true) || isset($seen[$day])) {
                return 'calendar.weekend_days must be day names separated by commas, such as friday,saturday.';
            }
            $seen[$day] = true;
        }

        return null;
    }

    private static function validateLabelsResolveMaxIds(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'labels.resolve_max_ids must be a whole number.';
        }
        $max = (int) $value;
        if ($max < 1 || $max > 500) {
            return 'labels.resolve_max_ids must be between 1 and 500.';
        }

        return null;
    }

    private static function validateDesktopLoginMaxHours(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'auth.desktop_login_max_hours must be a whole number of hours.';
        }
        $hours = (int) $value;
        if ($hours < 1) {
            return 'auth.desktop_login_max_hours must be at least 1 hour.';
        }
        if ($hours > 2160) {
            return 'auth.desktop_login_max_hours must be 2160 (90 days) or fewer.';
        }

        return null;
    }

    /**
     * Validate the From address: a valid email, or empty to leave unconfigured.
     */
    private static function validateFromAddress(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return 'mail.from_address must be a valid email address (or empty).';
        }

        return null;
    }

    /**
     * Validate a literal boolean setting value ('true' | 'false').
     */
    private static function validateBoolean(string $value, string $key): ?string
    {
        if ($value !== 'true' && $value !== 'false') {
            return "{$key} must be 'true' or 'false'.";
        }

        return null;
    }

    private static function validateStorageDriver(string $value): ?string
    {
        if ($value !== 'local' && $value !== 's3') {
            return "storage.driver must be 'local' or 's3'.";
        }

        return null;
    }

    /**
     * An S3 endpoint / public base URL: an absolute `http(s)://host[:port]` URL
     * (#1622). Empty is allowed — it clears the value. The endpoint takes no
     * path (the driver builds every request from scheme + host + port); the
     * public base URL may carry one, since a CDN often fronts a bucket under a
     * prefix. Neither takes a query, fragment or credentials.
     */
    private static function validateS3Url(string $value, string $key, bool $allowPath): ?string
    {
        if ($value === '') {
            return null;
        }

        $shape = $allowPath ? 'http(s)://host[:port][/path]' : 'http(s)://host[:port]';
        $message = "{$key} must be an absolute URL of the form {$shape}, for example https://s3.eu-central-003.backblazeb2.com.";

        if (trim($value) !== $value || preg_match('/\s/', $value) === 1) {
            return $message;
        }

        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return $message;
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return $message;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return $message;
        }
        if (!$allowPath && isset($parts['path']) && $parts['path'] !== '/') {
            return $message;
        }

        return null;
    }

    /**
     * Normalise a value for a known key into its canonical stored form.
     *
     * This is the value that is actually persisted, so a caller's incidental
     * formatting can never leak into storage. `site_name` is trimmed of
     * surrounding whitespace (so `" Acme "` is stored as `"Acme"`); the other
     * keys are stored verbatim. Callers MUST {@see validate()} first — normalise
     * does not validate, and an unknown key is returned unchanged.
     *
     * @param string $key   The setting key.
     * @param string $value The validated candidate value.
     * @return string The canonical value to persist.
     */
    /**
     * A three-letter ISO 4217 code. Format only: refusing a code we hold no
     * exponent for would stop an operator selling in an ordinary two-decimal
     * currency for no reason, and the exponent table's safe default covers it.
     */

    /**
     * The day access is withdrawn. Zero is legitimate — due on receipt, locked
     * the moment it lapses — and somebody's deliberate choice rather than
     * something to refuse.
     */
    private static function validateLockAfterDays(string $value): ?string
    {
        if (preg_match('/^\d+$/', trim($value)) !== 1) {
            return 'must be a whole number of days after the due date';
        }

        return (int) $value <= 365 ? null : 'must be at most 365 days';
    }

    private static function validateCurrencyCode(string $value): ?string
    {
        return preg_match('/^[A-Z]{3}$/', strtoupper(trim($value))) === 1
            ? null
            : 'must be a three-letter ISO 4217 currency code, such as USD';
    }

    /**
     * Empty, or a well-formed plan key. Whether that plan exists is not asked
     * here: it can be retired after this is saved, so creating a workspace has
     * to cope with a missing plan anyway.
     */
    private static function validatePlanKey(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        try {
            PlanService::assertValidKey($value);
        } catch (PlanValidationException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Basis points, 0-10000. A rate above 100% is always a units mistake —
     * somebody typed 16 meaning sixteen per cent and got 0.16%, then corrected
     * it to 1600% — and both directions are worth catching loudly.
     */
    private static function validateTaxRateBasisPoints(string $value): ?string
    {
        if (preg_match('/^\d+$/', trim($value)) !== 1) {
            return 'must be a whole number of basis points (1600 = 16%)';
        }

        return (int) $value <= 10000
            ? null
            : 'must be at most 10000 basis points (100%)';
    }

    /**
     * What is kept back from an affiliate payout, in basis points.
     *
     * Zero is legitimate and is the default: nothing is withheld until somebody
     * establishes what the obligation is.
     *
     * CAPPED WELL BELOW 100%, unlike sales tax. A withholding rate is a slice of
     * somebody's earnings, and a figure above half is a typo rather than a
     * policy — most obviously a percentage typed where basis points belong (a
     * "30" meaning thirty per cent is 30 bp and harmless, but a "3000" meaning
     * three thousand basis points read as a percentage is not). Half is already
     * more than any withholding regime the company is likely to meet, so the
     * refusal costs nothing real and catches the mistake that would otherwise
     * reach somebody's bank transfer.
     */
    private static function validateWithholdingBasisPoints(string $value): ?string
    {
        if (preg_match('/^\d+$/', trim($value)) !== 1) {
            return 'must be a whole number of basis points (500 = 5%), or 0 for none';
        }

        return (int) $value <= 5000
            ? null
            : 'must be at most 5000 basis points (50%) — a higher figure is almost always a typo';
    }

    /** Days from issue to due. Zero is legitimate: due on receipt. */
    private static function validatePaymentTermsDays(string $value): ?string
    {
        if (preg_match('/^\d+$/', trim($value)) !== 1) {
            return 'must be a whole number of days';
        }

        return (int) $value <= 365 ? null : 'must be at most 365 days';
    }

    /**
     * The format must contain a sequence placeholder, or every invoice in a
     * series gets the same number and the uniqueness index rejects the second
     * one — at issue time, on a customer's invoice, which is the worst possible
     * moment to discover a settings typo.
     */
    private static function validateInvoiceNumberFormat(string $value): ?string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return 'must not be empty';
        }

        if (preg_match('/\{SEQ(?::\d+)?\}/', $trimmed) !== 1) {
            return 'must contain {SEQ} or {SEQ:n}, or every invoice in a series '
                . 'would be numbered the same';
        }

        if (strlen($trimmed) > 64) {
            return 'must fit the 64-character invoice number column';
        }

        return null;
    }

    public static function normalize(string $key, string $value): string
    {
        return match ($key) {
            self::SITE_NAME => trim($value),
            default => $value,
        };
    }

    /** WHIT-1225: empty, or the JSON of a workspace's colour overrides (ThemeValidator). */
    private static function validateThemeOverrides(string $value): ?string
    {
        if (trim($value) === '') {
            return null;
        }
        if (strlen($value) > 8000) {
            return 'branding_theme_overrides is too long.';
        }
        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'branding_theme_overrides must be JSON.';
        }
        $errors = \Whity\Core\Theme\ThemeValidator::validateOverrides($decoded);

        return $errors === [] ? null : $errors[0];
    }

    private static function validateSiteName(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return 'site_name must not be empty.';
        }
        // The trimmed value is what gets stored ({@see normalize()}), so the
        // <= 120 limit applies to it. Count characters (not bytes) so the limit
        // is multibyte-correct.
        if (mb_strlen($trimmed) > self::SITE_NAME_MAX) {
            return 'site_name must be at most ' . self::SITE_NAME_MAX . ' characters.';
        }

        return null;
    }

    private static function validateTimezone(string $value): ?string
    {
        if (!in_array($value, DateTimeZone::listIdentifiers(), true)) {
            return 'timezone must be a valid IANA time zone identifier.';
        }

        return null;
    }

    private static function validateLocale(string $value): ?string
    {
        if (preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $value) !== 1) {
            return 'locale must match the pattern ^[a-z]{2}(-[A-Z]{2})?$ (e.g. "en" or "en-US").';
        }

        return null;
    }

    private static function validateMaintenanceUntil(string $value): ?string
    {
        if ($value === '' || \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value) !== false) {
            return null;
        }

        return 'maintenance.until must be an ISO 8601 date and time with an offset (or empty).';
    }

    private static function validateSupportEmail(string $value): ?string
    {
        // Empty is the explicit "unset" value for support_email.
        if ($value === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return 'support_email must be a valid email address (or empty).';
        }

        return null;
    }

    /** Comma-separated MCP tool names, each `[A-Za-z0-9_-]{1,64}`; empty is fine. */
    /**
     * Comma-separated plugin names, each one a plugin could be loaded under (it has a slug).
     */
    private static function validatePluginNameList(string $value, string $key): ?string
    {
        if (trim($value) === '') {
            return null;
        }
        foreach (explode(',', $value) as $name) {
            $name = trim($name);
            if ($name === '' || strlen($name) > 128 || \Whity\Sdk\PluginNamespace::slug($name) === null) {
                return "{$key} must be a comma-separated list of plugin names.";
            }
        }

        return null;
    }

    private static function validateReservedHandles(string $value): ?string
    {
        if (strlen($value) > 10000) {
            return self::HANDLES_RESERVED . ' is too long.';
        }
        foreach (\Whity\Core\Tenant\ReservedHandles::parseOperatorList($value) as $handle) {
            if (preg_match('/^[a-z0-9-]{1,30}$/', $handle) !== 1) {
                return self::HANDLES_RESERVED . ' must list handles (letters a to z, numbers and dashes), one per line.';
            }
        }

        return null;
    }

    private static function validateToolNameList(string $value, string $key): ?string
    {
        if (trim($value) === '') {
            return null;
        }
        foreach (explode(',', $value) as $name) {
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', trim($name)) !== 1) {
                return "{$key} must be a comma-separated list of tool names.";
            }
        }
        return null;
    }

    private static function validateMcpEnabled(string $value): ?string
    {
        if ($value !== 'true' && $value !== 'false') {
            return "mcp.enabled must be 'true' or 'false'.";
        }

        return null;
    }

    /**
     * Max steps one route may declare: a whole number, at least 1, capped at 200
     * (a sanity ceiling on the ADMIN-set value itself — not the enforced
     * default).
     */
    private static function validateRoutingMaxSteps(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'documents.routing_max_steps must be a whole number.';
        }
        $steps = (int) $value;
        if ($steps < 1) {
            // Not zero. A route with no steps issues a document to nobody and
            // records it as sent, which is the one outcome the engine refuses
            // outright — so the ceiling must not be settable to a value that
            // makes every route illegal instead.
            return 'documents.routing_max_steps must be at least 1.';
        }
        if ($steps > 200) {
            // A sanity bound on the ADMIN-set value, not on the enforced
            // default: a route is written in ONE transaction, so this is a
            // ceiling on how long that transaction may be held.
            return 'documents.routing_max_steps must be 200 or fewer.';
        }

        return null;
    }

    /**
     * Max people one step may resolve to: a whole number, at least 1, capped at
     * 100000 (a sanity ceiling on the admin-set value itself).
     */
    /**
     * How many people a group preview SHOWS: a whole number, at least 1, capped
     * at 100.
     *
     * Zero is refused. A preview whose sample is empty says "1,043 people" and
     * shows nobody, which is the one thing a sanity check must not do — the
     * number is the part an author cannot verify, and the faces are how they
     * verify it.
     *
     * 100 is the upper bound on the ADMIN-SET value, not a page size to be
     * raised later. Past a hundred rows a sample has stopped being a sample and
     * has become the member list the whole rule-not-list design exists to avoid
     * rendering, and the cost is paid on a screen somebody opens to answer a
     * yes/no question.
     */
    private static function validateGroupsPreviewSampleSize(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'groups.preview_sample_size must be a whole number.';
        }
        $size = (int) $value;
        if ($size < 1) {
            return 'groups.preview_sample_size must be at least 1.';
        }
        if ($size > 100) {
            return 'groups.preview_sample_size must be 100 or fewer.';
        }

        return null;
    }

    /**
     * What an approval step's fan-out means: one of the closed quorum vocabulary
     * (#1014).
     *
     * Validated against {@see \Whity\Core\Document\Routing\RouteQuorum} rather
     * than against a list written out here, so the setting, the CHECK constraint
     * migration 119 puts on `document_route_steps.decision_quorum` and the engine
     * cannot drift into admitting three different sets — the failure the routing
     * ACTION vocabulary already has a dedicated test for.
     *
     * There is deliberately no "off" value. A step that should not gate is a step
     * with `decision` false; a quorum that meant "nobody has to approve" would be
     * an approval step that approves itself.
     */
    private static function validateRoutingApprovalQuorum(string $value): ?string
    {
        if (!RouteQuorum::isValid($value)) {
            return 'documents.routing_approval_quorum must be one of: ' . implode(', ', RouteQuorum::all()) . '.';
        }

        return null;
    }

    /**
     * The channels a routing notification is offered on (#1054): a
     * comma-separated list of channel slugs, or empty for none.
     *
     * VALIDATED FOR SHAPE, NOT FOR MEMBERSHIP, and that asymmetry with
     * {@see validateRoutingApprovalQuorum()} above is deliberate rather than
     * laziness. A quorum is a value the ENGINE implements, so the set is closed
     * and drift between the setting and the engine is a real bug. A channel is
     * whatever a TRANSPORT has registered for
     * ({@see \Whity\Core\Notification\TransportRegistry}) — core ships `in_app`
     * and `email`, and a plugin may register `sms` or `whatsapp` at boot. A
     * closed list here would refuse the very extension the registry exists to
     * allow, and it would refuse it in a settings validator, where the author of
     * the plugin has no way to reach.
     *
     * A channel nothing serves is therefore accepted and then simply resolves to
     * no transport, which the dispatcher already records per delivery — a
     * visible, per-notification "nothing sent" rather than a settings write that
     * fails for a channel the operator's own plugin provides.
     *
     * EMPTY IS VALID and means "notify nobody". See the constant for why that
     * reading is safe here and is not safe for a numeric ceiling.
     */
    private static function validateRoutingNotificationChannels(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $channels = array_map('trim', explode(',', $trimmed));
        if (count($channels) > 8) {
            return 'documents.routing_notification_channels must name 8 channels or fewer.';
        }

        foreach ($channels as $channel) {
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $channel) !== 1) {
                return "documents.routing_notification_channels: '{$channel}' is not a channel slug "
                    . '(lower-case letters, digits and underscores, starting with a letter).';
            }
        }

        if (count(array_unique($channels)) !== count($channels)) {
            // Refused rather than de-duplicated. A repeated channel is a typo the
            // operator can see and fix; silently collapsing it would leave them
            // believing they had configured something they had not — and the
            // dispatcher would record one delivery where the list says two.
            return 'documents.routing_notification_channels names the same channel twice.';
        }

        return null;
    }

    private static function validateRoutingMaxRecipients(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'documents.routing_max_recipients_per_step must be a whole number.';
        }
        $recipients = (int) $value;
        if ($recipients < 1) {
            return 'documents.routing_max_recipients_per_step must be at least 1.';
        }
        if ($recipients > 100000) {
            return 'documents.routing_max_recipients_per_step must be 100000 or fewer.';
        }

        return null;
    }

    /**
     * Max dataset rows per render request: a whole number, at least 1, capped
     * at 100000 (a sanity ceiling on the ADMIN-set value itself — not the
     * enforced default).
     */
    private static function validateRenderMaxRows(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'documents.render_max_rows must be a whole number.';
        }
        $rows = (int) $value;
        if ($rows < 1) {
            return 'documents.render_max_rows must be at least 1.';
        }
        if ($rows > 100000) {
            return 'documents.render_max_rows must be 100000 or fewer.';
        }

        return null;
    }

    /**
     * Max total render units (dataRows x template pages, pre-tiling) per
     * request: a whole number, at least 1, capped at 1000000.
     */
    private static function validateRenderMaxPages(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'documents.render_max_pages must be a whole number.';
        }
        $pages = (int) $value;
        if ($pages < 1) {
            return 'documents.render_max_pages must be at least 1.';
        }
        if ($pages > 1000000) {
            return 'documents.render_max_pages must be 1000000 or fewer.';
        }

        return null;
    }

    /**
     * Max ids accepted in one bulk lifecycle request: a whole number, at least
     * 1, capped at 10000 (a sanity ceiling on the ADMIN-set value itself).
     *
     * At least 1 rather than 0: zero would refuse every batch, which is
     * indistinguishable from the endpoint being broken. An operator who wants
     * that removes the permission the type declares for the action.
     */
    private static function validateBulkMaxIds(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'data_types.bulk_max_ids must be a whole number.';
        }
        $ids = (int) $value;
        if ($ids < 1) {
            return 'data_types.bulk_max_ids must be at least 1.';
        }
        if ($ids > 10000) {
            return 'data_types.bulk_max_ids must be 10000 or fewer.';
        }

        return null;
    }

    /**
     * Max JSON-encoded template size (bytes) accepted for render: a whole
     * number, at least 1024, capped at 20 MiB.
     */
    private static function validateRenderMaxTemplateBytes(string $value): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 'documents.render_max_template_bytes must be a whole number.';
        }
        $bytes = (int) $value;
        if ($bytes < 1024) {
            return 'documents.render_max_template_bytes must be at least 1024.';
        }
        if ($bytes > 20 * 1024 * 1024) {
            return 'documents.render_max_template_bytes must be 20971520 (20 MiB) or fewer.';
        }

        return null;
    }

    /**
     * The three flowing-mode ceilings (#1072), which differ only in their name
     * and their sanity bound.
     *
     * Written once and parameterised by key, rather than as three near-identical
     * private methods, because the difference between them carries no meaning —
     * and three copies is how `documents.render_max_*` ended up with one arm
     * checking `>= 1` and another `>= 1024` for no recorded reason. The bound
     * passed in is a sanity limit on the ADMIN-SET VALUE, not the enforced
     * default: an operator may set any of these ABOVE what the render service
     * accepts, which is deliberate and safe (the service answers 422 and
     * {@see \Whity\Core\Document\Render\RenderServiceClient} relays it as one).
     */
    private static function validateFlowCeiling(string $key, string $value, int $min, int $max): ?string
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return $key . ' must be a whole number.';
        }

        $number = (int) $value;
        if ($number < $min) {
            return $key . ' must be at least ' . $min . '.';
        }
        if ($number > $max) {
            return $key . ' must be ' . $max . ' or fewer.';
        }

        return null;
    }
}
