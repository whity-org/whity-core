'use client';

/**
 * Shared primitives for the Website Settings console (WC-235 / WC-2b9d4f6a).
 * Split across two pages after the global-settings privilege fix:
 *   - /admin/settings         → the caller tenant's overrides (settings:write)
 *   - /admin/settings/global  → platform-wide defaults, SYSTEM TENANT ONLY
 *
 * The global page is gated client-side on the system tenant (id 0) to mirror the
 * backend, which rejects a non-system caller with 403 even if they hold
 * settings:manage (a regular tenant's admin does). Never present the global form
 * to a caller the backend will reject.
 *
 * Both surfaces are REGISTRY-DRIVEN: the backend publishes a `registry`
 * descriptor list ({ key, type, default }) alongside the values, and the client
 * renders one control per descriptor grouped into friendly sections. A key the
 * client does not recognise still renders (labelled from its key, as a text
 * input for an unknown type), so new backend settings surface automatically
 * without a frontend change.
 */
import * as React from 'react';
import type { components } from '@whity/api-client';
import type { useToast } from '@/lib/toast-context';
import { Badge } from '@whity/ui/badge';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Input } from '@/components/ui/input';
import { EasyModeStartControl } from './easy-mode-start-control';
import { FieldSelect } from '@/components/field-select';
import { Switch } from '@whity/ui/switch';
import { dateLocaleFor, monthNames } from '@whity/features/datetime';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';

// Granular RBAC for the Website Settings console (mirrors the backend catalogue):
//   read   → may view the effective/editable set (else Access Denied)
//   write  → may edit the CURRENT tenant's overrides (else read-only)
//   manage → may edit the GLOBAL platform defaults — AND only from the system tenant
export const SETTINGS_READ = 'settings:read';
export const SETTINGS_WRITE = 'settings:write';
export const SETTINGS_MANAGE = 'settings:manage';

/** Admin-enforced 2FA policy CRUD + status (WC-525), tenant-scoped self-service. */
export const SECURITY_MANAGE = 'security:manage';

/** The system tenant (id 0) is the only tenant that may manage global defaults. */
export const SYSTEM_TENANT_ID = 0;

export type SettingsValueMap = components['schemas']['SettingsValueMap'];
export type SettingKey = keyof SettingsValueMap;
export type AddToast = ReturnType<typeof useToast>['addToast'];

/**
 * One registry descriptor as published by the backend settings endpoints.
 * `options` accompanies `type:"enum"` (the allowed values); it is optional so a
 * backend that has not yet added enum support degrades to a text input.
 * `isFlag` mirrors `options`' shape: present (and always `true`) only for keys
 * {@see SettingsRegistry::isFeatureFlag()} curates as a "feature flag" — see
 * the Feature Flags tab (`feature-flags/page.tsx`), which filters the registry
 * on this field alone rather than a hardcoded key list.
 */
export type RegistryEntry = components['schemas']['SettingsRegistryEntry'] & {
  options?: string[];
  isFlag?: boolean;
  /**
   * Plugin-declared keys (#713 item 1) additionally carry their own
   * presentation and attribution, because core cannot hardcode either:
   *   - `source` — the plugin that declared the key. Shown beside the control,
   *     so an operator changing `acme:mode` on a shared screen knows whose
   *     setting it is and which plugin to remove to make it go away.
   *   - `label` / `description` — locale => text, supplied by the declaration.
   *     Core keys carry neither (their copy lives in fieldMeta() below).
   * All optional: a core descriptor is unchanged.
   */
  source?: string;
  label?: Record<string, string>;
  description?: string;
};

/** The namespace separator the host puts between a plugin and its key. */
export const PLUGIN_KEY_SEPARATOR = ':';

/** Whether a registry key was declared by a plugin rather than by core. */
export function isPluginKey(key: string): boolean {
  return key.includes(PLUGIN_KEY_SEPARATOR);
}

/**
 * The value map is registry-driven and open-ended: beyond the four typed
 * SettingsValueMap fields the backend adds governance / SSO / storage keys over
 * time, so we treat the returned map as a plain string record on the client.
 */
export type SettingsMap = Record<string, string>;

/** The General tab's tenant-overridable key set. */
export type GeneralSettingKey = 'support_email' | 'timezone' | 'locale';

// The General tab's tenant-overridable keys, in the order of its card
// (TplSettingsGeneral, section 25: support email, time zone, language). The
// product name (`site_name`) is on Branding with the logo and colour
// (TplAdminBranding).
export const GENERAL_SETTING_KEYS: readonly GeneralSettingKey[] = ['support_email', 'timezone', 'locale'];

/**
 * Per-tenant DISPLAY preferences, rendered on the General tab beneath the four
 * fields above (#1068).
 *
 * A separate list because these are rendered from the SERVER's registry
 * descriptor — which supplies the control type and the default — rather than
 * from a bespoke control per key. A second display preference is a string here
 * and nothing else.
 */
export const DISPLAY_SETTING_KEYS: readonly string[] = [
  'ui.hide_dates',
  // WHIT-1607: what this workspace's pushes to the phone apps say. A row on
  // this card rather than a tab of its own, for the same reason as above.
  'notifications.push_show_content',
  // WHIT-1688 (beta): offer the guided way to fill this workspace's forms.
  'forms.guided_mode',
  // WHIT-1874: one email on work days of what waits for each person.
  'documents.waiting_email',
  // WHIT-2133: after how many working days an approval is late.
  'documents.answer_days',
  // WHIT-2156: the small whity.dev at the foot of printed pages.
  'documents.whity_credit',
  // WHIT-2151: what the Inbox and a form's responses start with.
  'lists.start_order',
];

/**
 * Easy mode for this workspace's people (WHIT-1812, design section 53 §8): what
 * they start with until they choose, and whether they are asked after sign-in.
 */
export const EASY_MODE_SETTING_KEYS: readonly string[] = ['easy_mode.start', 'easy_mode.ask'];

/**
 * What the public check of a document's QR code tells a holder (#1036, #1730):
 * how much it discloses, and at the `signed` level whether it names who signed.
 * Per workspace, from the registry, like the company details below.
 */
export const DOCUMENT_CHECK_SETTING_KEYS: readonly string[] = [
  'documents.qr_public_detail',
  'documents.qr_public_signer_names',
];

/**
 * The levels of `documents.qr_public_detail`, each in plain words: a short name
 * for the choice and what that level adds, shown under it once chosen.
 *
 * @i18n-keys admin
 *   settings.qrDetail.undated.label = Without a date
 *   settings.qrDetail.undated.help = Says only that the document is genuine and who issued it, with no date.
 *   settings.qrDetail.minimal.label = Basic
 *   settings.qrDetail.minimal.help = Says that the document is genuine, who issued it and when.
 *   settings.qrDetail.stage.label = With its stage
 *   settings.qrDetail.stage.help = Also says where the document is now, and tells a withdrawn code from an unknown one.
 *   settings.qrDetail.described.label = Described
 *   settings.qrDetail.described.help = Also says what kind of document it is, its revision and how many pages it has.
 *   settings.qrDetail.signed.label = Signed
 *   settings.qrDetail.signed.help = Adds who signed as their roles, with dates, and warns when the signing record was changed.
 */
export function qrDetailLevelCopy(t: TranslateFn, level: string): { label: string; help: string } | null {
  switch (level) {
    case 'undated':
      return {
        label: t('settings.qrDetail.undated.label', 'Without a date'),
        help: t('settings.qrDetail.undated.help', 'Says only that the document is genuine and who issued it, with no date.'),
      };
    case 'minimal':
      return {
        label: t('settings.qrDetail.minimal.label', 'Basic'),
        help: t('settings.qrDetail.minimal.help', 'Says that the document is genuine, who issued it and when.'),
      };
    case 'stage':
      return {
        label: t('settings.qrDetail.stage.label', 'With its stage'),
        help: t(
          'settings.qrDetail.stage.help',
          'Also says where the document is now, and tells a withdrawn code from an unknown one.'
        ),
      };
    case 'described':
      return {
        label: t('settings.qrDetail.described.label', 'Described'),
        help: t(
          'settings.qrDetail.described.help',
          'Also says what kind of document it is, its revision and how many pages it has.'
        ),
      };
    case 'signed':
      return {
        label: t('settings.qrDetail.signed.label', 'Signed'),
        help: t(
          'settings.qrDetail.signed.help',
          'Adds who signed as their roles, with dates, and warns when the signing record was changed.'
        ),
      };
    default:
      return null;
  }
}

/**
 * The workspace's company details (WHIT-788): what its documents, letterheads
 * and invoices print. Plain text from the registry, so they need no bespoke
 * controls.
 */
export const COMPANY_SETTING_KEYS: readonly string[] = [
  'company.name',
  'company.address',
  'company.tax_id',
  'company.phone',
  'company.email',
  'company.name_ar',
  'company.address_ar',
  // The workspace currency (CU.4): USD for a new workspace, the currency it
  // already used for one made before design 3.5.1.
  'billing.default_currency',
];

/**
 * Numbers and codes stay left to right in Arabic (3.7): a phone
 * number must not read backwards. A name or an address can be in either
 * language, so it follows its own text.
 */
const COMPANY_INPUT_DIR: Readonly<Record<string, 'ltr' | 'rtl' | 'auto'>> = {
  'company.name': 'auto',
  'company.address': 'auto',
  'company.tax_id': 'ltr',
  'company.phone': 'ltr',
  'company.email': 'ltr',
  'company.name_ar': 'rtl',
  'company.address_ar': 'rtl',
  'billing.default_currency': 'ltr',
};

/**
 * Short labels for the fixed per-tenant key set, as rendered on the General and
 * Branding tabs.
 *
 * A FUNCTION of `t` rather than a constant map because a constant cannot be
 * translated: it is built once at module scope, before any provider exists.
 * The keys stay literal at the call site, which is what keeps them extractable
 * (see docs/wiki/Internationalization.md).
 */
export function generalFieldLabels(t: TranslateFn): Record<SettingKey, string> {
  return {
    site_name: t('settings.field.site_name', 'Site name'),
    timezone: t('settings.field.timezone', 'Timezone'),
    locale: t('settings.field.locale', 'Main language'),
    support_email: t('settings.field.support_email', 'Support email'),
  };
}

// ---------------------------------------------------------------------------
// Field + section metadata (friendly labels / help text / grouping).
// ---------------------------------------------------------------------------

export interface FieldMeta {
  label: string;
  help?: string;
}

/**
 * Human-facing label + help for known keys. A key absent here still renders,
 * labelled from a humanised form of its key (see {@link fieldMetaFor}).
 */
export function fieldMeta(t: TranslateFn): Record<string, FieldMeta> {
  return {
    'ui.hide_dates': {
      label: t('settings.meta.ui.hide_dates.label', 'Hide dates and times'),
      help: t(
        'settings.meta.ui.hide_dates.help',
        'Stop showing dates and times anywhere in the interface. Everything is still recorded — timestamps stay in the database, in the audit trail and in the API, and turning this off brings them all back. The public document-verification page is not affected; it has its own setting.'
      ),
    },
    'forms.guided_mode': {
      label: t('settings.meta.forms.guided_mode.label', 'Offer the guided way to fill forms (beta)'),
      help: t(
        'settings.meta.forms.guided_mode.help',
        'People filling your forms can choose to see one question at a time, with large buttons for choices, and switch back to the normal form at any time. Their answers and drafts stay the same either way.'
      ),
    },
    'documents.waiting_email': {
      label: t('settings.meta.documents.waiting_email.label', 'Email people once a day about what waits for them'),
      help: t(
        'settings.meta.documents.waiting_email.help',
        'Anyone with a request, a document or an opinion waiting since before today gets one email on work days, not on weekends or closed days: how many, how long the oldest has waited, and one button. Each person can stop it in their preferences.'
      ),
    },
    'documents.answer_days': {
      label: t('settings.meta.documents.answer_days.label', 'Working days to answer an approval'),
      help: t(
        'settings.meta.documents.answer_days.help',
        'After that it is shown as late. Whoever has it and the administrators are told once. 0 turns this off. A step in a route can have its own number.'
      ),
    },
    'documents.whity_credit': {
      label: t('settings.meta.documents.whity_credit.label', 'Show whity.dev on printed papers'),
      help: t(
        'settings.meta.documents.whity_credit.help',
        'One small grey line at the foot of every page of a PDF or printed paper. Automatic shows it unless your plan removes Whity’s name. Papers already made don’t change.'
      ),
    },
    'lists.start_order': {
      label: t('settings.meta.lists.start_order.label', 'What people see first in their work'),
      help: t(
        'settings.meta.lists.start_order.help',
        'For the Inbox and the responses to a form. Each person can change it for themselves, and urgent items always come first. Oldest first puts whoever sent a form first at the top, also after changes or a move to another route.'
      ),
    },
    'easy_mode.start': {
      label: t('settings.meta.easy_mode.start.label', 'People here start with'),
      help: t(
        'settings.meta.easy_mode.start.help',
        'For people who have not chosen yet. What somebody chooses for themselves always wins.'
      ),
    },
    'easy_mode.ask': {
      label: t('settings.meta.easy_mode.ask.label', 'Ask people after they sign in'),
      help: t(
        'settings.meta.easy_mode.ask.help',
        'They choose Easy or Full each time they sign in, until they tick “Don’t ask me again”. Customers are never asked.'
      ),
    },
    'notifications.push_show_content': {
      label: t('settings.meta.notifications.push_show_content.label', 'Show message content in phone notifications'),
      help: t(
        'settings.meta.notifications.push_show_content.help',
        'When this is off, notifications on phones only say "You have something new". Messages, names and other details are not sent through Google or Apple, and people see them after they open and unlock the app. Turn it off for clinics and other private work.'
      ),
    },
    'documents.qr_public_detail': {
      label: t('settings.meta.documents.qr_public_detail.label', 'What the check shows'),
      help: t(
        'settings.meta.documents.qr_public_detail.help',
        'How much a person learns when they scan the code on one of your documents. Nobody needs to sign in to see it.'
      ),
    },
    'documents.qr_public_signer_names': {
      label: t('settings.meta.documents.qr_public_signer_names.label', 'Show the names of people who signed'),
      help: t(
        'settings.meta.documents.qr_public_signer_names.help',
        'Off: the check says “Signed as Director”. On: it also says who that was.'
      ),
    },
    'maintenance.active': {
      label: t('settings.meta.maintenance.active.label', 'Announce maintenance'),
      help: t(
        'settings.meta.maintenance.active.help',
        'Tell everyone the service is being updated, on the status page and at the top of every page. It does not stop anybody working.'
      ),
    },
    'error_tracking.enabled': {
      label: t('settings.meta.error_tracking.enabled.label', 'Record errors'),
      help: t(
        'settings.meta.error_tracking.enabled.help',
        'Capture unhandled errors from this instance. Off means nothing is recorded or sent.'
      ),
    },
    'error_tracking.provider': {
      label: t('settings.meta.error_tracking.provider.label', 'Destination'),
      help: t(
        'settings.meta.error_tracking.provider.help',
        'Keep errors on this instance in the built-in inbox, or forward them over the Sentry protocol.'
      ),
    },
    'error_tracking.environment': {
      label: t('settings.meta.error_tracking.environment.label', 'Environment label'),
      help: t(
        'settings.meta.error_tracking.environment.help',
        'Tags events with the deployment they came from (e.g. staging, production). Leave blank to omit.'
      ),
    },
    'error_tracking.notify_admins': {
      label: t('settings.meta.error_tracking.notify_admins.label', 'Email platform admins'),
      help: t(
        'settings.meta.error_tracking.notify_admins.help',
        'Alerts admins when an error group first appears, or reappears after being resolved. Sent through the durable queue, so a mail outage never loses an alert.'
      ),
    },
    'error_tracking.retention_days': {
      label: t('settings.meta.error_tracking.retention_days.label', 'Retention (days)'),
      help: t(
        'settings.meta.error_tracking.retention_days.help',
        'How long resolved groups and their occurrences are kept before pruning.'
      ),
    },
    'company.name': {
      label: t('settings.meta.company.name.label', 'Company name'),
      help: t('settings.meta.company.name.help', 'Printed on letterheads and invoices. Leave blank to use the site name.'),
    },
    'company.address': {
      label: t('settings.meta.company.address.label', 'Address'),
      help: t('settings.meta.company.address.help', 'Printed on letterheads and invoices.'),
    },
    'company.tax_id': {
      label: t('settings.meta.company.tax_id.label', 'Tax number'),
      help: t('settings.meta.company.tax_id.help', 'Printed on invoices. A template that uses it can\'t be issued without it.'),
    },
    'company.phone': {
      label: t('settings.meta.company.phone.label', 'Phone'),
      help: t('settings.meta.company.phone.help', 'Printed on the letterhead when the document theme lists it.'),
    },
    'company.email': {
      label: t('settings.meta.company.email.label', 'Email'),
      help: t('settings.meta.company.email.help', 'Printed on the letterhead when the document theme lists it.'),
    },
    'company.name_ar': {
      label: t('settings.meta.company.name_ar.label', 'Company name in Arabic'),
      help: t('settings.meta.company.name_ar.help', 'Printed beside the English name when a letterhead is in English and Arabic.'),
    },
    'company.address_ar': {
      label: t('settings.meta.company.address_ar.label', 'Address in Arabic'),
      help: t('settings.meta.company.address_ar.help', 'Printed under the Arabic name on a letterhead in English and Arabic.'),
    },
    'billing.default_currency': {
      label: t('settings.meta.billing.default_currency.label', 'Currency'),
      help: t(
        'settings.meta.billing.default_currency.help',
        'New prices, services and documents start in this currency, as a three-letter code such as USD or JOD. Amounts already saved keep their own currency.'
      ),
    },
    site_name: {
      label: t('settings.meta.site_name.label', 'Site name'),
      help: t(
        'settings.meta.site_name.help',
        'The public name of this instance, shown in the browser title and on the sign-in screen.'
      ),
    },
    timezone: {
      label: t('settings.meta.timezone.label', 'Default timezone'),
      help: t(
        'settings.meta.timezone.help',
        'Applied for tenants that have not chosen their own timezone.'
      ),
    },
    locale: {
      label: t('settings.meta.locale.label', 'Default locale'),
      help: t(
        'settings.meta.locale.help',
        'Default interface language for tenants that have not overridden it.'
      ),
    },
    support_email: {
      label: t('settings.meta.support_email.label', 'Support email'),
      help: t('settings.meta.support_email.help', 'Shown to users who need help. Leave blank to hide it.'),
    },
    'mcp.enabled': {
      label: t('settings.meta.mcp.enabled.label', 'Model Context Protocol (MCP) endpoint'),
      help: t(
        'settings.meta.mcp.enabled.help',
        'Expose the MCP tool endpoint so connected AI clients can call this instance.'
      ),
    },
    'auth.self_registration_enabled': {
      label: t('settings.meta.auth.self_registration_enabled.label', 'Public sign-up'),
      help: t(
        'settings.meta.auth.self_registration_enabled.help',
        'Let anyone create an account from the public registration page. Off by default — an operator-provisioned instance opens sign-up explicitly.'
      ),
    },
    'auth.registration_approval_required': {
      label: t('settings.meta.auth.registration_approval_required.label', 'Require admin approval'),
      help: t(
        'settings.meta.auth.registration_approval_required.help',
        'When sign-up is open, hold each new account as pending until an administrator approves it.'
      ),
    },
    'auth.sso_enabled': {
      label: t('settings.meta.auth.sso_enabled.label', 'Single sign-on (SSO)'),
      help: t(
        'settings.meta.auth.sso_enabled.help',
        'Master switch for federated sign-in. When off, every configured identity provider is disabled instance-wide.'
      ),
    },
    'auth.sso_link_only': {
      label: t('settings.meta.auth.sso_link_only.label', 'Identity provider for AI apps only'),
      help: t(
        'settings.meta.auth.sso_link_only.help',
        'Works while single sign-on is off. On: signed-in people can link their account at this server’s identity provider in My settings › Password and two-step, so AI apps that sign in there can work for them. Nobody can use the provider to sign in, join, accept an invitation or confirm anything, and no sign-in page shows it. Off: nothing can be linked while single sign-on is off.'
      ),
    },
    'auth.sign_in_order': {
      label: t('settings.meta.auth.sign_in_order.label', 'Order of the sign-in services'),
      help: t(
        'settings.meta.auth.sign_in_order.help',
        'People see the services in this order on the sign-in, sign-up, join, form and invitation pages. Where a page has no email form, the first one is the filled button.'
      ),
    },
    'auth.sign_in_note_en': {
      label: t('settings.meta.auth.sign_in_note_en.label', 'Line under the buttons, in English'),
      help: t(
        'settings.meta.auth.sign_in_note_en.help',
        'Optional. One short line of plain text, such as: Used Orbit before? Use it again. Empty shows nothing.'
      ),
    },
    'auth.sign_in_note_ar': {
      label: t('settings.meta.auth.sign_in_note_ar.label', 'Line under the buttons, in Arabic'),
      help: t('settings.meta.auth.sign_in_note_ar.help', 'If only one language is filled in, everyone sees that one.'),
    },
    'auth.sign_in_link_url': {
      label: t('settings.meta.auth.sign_in_link_url.label', 'Link beside the line'),
      help: t(
        'settings.meta.auth.sign_in_link_url.help',
        'Optional. A page on this site that starts with /, or an address that starts with https://. It shows only when it also has words.'
      ),
    },
    'auth.sign_in_link_en': {
      label: t('settings.meta.auth.sign_in_link_en.label', 'Words of the link, in English'),
    },
    'auth.sign_in_link_ar': {
      label: t('settings.meta.auth.sign_in_link_ar.label', 'Words of the link, in Arabic'),
    },
    'auth.ai_app_email_match': {
      label: t('settings.meta.auth.ai_app_email_match.label', 'Match people by email for AI apps'),
      help: t(
        'settings.meta.auth.ai_app_email_match.help',
        'Works while single sign-on, or the choice above, is on. On: the sign-in provider can read the name, email address and language of the people chosen below, when they have confirmed their address. When somebody allows an AI app there, and has confirmed the same email address there and here, their account here is linked without another step and the app can work for them. It makes no new account and signs nobody in to this site. Administrators, people who have or must turn on two-step, and members of the System workspace always link their account themselves. Somebody linked this way who becomes one of them later must link it themselves before AI apps work for them again. Off: nothing is shared and everybody links their own account. Accounts already linked stay linked until they are removed.'
      ),
    },
    'auth.ai_app_email_match_who': {
      label: t('settings.meta.auth.ai_app_email_match_who.label', 'Who is shared and matched'),
      help: t(
        'settings.meta.auth.ai_app_email_match_who.help',
        'Members belong to a workspace here. Customers only deal with one, for example to order or book. Somebody who is both counts as a member. Accounts already linked stay linked when you change this.'
      ),
    },
    'auth.self_2fa_recovery_enabled': {
      label: t('settings.meta.auth.self_2fa_recovery_enabled.label', 'Self-service two-step recovery'),
      help: t(
        'settings.meta.auth.self_2fa_recovery_enabled.help',
        'Let people who lost their two-step device ask to get back in themselves. Requests still go through the approval gate.'
      ),
    },
    'auth.sso_self_provision_workspace': {
      label: t('settings.meta.auth.sso_self_provision_workspace.label', 'Workspace on first single sign-on'),
      help: t(
        'settings.meta.auth.sso_self_provision_workspace.help',
        'Give a person who signs in through an operator identity provider, and belongs to no workspace, a new workspace of their own.'
      ),
    },
    'workspaces.self_create_enabled': {
      label: t('settings.meta.workspaces.self_create_enabled.label', 'People create their own workspaces'),
      help: t(
        'settings.meta.workspaces.self_create_enabled.help',
        'Let anyone signed in create another workspace from the workspace switcher and own it. It starts on the default plan, unless a plan for each further workspace is set below.'
      ),
    },
    'private_chats.invitations_per_day': {
      label: t('settings.meta.private_chats.invitations_per_day.label', 'Invitations from lists in 24 hours'),
      help: t(
        'settings.meta.private_chats.invitations_per_day.help',
        'The most invitations to the people on plugins’ lists that this whole installation emails in 24 hours. The rest wait, so sign-in email always gets through. 0 stops them.'
      ),
    },
    'private_chats.emails_per_day': {
      label: t('settings.meta.private_chats.emails_per_day.label', 'Emails about unread announcements in a day'),
      help: t(
        'settings.meta.private_chats.emails_per_day.help',
        'The most emails about unread announcements in private chats that this whole installation sends in a day. Whoever is left out is told the next day, so sign-in email always gets through. 0 stops them.'
      ),
    },
    'workspaces.max_owned_per_person': {
      label: t('settings.meta.workspaces.max_owned_per_person.label', 'Workspaces one person may own'),
      help: t(
        'settings.meta.workspaces.max_owned_per_person.help',
        "The most free or trial workspaces one person may own, counting ones they co-own. Paid workspaces don't count; one whose payment stopped, or that is being deleted, does. 0 means no limit."
      ),
    },
    'workspaces.self_delete': {
      label: t('settings.meta.workspaces.self_delete.label', 'Owners delete their workspaces'),
      help: t(
        'settings.meta.workspaces.self_delete.help',
        'An owner can delete a workspace from My workspaces. It closes for 14 days first, and any owner can keep it until then.'
      ),
    },
    'workspaces.backup_days': {
      label: t('settings.meta.workspaces.backup_days.label', 'Days until backups are gone'),
      help: t(
        'settings.meta.workspaces.backup_days.help',
        'After how many days no backup of this site holds a deleted workspace any more, all copies counted. Owners read it before they delete. 0 means no number is shown.'
      ),
    },
    'handles.reserved': {
      label: t('settings.meta.handles.reserved.label', 'Handles nobody may take'),
      help: t(
        'settings.meta.handles.reserved.help',
        "One handle per line. Whity's own pages and words are already kept; add local brands or words you don't want used. A workspace already using one keeps it."
      ),
    },
    'workspaces.additional_plan': {
      label: t('settings.meta.workspaces.additional_plan.label', 'Plan for each further workspace'),
      help: t(
        'settings.meta.workspaces.additional_plan.help',
        'The plan key a person’s second and later owned workspaces start on, in a trial, so each extra workspace pays. Their first starts on the default plan, and being invited stays free. Empty means the default plan for every workspace.'
      ),
    },
    'workspaces.additional_trial_days': {
      label: t('settings.meta.workspaces.additional_trial_days.label', 'Trial for each further workspace (days)'),
      help: t(
        'settings.meta.workspaces.additional_trial_days.help',
        'How long that plan is free. If it isn’t paid when the trial ends, the workspace becomes read-only until it is; nothing is deleted. 0 means it is read-only until it’s paid. Used only when the plan above is set.'
      ),
    },
    'workspaces.first_trial': {
      label: t('settings.meta.workspaces.first_trial.label', 'First workspace starts in that trial too'),
      help: t(
        'settings.meta.workspaces.first_trial.help',
        'For an installation with no free plan: a person’s first workspace also starts on the plan above, in its trial, and is asked to pay when the trial ends. Off: their first workspace starts on the default plan.'
      ),
    },
    'auth.password_sign_in': {
      label: t('settings.meta.auth.password_sign_in.label', 'Password sign-in'),
      help: t(
        'settings.meta.auth.password_sign_in.help',
        'Off: people sign in and sign up only with the identity provider. Password sign-in, reset and two-step set-up stop. The server can turn it back on with whity-cli auth password-sign-in on.'
      ),
    },
    'auth.email_code_sign_in': {
      label: t('settings.meta.auth.email_code_sign_in.label', 'Sign in with an emailed code'),
      help: t(
        'settings.meta.auth.email_code_sign_in.help',
        'On: people can sign in with a 6-digit code sent to their email, with no password. A form that asks for sign-in then asks only for an email address, and the workspace’s sign-up rules decide who may join. Customers are not asked to set up an authenticator app.'
      ),
    },
    'auth.app_sign_in': {
      label: t('settings.meta.auth.app_sign_in.label', 'Sign in from apps'),
      help: t(
        'settings.meta.auth.app_sign_in.help',
        'On: people sign in to Whity Desktop and other apps on their device through this server’s own sign-in page, and are asked before the app gets in. Off: apps can’t sign anyone in through the browser. Apps already signed in stay signed in.'
      ),
    },
    'storage.driver': {
      label: t('settings.meta.storage.driver.label', 'Storage driver'),
      help: t(
        'settings.meta.storage.driver.help',
        'Where uploaded files are stored: local disk, or an S3-compatible object store.'
      ),
    },
    'storage.s3.endpoint': {
      label: t('settings.meta.storage.s3.endpoint.label', 'S3 endpoint'),
      help: t('settings.meta.storage.s3.endpoint.help', 'Base URL of the S3-compatible service.'),
    },
    'storage.s3.region': { label: t('settings.meta.storage.s3.region.label', 'S3 region') },
    'storage.s3.bucket': { label: t('settings.meta.storage.s3.bucket.label', 'S3 bucket') },
    'storage.s3.access_key': {
      label: t('settings.meta.storage.s3.access_key.label', 'S3 access key'),
      help: t(
        'settings.meta.storage.s3.access_key.help',
        'The matching secret key is supplied via the deployment environment and is never stored here.'
      ),
    },
    'storage.s3.path_style': {
      label: t('settings.meta.storage.s3.path_style.label', 'S3 path-style addressing'),
      help: t(
        'settings.meta.storage.s3.path_style.help',
        'Use path-style bucket URLs (required by most self-hosted S3 gateways).'
      ),
    },
    'storage.s3.public_base_url': {
      label: t('settings.meta.storage.s3.public_base_url.label', 'S3 public base URL'),
      help: t(
        'settings.meta.storage.s3.public_base_url.help',
        'Public base URL used to serve stored assets, when it differs from the endpoint.'
      ),
    },
    // Outgoing email (managed on the dedicated Email settings page).
    'mail.transport': {
      label: t('settings.meta.mail.transport.label', 'Transport'),
      help: t('settings.meta.mail.transport.help', 'How outgoing email is delivered.'),
    },
    'mail.smtp.host': { label: t('settings.meta.mail.smtp.host.label', 'SMTP host') },
    'mail.smtp.port': {
      label: t('settings.meta.mail.smtp.port.label', 'SMTP port'),
      // Protocol port numbers and their transport names read the same in every
      // language, so the mask itself is not translated.
      help: '587 = STARTTLS · 465 = SSL · 25 / 1025 = none',
    },
    'mail.smtp.encryption': { label: t('settings.meta.mail.smtp.encryption.label', 'Encryption') },
    'mail.smtp.username': {
      label: t('settings.meta.mail.smtp.username.label', 'SMTP username'),
      help: t(
        'settings.meta.mail.smtp.username.help',
        'Optional — leave blank for unauthenticated relays.'
      ),
    },
    'mail.smtp.auth_mode': {
      label: t('settings.meta.mail.smtp.auth_mode.label', 'How to sign in'),
      help: t(
        'settings.meta.mail.smtp.auth_mode.help',
        'Google and Microsoft mailboxes usually need OAuth. Other mail servers usually use a password.'
      ),
    },
    'mail.oauth.provider': {
      label: t('settings.meta.mail.oauth.provider.label', 'Provider'),
      help: t('settings.meta.mail.oauth.provider.help', 'Who runs this mailbox.'),
    },
    'mail.oauth.client_id': {
      label: t('settings.meta.mail.oauth.client_id.label', 'Client ID'),
      help: t(
        'settings.meta.mail.oauth.client_id.help',
        "From the app you registered with the provider."
      ),
    },
    'mail.oauth.microsoft_tenant': {
      label: t('settings.meta.mail.oauth.microsoft_tenant.label', 'Microsoft directory'),
      help: t(
        'settings.meta.mail.oauth.microsoft_tenant.help',
        'Your directory ID. Use common if your app accepts accounts from any directory.'
      ),
    },
    'mail.from_address': {
      label: t('settings.meta.mail.from_address.label', 'From address'),
      help: t(
        'settings.meta.mail.from_address.help',
        'The address recipients see messages come from.'
      ),
    },
    'mail.from_name': {
      label: t('settings.meta.mail.from_name.label', 'From name'),
      help: t(
        'settings.meta.mail.from_name.help',
        'The display name shown alongside the from address.'
      ),
    },
    'mail.events.welcome_enabled': {
      label: t('settings.meta.mail.events.welcome_enabled.label', 'Welcome email'),
      help: t(
        'settings.meta.mail.events.welcome_enabled.help',
        'Send a welcome message when a new account is created.'
      ),
    },
    'mail.events.approval_enabled': {
      label: t('settings.meta.mail.events.approval_enabled.label', 'Approval decision email'),
      help: t(
        'settings.meta.mail.events.approval_enabled.help',
        'Notify a registrant when their account is approved or rejected.'
      ),
    },
    'mail.events.invitation_enabled': {
      label: t('settings.meta.mail.events.invitation_enabled.label', 'Workspace invitation email'),
      help: t(
        'settings.meta.mail.events.invitation_enabled.help',
        'Email people when they are invited to a workspace.'
      ),
    },
    'i18n.enabled': {
      label: t('settings.meta.i18n.enabled.label', 'Multiple languages'),
      help: t(
        'settings.meta.i18n.enabled.help',
        'Let people choose the language the interface is shown in, and mirror it for right-to-left languages. Off means everyone sees the default language, left-to-right, with no language control anywhere — stored preferences and translations are kept, so turning it back on restores them.'
      ),
    },
    'app.installable': {
      label: t('settings.meta.app.installable.label', 'Install as an app'),
      help: t(
        'settings.meta.app.installable.help',
        'Let people add this site to their phone or computer as an app that opens in its own window and shows a page of its own when there is no connection. Off removes the option and uninstalls the app’s offline support from browsers the next time they open a page. Until this is saved here, the PWA_ENABLED setting of the server decides.'
      ),
    },
    'navigation.hidden_ids': {
      label: t('settings.meta.navigation.hidden_ids.label', 'Hidden pages'),
      help: t(
        'settings.meta.navigation.hidden_ids.help',
        'Menu items and settings pages to remove from this installation, separated by commas: a menu item by its id, such as calendar or plugin-reports, and a settings page as settings.<id>, such as settings.sso. They leave every menu, and their pages open as not found. Permissions do not change. The WHITY_HIDDEN_NAV_IDS setting of the server hides more; it cannot be undone here.'
      ),
    },
    'navigation.home_path': {
      label: t('settings.meta.navigation.home_path.label', 'Home page'),
      help: t(
        'settings.meta.navigation.home_path.help',
        'Where people land after signing in, and where the logo and every home link go: a path on this site, such as /dashboard or /admin/x/forms-catalog. Leave it empty for the WHITY_HOME_PATH setting of the server, or the dashboard.'
      ),
    },
    'navigation.back_to_product_url': {
      label: t('settings.meta.navigation.back_to_product_url.label', 'Back to your product: address'),
      help: t(
        'settings.meta.navigation.back_to_product_url.help',
        'Adds a link at the top of the sidebar, for when {product} runs beside your own app: a path on this site, such as /, or an https:// address. Leave it empty for no link.'
      ),
    },
    'navigation.back_to_product_label': {
      label: t('settings.meta.navigation.back_to_product_label.label', 'Back to your product: label'),
      help: t(
        'settings.meta.navigation.back_to_product_label.help',
        'The words on that link, such as Back to Example Bakery. Up to 60 characters.'
      ),
    },
    'branding.credit_label': {
      label: t('settings.meta.branding.credit_label.label', 'Credit: words'),
      help: t(
        'settings.meta.branding.credit_label.help',
        'Who runs this installation, shown beside Built on Whity on the sign-in, join, form and customer pages, such as Enabled by Example Partner. Up to 60 characters. Leave it empty for the WHITY_CREDIT_LABEL setting of the server, or no credit.'
      ),
    },
    'branding.credit_url': {
      label: t('settings.meta.branding.credit_url.label', 'Credit: address'),
      help: t(
        'settings.meta.branding.credit_url.help',
        'An https:// address the credit links to, such as your own site. Leave it empty for plain words.'
      ),
    },
    'website.plans': {
      label: t('settings.meta.website.plans.label', 'Plans on the website'),
      help: t(
        'settings.meta.website.plans.help',
        'How your website shows the plans, as JSON: for each plan to show, "visible": true, the Arabic name, a tagline, the features shown, the highlighted plan and the button. Plans not listed stay off the website. Prices, limits and order come from the plans themselves.'
      ),
    },
    'website.contact_workspace': {
      label: t('settings.meta.website.contact_workspace.label', 'Website contact form inbox'),
      help: t(
        'settings.meta.website.contact_workspace.help',
        'The workspace whose Messages inbox receives the contact form on your website. Leave empty to turn the form off.'
      ),
    },
    'website.contact_email': {
      label: t('settings.meta.website.contact_email.label', 'Email each request to'),
      help: t(
        'settings.meta.website.contact_email.help',
        'Every request from that form is emailed here at once. Reply to the email to write to the person. Leave empty to send none.'
      ),
    },
    'website.contact_confirm': {
      label: t('settings.meta.website.contact_confirm.label', 'Confirm to the person'),
      help: t(
        'settings.meta.website.contact_confirm.help',
        'Someone who leaves an email gets a short email in their language: we got it, and one of us will write to you. At most one a day.'
      ),
    },
    'plugins.store_allowed_hosts': {
      label: t('settings.meta.plugins.store_allowed_hosts.label', 'Trusted plugin stores'),
      help: t(
        'settings.meta.plugins.store_allowed_hosts.help',
        'The addresses of the stores people may install plugins from, separated by commas, for example store.example.com. Only secure (https) stores on the public internet are accepted when a plugin is installed. Leave this empty to keep the plugin store off.'
      ),
    },
    'plugins.mcp_prompts_require_mark': {
      label: t('settings.meta.plugins.mcp_prompts_require_mark.label', 'Prompts only from Verified plugins'),
      help: t(
        'settings.meta.plugins.mcp_prompts_require_mark.help',
        'Offer AI agents the prompts of a server plugin only while the Whity store has marked its installed version Verified. Plugins added by hand or from another store have no mark, so their prompts stop while this is on. Tools are not affected.'
      ),
    },
    'plugins.store_allow_unsigned': {
      label: t('settings.meta.plugins.store_allow_unsigned.label', 'Allow unsigned store packages'),
      help: t(
        'settings.meta.plugins.store_allow_unsigned.help',
        "Server plugins from a store are installed only when Whity has signed that exact package. Whity doesn't sign store packages yet, so while this is off they can't be installed from a store. Turning this on lets unsigned ones in until {product} signs them; it's temporary, so turn it off again once it does. Every change to this switch, and every unsigned plugin it lets in, is kept in the audit log. A .zip you upload yourself isn't affected."
      ),
    },
    'plugins.billing_email_senders': {
      label: t('settings.meta.plugins.billing_email_senders.label', 'Plugins that send billing emails'),
      help: t(
        'settings.meta.plugins.billing_email_senders.help',
        "The plugins that may send Whity's own billing emails, receipts and failed payments, to the people who pay for each workspace, in this instance's name. Plugin names exactly as the plugins page shows them, separated by commas, for example WhityPay. Leave this empty so no plugin can."
      ),
    },
    'plugins.store_enabled': {
      label: t('settings.meta.plugins.store_enabled.label', 'Plugin marketplace'),
      help: t(
        'settings.meta.plugins.store_enabled.help',
        'Allow installing plugins from a trusted external store. A non-empty plugins.store_allowed_hosts allowlist is also required — this switch lets an operator disable the whole integration without losing that host list.'
      ),
    },
  };
}

export interface SectionDef {
  id: string;
  title: string;
  description?: string;
  /** Keys that belong to this section, in display order. */
  keys: readonly string[];
}

/**
 * Ordered sections for the global settings surface. New sections (Email, Rate
 * limits, …) are added here as their keys land; until then any unclaimed key
 * still renders under "Other settings" so nothing is silently hidden.
 */
export function settingsSections(t: TranslateFn): readonly SectionDef[] {
  return [
    {
      id: 'general',
      title: t('settings.section.general.title', 'General'),
      description: t(
        'settings.section.general.description',
        'Instance identity and defaults inherited by every tenant.'
      ),
      keys: ['site_name', 'support_email', 'timezone', 'locale'],
    },
    {
      id: 'company',
      title: t('settings.section.company.title', 'Company'),
      description: t(
        'settings.section.company.description',
        'What documents and invoices print for a workspace that has not filled in its own.'
      ),
      keys: COMPANY_SETTING_KEYS,
    },
    {
      id: 'easy-mode',
      title: t('settings.section.easyMode.title', 'Easy mode'),
      description: t(
        'settings.section.easyMode.description',
        'Large text and a few big buttons, for people who find the full app hard. For every workspace that has not chosen for itself.'
      ),
      keys: EASY_MODE_SETTING_KEYS,
    },
    {
      id: 'signup',
      title: t('settings.section.signup.title', 'Sign-up governance'),
      description: t(
        'settings.section.signup.description',
        'Control whether and how new people can create accounts on this instance.'
      ),
      keys: [
        'auth.self_registration_enabled',
        'auth.registration_approval_required',
        // Creating more workspaces while signed in (WHIT-1169).
        'workspaces.self_create_enabled',
        'workspaces.max_owned_per_person',
        // Invitations to the people on plugins' lists (WHIT-1749).
        'private_chats.invitations_per_day',
        // And the emails about what they haven't read (WHIT-1746).
        'private_chats.emails_per_day',
        // Deleting them (WHIT-1368).
        'workspaces.self_delete',
        'workspaces.backup_days',
        // Workspace @handles (WHIT-1363, design section 36).
        'handles.reserved',
        // Each further owned workspace pays (WHIT-1203).
        'workspaces.additional_plan',
        'workspaces.additional_trial_days',
        'workspaces.first_trial',
      ],
    },
    {
      id: 'i18n',
      title: t('settings.section.i18n.title', 'Languages'),
      description: t(
        'settings.section.i18n.description',
        'Whether this instance presents itself in more than one language.'
      ),
      keys: ['i18n.enabled'],
    },
    {
      id: 'signin',
      title: t('settings.section.signin.title', 'Sign-in & SSO'),
      description: t(
        'settings.section.signin.description',
        'Federated sign-in across the whole instance.'
      ),
      keys: [
        'auth.sso_enabled',
        'auth.sso_link_only',
        'auth.ai_app_email_match',
        'auth.ai_app_email_match_who',
        'auth.password_sign_in',
        'auth.email_code_sign_in',
        'auth.app_sign_in',
      ],
    },
    {
      id: 'integrations',
      title: t('settings.section.integrations.title', 'Integrations'),
      description: t(
        'settings.section.integrations.description',
        'Machine-facing endpoints and connected tooling.'
      ),
      keys: ['mcp.enabled'],
    },
    {
      // #2386: a product that runs Whity beside its own app removes the pages
      // it does not want. The ids are listed in docs/wiki/Hiding-Pages.md.
      id: 'pages',
      title: t('settings.section.pages.title', 'Pages'),
      description: t(
        'settings.section.pages.description',
        'Where people land, the way back to your own app, and the pages this installation leaves out, for when {product} runs beside another app.'
      ),
      keys: ['navigation.home_path', 'navigation.back_to_product_url', 'navigation.back_to_product_label', 'navigation.hidden_ids'],
    },
    {
      // Who runs this installation, credited beside Built on Whity.
      id: 'credit',
      title: t('settings.section.credit.title', 'Credit'),
      description: t(
        'settings.section.credit.description',
        'A line beside Built on Whity on the public pages that names who runs this installation for its users.'
      ),
      keys: ['branding.credit_label', 'branding.credit_url'],
    },
    {
      // The operator's own website: its contact form and its plans.
      id: 'website',
      title: t('settings.section.website.title', 'Your website'),
      description: t('settings.section.website.description', 'The contact form on your website, and the plans it shows.'),
      keys: ['website.contact_workspace', 'website.contact_email', 'website.contact_confirm', 'website.plans'],
    },
    {
      id: 'plugin-store',
      title: t('settings.section.pluginStore.title', 'Plugin store'),
      description: t(
        'settings.section.pluginStore.description',
        'Which stores plugins can be installed from, whether their packages must be signed by Whity, and whether agents get prompts only from Verified plugins. The plugin marketplace switch is in Feature flags.'
      ),
      keys: ['plugins.store_allowed_hosts', 'plugins.store_allow_unsigned', 'plugins.mcp_prompts_require_mark', 'plugins.billing_email_senders'],
    },
    {
      id: 'storage',
      title: t('settings.section.storage.title', 'Storage'),
      description: t('settings.section.storage.description', 'Where uploaded files and assets are kept.'),
      keys: [
        'storage.driver',
        'storage.s3.endpoint',
        'storage.s3.region',
        'storage.s3.bucket',
        'storage.s3.access_key',
        'storage.s3.path_style',
        'storage.s3.public_base_url',
      ],
    },
  ];
}

/**
 * Catch-all for PLUGIN-declared keys (#713 item 1).
 *
 * Grouped rather than scattered through core's sections deliberately: an
 * operator reading this page needs to know which switches belong to the
 * platform and which arrived with a plugin, because uninstalling the plugin
 * takes its keys with it. Only keys whose declaration opted in with
 * `admin => true` are published by the backend at all, so anything reaching
 * this section is here because its author chose to put it here.
 */
function pluginSection(t: TranslateFn): SectionDef {
  return {
    id: 'plugins',
    title: t('settings.section.plugins.title', 'Plugin settings'),
    description: t(
      'settings.section.plugins.description',
      'Settings declared by the plugins installed on this instance.'
    ),
    keys: [],
  };
}

/** Catch-all for registry keys not claimed by a named section above. */
function otherSection(t: TranslateFn): SectionDef {
  return {
    id: 'other',
    title: t('settings.section.other.title', 'Other settings'),
    description: t(
      'settings.section.other.description',
      'Additional settings published by this instance.'
    ),
    keys: [],
  };
}

export interface RegistrySection {
  section: SectionDef;
  entries: RegistryEntry[];
}

/**
 * Bucket registry descriptors into ordered sections. A section with no present
 * keys is dropped; any key not claimed by a named section is appended under
 * "Other settings" so a newly-added backend key always appears somewhere.
 */
export function groupRegistry(registry: readonly RegistryEntry[], t: TranslateFn): RegistrySection[] {
  const byKey = new Map(registry.map((entry) => [entry.key, entry]));
  const claimed = new Set<string>();
  const sections: RegistrySection[] = [];

  for (const section of settingsSections(t)) {
    const entries: RegistryEntry[] = [];
    for (const key of section.keys) {
      const entry = byKey.get(key);
      if (entry) {
        entries.push(entry);
        claimed.add(key);
      }
    }
    if (entries.length > 0) {
      sections.push({ section, entries });
    }
  }

  // Plugin-declared keys form their own section, in declaration order.
  const pluginEntries = registry.filter((entry) => !claimed.has(entry.key) && isPluginKey(entry.key));
  for (const entry of pluginEntries) {
    claimed.add(entry.key);
  }
  if (pluginEntries.length > 0) {
    sections.push({ section: pluginSection(t), entries: pluginEntries });
  }

  // `mail.*` keys are managed on the dedicated Email settings page (transport-
  // conditional layout + write-only password + test-send), so they are excluded
  // from this generic form rather than dumped into "Other settings".
  const leftover = registry.filter(
    (entry) =>
      !claimed.has(entry.key) &&
      !entry.key.startsWith('mail.') &&
      // The order, line and link of the sign-in services have their own card under Single sign-on.
      !entry.key.startsWith('auth.sign_in_')
  );
  if (leftover.length > 0) {
    sections.push({ section: otherSection(t), entries: leftover });
  }

  return sections;
}

/**
 * The registry entries curated as feature flags — the `isFlag` marker set by
 * the backend ({@see SettingsRegistry::FEATURE_FLAG_KEYS}), NOT a hardcoded
 * client-side key list, so a new flag added server-side appears here with
 * zero frontend changes. Order follows the registry's own declaration order.
 */
export function featureFlagEntries(registry: readonly RegistryEntry[]): RegistryEntry[] {
  return registry.filter((entry) => entry.isFlag === true);
}

/** Turn a raw key (`storage.s3.public_base_url`) into a readable label. */
export function humanizeKey(key: string): string {
  // Drop the plugin namespace first, so `acme:sync.interval` humanises from
  // `interval` rather than from `acme:sync.interval` — this is only the
  // FALLBACK path; a plugin that declared a label gets its own text instead.
  const bare = key.includes(PLUGIN_KEY_SEPARATOR)
    ? key.slice(key.lastIndexOf(PLUGIN_KEY_SEPARATOR) + 1)
    : key;
  const tail = bare.includes('.') ? bare.slice(bare.lastIndexOf('.') + 1) : bare;
  return tail
    .replace(/[_.]+/g, ' ')
    .trim()
    .replace(/\b\w/g, (char) => char.toUpperCase());
}

/** The label + help for a key, falling back to a humanised label. */
export function fieldMetaFor(key: string, t: TranslateFn): FieldMeta {
  return fieldMeta(t)[key] ?? { label: humanizeKey(key) };
}

/**
 * Label + help for one descriptor, preferring what the DECLARATION said.
 *
 * Core keys keep their curated copy in fieldMeta(). A plugin key cannot — core
 * has never heard of it — so the declaration carries its own label and
 * description and they win here. A plugin that declared neither still renders,
 * labelled from the humanised bare key.
 */
export function entryMetaFor(entry: RegistryEntry, t: TranslateFn): FieldMeta {
  const declared = entry.label?.en ?? Object.values(entry.label ?? {})[0];
  if (declared || entry.description) {
    return {
      label: declared || humanizeKey(entry.key),
      help: entry.description || undefined,
    };
  }

  return fieldMetaFor(entry.key, t);
}

/** A boolean setting is the literal string 'true'. */
export function isTruthyFlag(value: string): boolean {
  return value === 'true';
}

/** Common protocol acronyms shown uppercased in enum dropdowns. */
const ENUM_ACRONYMS = new Set(['smtp', 'tls', 'ssl', 's3', 'oidc', 'mcp']);

/** The choices of `lists.start_order` in words. */
export function listOrderLabel(t: TranslateFn, order: string): string {
  return order === 'oldest' ? t('settings.listOrder.oldest', 'Oldest first') : t('settings.listOrder.newest', 'Newest first');
}

/** The choices of `documents.whity_credit` in words. */
export function creditLabel(t: TranslateFn, choice: string): string {
  if (choice === 'on') return t('settings.whityCredit.on', 'Always');
  return choice === 'off' ? t('settings.whityCredit.off', 'Never') : t('settings.whityCredit.auto', 'Automatic');
}

/** Human-facing label for an enum option value (e.g. "smtp" → "SMTP"). */
export function enumOptionLabel(option: string): string {
  const lower = option.toLowerCase();
  if (ENUM_ACRONYMS.has(lower)) return option.toUpperCase();
  return lower.charAt(0).toUpperCase() + lower.slice(1);
}

function localeOptions(t: TranslateFn): ReadonlyArray<{ value: string; label: string }> {
  return [
    { value: 'en', label: t('settings.localeOption.en', 'English (en)') },
    { value: 'en-US', label: t('settings.localeOption.enUS', 'English — United States (en-US)') },
    { value: 'en-GB', label: t('settings.localeOption.enGB', 'English — United Kingdom (en-GB)') },
    { value: 'de', label: t('settings.localeOption.de', 'German (de)') },
    { value: 'fr', label: t('settings.localeOption.fr', 'French (fr)') },
    { value: 'es', label: t('settings.localeOption.es', 'Spanish (es)') },
    { value: 'ar', label: t('settings.localeOption.ar', 'Arabic (ar)') },
  ];
}

/** IANA timezone identifiers, with a guarded fallback for older runtimes. */
function timezoneOptions(): string[] {
  const supported = (Intl as unknown as { supportedValuesOf?: (key: string) => string[] })
    .supportedValuesOf;
  if (typeof supported === 'function') {
    try {
      return supported('timeZone');
    } catch {
      // Fall through to the static fallback below.
    }
  }
  return ['UTC', 'Europe/London', 'Europe/Berlin', 'America/New_York', 'America/Los_Angeles', 'Asia/Tokyo'];
}

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

interface SelectFieldProps {
  id: string;
  value: string;
  disabled: boolean;
  invalid?: boolean;
  describedBy?: string;
  onChange: (value: string) => void;
}

/**
 * WHIT-1837: beside the time zone, which Arabic month names it brings, so a
 * workspace on the wrong zone sees it and can put it right. The server lists
 * the zones; a main language with a country (`ar-JO`) decides instead, and then
 * there is nothing to say here.
 */
function ArabicMonthsNote({ id, zone, levantZones, mainLanguage = '' }: { id: string; zone: string; levantZones: string[] | undefined; mainLanguage?: string }) {
  const t = useTranslation('admin');
  if (levantZones === undefined || /^ar-[A-Z]{2}$/.test(mainLanguage)) return null;
  const months = monthNames(dateLocaleFor('ar', levantZones.includes(zone) ? 'levant' : 'gregorian'));

  return (
    <p id={id} className="text-xs text-muted-foreground" data-testid={id}>
      {t('settings.meta.timezone.arabicMonths', 'Arabic month names follow this: {names}', {
        // Kept together in an English sentence.
        names: `\u2067${months.slice(0, 2).join('، ')} … ${months[11]}\u2069`,
      })}
    </p>
  );
}

/** Choice of IANA timezone identifiers. */
function TimezoneSelect({ id, value, disabled, invalid, describedBy, onChange }: SelectFieldProps) {
  return (
    <FieldSelect
      id={id}
      value={value}
      disabled={disabled}
      invalid={invalid}
      describedBy={describedBy}
      onChange={onChange}
      options={timezoneOptions().map((tz) => ({ value: tz, label: tz }))}
    />
  );
}

/** Choice of short locale codes; keeps an out-of-list value selectable. */
function LocaleSelect({ id, value, disabled, invalid, describedBy, onChange }: SelectFieldProps) {
  const t = useTranslation('admin');
  return (
    <FieldSelect
      id={id}
      value={value}
      disabled={disabled}
      invalid={invalid}
      describedBy={describedBy}
      onChange={onChange}
      options={localeOptions(t)}
    />
  );
}

/**
 * Client-side validation mirroring the registry's intent (server stays
 * authoritative and will 422 the rest). Returns an error message, or null.
 *
 * `requireSiteName` is true for the GLOBAL defaults form, where an empty
 * site_name is meaningless. For the TENANT form an empty value CLEARS the
 * override (falls back to global/default), so emptiness is not an error there.
 *
 * Only inspects `site_name`/`support_email` — callers may pass a partial
 * settings object (e.g. the General tab, which no longer carries `locale`).
 */
export function validate(
  values: Pick<SettingsValueMap, 'site_name' | 'support_email'>,
  requireSiteName: boolean,
  t: TranslateFn
): string | null {
  if (requireSiteName && values.site_name.trim() === '') {
    return t('settings.validation.siteNameRequired', 'Site name cannot be empty.');
  }
  if (values.support_email.trim() !== '' && !EMAIL_RE.test(values.support_email.trim())) {
    return t(
      'settings.validation.supportEmailInvalid',
      'Support email must be a valid email address (or left blank).'
    );
  }
  return null;
}

/** Narrow a `details` envelope to per-field messages, discarding non-strings. */
export function fieldDetails(value: unknown): Record<string, string> | null {
  if (!value || typeof value !== 'object' || Array.isArray(value)) {
    return null;
  }
  const details: Record<string, string> = {};
  for (const [key, message] of Object.entries(value as Record<string, unknown>)) {
    if (typeof message === 'string' && message !== '') {
      details[key] = message;
    }
  }
  return Object.keys(details).length > 0 ? details : null;
}

/** A plugin's warning about one of its own settings, which the person confirms before it is saved (WHIT-2114). */
export interface SettingWarning {
  key: string;
  message: string;
}

/** The warnings a 409 asks the person to confirm, or null when the answer is not that. */
export function confirmNeededFrom(error: unknown): SettingWarning[] | null {
  if (!error || typeof error !== 'object' || !('confirm_needed' in error)) {
    return null;
  }
  const list = (error as { confirm_needed?: unknown }).confirm_needed;
  if (!Array.isArray(list)) {
    return null;
  }
  const warnings = list.filter(
    (w): w is SettingWarning =>
      !!w && typeof w === 'object' && typeof (w as SettingWarning).key === 'string' && typeof (w as SettingWarning).message === 'string'
  );
  return warnings.length > 0 ? warnings : null;
}

/** Shows a plugin's warnings in its own words; saving again with them confirmed is the caller's. */
export function ConfirmSettingChange({
  warnings,
  onConfirm,
  onCancel,
}: {
  warnings: SettingWarning[] | null;
  onConfirm: (keys: string[]) => void | Promise<void>;
  onCancel: () => void;
}) {
  const t = useTranslation('admin');
  return (
    <ConfirmAction
      open={warnings !== null}
      onOpenChange={(open) => {
        if (!open) onCancel();
      }}
      title={t('settings.confirmChange.title', 'Save this change?')}
      description={
        <span className="flex flex-col gap-2" data-testid="setting-warnings">
          {(warnings ?? []).map((w) => (
            <span key={w.key}>{w.message}</span>
          ))}
        </span>
      }
      confirmLabel={t('settings.confirmChange.confirm', 'Save the change')}
      cancelLabel={t('settings.confirmChange.cancel', 'Cancel')}
      variant="default"
      onConfirm={() => onConfirm((warnings ?? []).map((w) => w.key))}
    />
  );
}

/**
 * Badge text for the inherited/overridden indicator. Kept lowercase because the
 * badge capitalises it in CSS, exactly as before translation.
 */
function statusLabel(status: 'overridden' | 'inherited', t: TranslateFn): string {
  return status === 'overridden'
    ? t('settings.status.overridden', 'overridden')
    : t('settings.status.inherited', 'inherited');
}

interface SettingsFieldProps {
  settingKey: SettingKey;
  idPrefix: string;
  label: string;
  value: string;
  disabled: boolean;
  onChange: (value: string) => void;
  /** Optional inherited/overridden indicator (tenant form only). */
  status?: 'overridden' | 'inherited';
  /** How an enum option reads, for a screen that translates its own choices. */
  optionLabel?: (option: string) => string;
  /** On the time zone: the registry's `levantMonthZones` (WHIT-1837). */
  levantZones?: string[];
  /** The main language showing on the same form. */
  mainLanguage?: string;
}

/**
 * A single label-associated form control for the fixed per-tenant key set.
 * timezone/locale render as fixed-choice selects; everything else is an
 * input. (The global page uses {@link RegistrySettingControl}, which is
 * registry-driven and also renders boolean toggles.)
 */
export function SettingsField({
  settingKey,
  idPrefix,
  label,
  value,
  disabled,
  onChange,
  status,
  levantZones,
  mainLanguage,
}: SettingsFieldProps) {
  const t = useTranslation('admin');
  const id = `${idPrefix}-${settingKey}`;

  return (
    <div className="space-y-1.5">
      <div className="flex items-center justify-between gap-2">
        <label htmlFor={id} className="text-sm font-medium text-foreground">
          {label}
        </label>
        {status && (
          <Badge
            data-testid={`status-${settingKey}`}
            variant={status === 'overridden' ? 'default' : 'secondary'}
            className="text-xs font-medium capitalize"
          >
            {statusLabel(status, t)}
          </Badge>
        )}
      </div>

      {settingKey === 'timezone' ? (
        <>
          <TimezoneSelect
            id={id}
            value={value}
            disabled={disabled}
            describedBy={levantZones ? `${id}-months` : undefined}
            onChange={onChange}
          />
          <ArabicMonthsNote id={`${id}-months`} zone={value} levantZones={levantZones} mainLanguage={mainLanguage} />
        </>
      ) : settingKey === 'locale' ? (
        <LocaleSelect id={id} value={value} disabled={disabled} onChange={onChange} />
      ) : (
        <Input
          id={id}
          type={settingKey === 'support_email' ? 'email' : 'text'}
          value={value}
          disabled={disabled}
          onChange={(e) => onChange(e.target.value)}
        />
      )}
    </div>
  );
}

interface RegistrySettingControlProps {
  entry: RegistryEntry;
  idPrefix: string;
  value: string;
  disabled?: boolean;
  /** A per-field validation message (e.g. from a 422), shown under the control. */
  error?: string;
  status?: 'overridden' | 'inherited';
  /** How an enum option reads, for a screen that translates its own choices. */
  optionLabel?: (option: string) => string;
  /** The main language showing on the same form, for the line under the time zone. */
  mainLanguage?: string;
  onChange: (value: string) => void;
}

/**
 * Registry-driven control: chooses its input from the descriptor's `type`
 * (`bool` → toggle, `string`/unknown → text input) and its `key` (timezone /
 * locale render dedicated selects). Renders friendly label + help text and, when
 * present, an inline validation error. Unknown keys degrade gracefully to a text
 * input labelled from the key.
 */
export function RegistrySettingControl({
  entry,
  idPrefix,
  value,
  disabled = false,
  error,
  status,
  optionLabel = enumOptionLabel,
  mainLanguage,
  onChange,
}: RegistrySettingControlProps) {
  const t = useTranslation('admin');
  const { key, type } = entry;
  const meta = entryMetaFor(entry, t);
  const id = `${idPrefix}-${key.replace(/[.:]/g, '-')}`;
  const helpId = meta.help ? `${id}-help` : undefined;
  const errorId = error ? `${id}-error` : undefined;
  const describedBy = [helpId, errorId].filter(Boolean).join(' ') || undefined;

  const helpNode = meta.help ? (
    <p id={helpId} className="text-xs text-muted-foreground">
      {meta.help}
    </p>
  ) : null;

  const errorNode = error ? (
    <p id={errorId} role="alert" className="text-xs font-medium text-destructive">
      {error}
    </p>
  ) : null;

  // Attribution for a plugin-declared key (#713 item 1). Not decoration: these
  // controls sit on the same screen as core's own, and an operator about to
  // change one needs to know it belongs to a plugin — that its meaning is the
  // plugin's, and that removing the plugin removes the setting.
  const sourceNode = entry.source ? (
    <Badge
      data-testid={`setting-source-${key}`}
      variant="outline"
      className="text-xs font-medium"
    >
      {entry.source}
    </Badge>
  ) : null;

  // Boolean flags: label + help on the left, a toggle on the right.
  if (type === 'bool') {
    return (
      <div
        data-testid={`setting-row-${key}`}
        className="flex items-start justify-between gap-4 rounded-lg border border-border bg-muted/20 p-4"
      >
        <div className="space-y-0.5">
          <div className="flex items-center gap-2">
            <label htmlFor={id} className="text-sm font-medium text-foreground">
              {meta.label}
            </label>
            {sourceNode}
            {/* #1068: a bool control could not report inherited/overridden, and
                every other control on the tenant card can. On a card whose whole
                subject is per-tenant OVERRIDES, a row that cannot say whether it
                is one is the row an operator misreads. Only rendered when a
                caller passes `status`, so the global-only surfaces that have no
                such distinction are unchanged. */}
            {status && (
              <Badge
                data-testid={`status-${key}`}
                variant={status === 'overridden' ? 'default' : 'secondary'}
                className="text-xs font-medium capitalize"
              >
                {statusLabel(status, t)}
              </Badge>
            )}
          </div>
          {helpNode}
          {errorNode}
        </div>
        <Switch
          id={id}
          data-testid={`setting-switch-${key}`}
          checked={isTruthyFlag(value)}
          disabled={disabled}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy}
          onCheckedChange={(next) => onChange(next ? 'true' : 'false')}
        />
      </div>
    );
  }

  return (
    <div data-testid={`setting-row-${key}`} className="space-y-1.5">
      <div className="flex items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          <label htmlFor={id} className="text-sm font-medium text-foreground">
            {meta.label}
          </label>
          {sourceNode}
        </div>
        {status && (
          <Badge
            data-testid={`status-${key}`}
            variant={status === 'overridden' ? 'default' : 'secondary'}
            className="text-xs font-medium capitalize"
          >
            {statusLabel(status, t)}
          </Badge>
        )}
      </div>
      {helpNode}
      {key === 'timezone' ? (
        <>
          <TimezoneSelect
            id={id}
            value={value}
            disabled={disabled}
            invalid={Boolean(error)}
            describedBy={[describedBy, entry.levantMonthZones && `${id}-months`].filter(Boolean).join(' ') || undefined}
            onChange={onChange}
          />
          <ArabicMonthsNote id={`${id}-months`} zone={value} levantZones={entry.levantMonthZones} mainLanguage={mainLanguage} />
        </>
      ) : key === 'locale' ? (
        <LocaleSelect
          id={id}
          value={value}
          disabled={disabled}
          invalid={Boolean(error)}
          describedBy={describedBy}
          onChange={onChange}
        />
      ) : key === 'easy_mode.start' ? (
        // Roles belong to a workspace, so the platform's own default offers none.
        <EasyModeStartControl
          id={id}
          value={value}
          disabled={disabled}
          invalid={Boolean(error)}
          describedBy={describedBy}
          someRoles={idPrefix === 'tenant'}
          onChange={onChange}
        />
      ) : type === 'enum' && entry.options && entry.options.length > 0 ? (
        <FieldSelect
          id={id}
          value={value}
          disabled={disabled}
          invalid={Boolean(error)}
          describedBy={describedBy}
          onChange={onChange}
          options={entry.options.map((option) => ({ value: option, label: optionLabel(option) }))}
        />
      ) : (
        <Input
          id={id}
          type={key === 'support_email' || key === 'company.email' ? 'email' : 'text'}
          dir={COMPANY_INPUT_DIR[key]}
          value={value}
          disabled={disabled}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy}
          onChange={(e) => onChange(e.target.value)}
        />
      )}
      {errorNode}
    </div>
  );
}
