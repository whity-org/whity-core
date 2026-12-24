<?php

declare(strict_types=1);

namespace Whity\Sdk;

/**
 * Optional role-seeding declaration for plugins.
 *
 * A plugin MAY implement this interface — in addition to
 * {@see PluginInterface} — to declare custom roles and default permission
 * mappings. The host automatically seeds those roles when the plugin first
 * activates and removes the permission grants when the plugin is uninstalled.
 *
 * Like {@see PluginRequirementsInterface} and {@see PluginFrontendInterface},
 * this is a capability side-interface: implementing it is optional and does not
 * affect plugin loading for plugins that omit it.
 *
 * Role names
 * ----------
 * Role names must be non-empty strings. They are scoped to the tenant the
 * plugin is activated for (or the system tenant when the activation is global).
 * The (name, tenant_id) pair is unique in the `roles` table; seeding is
 * idempotent — a role that already exists is left untouched.
 *
 * Parent roles
 * ------------
 * The optional `parent` key in a role descriptor names an EXISTING system role
 * or another role declared in this same array. The host resolves the parent by
 * name within the same tenant scope. If the named parent does not exist at seed
 * time, the role is created without a parent (no error is raised — idempotent
 * and forward-safe).
 *
 * A name per language (SDK 1.258)
 * --------------------------------
 * The key is how the host stores the role. `'label' => ['en' => 'Lab manager',
 * 'ar' => 'مدير المختبر']` is what people read, in their own language, wherever
 * the host names the role. English is required, and a language without a name
 * shows the English one. At most 60 letters each. A workspace can write its own
 * name for a role in Translations (domain `roles`), and that one wins. Without a
 * label, or on an older host, `lab_manager` reads "Lab manager".
 *
 * Private roles (SDK 1.241)
 * -------------------------
 * `'private' => true` marks a role whose holders are private people, such as
 * the learners of a school. Core's lists of people leave them out for
 * connected AI apps: a list, a search and a list's total don't have them, and
 * opening one answers "not found". Somebody who also holds an ordinary role in
 * the workspace is not private. Numbers stay: how many people hold a role still
 * counts everybody. API keys are not affected.
 *
 * The mark follows the declaration at every start, and an administrator can't
 * turn it off. It stays when the plugin is disabled. An older host ignores it.
 *
 * It covers core's lists only. What the plugin's own routes and tools answer
 * is the plugin's to decide ({@see \Whity\Sdk\Mcp\CallingApp}).
 *
 * Permission grants
 * -----------------
 * Keys in {@see getRolePermissions()} must match keys from {@see getRoles()}.
 * Permission slugs must already exist in the `permissions` catalogue; slugs
 * that are absent at seed time are silently skipped. Grants are idempotent.
 *
 * Since SDK 1.72 the host grants a slug only when it is one of the plugin's
 * own: declared in {@see PluginInterface::getPermissions()}, not a core
 * permission and not under a core resource (`users:*`, `roles:*`, ...). It
 * grants only to a role this plugin created, or to an existing role the
 * operator approved for the plugin. Anything else is skipped and logged.
 *
 * Uninstall
 * ---------
 * On uninstall the host removes the role_permissions entries this plugin made,
 * and nothing else: a grant that core or the operator made stays, even when
 * the plugin lists the same permission. The role rows themselves are
 * intentionally retained — an
 * operator or another migration may have assigned users to them, so deleting
 * the role could orphan user accounts. Operators can remove the roles manually
 * if desired.
 *
 * TODO: a future option could remove roles with zero user/OU assignments.
 *
 * @deprecated 1.161 Use {@see \Whity\Sdk\Contribute\PluginRolesInterface}, the same type under the name it keeps in 2.0 (D6).
 *             This name keeps working through 2.0.x.
 */
interface PluginRolesInterface
{
    /**
     * Custom roles to seed when this plugin activates.
     *
     * Keys are role names (e.g. 'instructor'); values are arrays with optional
     * keys: 'description' (string) and 'parent' (string — parent role name,
     * must be an existing system role or another role declared in this array)
     * and 'private' (bool, SDK 1.241) and 'label' (its name per language, SDK
     * 1.258): see above.
     *
     * @return array<string, array{description?: string, parent?: string, private?: bool, label?: array<string, string>}>
     */
    public function getRoles(): array;

    /**
     * Default permission slugs to grant to each declared role on activation.
     *
     * Keys are role names matching {@see getRoles()}; values are lists of
     * permission slugs that must already exist in the permissions table.
     * Slugs not found in the catalogue are skipped silently.
     *
     * @return array<string, list<string>>
     */
    public function getRolePermissions(): array;
}
