<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Plugin\PluginCoreGrants;
use Whity\Core\Plugin\PluginOperatorGate;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\StaffOnlyPermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Sdk\PluginInterface;

/**
 * Core permissions a plugin asks for its roles, and the operator's approvals
 * (#2256). Operators only (the system workspace), audited.
 *
 *  - `GET  /api/plugins/{name}/core-grants[?tenant_id=]` — per workspace and
 *    role: what the plugin asks for, and what is approved.
 *  - `POST /api/plugins/{name}/core-grants/{role}/approve {tenant_id, permissions}`
 *  - `POST /api/plugins/{name}/core-grants/{role}/revoke {tenant_id, permissions?}`
 *
 * `tenant_id` is the workspace the approval holds in, also for a plugin's
 * global role (WHIT-1592); 0 approves the global role for every workspace and
 * must be asked for: a request without `tenant_id` is refused. An approval grants exactly
 * what the plugin asked for that role, or the listed part of it, and only what
 * the approving operator holds themselves.
 *
 * What is approved can be listed and taken back also while the plugin isn't
 * loaded; approving needs the plugin, which says what it asks for.
 */
final class PluginCoreGrantsApiHandler
{
    public function __construct(
        private readonly PDO $db,
        private readonly PluginLoader $loader,
        private readonly RoleChecker $roleChecker,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /** WHIT-1744: private chats keep somebody who handles reports. `public/index.php` always wires it. */
    private ?\Whity\Core\Chat\PrivateChats\LastReportHandler $reportHandlers = null;

    public function keepAReportHandler(\Whity\Core\Chat\PrivateChats\LastReportHandler $reportHandlers): void
    {
        $this->reportHandlers = $reportHandlers;
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $plugin = $this->plugin($params);
        $grants = new PluginCoreGrants($this->db);
        $name = $plugin?->getName() ?? $this->nameWithApprovals($grants, $params);
        if ($name === null) {
            return Response::error('Plugin not found', 404);
        }

        $requests = $plugin === null ? [] : PluginCoreGrants::requests($plugin);
        $query = [];
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $only = isset($query['tenant_id']) && is_string($query['tenant_id']) && ctype_digit($query['tenant_id'])
            ? (int) $query['tenant_id']
            : null;

        $rows = [];
        $listed = [];
        foreach ($this->workspacesWithRoles(array_keys($requests), $only) as $workspace) {
            foreach ($plugin === null ? [] : $grants->status($plugin, $workspace['id']) as $row) {
                if ($row['role_id'] === null) {
                    continue;
                }
                $rows[] = [
                    'tenant_id' => $workspace['id'],
                    'workspace' => $workspace['name'],
                    'role' => $row['role'],
                    'requested' => $row['requested'],
                    'granted' => $row['granted'],
                ];
                $listed[$workspace['id'] . ':' . $row['role']] = true;
            }
        }
        // What is approved and not shown yet: the plugin isn't loaded, or no
        // longer asks for it, or its global role is approved in one workspace.
        foreach ($grants->approvals($name, $only) as $row) {
            if (!isset($listed[$row['tenant_id'] . ':' . $row['role']])) {
                $rows[] = [
                    'tenant_id' => $row['tenant_id'],
                    'workspace' => $row['workspace'],
                    'role' => $row['role'],
                    'requested' => $requests[$row['role']] ?? [],
                    'granted' => $row['granted'],
                ];
            }
        }

        return Response::json(['data' => ['plugin' => $name, 'requests' => $requests, 'grants' => $rows]]);
    }

    /** @param array<string, string> $params */
    public function approve(Request $request, array $params): Response
    {
        return $this->change($request, $params, true);
    }

    /** @param array<string, string> $params */
    public function revoke(Request $request, array $params): Response
    {
        $change = fn (): Response => $this->change($request, $params, false);

        return $this->reportHandlers?->around(TenantContext::getTenantId() ?? 0, $change) ?? $change();
    }

    /** @param array<string, string> $params */
    private function change(Request $request, array $params, bool $approve): Response
    {
        $refusal = PluginOperatorGate::refusal();
        if ($refusal !== null) {
            return $refusal;
        }
        $plugin = $this->plugin($params);
        $grants = new PluginCoreGrants($this->db);
        $name = $plugin?->getName() ?? ($approve ? null : $this->nameWithApprovals($grants, $params));
        if ($name === null) {
            return Response::error('Plugin not found', 404);
        }
        $role = (string) ($params['role'] ?? '');
        if ($role === '') {
            return Response::error('A role is required', 400);
        }

        $body = JsonBody::parsed($request);
        // WHIT-1592: which workspace is always said. 0 (every workspace) only
        // when asked for, never as the default.
        if (!array_key_exists('tenant_id', $body)) {
            return Response::error('Say which workspace, or 0 for every workspace', 422, [
                'reason' => 'workspace_required',
            ]);
        }
        $tenantId = $body['tenant_id'];
        if (!is_int($tenantId) || $tenantId < 0) {
            return Response::error('tenant_id must be a workspace id', 422);
        }
        $permissions = null;
        if (array_key_exists('permissions', $body) && $body['permissions'] !== null) {
            if (!is_array($body['permissions']) || array_filter($body['permissions'], 'is_string') !== $body['permissions']) {
                return Response::error('permissions must be a list of permission names', 422);
            }
            /** @var list<string> $permissions */
            $permissions = array_values($body['permissions']);
        }

        $actor = is_object($request->user) && isset($request->user->profile_id) && is_int($request->user->profile_id)
            ? $request->user->profile_id
            : null;

        if ($approve && $plugin !== null) {
            // Plain-words refusals decided here, so no exception text reaches
            // the client (WC-186). An approval grants exactly what was asked.
            $requested = PluginCoreGrants::requests($plugin)[$role] ?? null;
            if ($requested === null) {
                return Response::error('This plugin does not ask for core permissions for that role', 422, [
                    'reason' => 'not_requested',
                ]);
            }
            if ($permissions === null || $permissions === []) {
                return Response::error('Say which permissions you approve, as the list shows them', 422, [
                    'reason' => 'permissions_required',
                    'permissions' => $requested,
                ]);
            }
            $extra = array_values(array_diff($permissions, $requested));
            if ($extra !== []) {
                return Response::error('The plugin did not ask for some of these permissions', 422, [
                    'reason' => 'not_requested',
                    'permissions' => $extra,
                ]);
            }
            // The grant guard: the approving operator can only hand out what
            // they hold themselves.
            $held = $actor === null ? [] : array_fill_keys(
                $this->roleChecker->getEffectivePermissionsForProfile($actor, (int) TenantContext::getTenantId()),
                true
            );
            $missing = array_values(array_filter($permissions, static fn (string $p): bool => !isset($held[$p])));
            if ($missing !== []) {
                return Response::error('You can only approve permissions you hold', 403, [
                    'reason' => 'exceeds_your_access',
                    'permissions' => $missing,
                ]);
            }
            try {
                $changed = $grants->approve($plugin, $role, $tenantId, $actor, $permissions);
            } catch (\DomainException) {
                return StaffOnlyPermissions::refusal();
            } catch (\InvalidArgumentException) {
                // What is left after the checks above: the role is not in
                // that workspace.
                return Response::error('That role does not exist in that workspace', 422, [
                    'reason' => 'role_not_found',
                ]);
            }
        } else {
            $changed = $grants->revoke($name, $role, $tenantId, $permissions);
        }
        RoleChecker::clearCache();

        $this->audit?->record($approve ? 'plugin.core_grant_approve' : 'plugin.core_grant_revoke', [
            'target_type' => 'plugin',
            'target_id' => null,
            'metadata' => [
                'plugin' => $name,
                'role' => $role,
                'role_tenant_id' => $tenantId === 0 ? null : $tenantId,
                'permissions' => $changed,
            ],
        ]);

        $status = array_values(array_filter(
            $plugin === null ? $grants->approvals($name, $tenantId) : $grants->status($plugin, $tenantId),
            static fn (array $row): bool => $row['role'] === $role
        ));

        return Response::json(['data' => [
            'plugin' => $name,
            'role' => $role,
            'tenant_id' => $tenantId,
            $approve ? 'approved' : 'revoked' => $changed,
            'requested' => $status[0]['requested'] ?? [],
            'granted' => $status[0]['granted'] ?? [],
        ]]);
    }

    /** @param array<string, string> $params */
    private function plugin(array $params): ?PluginInterface
    {
        $name = (string) ($params['name'] ?? '');
        foreach ($this->loader->getPlugins() as $key => $plugin) {
            if ($plugin->getName() === $name || (string) $key === $name) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * The name of a plugin that isn't loaded and still holds approvals.
     *
     * @param array<string, string> $params
     */
    private function nameWithApprovals(PluginCoreGrants $grants, array $params): ?string
    {
        $name = (string) ($params['name'] ?? '');
        foreach ($this->loader->getPluginMetadata() as $meta) {
            if ($meta['id'] === $name) {
                $name = $meta['name'];
            }
        }

        return $grants->workspacesWithApprovals($name) === [] ? null : $name;
    }

    /**
     * Workspaces (and 0 for the global roles) that have at least one of these
     * roles, with their names. Asked about one workspace, that workspace: a
     * plugin's global roles are approved there too (WHIT-1592).
     *
     * @param list<string> $roles
     * @return list<array{id: int, name: string}>
     */
    private function workspacesWithRoles(array $roles, ?int $only): array
    {
        if ($roles === []) {
            return [];
        }
        if ($only !== null && $only > 0) {
            $stmt = $this->db->prepare('SELECT name FROM tenants WHERE id = :id');
            $stmt->execute([':id' => $only]);
            $name = $stmt->fetchColumn();

            return $name === false ? [] : [['id' => $only, 'name' => (string) $name]];
        }
        $placeholders = implode(', ', array_fill(0, count($roles), '?'));
        // Operator-only read across workspaces: which workspaces have the
        // plugin's roles at all. Names only, no workspace data.
        // @tenant-guard-ignore: operator-only (PluginOperatorGate), lists which workspaces have the plugin's roles
        $stmt = $this->db->prepare(
            "SELECT DISTINCT COALESCE(r.tenant_id, 0) AS tenant_id, t.name
               FROM roles r LEFT JOIN tenants t ON t.id = COALESCE(r.tenant_id, 0)
              WHERE r.name IN ({$placeholders})
              ORDER BY tenant_id"
        );
        $stmt->execute($roles);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['tenant_id'];
            if ($only !== null && $id !== $only) {
                continue;
            }
            $out[] = ['id' => $id, 'name' => (string) ($row['name'] ?? '')];
        }

        return $out;
    }
}
