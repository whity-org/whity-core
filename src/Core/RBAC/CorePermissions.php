<?php

declare(strict_types=1);

namespace Whity\Core\RBAC;

/**
 * CorePermissions defines the canonical set of permissions enforced by the core
 * system, expressed using the `resource:action` naming pattern.
 *
 * These constants are the single source of truth for built-in permissions and
 * are registered into the {@see PermissionRegistry} under the `core` source so
 * that the RBAC layer can validate them (see issue #55, where core permissions
 * were previously never registered and therefore always failed validation).
 *
 * NOTE: historical database seeds (migrations 002 and 007) use a dot-notation
 * variant (e.g. `users.read`). The `resource:action` pattern defined here is the
 * pattern mandated by the RBAC permission model going forward. Aligning the
 * seeds is tracked separately and is intentionally out of scope for this class.
 */
final class CorePermissions
{
    /**
     * Source tag applied to all core permissions in the registry.
     */
    public const SOURCE = 'core';

    /**
     * Read the server statistics (#990, WHIT-872).
     *
     * Holding it isn't enough: `GET /api/admin/stats` and the System nav item
     * answer only in the system tenant (H.3), because the seeded `admin` is one
     * global role held in every workspace. Migration 157 granted it to whoever
     * held `users:read`; it no longer follows that permission, and migration 199
     * took it off the roles workspaces own.
     */
    public const STATS_READ = 'stats:read';

    /**
     * Database migrations (#990, migration 220). `migrations:read` lists core
     * migrations and whether each has run (`GET /api/migrations`);
     * `migrations:manage` runs and rolls them back, which only the CLI exposes.
     * Two slugs because seeing the schema's state is not the authority to change it.
     */
    public const MIGRATIONS_READ = 'migrations:read';
    public const MIGRATIONS_MANAGE = 'migrations:manage';

    // User management
    public const USERS_READ = 'users:read';
    public const USERS_WRITE = 'users:write';
    public const USERS_DELETE = 'users:delete';

    // Role management
    public const ROLES_READ = 'roles:read';
    public const ROLES_WRITE = 'roles:write';
    public const ROLES_DELETE = 'roles:delete';
    public const ROLES_MANAGE = 'roles:manage';

    // Tenant management
    public const TENANTS_READ = 'tenants:read';
    public const TENANTS_WRITE = 'tenants:write';
    public const TENANTS_DELETE = 'tenants:delete';

    // Organizational unit management
    public const OUS_READ = 'ous:read';
    public const OUS_WRITE = 'ous:write';
    public const OUS_DELETE = 'ous:delete';
    public const OUS_ASSIGN = 'ous:assign';

    // Permission catalogue
    public const PERMISSIONS_READ = 'permissions:read';

    // Audit trail (WC-34): read-only access to the security audit log.
    public const AUDIT_READ = 'audit:read';

    // Plugin lifecycle management (WC-218). The single coarse `plugins:manage`
    // permission was replaced by six per-action permissions so each plugin
    // operation can be delegated independently. Each constant maps to exactly
    // one lifecycle route (see public/index.php), except PLUGINS_ENABLE which
    // gates both enable-by-name and re-enable-by-id, and PLUGINS_UPLOAD whose
    // route is introduced in a later slice but whose permission is defined and
    // seeded now so it can be granted ahead of the feature landing.
    public const PLUGINS_READ = 'plugins:read';
    public const PLUGINS_ENABLE = 'plugins:enable';
    public const PLUGINS_DISABLE = 'plugins:disable';
    public const PLUGINS_UPLOAD = 'plugins:upload';
    // S.9: installing from a trusted store, apart from uploading unreviewed code.
    public const PLUGINS_INSTALL = 'plugins:install';
    public const PLUGINS_UNINSTALL = 'plugins:uninstall';
    public const PLUGINS_RELOAD = 'plugins:reload';

    // Whity Builder (WHIT-764): a workspace's own plugins. BUILD is drafting
    // (validate a manifest, see what publishing it would change); PUBLISH makes
    // a version live, including rolling back to an older one. Split so a
    // builder can prepare a change someone else puts live.
    public const PLUGINS_BUILD = 'plugins:build';
    public const PLUGINS_PUBLISH = 'plugins:publish';

    // Desktop plugin release catalog/download. Distinct from PLUGINS_READ: this
    // gates an enrolled desktop device's access to proprietary obfuscated
    // desktop-plugin builds (list + zip download), a different trust boundary
    // than viewing the server's own installed-plugin list. Global catalog (no
    // tenant scoping) in v1 — every authenticated device on this instance sees
    // every release; per-tenant entitlement is a deferred follow-up.
    public const DESKTOP_PLUGINS_READ = 'desktop-plugins:read';

    // Desktop app self-update manifest (WC-app-self-update). Gates an enrolled
    // desktop device's read access to its own update-check endpoint — kept
    // distinct from DESKTOP_PLUGINS_READ since "may this device learn about a
    // newer app build" is a separate grant from "may this device download
    // plugin packages," even though both are consumed by the same client via
    // the same bearer token.
    public const DESKTOP_APP_UPDATES_READ = 'desktop-app-updates:read';

    // Permission delegation management (WC-34). Gates the delegation API; the
    // runtime subset-of-own-permissions invariant is enforced independently in
    // the delegation service so holding this permission never lets a grantor
    // delegate beyond what they themselves hold.
    public const DELEGATION_MANAGE = 'delegation:manage';

    // Family relations management (WC-65). RELATIONS_READ gates the read surface
    // (relationship-type vocabulary, persons, and a node's relations); the broader
    // RELATIONS_MANAGE gates every write (create/edit/delete a person, add/remove a
    // relation edge). Both are seeded and granted to the admin role by migration
    // 020_create_relations.
    public const RELATIONS_READ = 'relations:read';
    public const RELATIONS_MANAGE = 'relations:manage';

    // Website settings (Website Settings feature). SETTINGS_READ gates viewing
    // the effective/editable set; SETTINGS_WRITE gates editing the CURRENT
    // tenant's overrides; SETTINGS_MANAGE gates editing the GLOBAL platform
    // defaults. All three are seeded and granted to the admin role by the
    // settings-permissions seeding migration.
    public const SETTINGS_READ = 'settings:read';
    public const SETTINGS_WRITE = 'settings:write';
    public const SETTINGS_MANAGE = 'settings:manage';

    // MCP token administration (WC-149b2fc9): seeing and revoking everyone's AI
    // connections in the workspace. A person's own tokens need no permission (#1623).
    public const MCP_TOKENS_MANAGE = 'mcp:tokens:manage';

    // Workspace agents (WHIT-815). Creates, edits and archives the workspace's
    // agent definitions: persona, toolsets and grant template. Migration 180
    // grants it to every role holding mcp:tokens:manage.
    public const AGENTS_MANAGE = 'agents:manage';

    // Self-service registration approval (WC-235). Gates the system-tenant-only
    // review of pending registrations: list, approve (invited → active) and
    // reject (invited → suspended). Necessary but not sufficient — the handler
    // additionally requires the caller to be acting in the system tenant (id 0),
    // since a freshly-registered tenant's only member is the pending owner.
    public const REGISTRATIONS_APPROVE = 'registrations:approve';

    // Federated-auth provider management (WC-e6287d12). Gates the per-tenant CRUD
    // of identity-provider (SSO/OIDC) configurations — client id/secret, issuer,
    // scopes, domain binding. Tenant-scoped: an admin manages only their own
    // tenant's providers.
    public const AUTH_PROVIDERS_MANAGE = 'auth_providers:manage';

    /**
     * Manage this tenant's verified email domains (#990).
     *
     * Sits beside `auth_providers:manage` deliberately: a verified domain and
     * an identity provider answer one question between them — who may sign in
     * here, and how. Migration 156 grants it to whoever already holds that.
     */
    public const EMAIL_DOMAINS_MANAGE = 'email_domains:manage';

    // Operator per-tenant entitlement management (WC-ent). Gates the operator API
    // that grants/limits a TARGET tenant's capabilities per subscription tier.
    // Necessary but not sufficient — the handler additionally requires the caller
    // to be acting in the system tenant (id 0), so a regular tenant admin (who
    // also holds this on the global admin role) can never edit another tenant's
    // entitlements. Mirrors REGISTRATIONS_APPROVE.
    public const ENTITLEMENTS_MANAGE = 'entitlements:manage';

    // Per-tenant storage backend management (WC-storage). Gates a tenant's
    // self-service CRUD of its own object-storage backend config. Tenant-scoped
    // (a tenant manages only its own). Necessary but not sufficient — the handler
    // additionally requires the storage.custom_backend ENTITLEMENT, so a tenant
    // may only configure a custom backend when its plan includes it.
    public const STORAGE_MANAGE = 'storage:manage';

    // Operator subscription-plan management (WC-plans, ADR 0010). Gates the
    // catalog CRUD of plans + their entitlement bundles, and applying a plan to a
    // target tenant. A PLATFORM capability: necessary but not sufficient — the
    // handler additionally requires the caller to be acting in the system tenant
    // (id 0). Mirrors ENTITLEMENTS_MANAGE.
    public const PLANS_MANAGE = 'plans:manage';

    // Operator subscription (billing-state) management (WC-billing). Gates setting
    // a TARGET tenant's subscription status / plan / enforcement mode — the point
    // where an out-of-band payment is reflected in-app, and where the system admin
    // sets their own tenant's tier in a sovereign deployment. PLATFORM capability:
    // the handler additionally requires acting in the system tenant (id 0). A
    // tenant admin's read-only view of its OWN subscription is gated separately on
    // settings:read (and is exempt from the payment wall so it stays reachable).
    public const SUBSCRIPTIONS_MANAGE = 'subscriptions:manage';

    // A TENANT'S OWN BILLING (#billing). Distinct from the two operator
    // capabilities above, and the distinction is the point: those are
    // PLATFORM powers that additionally require acting in the system tenant,
    // because they set what somebody ELSE is charged. These are ordinary
    // tenant-scoped permissions for a customer looking at their own account.
    //
    //   billing:view — see this tenant's invoices, what is owed, and the
    //     payments made against them. Read-only, and separate from
    //     `billing:pay` because a finance viewer who may read the account is
    //     not necessarily someone who may spend from it.
    //   billing:pay  — start a payment for this tenant's invoice. It does not
    //     settle anything: only a verified provider callback does that, so
    //     this grants the ability to be ASKED for money, not to declare an
    //     invoice paid.
    public const BILLING_VIEW = 'billing:view';
    public const BILLING_PAY = 'billing:pay';

    // Per-device licensing. THREE SLUGS, because issuing is not the same job as
    // reading and neither is the same as provisioning stock.
    //
    //   licensing:view    — see this tenant's units and their state. A finance
    //     viewer auditing what is billable needs this and nothing else.
    //   licensing:issue   — mint an activation code. This is the COMMERCIAL
    //     act: a code is what a salesperson hands over when something is sold,
    //     and redeeming one starts a bill. Separated from `manage` so a
    //     salesperson can sell without also being able to retire a customer's
    //     hardware.
    //   licensing:manage  — provision serials, revoke codes, retire units.
    //     Destructive and inventory-shaped rather than commercial.
    //
    // Redemption is deliberately absent. It is authorised by POSSESSION of the
    // code, by someone who may have no account at all, so there is no
    // capability to hold — see the public redemption route.
    public const LICENSING_VIEW = 'licensing:view';
    public const LICENSING_ISSUE = 'licensing:issue';
    public const LICENSING_MANAGE = 'licensing:manage';

    // Document/label designer (WC-docdesigner). Tenant-scoped. read = view/list
    // templates & blocks (list/get are ADDITIONALLY row-filtered server-side by
    // scope + a row's required_permission, so a technician never receives a gated
    // contracts template); write = create/update/delete own; publish = set a
    // template/block tenant-wide/global or attach a required_permission tag;
    // render = produce server-side PDF/PNG (Track 2).
    public const DOCUMENTS_READ = 'documents:read';
    public const DOCUMENTS_WRITE = 'documents:write';
    public const DOCUMENTS_PUBLISH = 'documents:publish';
    public const DOCUMENTS_RENDER = 'documents:render';
    // Issuing a document (editor M4c, the owner's call on 31 Oct): raising the
    // record, its QR code and its stored PDF, and correcting it. Separate from
    // DOCUMENTS_RENDER, which now only previews a PDF and stores nothing.
    // Migration 166 grants it to every role that held render.
    public const DOCUMENTS_ISSUE = 'documents:issue';
    // Taking an issued document back (S5, migration 201). Its own permission
    // because issuing is an everyday act and withdrawing is not.
    public const DOCUMENTS_WITHDRAW = 'documents:withdraw';
    // Workspace document themes (editor M4d, E.44): create, edit and archive
    // them, and set the workspace's default theme. Two segments only
    // (PermissionRegistry). Migration 172 grants it to every role that held
    // DOCUMENTS_PUBLISH.
    public const DOCUMENTS_THEMES = 'documents:themes';
    // Company stamps (#1729, migration 336): create, change and archive the
    // workspace's stamps and choose who holds them. Applying a stamp needs no
    // permission: being a holder reached by a `stamp` step is the authority.
    public const DOCUMENTS_STAMPS = 'documents:stamps';
    // Comments and suggestions in the editor (editor M5; E.10, E.29). Suggest
    // is the permission of people who read but don't edit, and of agents,
    // whose every change is a suggestion (E.4); accepting and rejecting stays
    // with DOCUMENTS_WRITE. Comment starts threads, replies, resolves and
    // reopens. Two segments only (PermissionRegistry). Migration 186 grants
    // both to every role that held DOCUMENTS_READ.
    public const DOCUMENTS_SUGGEST = 'documents:suggest';
    public const DOCUMENTS_COMMENT = 'documents:comment';

    // Issued DOCUMENTS, as opposed to the templates above (#947 item 1,
    // migration 109). The four permissions above are the designer's; a document
    // that has been rendered and stored is an ordinary business record, and the
    // baseline rule for one is "you see what you raised". `documents:read:all`
    // is the tenant-wide override — the auditor/administrator grant — evaluated
    // by {@see \Whity\Core\Document\DocumentVisibilityPolicy}. Reusing
    // DOCUMENTS_READ for issued documents would have handed every template
    // author the tenant's whole output as a side effect of a capability they
    // already held.
    public const DOCUMENTS_READ_ALL = 'documents:read:all';

    // Putting an issued document into CIRCULATION (#947 item 3, migration 113).
    //
    // One permission, and only for the act that STARTS a routing: choosing the
    // steps a document follows and sending it. Acting on an item that reached
    // you is deliberately NOT gated by a permission — being a recipient is the
    // authorization, because the route named a rule, the rule resolved to you,
    // and the engine wrote the row. A second permission on top would let a route
    // resolve to somebody who then cannot answer it: the item sits open forever
    // and the person holding it has no way to discover why.
    //
    // Reading a document's routes and trail stays on DOCUMENTS_READ plus the
    // row filter. A separate `documents:trail:read` would be a second answer to
    // the question DOCUMENTS_READ_ALL already answers, with no case that
    // distinguishes them.
    public const DOCUMENTS_ROUTE = 'documents:route';

    // Admin-enforced 2FA policy (WC-525): tenant/OU/user-scoped rows an admin
    // sets to require 2FA enrollment. Tenant-scoped.
    public const SECURITY_MANAGE = 'security:manage';

    // Native taxonomy/tagging (WC-621). A domain-neutral tagging primitive:
    // tag groups + tags + polymorphic entity<->tag associations. Tenant-scoped.
    // read = list/read groups & tags, read an entity's tags, and filter entities
    // by tag; manage = create/update/delete groups & tags and attach/detach tags
    // to entities.
    public const TAGS_READ = 'tags:read';
    public const TAGS_MANAGE = 'tags:manage';

    // Named USER GROUPS (#999, migration 116). A group is a named, reusable RULE
    // over the tenant's people — "everyone holding the instructor role" stored
    // once and referenced from many places — not a membership table. Tenant-scoped.
    //
    // TWO SLUGS, AND EACH ONE PASSES #987's TEST. That test is: a permission
    // nobody would revoke separately is a second name for an existing one. Both
    // survive it in both directions.
    //
    //   read  = list the tenant's groups, read one, and PREVIEW what a group
    //           resolves to (a count plus a small sample, never the full list).
    //           Grantable WITHOUT write, because a person composing a route must
    //           be able to see the groups they may name without being able to
    //           invent one — and withholdable on its own, because the names
    //           themselves carry information ("Under investigation" is a
    //           sentence, not a label).
    //   write = create, rename, redefine and delete a group. Deliberately NOT
    //           folded into `roles:write`: defining a group is naming a query,
    //           not granting authority, so a coordinator who curates circulation
    //           audiences can hold this while being kept out of RBAC entirely,
    //           and a security administrator who edits RBAC need not hold it.
    //
    // There is no `groups:delete`. Unlike users/roles/tenants, deleting a group
    // destroys a DEFINITION and no person, no history and no document — the
    // routes it was named in keep running and report the missing group by name.
    // An operator who would revoke deletion while granting redefinition has not
    // narrowed anything: redefining a group to resolve to nobody is the same
    // outcome reached by a different verb.
    public const GROUPS_READ = 'groups:read';
    public const GROUPS_WRITE = 'groups:write';

    // Document ROUTE TEMPLATES (#1027, migration 118). A template is a reusable,
    // branching flow design — the record the node-based editor edits.
    //
    // Deliberately NOT folded into `documents:route`. Routing a document is an
    // everyday act many people perform; DESIGNING the flow that every document
    // of a kind will follow is an act of organisational policy. A clerk who may
    // send a form onward should not thereby be able to rewrite where every form
    // goes, and collapsing the two would make that impossible to express.
    //
    // The split mirrors `groups:read` / `groups:write` above and for the same
    // reason: reading a design is what a router needs to pick one, writing it is
    // what a designer needs, and the two audiences are not the same people.
    public const ROUTE_TEMPLATES_READ = 'route_templates:read';
    public const ROUTE_TEMPLATES_WRITE = 'route_templates:write';

    // Generic async-job API (WC-jobs-api). Tenant-scoped submission + status.
    // submit = POST /api/jobs (enqueue an allow-listed job name for this tenant)
    // and read its own jobs; read = GET /api/jobs/{id} status/progress/result.
    public const JOBS_SUBMIT = 'jobs:submit';
    public const JOBS_READ = 'jobs:read';

    // Notification administration (WC-notifications, #4b87abf0). The self-service
    // inbox + preferences are user-scoped and need NO permission; these gate the
    // ADMIN surfaces. notification_settings:manage governs a tenant's sender
    // configuration (from/reply-to, transport, encrypted creds — see
    // TenantNotificationSettingsApiHandler). notifications:manage governs
    // managing notifications themselves (e.g. templates administration / broadcast
    // surfaces as they land).
    public const NOTIFICATIONS_MANAGE = 'notifications:manage';
    public const NOTIFICATION_SETTINGS_MANAGE = 'notification_settings:manage';

    // Password-reset approval queue (WC-password-reset-2fa-recovery). Gates the
    // admin review of pending SELF-SERVICE password-reset requests staged for
    // approval (auth.password_reset_approval_required) — list/approve/reject.
    // Deliberately narrow and distinct from USERS_WRITE (too broad — grants
    // full user mutation, not just reviewing a staged credential change) and
    // from SECURITY_MANAGE (a different, unrelated policy surface). Unlike
    // REGISTRATIONS_APPROVE, this is NOT system-tenant-restricted: the
    // requesting user's account and its tenant already exist, so their OWN
    // tenant's admin (any tenant) reviews it — the handler scopes the queue to
    // tenants where the requester holds an active membership.
    public const PASSWORD_RESETS_APPROVE = 'password_resets:approve';

    // 2FA-recovery approval queue (WC-password-reset-2fa-recovery). Gates the
    // admin review of "I lost my 2FA device" recovery requests: list/approve/
    // reject, and the optional admin-direct-force fallback (no prior request).
    // Approving CLEARS the target profile's 2FA (mirrors TwoFactorHandler::
    // disable(), applied to the TARGET, not the caller) and issues a fresh
    // password-reset link — a genuinely account-takeover-adjacent capability,
    // so it is kept intentionally distinct and narrow rather than folded into
    // PASSWORD_RESETS_APPROVE or SECURITY_MANAGE. Tenant-scoped like
    // PASSWORD_RESETS_APPROVE above, not system-tenant-restricted.
    public const TWO_FACTOR_RECOVERY_APPROVE = 'two_factor_recovery:approve';

    // i18n admin management (WC-583): languages are a GLOBAL catalogue (no
    // tenant_id column at all), so create/update/enable/disable is a PLATFORM
    // capability — necessary but not sufficient, the handler additionally
    // requires the caller to be acting in the system tenant (id 0), mirroring
    // ENTITLEMENTS_MANAGE/PLANS_MANAGE (a regular tenant admin must never be
    // able to disable a language for the whole install). translations:manage
    // gates create/update/delete of a translation ROW; the row's scope
    // (system default, tenant_id NULL, vs a tenant override, tenant_id>0)
    // follows the caller — the system tenant writes/deletes only system
    // defaults, a regular tenant writes/deletes only its OWN override, the
    // same asymmetry as base roles (WC-110) and global settings (WC-224).
    public const LANGUAGES_MANAGE = 'languages:manage';
    public const TRANSLATIONS_MANAGE = 'translations:manage';

    // TIME WINDOWS (#1070, migration 126). A named, non-overlapping period a
    // tenant's records are scoped to and rolled up by, which can be CLOSED the
    // way a set of books is closed.
    //
    // FOUR slugs rather than the usual read/write pair, because sealing and
    // unsealing are not writes. Defining the vocabulary and adjusting a
    // period's dates is configuration; CLOSING is a control an operator
    // exercises routinely and which other people then rely on; REOPENING undoes
    // a seal they relied on. An institution will want the last of those held by
    // fewer people than the others, and folding it into `:close` would make
    // "may seal the books" and "may unseal them" one grant, which nothing means
    // to say. Each of the four is a permission somebody would revoke separately
    // — the #987 test for whether a slug is a real capability or a second name
    // for an existing one.
    public const TIME_WINDOWS_READ = 'time_windows:read';
    public const TIME_WINDOWS_WRITE = 'time_windows:write';
    public const TIME_WINDOWS_CLOSE = 'time_windows:close';
    public const TIME_WINDOWS_REOPEN = 'time_windows:reopen';

    // FORMS (migrations 127/128). Tenant-authored forms, their fields, and the
    // submissions people make against them.
    //
    // THREE slugs rather than the usual read/write pair, because there are three
    // audiences and two of them barely overlap. AUTHORING a form is
    // organisational policy — deciding what everyone must declare — while
    // FILLING ONE IN is the everyday act performed by the largest audience in the
    // tenant, and READING what came back is a third job done by approvers who
    // will never author anything.
    //
    // `forms:submit` is deliberately not folded into `forms:read`, which is the
    // tempting fold and the wrong one: it would mean that letting somebody file a
    // request also lets them read every request everybody else filed. Each of the
    // three is a permission somebody would revoke separately — the #987 test for
    // whether a slug is a real capability or a second name for an existing one.
    //
    // Reading back one's OWN submissions is gated on `forms:submit`, not
    // `forms:read`: the row already names exactly one person, so a tenant-wide
    // permission has nothing left to decide. Same argument migration 113 makes
    // about routing ("being a recipient IS the authorization").
    public const FORMS_READ = 'forms:read';
    public const FORMS_MANAGE = 'forms:manage';
    public const FORMS_SUBMIT = 'forms:submit';
    // Record the office's decision on a submission (migration 195). Separate from
    // `forms:read`, because reading a submission must not be enough to change its
    // outcome, and from `forms:manage`, because recording decisions is not authoring.
    public const FORMS_REVIEW = 'forms:review';
    // Issue and revoke the keys that open a plugin's public form (migration 217).
    public const PUBLIC_FORM_KEYS_MANAGE = 'public_form_keys:manage';
    // Workspace-controlled customer sign-up (WHIT-915, migration 222): the mode,
    // the starting role and the queue of people waiting to join.
    public const SIGNUP_MANAGE = 'signup:manage';
    // MESSAGES (ADR 0016, migration 244). Read the workspace's conversations with
    // customers; reply and write notes; assign, change status and set channels up.
    // Customers never use these: their side checks ownership of the conversation.
    public const MESSAGES_READ = 'messages:read';
    public const MESSAGES_REPLY = 'messages:reply';
    public const MESSAGES_MANAGE = 'messages:manage';
    // Reported messages of private people, and nothing else of their chats (WHIT-1744).
    public const CHAT_MODERATE = 'chat:moderate';
    // Invite the people on a plugin's list you manage; roles that change settings begin with it (WHIT-1749).
    public const CHAT_INVITE_LIST = 'chat:invite-list';
    // CONVENING (migrations 130/131). Deliberative BODIES that meet, minute a
    // numbered decision, and — where the agenda item carried a document — drive
    // that document's existing approval route with the decision.
    //
    // THREE slugs rather than a read/write pair, and the third is the reason.
    // Assembling an agenda, moving a date and sending invitations are
    // secretarial acts an organisation hands to whoever runs the calendar.
    // MINUTING WHAT THE BODY CONCLUDED is the act that reaches
    // {@see \Whity\Core\Document\Routing\DocumentRouter::act()} with a
    // verdict, so it can approve or reject somebody's document — the same
    // consequence a recipient's own approval has, from a different chair. An
    // institution will want that held by fewer people than the calendar, and one
    // grant covering both would make the separation inexpressible.
    //
    // Responding to an INVITATION is under none of them: being invited is the
    // authorization, exactly as being a recipient is (migration 113).
    public const CONVENING_READ = 'convening:read';
    public const CONVENING_MANAGE = 'convening:manage';
    public const CONVENING_DECIDE = 'convening:decide';

    // CALENDAR (migrations 247 to 249, ADR 0017). Staff calendars, services,
    // availability and bookings. Read and write go to every staff role (anchor
    // documents:read); manage to the roles that run the workspace.
    /** Learning (design 57, WHIT-1662). */
    public const LEARN_COURSES_READ = 'learn_courses:read';
    public const LEARN_COURSES_MANAGE = 'learn_courses:manage';
    public const LEARN_ITEMS_READ = 'learn_items:read';
    public const LEARN_ITEMS_WRITE = 'learn_items:write';
    public const LEARN_ITEMS_APPROVE = 'learn_items:approve';
    public const LEARN_ENROLMENTS_MANAGE = 'learn_enrolments:manage';
    public const LEARN_RESULTS_READ = 'learn_results:read';
    public const LEARN_RESULTS_READ_ALL = 'learn_results:read_all';
    public const LEARN_LEARNERS_FORGET = 'learn_learners:forget';

    public const CALENDAR_READ = 'calendar:read';
    public const CALENDAR_WRITE = 'calendar:write';
    public const CALENDAR_MANAGE = 'calendar:manage';
    // WHIT-1334 (design section 35, SL.4): the walk-in queue at the front
    // desk. Granted by capability to roles holding calendar:write and
    // contacts:write, since the booking and the contact are made as that person.
    public const CALENDAR_FRONT_DESK = 'calendar:front_desk';
    // WHIT-1334 (design section 35 §4, SL.7): set staff commission rates and
    // see what each earned. Granted by capability to roles holding
    // calendar:manage.
    public const CALENDAR_COMMISSION = 'calendar:commission';
    // WHIT-1427 (design section 39 §4, AP.9): appointment reports, the
    // no-show and late-cancel rates. Granted by capability to roles holding
    // calendar:manage (migration 364). Everyone sees their own rate without it.
    public const CALENDAR_REPORTS = 'calendar:reports';
    // WHIT-1443 (design section 39 §7.3, AP.21): see and write visit records
    // (notes, forms and files for a booking). Granted to NO role: an admin
    // gives it to the roles that need it, without holding it
    // (RoleGrantGuard::GIVEN_ON_PURPOSE, WHIT-1778). The treating staff member always
    // sees their own visits; an agent only through a grant of this.
    public const CALENDAR_VISIT_NOTES = 'calendar:visit_notes';
    // WHIT-1565 (design section 49 §6, SH.4, migration 422): the shared
    // calendars. shared_manage posts to the workspace's and every unit's and
    // changes their categories (roles holding settings:write); unit_post posts
    // to the units in the person's reach (the same roles since migration 479,
    // so that an admin can give it to others).
    public const CALENDAR_SHARED_MANAGE = 'calendar:shared_manage';
    public const CALENDAR_UNIT_POST = 'calendar:unit_post';
    // WHIT-1802 (design section 52, migration 484): make, publish and end the
    // splash screens people see after signing in, and read their totals. Goes
    // to the roles holding settings:write; an admin can give it to others.
    public const SPLASH_MANAGE = 'splash:manage';

    // CONTACTS (migrations 261 and 262, design 3.3 A8). Customers and
    // suppliers as one record, with tags and spreadsheet import. Read and
    // write go to every staff role (anchor documents:read); import to the
    // roles that run the workspace.
    public const CONTACTS_READ = 'contacts:read';
    public const CONTACTS_WRITE = 'contacts:write';
    public const CONTACTS_IMPORT = 'contacts:import';
    // INVENTORY (migrations 317-319, WHIT-1232, design section 31). Read goes to
    // every staff role (anchor documents:read); write, stock:adjust and the
    // settings to the roles that run the workspace. Approving is never a
    // permission: it comes from routing rules (IV.19).
    public const INVENTORY_READ = 'inventory:read';
    public const INVENTORY_WRITE = 'inventory:write';
    public const STOCK_ADJUST = 'stock:adjust';
    public const INVENTORY_SETTINGS = 'inventory:settings';
    // Counts go to every staff role, transfers to the roles that run the
    // workspace (migration 320, WHIT-1233).
    public const STOCK_COUNT = 'stock:count';
    public const STOCK_TRANSFER = 'stock:transfer';
    // Purchase orders and what suppliers sell (migration 321, WHIT-1234): the
    // roles that run the workspace.
    public const PURCHASES_READ = 'purchases:read';
    public const PURCHASES_WRITE = 'purchases:write';
    // Quotes to customers (WHIT-1321, design section 34, QT.8): the roles that
    // run the workspace. Turning one into an order or an invoice also needs
    // the target's own permission; approving is the route, never a permission.
    public const QUOTES_READ = 'quotes:read';
    public const QUOTES_WRITE = 'quotes:write';
    // Sales orders, their deliveries and invoicing from them (migration 429,
    // WHIT-1584): whoever holds the quote permissions.
    public const SALES_ORDERS_READ = 'sales_orders:read';
    public const SALES_ORDERS_WRITE = 'sales_orders:write';
    // The sales pipeline (migration 374, WHIT-1451, design section 42, CR.17).
    // Read and write go to every staff role that sees customers (anchor
    // contacts:read); manage and reports to the roles that run the workspace.
    // With crm.own_deals_only on, deals:manage is also what sees everyone's.
    public const DEALS_READ = 'deals:read';
    public const DEALS_WRITE = 'deals:write';
    public const DEALS_MANAGE = 'deals:manage';
    public const DEALS_REPORTS = 'deals:reports';
    public const LEADS_READ = 'leads:read';
    public const LEADS_WRITE = 'leads:write';
    // What a business sells (migration 409, WHIT-1520, design section 45 §6.5):
    // the menu, its add-ons and opening hours. Read goes to the roles that see
    // inventory, write to those that change it; putting the menu online is
    // settings:write, as the booking page is.
    public const CATALOGUE_READ = 'catalogue:read';
    public const CATALOGUE_WRITE = 'catalogue:write';
    // Coupons and offers on it (migration 410, §6.2). The operator's own
    // promotions on plans are plans:manage.
    public const PROMOTIONS_READ = 'promotions:read';
    public const PROMOTIONS_WRITE = 'promotions:write';
    // Coupons given to one customer by a plugin or core (migration 419,
    // WHIT-1552): a customer's name next to money off, so its own read.
    public const PROMOTIONS_ISSUED_READ = 'promotions:issued:read';
    // Loyalty (migration 412, WHIT-1522, design section 45 §11, MK.29). Read and
    // write go to every staff role that sees customers (anchor contacts:read);
    // manage to the roles that run the workspace.
    public const LOYALTY_READ = 'loyalty:read';
    public const LOYALTY_WRITE = 'loyalty:write';
    public const LOYALTY_MANAGE = 'loyalty:manage';
    // Referrals (migration 420, WHIT-1551): view goes with loyalty:read, manage
    // (settings, approving a perk) with loyalty:manage.
    public const LOYALTY_REFERRALS_VIEW = 'loyalty:referrals:view';
    public const LOYALTY_REFERRALS_MANAGE = 'loyalty:referrals:manage';
    // Time log (WHIT-1466, design section 44 §6, PQ.10).
    public const TIME_LOG = 'time:log';
    public const TIME_READ_ALL = 'time:read:all';
    // KPIs (WHIT-1511, design section 48 §10, GK.6). The number itself follows
    // the permission of the data behind it. Goals (WHIT-1512): `goals:write`
    // is a manager's, for their own branch or team and personal goals.
    public const GOALS_READ = 'goals:read';
    public const GOALS_WRITE = 'goals:write';
    public const GOALS_MANAGE = 'goals:manage';
    public const KPIS_ENTER = 'kpis:enter';
    // Proposals (WHIT-1472, design section 44 §12).
    public const PROPOSALS_READ = 'proposals:read';
    public const PROPOSALS_WRITE = 'proposals:write';
    public const PROPOSALS_CATALOG = 'proposals:catalog';
    public const PROPOSALS_RATES = 'proposals:rates';
    // ACCOUNTING (migrations 344-346, WHIT-1318, design section 32). Read goes
    // to the roles that run the workspace; posting, closing and the settings
    // to the roles holding settings:write, and to each workspace's Accountant
    // role. Approving is never a permission (AC.24).
    public const ACCOUNTING_READ = 'accounting:read';
    public const ACCOUNTING_POST = 'accounting:post';
    public const ACCOUNTING_CLOSE = 'accounting:close';
    public const ACCOUNTING_SETTINGS = 'accounting:settings';
    // Sales invoices and credit notes (migration 350, WHIT-1318 A2a): read to the
    // roles that run the workspace or post to the books, write to the roles
    // holding settings:write or accounting:post (the Accountant role).
    public const INVOICES_READ = 'invoices:read';
    public const INVOICES_WRITE = 'invoices:write';
    // Payments received, allocations and cheques (migration 351, WHIT-1318 A2b),
    // granted like the invoice slugs.
    public const PAYMENTS_READ = 'payments:read';
    public const PAYMENTS_WRITE = 'payments:write';
    // Taking customers' money through a gateway (migration 405, WHIT-1518,
    // design section 45 §7.6). `payments:write` asks for it and takes it; giving
    // it back and choosing the gateways are their own. Granted to the roles
    // holding payments:write and settings:write.
    public const PAYMENTS_REFUND = 'payments:refund';
    public const PAYMENTS_SETTINGS = 'payments:settings';
    // Supplier bills and supplier credits (migration 352, WHIT-1318 A3a),
    // granted like the invoice slugs.
    public const BILLS_READ = 'bills:read';
    public const BILLS_WRITE = 'bills:write';
    // Make feed keys for Power BI, Excel and other reporting tools (migration
    // 384, WHIT-1470, design section 43 §6.4): granted to the roles holding
    // settings:write (Owner, Admin) and accounting:post (Accountant).
    public const FEED_USE = 'feed:use';
    // API keys (migration 393, WHIT-1497, design section 46 §3, CN.6): make keys
    // that act as yourself, and make and revoke everyone's, service accounts
    // included. Granted to the roles holding settings:write (Owner, Admin).
    public const API_KEYS_USE = 'api_keys:use';
    public const API_KEYS_MANAGE = 'api_keys:manage';
    // Outgoing webhooks (migration 403, WHIT-1505, design section 46 §4): which
    // other programs are told when something happens. Granted to the roles
    // holding settings:write (Owner, Admin).
    public const WEBHOOKS_MANAGE = 'webhooks:manage';
    // Connections to outside products through connector plugins (migration 424,
    // WHIT-1583, design section 46 §6.1). Granted to the roles holding
    // settings:write (Owner, Admin).
    public const CONNECTIONS_MANAGE = 'connections:manage';
    // Platforms (migration 407, WHIT-1519, design section 45 §4.4, MK.2-MK.6):
    // the first four run the platform this workspace owns, the last speaks for
    // this workspace on someone else's. Granted to the roles holding
    // settings:write (Owner, Admin).
    public const PLATFORM_READ = 'platform:read';
    public const PLATFORM_VENDORS = 'platform:vendors';
    public const PLATFORM_RULES = 'platform:rules';
    public const PLATFORM_MONEY = 'platform:money';
    public const PLATFORM_MEMBERSHIP = 'platform:membership';
    // A person claims back money they spent (migration 353, WHIT-1318 A3b).
    public const EXPENSES_SUBMIT = 'expenses:submit';
    // TASKS on Taskaat (A10, T.3). Tasks and boards live in the workspace's
    // Taskaat; these gate Whity's way into them. Read and write go to every
    // staff role (anchor documents:read); manage (connecting the workspace to
    // Taskaat) to the roles that run the workspace.
    public const TASKS_READ = 'tasks:read';
    public const TASKS_WRITE = 'tasks:write';
    public const TASKS_MANAGE = 'tasks:manage';

    // CUSTOM FIELDS (migrations 263 and 264, design 3.3 A9). Defining the
    // workspace's own fields on its records; filling them in needs only the
    // record's own permissions.
    public const FIELDS_MANAGE = 'fields:manage';

    /**
     * Whether a plugin may own this permission: a `resource:action` slug that
     * is not a core permission and not under a core resource
     * (GHSA-r4hx-wj99-jw8m). The plugin role seeder, the catalogue step and the
     * System operator's grant rule all ask this one question.
     *
     * @param string $permission The slug.
     * @return bool
     */
    public static function isPluginOwnable(string $permission): bool
    {
        if (preg_match('/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/', $permission) !== 1) {
            return false;
        }

        static $coreResources = null;
        if ($coreResources === null) {
            $coreResources = [];
            foreach (self::all() as $core) {
                $coreResources[explode(':', $core, 2)[0]] = true;
            }
        }

        return !isset($coreResources[explode(':', $permission, 2)[0]]);
    }

    /**
     * Return the full list of core permission strings.
     *
     * @return array<int, string> Ordered list of `resource:action` permissions.
     */
    public static function all(): array
    {
        return [
            self::STATS_READ,
            self::MIGRATIONS_READ,
            self::MIGRATIONS_MANAGE,
            self::USERS_READ,
            self::USERS_WRITE,
            self::USERS_DELETE,
            self::ROLES_READ,
            self::ROLES_WRITE,
            self::ROLES_DELETE,
            self::ROLES_MANAGE,
            self::TENANTS_READ,
            self::TENANTS_WRITE,
            self::TENANTS_DELETE,
            self::OUS_READ,
            self::OUS_WRITE,
            self::OUS_DELETE,
            self::OUS_ASSIGN,
            self::PERMISSIONS_READ,
            self::AUDIT_READ,
            self::PLUGINS_READ,
            self::PLUGINS_ENABLE,
            self::PLUGINS_DISABLE,
            self::PLUGINS_UPLOAD,
            self::PLUGINS_INSTALL,
            self::PLUGINS_UNINSTALL,
            self::PLUGINS_RELOAD,
            self::PLUGINS_BUILD,
            self::PLUGINS_PUBLISH,
            self::DESKTOP_PLUGINS_READ,
            self::DESKTOP_APP_UPDATES_READ,
            self::DELEGATION_MANAGE,
            self::RELATIONS_READ,
            self::RELATIONS_MANAGE,
            self::SETTINGS_READ,
            self::SETTINGS_WRITE,
            self::SETTINGS_MANAGE,
            self::MCP_TOKENS_MANAGE,
            self::AGENTS_MANAGE,
            self::REGISTRATIONS_APPROVE,
            self::AUTH_PROVIDERS_MANAGE,
            self::EMAIL_DOMAINS_MANAGE,
            self::ENTITLEMENTS_MANAGE,
            self::STORAGE_MANAGE,
            self::PLANS_MANAGE,
            self::SUBSCRIPTIONS_MANAGE,
            self::BILLING_VIEW,
            self::BILLING_PAY,
            self::LICENSING_VIEW,
            self::LICENSING_ISSUE,
            self::LICENSING_MANAGE,
            self::DOCUMENTS_READ,
            self::DOCUMENTS_WRITE,
            self::DOCUMENTS_PUBLISH,
            self::DOCUMENTS_RENDER,
            self::DOCUMENTS_ISSUE,
            self::DOCUMENTS_WITHDRAW,
            self::DOCUMENTS_THEMES,
            self::DOCUMENTS_STAMPS,
            self::DOCUMENTS_SUGGEST,
            self::DOCUMENTS_COMMENT,
            self::DOCUMENTS_READ_ALL,
            self::DOCUMENTS_ROUTE,
            self::SECURITY_MANAGE,
            self::TAGS_READ,
            self::TAGS_MANAGE,
            self::GROUPS_READ,
            self::GROUPS_WRITE,
            self::ROUTE_TEMPLATES_READ,
            self::ROUTE_TEMPLATES_WRITE,
            self::JOBS_SUBMIT,
            self::JOBS_READ,
            self::NOTIFICATIONS_MANAGE,
            self::NOTIFICATION_SETTINGS_MANAGE,
            self::PASSWORD_RESETS_APPROVE,
            self::TWO_FACTOR_RECOVERY_APPROVE,
            self::LANGUAGES_MANAGE,
            self::TRANSLATIONS_MANAGE,
            self::TIME_WINDOWS_READ,
            self::TIME_WINDOWS_WRITE,
            self::TIME_WINDOWS_CLOSE,
            self::TIME_WINDOWS_REOPEN,
            self::FORMS_READ,
            self::FORMS_MANAGE,
            self::FORMS_SUBMIT,
            self::FORMS_REVIEW,
            self::PUBLIC_FORM_KEYS_MANAGE,
            self::SIGNUP_MANAGE,
            self::MESSAGES_READ,
            self::MESSAGES_REPLY,
            self::MESSAGES_MANAGE,
            self::CHAT_MODERATE,
            self::CHAT_INVITE_LIST,
            self::CONVENING_READ,
            self::CONVENING_MANAGE,
            self::CONVENING_DECIDE,
            self::CALENDAR_READ,
            self::CALENDAR_WRITE,
            self::CALENDAR_MANAGE,
            self::CALENDAR_FRONT_DESK,
            self::CALENDAR_COMMISSION,
            self::CALENDAR_REPORTS,
            self::CALENDAR_VISIT_NOTES,
            self::CALENDAR_SHARED_MANAGE,
            self::CALENDAR_UNIT_POST,
            self::SPLASH_MANAGE,
            self::LEARN_COURSES_READ,
            self::LEARN_COURSES_MANAGE,
            self::LEARN_ITEMS_READ,
            self::LEARN_ITEMS_WRITE,
            self::LEARN_ITEMS_APPROVE,
            self::LEARN_ENROLMENTS_MANAGE,
            self::LEARN_RESULTS_READ,
            self::LEARN_RESULTS_READ_ALL,
            self::LEARN_LEARNERS_FORGET,
            self::CONTACTS_READ,
            self::CONTACTS_WRITE,
            self::CONTACTS_IMPORT,
            self::INVENTORY_READ,
            self::INVENTORY_WRITE,
            self::STOCK_ADJUST,
            self::INVENTORY_SETTINGS,
            self::STOCK_COUNT,
            self::STOCK_TRANSFER,
            self::PURCHASES_READ,
            self::PURCHASES_WRITE,
            self::QUOTES_READ,
            self::QUOTES_WRITE,
            self::SALES_ORDERS_READ,
            self::SALES_ORDERS_WRITE,
            self::DEALS_READ,
            self::DEALS_WRITE,
            self::DEALS_MANAGE,
            self::DEALS_REPORTS,
            self::LEADS_READ,
            self::LEADS_WRITE,
            self::CATALOGUE_READ,
            self::CATALOGUE_WRITE,
            self::PROMOTIONS_READ,
            self::PROMOTIONS_WRITE,
            self::PROMOTIONS_ISSUED_READ,
            self::LOYALTY_READ,
            self::LOYALTY_WRITE,
            self::LOYALTY_MANAGE,
            self::LOYALTY_REFERRALS_VIEW,
            self::LOYALTY_REFERRALS_MANAGE,
            self::TIME_LOG,
            self::TIME_READ_ALL,
            self::GOALS_READ,
            self::GOALS_WRITE,
            self::GOALS_MANAGE,
            self::KPIS_ENTER,
            self::PROPOSALS_READ,
            self::PROPOSALS_WRITE,
            self::PROPOSALS_CATALOG,
            self::PROPOSALS_RATES,
            self::ACCOUNTING_READ,
            self::ACCOUNTING_POST,
            self::ACCOUNTING_CLOSE,
            self::ACCOUNTING_SETTINGS,
            self::INVOICES_READ,
            self::INVOICES_WRITE,
            self::PAYMENTS_READ,
            self::PAYMENTS_WRITE,
            self::PAYMENTS_REFUND,
            self::PAYMENTS_SETTINGS,
            self::BILLS_READ,
            self::BILLS_WRITE,
            self::FEED_USE,
            self::API_KEYS_USE,
            self::API_KEYS_MANAGE,
            self::WEBHOOKS_MANAGE,
            self::CONNECTIONS_MANAGE,
            self::PLATFORM_READ,
            self::PLATFORM_VENDORS,
            self::PLATFORM_RULES,
            self::PLATFORM_MONEY,
            self::PLATFORM_MEMBERSHIP,
            self::EXPENSES_SUBMIT,
            self::FIELDS_MANAGE,
            self::TASKS_READ,
            self::TASKS_WRITE,
            self::TASKS_MANAGE,
        ];
    }
}
