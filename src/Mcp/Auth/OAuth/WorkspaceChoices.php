<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

use PDO;

/**
 * The workspaces an app connected to all of a person's workspaces may work in,
 * and the one the person last chose for it (WHIT-1532, owner decision 6 Dec
 * 2026 "One connection, all workspaces").
 *
 * A token from the sign-in server that names no workspace, held by a person
 * with several, covers all of them. Which one a call acts in is the person's
 * last choice for that app, remembered per person and app (the token's
 * client), and re-checked against an ACTIVE membership on every call: a
 * suspension or removal takes effect at once, and the app then has to choose
 * again. The system tenant (0) is never offered, never remembered and never
 * returned.
 *
 * Worker-safe: holds the connection and a configuration closure only.
 */
final class WorkspaceChoices
{
    /**
     * @param (\Closure(int): bool)|null $mcpEnabled Whether MCP is on for a
     *        workspace (the transport's own check). A workspace with it off is
     *        neither offered nor chosen, or every call would fail there.
     */
    public function __construct(
        private readonly PDO $db,
        private readonly ?\Closure $mcpEnabled = null,
    ) {}

    /**
     * The person's workspaces such an app may work in: active memberships, not
     * the system tenant, with MCP on; of those, only the ones they picked for
     * the app when they picked some ($only).
     *
     * @param list<int>|null $only
     * @return list<array{id: int, name: string, slug: ?string}>
     */
    public function available(int $profileId, ?array $only = null): array
    {
        $workspaces = OAuthWorkspacesHandler::workspacesOf($this->db, $profileId);
        return array_values(array_filter(
            $workspaces,
            fn (array $workspace): bool => $workspace['id'] > 0
                && ($only === null || in_array($workspace['id'], $only, true))
                && ($this->mcpEnabled === null || ($this->mcpEnabled)($workspace['id'])),
        ));
    }

    /**
     * One workspace by its id, to name it. Says nothing about who may work
     * there: only for a principal already verified for it.
     *
     * @return array{id: int, name: string, slug: ?string}|null
     */
    public function named(int $tenantId): ?array
    {
        if ($tenantId <= 0) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT name, slug FROM tenants WHERE id = ?');
        $stmt->execute([$tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $slug = $row['slug'] ?? null;
        return ['id' => $tenantId, 'name' => (string) $row['name'], 'slug' => is_string($slug) && $slug !== '' ? $slug : null];
    }

    /**
     * The workspace the person last chose for this app, if they may still work
     * in it; null when they never chose, or when the last choice is no longer
     * available (the app must then choose again, never fall back silently to an
     * older choice).
     *
     * @param list<array{id: int, name: string, slug: ?string}>|null $available
     */
    public function current(int $profileId, string $clientKey, ?array $available = null): ?int
    {
        // Bound to the tenants the person has a membership in, whatever its status: the newest choice decides, and is then checked against an active one
        $stmt = $this->db->prepare(
            "SELECT tenant_id FROM mcp_workspace_choices
             WHERE profile_id = ? AND client_key = ?
               AND tenant_id IN (SELECT tenant_id FROM memberships WHERE profile_id = ? AND tenant_id <> 0)
             ORDER BY chosen_us DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$profileId, $clientKey, $profileId]);
        $tenantId = $stmt->fetchColumn();
        if ($tenantId === false) {
            return null;
        }
        $tenantId = (int) $tenantId;
        foreach ($available ?? $this->available($profileId) as $workspace) {
            if ($workspace['id'] === $tenantId) {
                return $tenantId;
            }
        }
        return null;
    }

    /**
     * Remember the person's choice for this app. The caller has checked that it
     * is one of {@see available()}.
     */
    public function choose(int $profileId, string $clientKey, int $tenantId): void
    {
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('The system workspace cannot be chosen.');
        }
        $now = self::nowMicros();
        $this->db->prepare(
            'INSERT INTO mcp_workspace_choices (tenant_id, profile_id, client_key, chosen_us) VALUES (?, ?, ?, ?)
             ON CONFLICT (tenant_id, profile_id, client_key) DO NOTHING'
        )->execute([$tenantId, $profileId, $clientKey, $now]);
        $this->db->prepare(
            'UPDATE mcp_workspace_choices SET chosen_us = ? WHERE tenant_id = ? AND profile_id = ? AND client_key = ?'
        )->execute([$now, $tenantId, $profileId, $clientKey]);
    }

    /**
     * Which app a choice belongs to: the token's client (RFC 9068 `client_id`,
     * else `azp`), hashed to a fixed width. A token naming no client shares one
     * choice across such tokens.
     *
     * @param array<string, mixed> $claims
     */
    public static function clientKeyOf(array $claims): string
    {
        $client = $claims['client_id'] ?? $claims['azp'] ?? null;
        return hash('sha256', is_string($client) && $client !== '' ? $client : '-');
    }

    private static function nowMicros(): int
    {
        return (int) floor(microtime(true) * 1_000_000);
    }
}
