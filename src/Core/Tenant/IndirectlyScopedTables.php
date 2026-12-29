<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

/**
 * Every core table with no `tenant_id` column that is not a sanctioned global
 * either, and why it is still safe (WHIT-1586).
 *
 * A core table is in exactly one of four places:
 *  - {@see TenantOwnedTables}: it has a `tenant_id` column;
 *  - {@see SanctionedGlobalTables}: a person's identity, or a platform-unique
 *    key, shared by every workspace by design;
 *  - {@see self::THROUGH}: its rows belong to whoever owns the parent row a
 *    column points at (a role's grants belong to the role's workspace);
 *  - {@see self::INSTALL_WIDE}: the installation's own catalogues and
 *    bookkeeping, which only the operator (the system workspace) writes and no
 *    workspace's data is kept in.
 *
 * `EveryTableHasATenantScopeTest` fails when a migration adds a table that is
 * in none of them, so a new table cannot quietly skip tenant scope. The
 * cross-tenant probe reads {@see self::THROUGH} to aim at child rows the other
 * workspace owns and to tell whose a changed row is.
 *
 * Adding a table here is a review decision. Prefer a `tenant_id` column.
 */
final class IndirectlyScopedTables
{
    /**
     * table => [column, parent table, reason]. The parent `tenants` means the
     * column holds a workspace id under another name.
     *
     * @var array<string, array{string, string, string}>
     */
    private const THROUGH = [
        'role_permissions' => ['role_id', 'roles', "A role's grants belong to the role's workspace; the shared core roles (no tenant) are changed only by migrations and the system workspace."],
        'plugin_role_approvals' => ['role_id', 'roles', "An approval of a plugin's role belongs to the workspace that owns the role."],
        'audit_log_seals' => ['audit_id', 'audit_log', 'A seal is the hash of one audit row and belongs to that row; it holds hashes only.'],
        'platforms' => ['owner_tenant_id', 'tenants', 'One marketplace per owner workspace (WHIT-1519). Vendors and the public page read it on purpose; only the owner changes it.'],
        'platform_rules' => ['platform_id', 'platforms', "A platform's commission rules; read by its vendors, changed only by the platform's owner."],
        'platform_plans' => ['platform_id', 'platforms', "What a platform sells its vendors; read by vendors and the public page, changed only by the platform's owner."],
        'platform_customers' => ['platform_id', 'platforms', "A person's place on a platform (WHIT-1593). The platform's owner reads its own customers; the person reads their own rows by profile_id. No vendor reads it."],
        'customer_consents' => ['profile_id', 'profiles', "A person's consents, given and withdrawn (WHIT-1593). The person's own: every read binds the person, and a workspace asking binds itself as the scope."],
        'platform_categories' => ['platform_id', 'platforms', "A platform's browse tree; public, changed only by the platform's owner."],
        'backup_codes' => ['profile_id', 'profiles', "A person's 2FA backup codes belong to the person, like the profile (ADR 0005)."],
        'native_sign_in_codes' => ['profile_id', 'profiles', 'A one-time desktop sign-in code for one person, exchanged once (WHIT-1386).'],
        'push_devices' => ['profile_id', 'profiles', "The phone app's push tokens belong to the person, across every workspace they work in or are a guest of (WHIT-1594); only they and the push transport sending to them reach them."],
        'look_comparison_people' => ['profile_id', 'profiles', "The look a person has while the operator compares looks (WHIT-1819): the person's, in every workspace. `drawn_in` only spreads the looks evenly; nobody but the person is ever shown a row."],
        'plan_prices' => ['plan_id', 'plans', "A plan's prices belong to the plan, an install-wide catalogue."],
        'plan_entitlements' => ['plan_id', 'plans', "A plan's limits belong to the plan, an install-wide catalogue."],
        'promotion_plans' => ['promotion_id', 'promotions', 'Which plans a promotion covers; part of the install-wide promotion.'],
        'affiliate_commissions' => ['affiliate_id', 'affiliates', "The operator's own affiliate programme: a commission belongs to the affiliate."],
        'affiliate_payouts' => ['affiliate_id', 'affiliates', "The operator's own affiliate programme: a payout belongs to the affiliate."],
    ];

    /**
     * table => reason. Written only by the operator, the installer or the
     * runtime itself, and holding nothing a workspace put there.
     *
     * @var array<string, string>
     */
    private const INSTALL_WIDE = [
        'tenants' => 'The workspace registry itself: a row IS a workspace, reached by its id, which every request is scoped by.',
        'permissions' => 'The permission catalogue (resource:action names); the same for every workspace.',
        'relationship_types' => 'The catalogue of relation kinds (manager of, parent of); the same for every workspace.',
        'languages' => 'The languages the installation offers; managed by the operator.',
        'plans' => 'The tiers the operator sells; a private one is shown only to the workspaces it is for (PlanVisibility).',
        'promotions' => "The operator's promotion codes; a redemption is recorded per workspace elsewhere.",
        'affiliates' => "The operator's own affiliate programme (people the operator pays), managed from the system workspace.",
        'audit_log_chain' => 'The head of the audit hash chain across all rows: a hash and a counter, no workspace data.',
        'desktop_app_releases' => 'Published desktop app builds; the same for everyone.',
        'look_comparisons' => "The operator's comparisons of two looks (WHIT-1819): which skins, shares, days and workspaces.",
        'look_comparison_jobs' => 'Totals for each compared look and day (WHIT-1819), with no person and no workspace in them.',
        'app_versions' => 'The newest and minimum version of each app build per platform (WHIT-1606); the same for everyone, set by the operator.',
        'desktop_plugin_releases' => 'Published desktop plugin builds; the same for everyone.',
        'error_groups' => "The operator's error inbox across the installation; every route refuses any workspace but the system workspace.",
        'health_samples' => "The installation's own health checks (latency, status per component).",
        'code_plugin_access' => 'Which workspaces may use each installed code plugin; the choice per workspace lives in tenant_code_plugins.',
        'plugin_agent_context_grants' => "Which code plugins' prompts and resources the operator lets agents read; install-wide like the plugin's code.",
        'plugin_installs' => 'Which plugin packages are installed; code is installed once for the whole deployment.',
        'plugin_removals' => 'Plugin packages removed from the deployment, kept until purged.',
        'plugin_revocation_state' => "The store's signed revocation list as last applied; the same for everyone.",
        'plugin_version_marks' => 'Trust marks the operator granted to plugin versions.',
        'plugin_versions_seen' => 'Which plugin versions the runtime has loaded, for update notices.',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(array_keys(self::THROUGH), array_keys(self::INSTALL_WIDE));
    }

    /** @return array<string, array{column: string, parent: string, reason: string}> */
    public static function through(): array
    {
        $out = [];
        foreach (self::THROUGH as $table => [$column, $parent, $reason]) {
            $out[$table] = ['column' => $column, 'parent' => $parent, 'reason' => $reason];
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function installWide(): array
    {
        return self::INSTALL_WIDE;
    }

    public static function reasonFor(string $table): ?string
    {
        $table = strtolower($table);

        return self::THROUGH[$table][2] ?? self::INSTALL_WIDE[$table] ?? null;
    }

    /**
     * The workspace a row of a THROUGH table belongs to, as SQL over the alias
     * `t`, following parents until a `tenant_id` (or null when the chain ends
     * at a person or an install-wide row).
     */
    public static function ownerSql(string $table, string $alias = 't'): ?string
    {
        $link = self::THROUGH[strtolower($table)] ?? null;
        if ($link === null) {
            return null;
        }
        [$column, $parent] = $link;
        if ($parent === 'tenants') {
            return "{$alias}.\"{$column}\"";
        }
        $p = $alias . 'p';
        if (TenantOwnedTables::isTenantOwned($parent)) {
            return "(SELECT {$p}.tenant_id FROM \"{$parent}\" {$p} WHERE {$p}.id = {$alias}.\"{$column}\")";
        }
        $inner = self::ownerSql($parent, $p);

        return $inner === null ? null : "(SELECT {$inner} FROM \"{$parent}\" {$p} WHERE {$p}.id = {$alias}.\"{$column}\")";
    }
}
