<?php

declare(strict_types=1);

namespace Whity\Core\RBAC;

/**
 * What each core permission actually does, in one place.
 *
 * WHY THIS EXISTS. `permissions.description` is rendered and searched in the
 * role editor, so it is what an administrator reads when deciding whether to
 * grant something. On a fresh database 43 of 63 rows said `Core permission
 * (groups:read)` — generated filler standing in for the one piece of text whose
 * whole job is to explain the grant.
 *
 * The cause was ordering, and the consequence was backwards. Migration 013 seeds
 * the WHOLE of {@see CorePermissions::all()} — read from today's class, not from
 * the catalogue as it stood when 013 was written — with placeholder text. Every
 * later migration carrying the real description then inserts `ON CONFLICT (name)
 * DO NOTHING`, finds the row already there, and discards it. So an old
 * installation kept the good text it was given, and a NEW one got filler for
 * everything: the fresh install was the degraded case.
 *
 * WHY A PLAIN MAP AND NOT ROW PROVENANCE. #1057 solved the same shape for
 * translations with a `source_managed` column, because a human can edit a
 * translation and that edit must survive a re-sync. Nothing edits a permission
 * description: there is no write path to that column anywhere outside
 * migrations, and no API that changes one. So the database has no opinion worth
 * protecting here, and the code can simply be authoritative.
 *
 * KEEPING IT HONEST. {@see CorePermissionDescriptionsTest} asserts that every
 * slug in {@see CorePermissions::all()} appears below and that none of the text
 * is filler, so adding a permission without describing it fails the build rather
 * than shipping another `Core permission (x)`.
 */
final class CorePermissionDescriptions
{
    /**
     * Slug => human description. Authoritative: the migration syncs the database
     * to this, it never reads back.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        // Not SQL. This file contains no database access of any kind — it is a
        // map of English sentences.
        //
        // The scanner stitches every string literal in a statement together and
        // looks for a DML verb beside a known table name, which is the right
        // design for `'DELETE FROM ' . $table`. Here it concatenates 68
        // descriptions into one line containing "Delete roles", "Create and
        // update roles" and "View roles and their assignments", and reasonably
        // concludes it has found an unscoped DELETE on `roles`.
        //
        // Annotated rather than reworded: writing around the scanner would mean
        // choosing worse descriptions to avoid saying "delete roles" on the page
        // whose entire job is to say what `roles:delete` does.
        //
        // The tag is last because only its own line counts, and the scanner
        // looks at most three lines above the statement.
        // @tenant-guard-ignore: prose, not a query — reasoning directly above
        return [
        CorePermissions::USERS_READ                   => 'List and view users',
        CorePermissions::USERS_WRITE                  => 'Create and update users',
        CorePermissions::USERS_DELETE                 => 'Delete users',
        CorePermissions::ROLES_READ                   => 'View roles and their assignments',
        CorePermissions::ROLES_WRITE                  => 'Create and update roles',
        CorePermissions::ROLES_DELETE                 => 'Delete roles',
        CorePermissions::ROLES_MANAGE                 => 'Grant and revoke a role\'s permissions, and assign roles on individual records',
        CorePermissions::TENANTS_READ                 => 'Read tenants',
        CorePermissions::TENANTS_WRITE                => 'Create and update tenants',
        CorePermissions::TENANTS_DELETE               => 'Delete tenants',
        CorePermissions::OUS_READ                     => 'View the organisational-unit tree, and the roles and members attached to each unit',
        CorePermissions::OUS_WRITE                    => 'Create and update organisational units',
        CorePermissions::OUS_DELETE                   => 'Delete an organisational unit',
        CorePermissions::OUS_ASSIGN                   => 'Attach roles to an organisational unit, and detach them again',
        CorePermissions::PERMISSIONS_READ             => 'See the permission catalogue and which permissions a role holds',
        CorePermissions::AUDIT_READ                   => 'Read the audit log — who did what, to what, and when',
        CorePermissions::PLUGINS_READ                 => 'List installed plugins and their lifecycle state',
        CorePermissions::PLUGINS_ENABLE               => 'Enable or re-enable a plugin',
        CorePermissions::PLUGINS_DISABLE              => 'Disable an active plugin',
        CorePermissions::PLUGINS_UPLOAD               => 'Upload a plugin package of unreviewed code',
        CorePermissions::PLUGINS_INSTALL              => 'Install and update plugins from a trusted store',
        CorePermissions::PLUGINS_UNINSTALL            => 'Uninstall a plugin (disable, roll back migrations, remove files)',
        CorePermissions::PLUGINS_RELOAD               => 'Reload the plugin registry',
        CorePermissions::PLUGINS_BUILD                => 'Draft workspace plugins: validate a manifest and see what publishing it would change',
        CorePermissions::PLUGINS_PUBLISH              => 'Put a version of a workspace plugin live, or roll back to an earlier one',
        CorePermissions::DESKTOP_PLUGINS_READ         => 'Let an enrolled desktop device list and download desktop-plugin release packages',
        CorePermissions::DESKTOP_APP_UPDATES_READ     => 'Let an enrolled desktop device check whether a newer application build exists',
        CorePermissions::DELEGATION_MANAGE            => 'Create and revoke delegations: letting one person act with another\'s authority, for a time',
        CorePermissions::RELATIONS_READ               => 'Read family relations and persons',
        CorePermissions::RELATIONS_MANAGE             => 'Create, edit and delete family relations and persons',
        CorePermissions::SETTINGS_READ                => 'View website settings (effective and editable set)',
        CorePermissions::SETTINGS_WRITE               => 'Edit the current tenant\'s website-settings overrides',
        CorePermissions::SETTINGS_MANAGE              => 'Edit the global website-settings defaults',
        CorePermissions::MCP_TOKENS_MANAGE            => "See and revoke everyone's AI connections in this workspace",
        CorePermissions::AGENTS_MANAGE                => "Create, edit and archive the workspace's agents: their persona, tools and starting grant",
        CorePermissions::REGISTRATIONS_APPROVE        => 'Review and approve/reject pending self-service registrations (system tenant)',
        CorePermissions::AUTH_PROVIDERS_MANAGE        => 'Manage this tenant\'s identity-provider (SSO/OIDC) configurations',
        CorePermissions::EMAIL_DOMAINS_MANAGE         => 'Manage this tenant\'s verified email domains — which addresses may be trusted for sign-in',
        CorePermissions::STATS_READ                   => 'Read the server statistics. Only takes effect in the system tenant',
        CorePermissions::MIGRATIONS_READ              => 'See which database migrations have run',
        CorePermissions::MIGRATIONS_MANAGE            => 'Run and roll back database migrations from the command line',
        CorePermissions::ENTITLEMENTS_MANAGE          => 'Manage a target tenant\'s entitlements (operator, per subscription tier)',
        CorePermissions::STORAGE_MANAGE               => 'Manage this tenant\'s storage backend configuration',
        CorePermissions::PLANS_MANAGE                 => 'Manage subscription plans and apply them to tenants (operator)',
        CorePermissions::SUBSCRIPTIONS_MANAGE         => 'Manage a tenant\'s subscription / billing state (operator)',
        CorePermissions::BILLING_VIEW                 => 'View this tenant\'s own invoices and payment history',
        CorePermissions::BILLING_PAY                  => 'Start a payment for this tenant\'s own invoices',
        CorePermissions::LICENSING_VIEW               => "View this tenant's licensed devices and their activation state",
        CorePermissions::LICENSING_ISSUE              => 'Issue activation codes — the commercial act of selling a licence',
        CorePermissions::LICENSING_MANAGE             => "Provision serials, revoke codes and retire this tenant's devices",
        CorePermissions::DOCUMENTS_READ               => 'View and list document/label templates and blocks',
        CorePermissions::DOCUMENTS_WRITE              => 'Create, update and delete document/label templates and blocks',
        CorePermissions::DOCUMENTS_PUBLISH            => 'Publish a template/block tenant-wide or global, or set its required-permission tag',
        CorePermissions::DOCUMENTS_RENDER             => 'Preview a template as a PDF through Whity Render, and print label sheets; nothing is stored',
        CorePermissions::DOCUMENTS_ISSUE              => 'Issue a document from a template: the record, its QR code and its PDF, and correct it',
        CorePermissions::DOCUMENTS_WITHDRAW           => 'Withdraw an issued document: its codes stop being honoured and open items on it close. The record is kept.',
        CorePermissions::DOCUMENTS_THEMES             => "Create, edit and archive the workspace's document themes, and choose its default theme",
        CorePermissions::DOCUMENTS_STAMPS             => "Create, change and archive the workspace's company stamps and choose who holds them",
        CorePermissions::DOCUMENTS_SUGGEST            => 'Suggest changes to a document, which someone who can edit it accepts or rejects',
        CorePermissions::DOCUMENTS_COMMENT            => 'Comment on a document: start threads, reply, resolve and reopen them',
        CorePermissions::DOCUMENTS_READ_ALL           => 'See every issued document in the tenant, not only the ones you raised',
        CorePermissions::DOCUMENTS_ROUTE              => 'Put an issued document into circulation and choose the steps it follows',
        CorePermissions::SECURITY_MANAGE              => 'Set the tenant two-factor policy — who must enrol, and by when',
        CorePermissions::TAGS_READ                    => 'View tag groups, tags, an entity\'s tags, and filter entities by tag',
        CorePermissions::TAGS_MANAGE                  => 'Create/update/delete tag groups & tags and attach/detach tags to entities',
        CorePermissions::GROUPS_READ                  => 'See the tenant\'s user groups and how many people each one currently resolves to',
        CorePermissions::GROUPS_WRITE                 => 'Define, rename and delete user groups — the named rules that say which people a set contains',
        CorePermissions::ROUTE_TEMPLATES_READ         => 'See the tenant\'s document route templates and how many people each stage currently reaches',
        CorePermissions::ROUTE_TEMPLATES_WRITE        => 'Design, rename and delete document route templates — the reusable flows a document travels',
        CorePermissions::JOBS_SUBMIT                  => 'Submit async jobs via the API and read their status/result',
        CorePermissions::JOBS_READ                    => 'Read async job status, progress and result',
        CorePermissions::NOTIFICATIONS_MANAGE         => 'Administer notifications (templates, broadcasts) for the tenant',
        CorePermissions::NOTIFICATION_SETTINGS_MANAGE => 'Manage the tenant\'s notification sender configuration (from/reply-to, transport, credentials)',
        CorePermissions::PASSWORD_RESETS_APPROVE      => 'Review and approve/reject pending self-service password-reset requests (own tenant)',
        CorePermissions::TWO_FACTOR_RECOVERY_APPROVE  => 'Review and approve/reject "lost my 2FA device" recovery requests; clears the target profile\'s 2FA on approval (own tenant)',
        CorePermissions::LANGUAGES_MANAGE             => 'Create/update languages and toggle enabled/disabled (system tenant only)',
        CorePermissions::TRANSLATIONS_MANAGE          => 'Create/update/delete translation strings (system defaults or tenant overrides)',
        CorePermissions::TIME_WINDOWS_READ            => 'See the tenant\'s named periods, their boundaries, and whether each is open or closed',
        CorePermissions::TIME_WINDOWS_WRITE           => 'Define the tenant\'s period vocabulary, and create and adjust the periods themselves',
        CorePermissions::TIME_WINDOWS_CLOSE           => 'Close a period — seal it, after being told what it still holds unfinished',
        CorePermissions::TIME_WINDOWS_REOPEN          => 'Reopen a closed period, on the record, with a stated reason',
        CorePermissions::FORMS_READ                   => 'See the tenant\'s forms and the submissions made against them',
        CorePermissions::FORMS_MANAGE                 => 'Author forms — add and order fields, decide what is required, and set where submissions go',
        CorePermissions::FORMS_SUBMIT                 => 'Fill in and submit a published form, and read back one\'s own submissions',
        CorePermissions::FORMS_REVIEW                 => 'Record the office\'s decision and notes on a submitted form',
        CorePermissions::SIGNUP_MANAGE                => 'Turn customer sign-up on or off for this workspace, choose the starting role, and approve or reject people waiting to join',
        CorePermissions::MESSAGES_READ                => 'See the workspace\'s conversations with customers',
        CorePermissions::MESSAGES_REPLY               => 'Reply to customers and write internal notes in conversations',
        CorePermissions::MESSAGES_MANAGE              => 'Assign conversations, change their status and set up message channels',
        CorePermissions::CHAT_MODERATE                => 'Handle reported messages of private people: see the message and the few before it, and nothing else of the chat',
        CorePermissions::CHAT_INVITE_LIST             => 'Invite the people on a list you manage who have no account yet, where the workspace allows it',
        CorePermissions::PUBLIC_FORM_KEYS_MANAGE      =>'Issue and revoke the keys that open a plugin\'s public form for this workspace',
        CorePermissions::CONVENING_READ               => 'See the tenant\'s convening bodies, their meetings, agendas and recorded decisions',
        CorePermissions::CONVENING_MANAGE             => 'Create and change convening bodies and their membership, build agendas, schedule ',
        CorePermissions::LEARN_COURSES_READ           => 'See the workspace\'s courses, their topics and skills',
        CorePermissions::LEARN_COURSES_MANAGE         => 'Make and change courses, their topics and skills',
        CorePermissions::LEARN_ITEMS_READ             => 'Read a course\'s questions, drafts included',
        CorePermissions::LEARN_ITEMS_WRITE            => 'Write and import questions and send them for review',
        CorePermissions::LEARN_ITEMS_APPROVE          => 'Approve, publish, return and retire questions written by others',
        CorePermissions::LEARN_ENROLMENTS_MANAGE      => 'Enrol customers in courses and say who teaches them',
        CorePermissions::LEARN_RESULTS_READ           => 'See the practice results of the learners in the courses you teach',
        CorePermissions::LEARN_RESULTS_READ_ALL       => 'See the practice results of every course\'s learners',
        CorePermissions::LEARN_LEARNERS_FORGET        => 'Delete one learner\'s tests, answers and notes for good',
        CorePermissions::CALENDAR_READ                => 'See the team\'s calendars, bookings and services',
        CorePermissions::CALENDAR_WRITE               => 'Keep your own calendar events, and book, move and cancel customer bookings',
        CorePermissions::CALENDAR_MANAGE              => 'Set up services, everyone\'s working hours and time off, and the public booking page',
        CorePermissions::CALENDAR_FRONT_DESK          => 'Add walk-ins to the queue at the front desk and hand them to staff',
        CorePermissions::CALENDAR_COMMISSION          => 'Set staff commission rates and see what each earned',
        CorePermissions::CALENDAR_REPORTS             => 'See appointment reports: no-show and late-cancel rates',
        CorePermissions::CALENDAR_VISIT_NOTES         => 'See and write visit records: notes, forms and files for a booking',
        CorePermissions::CALENDAR_SHARED_MANAGE       => 'Post to the workspace calendar and every unit calendar, and change their categories',
        CorePermissions::CALENDAR_UNIT_POST           => 'Post to the calendars of your own units and the units below them',
        CorePermissions::SPLASH_MANAGE                => 'Make the splash screens people see after signing in',
        CorePermissions::CONTACTS_READ                => 'See customers and suppliers, their tags and details',
        CorePermissions::CONTACTS_WRITE               => 'Add and change customers and suppliers, and their tags',
        CorePermissions::CONTACTS_IMPORT              => 'Import customers and suppliers from a spreadsheet, and undo an import',
        CorePermissions::INVENTORY_READ               => 'See items, places, stock and its history',
        CorePermissions::INVENTORY_WRITE              => 'Add and change items, units, barcodes and places',
        CorePermissions::STOCK_ADJUST                 => 'Set opening stock and adjust stock, waste included',
        CorePermissions::INVENTORY_SETTINGS           => 'Change the inventory settings',
        CorePermissions::STOCK_COUNT                  => 'Count stock and finish counts',
        CorePermissions::STOCK_TRANSFER               => 'Send and receive stock between places',
        CorePermissions::PURCHASES_READ               => 'See purchase orders and what suppliers sell',
        CorePermissions::PURCHASES_WRITE              => 'Draft, send and receive purchase orders',
        CorePermissions::QUOTES_READ                  => 'See quotes to customers',
        CorePermissions::QUOTES_WRITE                 => 'Draft, send and turn quotes into orders or invoices',
        CorePermissions::SALES_ORDERS_READ            => 'See sales orders and their deliveries',
        CorePermissions::SALES_ORDERS_WRITE           => 'Take sales orders, deliver them and invoice them',
        CorePermissions::DEALS_READ                   => 'See deals, the pipeline board and their history',
        CorePermissions::DEALS_WRITE                  => 'Add and change deals, move them through stages, and mark them won or lost',
        CorePermissions::DEALS_MANAGE                 => 'Set up pipelines, stages and lost reasons, and hand any deal to someone else',
        CorePermissions::DEALS_REPORTS                => 'See pipeline reports for everyone, not only your own deals',
        CorePermissions::LEADS_READ                   => 'See leads: people who showed interest and are not customers yet',
        CorePermissions::LEADS_WRITE                  => 'Add, work and convert leads',
        CorePermissions::CATALOGUE_READ               => 'See the menu, its add-ons and opening hours',
        CorePermissions::CATALOGUE_WRITE              => 'Change the menu, its add-ons and opening hours',
        CorePermissions::PROMOTIONS_READ              => 'See the coupons and offers on what you sell, and how much they were used',
        CorePermissions::PROMOTIONS_WRITE             => 'Make and change coupons and offers on what you sell',
        CorePermissions::PROMOTIONS_ISSUED_READ       => 'See the coupons given to customers, who has which and whether it was used',
        CorePermissions::LOYALTY_READ                 => 'See loyalty programmes, who collects and what they have',
        CorePermissions::LOYALTY_WRITE                => 'Add stamps and points, hand over rewards, and undo your own',
        CorePermissions::LOYALTY_MANAGE               => "Set up loyalty programmes and rewards, correct a balance, and undo anyone's entry",
        CorePermissions::LOYALTY_REFERRALS_VIEW       => 'See who invited whom, the perks they earned and the referral report',
        CorePermissions::LOYALTY_REFERRALS_MANAGE     => 'Set up referrals, and give or refuse a perk that waits for you',
        CorePermissions::TIME_LOG                     => 'Log your own working time and run a timer',
        CorePermissions::TIME_READ_ALL                => "See everyone's logged time, not only your own",
        CorePermissions::GOALS_READ                   => "See the company's goals and KPIs, and whether they are on track",
        CorePermissions::GOALS_WRITE                  => 'Make and change the goals of your own branch or team, and personal goals',
        CorePermissions::GOALS_MANAGE                 => "Make and change the whole company's goals, and KPIs and their targets",
        CorePermissions::KPIS_ENTER                   => 'Type or send values for the KPIs you own',
        CorePermissions::PROPOSALS_READ               => 'See proposals, the option catalog and the price book',
        CorePermissions::PROPOSALS_WRITE              => 'Draft, change and send proposals',
        CorePermissions::PROPOSALS_CATALOG            => 'Change the option catalog, the templates and the price book',
        CorePermissions::PROPOSALS_RATES              => 'See how the hourly rate is worked out, and approve rates and default hours',
        CorePermissions::ACCOUNTING_READ              => 'See accounts, entries and reports',
        CorePermissions::ACCOUNTING_POST              => 'Post and reverse journal entries',
        CorePermissions::ACCOUNTING_CLOSE             => 'Close and reopen accounting periods',
        CorePermissions::ACCOUNTING_SETTINGS          => 'Change the chart of accounts and the accounting settings',
        CorePermissions::INVOICES_READ                => 'See invoices and credit notes',
        CorePermissions::INVOICES_WRITE               => 'Draft, issue and credit invoices',
        CorePermissions::PAYMENTS_READ                => 'See payments and what they settle',
        CorePermissions::PAYMENTS_WRITE               => 'Take and record payments, allocate them and handle cheques',
        CorePermissions::PAYMENTS_REFUND              => 'Give customers their money back',
        CorePermissions::PAYMENTS_SETTINGS            => 'Choose how the workspace takes payments',
        CorePermissions::BILLS_READ                   => 'See supplier bills and supplier credits',
        CorePermissions::BILLS_WRITE                  => 'Enter, post and credit supplier bills',
        CorePermissions::FEED_USE                     => 'Connect reporting tools such as Power BI or Excel',
        CorePermissions::API_KEYS_USE                 => 'Make API keys that act as yourself',
        CorePermissions::API_KEYS_MANAGE              => 'Make keys for service accounts, and see and revoke every key',
        CorePermissions::WEBHOOKS_MANAGE              => 'Choose which other programs Whity tells when something happens',
        CorePermissions::CONNECTIONS_MANAGE           => 'Connect the workspace to other products, such as a CRM or accounting package',
        CorePermissions::PLATFORM_READ                => 'See the platform: its vendors, plans, categories, rules and reports',
        CorePermissions::PLATFORM_VENDORS             => 'Invite, approve, refuse, suspend and remove vendors, and set their plan and categories',
        CorePermissions::PLATFORM_RULES               => 'Open the platform and set its rules, plans, categories and commission',
        CorePermissions::PLATFORM_MONEY               => 'See what vendors owe and are owed, and pay them',
        CorePermissions::PLATFORM_MEMBERSHIP          => 'Apply to a platform, accept its terms, pay its plan and leave it',
        CorePermissions::EXPENSES_SUBMIT              => 'Claim back money spent for the workspace',
        CorePermissions::FIELDS_MANAGE                => 'Add, change and archive the workspace\'s own fields on its records',
        CorePermissions::TASKS_READ                   => 'See tasks and boards in the workspace\'s Taskaat',
        CorePermissions::TASKS_WRITE                  => 'Create and change tasks in the workspace\'s Taskaat: checks, evidence and reviews',
        CorePermissions::TASKS_MANAGE                 => 'Connect the workspace to Taskaat, or disconnect it',
        CorePermissions::CONVENING_DECIDE             => 'Record a body\'s decision on an agenda item — the act that can approve or reject a ',
        ];
    }

    /**
     * The description for one slug, or null when it is not a core permission —
     * a plugin's own permissions are described by the plugin.
     */
    public static function for(string $slug): ?string
    {
        return self::all()[$slug] ?? null;
    }

    /** Static catalogue only — never instantiated. */
    private function __construct()
    {
    }
}
