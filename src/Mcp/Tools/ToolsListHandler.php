<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\JsonRpc\MethodHandler;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\AskFirst;
use Whity\Mcp\Auth\McpScope;

/**
 * MCP tools/list handler (WC-001754c6, filtered WC-e8c4d228).
 *
 * Returns only the tools the caller is permitted to use. Open tools (no
 * requiredRole / requiredPermission) are visible to all callers including
 * unauthenticated ones. Protected tools are hidden when the bearer token is
 * absent or invalid, or when RoleChecker denies the required grant.
 *
 * Filtering is soft-auth: a bad or missing token never throws — it simply
 * limits the visible set to open tools. RBAC is still hard-enforced in
 * ToolsCallHandler when the caller tries to invoke a protected tool.
 */
final class ToolsListHandler implements MethodHandler
{
    public function __construct(
        private readonly ToolDeriver    $toolDeriver,
        private readonly RoleChecker    $roleChecker,
        private readonly TokenValidator $tokenValidator,
        // SDK 1.43. Optional so every existing construction site keeps working:
        // an installation with no tool-authoring plugin behaves exactly as it
        // did, rather than every caller having to pass an empty registry.
        private readonly ?AuthoredToolRegistry $authoredTools = null,
        // WHIT-1892: which of the person's own apps ask before a change.
        private readonly ?AskFirst $askFirst = null,
    ) {}

    /**
     * Plugins switched off for a workspace (WHIT-1123) list no tools there.
     * Null: every plugin's tools are listed, as before.
     */
    private ?\Whity\Core\Plugin\Workspace\PluginWorkspaceGate $workspaceGate = null;

    public function setWorkspaceGate(\Whity\Core\Plugin\Workspace\PluginWorkspaceGate $gate): void
    {
        $this->workspaceGate = $gate;
    }

    /** @param array<string, mixed> $tool */
    private function offForWorkspace(array $tool, ?int $tenantId): bool
    {
        if ($this->workspaceGate === null) {
            return false;
        }
        $meta = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
        $toolset = $meta[ToolSurface::META_TOOLSET] ?? null;

        return $this->workspaceGate->isToolsetOffForWorkspace(is_string($toolset) ? $toolset : null, $tenantId);
    }

    /** @param array<string, mixed>|null $params */
    public function __invoke(?array $params, ?string $bearerToken): mixed
    {
        $principal = $bearerToken !== null
            ? $this->tokenValidator->validateBearerForMcp($bearerToken)
            : null;

        // WHIT-748: `?toolsets=` narrows what is shown. Presentation only;
        // the token's own toolsets (applied in listFor) are what restrict.
        $surface = ToolSurfaceRequest::fromParams($params);
        $tools   = array_values(array_filter(
            $this->listFor($principal, TenantContext::getTenantId()),
            static fn (array $tool): bool => $surface->selectsTool($tool),
        ));

        return ['tools' => $tools];
    }

    /**
     * The tools a principal would see, by the exact filter tools/list applies.
     *
     * Public so the connect wizard's scope preview (WHIT-697) answers "what
     * could an app with this scope do?" from this code rather than from a
     * second copy of it, which would agree today and drift later.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(?McpPrincipal $principal, ?int $tenantId): array
    {
        $asks      = $principal !== null && $this->askFirst?->asks($principal) === true;
        $accessMap = $this->toolDeriver->buildAccessMap();
        $derived   = $this->toolDeriver->deriveTools();
        $tools     = [];
        foreach ($derived as $tool) {
            $name   = (string) ($tool['name'] ?? '');
            // ADR-0006 §4 (WHIT-695): ungated routes stay off the list unless
            // their schema opts in.
            if (!$this->toolDeriver->isExposed($name)) {
                continue;
            }
            if ($this->offForWorkspace($tool, $tenantId)) {
                continue;
            }
            $access = $accessMap[$name] ?? ['requiredRole' => null, 'requiredPermission' => null];
            if (self::inTokenToolsets($tool, $principal) && $this->callerCanUse($access, $principal, $tenantId)) {
                $tool = $this->withAgentMode($tool, $access, $principal, $asks);
                if ($tool !== null) {
                    $tools[] = $tool;
                }
            }
        }

        // Authored tools are filtered through the SAME callerCanUse() as
        // derived ones, deliberately: two filters would be two chances to let
        // a tool through that the other would have hidden, and tools/list is
        // the surface a model reads to decide what it may attempt.
        if ($this->authoredTools !== null) {
            // Drop anything a derived tool already named. Done here rather than
            // at registration because derivation happens after plugins load —
            // there was nothing to collide with at the time they registered.
            $this->authoredTools->dropCollisionsWith(
                array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $derived)
            );

            $authoredAccess = $this->authoredTools->accessMap();
            foreach ($this->authoredTools->toolObjects() as $tool) {
                $name   = (string) ($tool['name'] ?? '');
                if ($this->offForWorkspace($tool, $tenantId)) {
                    continue;
                }
                $access = $authoredAccess[$name] ?? ['requiredRole' => null, 'requiredPermission' => null];
                if (self::inTokenToolsets($tool, $principal) && $this->callerCanUse($access, $principal, $tenantId)) {
                    $tool = $this->withAgentMode($tool, $access, $principal, $asks);
                    if ($tool !== null) {
                        $tools[] = $tool;
                    }
                }
            }
        }

        return self::inStableOrder($tools);
    }

    /**
     * Always-on operations first, in {@see CoreToolsets::ALWAYS_ON} order, then
     * everything else by toolset and name (WHIT-747). The order depends only on
     * the catalogue, never on declaration or plugin-load order, so it is the
     * same on every worker and stays put while nothing changes: the
     * deterministic order MCP 2026-07-28 asks for, which keeps clients' caches
     * and prompt caches valid.
     *
     * @param list<array<string, mixed>> $tools
     * @return list<array<string, mixed>>
     */
    private static function inStableOrder(array $tools): array
    {
        $rank = array_flip(CoreToolsets::ALWAYS_ON);
        $key  = static function (array $tool) use ($rank): array {
            $meta       = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
            $name       = (string) ($tool['name'] ?? '');
            $alwaysOn   = ($meta[ToolSurface::META_VISIBILITY] ?? null) === ToolSurface::VISIBILITY_ALWAYS_ON;
            return [
                $alwaysOn ? 0 : 1,
                $alwaysOn ? ($rank[$name] ?? PHP_INT_MAX) : 0,
                (string) ($meta[ToolSurface::META_TOOLSET] ?? ''),
                $name,
            ];
        };
        usort($tools, static fn (array $a, array $b): int => $key($a) <=> $key($b));

        return $tools;
    }

    /**
     * WHIT-753: for an agent, what its grant lets it do with the tool, as
     * `_meta` `dev.whity/agentMode` (`allow` or `ask`), so search can say ahead
     * of time what will need a person's approval. A tool the grant turns Off is
     * left out, like any tool the caller can't use. A person's own app gets it
     * too while it asks before it changes anything ($asks, WHIT-1892). Other
     * callers: unchanged.
     *
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $access
     * @return array<string, mixed>|null
     */
    private function withAgentMode(array $tool, array $access, ?McpPrincipal $principal, bool $asks): ?array
    {
        if ($principal === null) {
            return $tool;
        }
        // An area whose changes wait whoever asks (WHIT-1670), as tools/call holds them.
        $toolset = $tool['_meta'][ToolSurface::META_TOOLSET] ?? null;
        $asks    = $asks || (is_string($toolset) && $this->authoredTools?->writesNeedApproval($toolset) === true && AskFirst::changes($tool));
        if (!$asks && !AgentScopeGrant::appliesTo($principal)) {
            return $tool;
        }
        $mode = AgentScopeGrant::appliesTo($principal) ? self::agentModeFor($tool, $access, $principal) : AgentScopeGrant::ALLOW;
        if ($mode === AgentScopeGrant::OFF) {
            return null;
        }
        if ($asks && AskFirst::changes($tool)) {
            $mode = AgentScopeGrant::ASK;
        }
        $meta = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
        $meta[self::META_AGENT_MODE] = $mode;
        $tool['_meta'] = $meta;

        return $tool;
    }

    public const META_AGENT_MODE = 'dev.whity/agentMode';

    /**
     * The agent's effective mode for a tool: its grant for the tool's
     * permission, lowered by the tool's agent policy and by having no undo.
     * Shared with tools/call so the list and the call cannot disagree.
     *
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $access
     */
    public static function agentModeFor(array $tool, array $access, McpPrincipal $principal): string
    {
        $meta        = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
        $permission  = is_string($access['requiredPermission'] ?? null) ? $access['requiredPermission'] : null;
        $policy      = is_string($meta[ToolSurface::META_AGENT_POLICY] ?? null) ? $meta[ToolSurface::META_AGENT_POLICY] : ToolSurface::AGENT_ALLOW;

        // A write with no undo is always Ask first for agents (owner decision
        // 11); one that declares an undo window may be Allowed (WHIT-812).
        return AgentScopeGrant::of($principal)->effectiveMode(
            $permission,
            // WHIT-912: core's decision, never the tool's own readOnlyHint.
            ToolSurface::readsOnly($tool),
            $policy,
            is_int($meta[ToolSurface::META_UNDO_WINDOW] ?? null) && $meta[ToolSurface::META_UNDO_WINDOW] > 0,
        );
    }

    /**
     * WHIT-749: a token that names toolsets reaches only tools in them. Read
     * from the tool's own `_meta`, the same value search and tools/call use.
     *
     * @param array<string, mixed> $tool
     */
    private static function inTokenToolsets(array $tool, ?McpPrincipal $principal): bool
    {
        if ($principal === null) {
            return true;
        }
        $meta = is_array($tool['_meta'] ?? null) ? $tool['_meta'] : [];
        $toolset = $meta[ToolSurface::META_TOOLSET] ?? null;

        $readOnly = is_array($tool['annotations'] ?? null) && ($tool['annotations']['readOnlyHint'] ?? false) === true;

        return McpScope::of($principal)->allowsToolset(is_string($toolset) ? $toolset : null, $readOnly);
    }

    /** @param array<string, mixed> $access */
    private function callerCanUse(array $access, ?McpPrincipal $principal, ?int $tenantId): bool
    {
        $requiredPermission = is_string($access['requiredPermission'] ?? null) ? $access['requiredPermission'] : null;
        $requiredRole       = is_string($access['requiredRole'] ?? null) ? $access['requiredRole'] : null;

        // WHIT-695: a token that names permissions reaches only items gated by
        // one of them. Applied before the open-item shortcut, which is exactly
        // what narrowing removes.
        if ($principal !== null && !McpScope::of($principal)->allowsPermission($requiredPermission)) {
            return false;
        }
        if ($requiredPermission === null && $requiredRole === null) {
            return true;
        }
        if ($principal === null || $tenantId === null) {
            return false;
        }
        if ($requiredPermission !== null) {
            return $this->roleChecker->hasPermissionForProfile($principal->userId, $requiredPermission, $tenantId);
        }
        return $this->roleChecker->hasRoleForProfile($principal->userId, $requiredRole, $tenantId);
    }
}
