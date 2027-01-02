<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth;

use PDO;
use Whity\Auth\JwtParser;

/**
 * Business logic for MCP token lifecycle: issuance, listing, and revocation.
 *
 * Tokens are long-lived (90 days) HS256 JWTs with type='mcp' and aud='mcp'.
 * Issued JTIs are tracked in `mcp_tokens`; revocation inserts the JTI into
 * the shared `revoked_tokens` table, consistent with access/refresh revocation.
 *
 * After migration 040, mcp_tokens is keyed on profiles.id (profile_id) rather
 * than users.id. Issued tokens carry `profile_id` in their JWT claims.
 * The dual-claim window (session bearer via validateSessionBearerForMcp) is
 * unaffected: session tokens still carry user_id and are resolved by
 * principalIdsFromClaims(), which falls back to profile_id when user_id is
 * absent — so both token shapes keep working through step E.
 *
 * Worker-safe: no static/global state — all state is per-call on the stack.
 */
final class McpTokenService
{
    /** MCP token lifetime: 90 days. */
    public const int TOKEN_LIFETIME_SECONDS = 7_776_000;

    /** How stale last_used_at may get before a call refreshes it. */
    public const int LAST_USED_RESOLUTION_SECONDS = 60;

    public function __construct(
        private readonly PDO $db,
        private readonly JwtParser $jwtParser,
        // WHIT-992: connection events for plugins. Null: none.
        private readonly ?McpConnectionEvents $events = null,
    ) {}

    /**
     * Issue a new MCP token, store its JTI in mcp_tokens, and return the raw JWT.
     *
     * @param string[] $scope         Requested scopes.
     * @param string   $principalKind Principal kind (default 'user').
     * @param string|null $asks       Whether and where a person's own app asks
     *                                before it changes anything, one of
     *                                {@see AskFirst::MODES}; null: not chosen.
     */
    public function issue(
        int $profileId,
        int $tenantId,
        string $name,
        array $scope,
        string $principalKind = 'user',
        ?string $asks = null,
    ): string {
        return $this->mint($profileId, $tenantId, $name, $scope, $principalKind, null, $asks)['token'];
    }

    /**
     * Issue an `ai-agent` credential bound to a workspace agent's assignment
     * (WHIT-816): its toolsets and grant are read from the assignment on
     * every call, and revoking the assignment revokes it.
     *
     * @param string[] $scope
     * @return array{token: string, jti: string}
     */
    public function issueForAssignment(int $profileId, int $tenantId, string $name, array $scope, int $assignmentId): array
    {
        return $this->mint($profileId, $tenantId, $name, $scope, 'ai-agent', $assignmentId);
    }

    /**
     * @param string[] $scope
     * @return array{token: string, jti: string}
     */
    private function mint(int $profileId, int $tenantId, string $name, array $scope, string $principalKind, ?int $assignmentId, ?string $asks = null): array
    {
        // Post-cutover: emit only {profile_id, active_tenant_id} — no legacy tenant_id.
        $token = $this->jwtParser->create([
            'profile_id'       => $profileId,
            'active_tenant_id' => $tenantId,
            'aud'              => 'mcp',
            'principal_kind'   => $principalKind,
            'scope'            => $scope,
            // Bound to the profile's epoch (#2262): a password change, reset or
            // "Sign out other sessions" ends it, like every other credential.
            'token_epoch'      => $this->currentEpoch($profileId),
        ], self::TOKEN_LIFETIME_SECONDS, 'mcp');

        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            throw new \RuntimeException('Failed to re-parse freshly issued MCP token');
        }

        $stmt = $this->db->prepare("
            INSERT INTO mcp_tokens (jti, profile_id, tenant_id, name, principal_kind, scope, expires_at, asks_first, asks_how)
            VALUES (?, ?, ?, ?, ?, ?, ?, " . ($asks !== AskFirst::NEVER ? 'TRUE' : 'FALSE') . ", ?)
        ");
        $stmt->execute([
            $claims['jti'],
            $profileId,
            $tenantId,
            $name,
            $principalKind,
            (string) json_encode($scope, JSON_THROW_ON_ERROR),
            date('Y-m-d H:i:s', (int) $claims['exp']),
            $asks === AskFirst::NEVER ? null : $asks,
        ]);
        if ($assignmentId !== null) {
            $bind = $this->db->prepare('UPDATE mcp_tokens SET agent_assignment_id = ? WHERE jti = ? AND tenant_id = ?');
            $bind->execute([$assignmentId, $claims['jti'], $tenantId]);
        }
        $this->events?->created((string) $claims['jti'], $tenantId);

        return ['token' => $token, 'jti' => (string) $claims['jti']];
    }

    /**
     * The profile's current token epoch. `profiles` is a global identity table
     * (ADR 0005 §1). A missing row reads 0; the validator refuses it anyway.
     */
    private function currentEpoch(int $profileId): int
    {
        $stmt = $this->db->prepare('SELECT token_epoch FROM profiles WHERE id = ? LIMIT 1');
        $stmt->execute([$profileId]);
        $epoch = $stmt->fetchColumn();

        return $epoch === false ? 0 : (int) $epoch;
    }

    /**
     * List active (non-expired, non-revoked) MCP tokens for a profile + tenant.
     *
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $profileId, int $tenantId): array
    {
        $stmt = $this->db->prepare("
            SELECT t.jti, t.name, t.principal_kind, t.scope, t.expires_at, t.created_at, t.last_used_at, t.asks_first, t.asks_how
            FROM   mcp_tokens t
            WHERE  t.profile_id = ?
              AND  t.tenant_id = ?
              AND  t.expires_at > NOW()
              AND  NOT EXISTS (
                       SELECT 1 FROM revoked_tokens r WHERE r.jti = t.jti
                   )
            ORDER BY t.created_at DESC
        ");
        $stmt->execute([$profileId, $tenantId]);

        $rows = $stmt->fetchAll();

        return array_values(array_map(function (array $row): array {
            // An agent follows its grant, so the choice is not its to show (WHIT-1892).
            $row['asks']       = $row['principal_kind'] === 'user' ? AskFirst::modeOf($row['asks_first'], $row['asks_how']) : null;
            $row['asks_first'] = $row['asks'] === null ? null : $row['asks'] !== AskFirst::NEVER;
            unset($row['asks_how']);
            $decoded = json_decode((string) $row['scope'], true);
            $row['scope'] = is_array($decoded) ? $decoded : [];
            return $row;
        }, $rows));
    }

    /**
     * One of the caller's active tokens, or null (WHIT-832).
     *
     * @return array<string, mixed>|null
     */
    public function findActive(string $jti, int $profileId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT t.jti, t.name, t.principal_kind, t.scope, t.expires_at, t.created_at, t.last_used_at, t.asks_first, t.asks_how
            FROM   mcp_tokens t
            WHERE  t.jti = ?
              AND  t.profile_id = ?
              AND  t.tenant_id = ?
              AND  t.expires_at > NOW()
              AND  NOT EXISTS (
                       SELECT 1 FROM revoked_tokens r WHERE r.jti = t.jti
                   )
            LIMIT 1
        ");
        $stmt->execute([$jti, $profileId, $tenantId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        $decoded      = json_decode((string) $row['scope'], true);
        $row['scope'] = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
        return $row;
    }

    /**
     * Store a token's scope (WHIT-832: its grant changed). The validator reads
     * grant entries from here on every call, so the change applies to the
     * token the client already holds.
     *
     * @param list<string> $scope
     */
    public function updateScope(string $jti, int $profileId, int $tenantId, array $scope): void
    {
        $stmt = $this->db->prepare('UPDATE mcp_tokens SET scope = ? WHERE jti = ? AND profile_id = ? AND tenant_id = ?');
        $stmt->execute([json_encode($scope, JSON_THROW_ON_ERROR), $jti, $profileId, $tenantId]);
        if ($stmt->rowCount() === 1) {
            $this->events?->grantChanged($jti, $tenantId, $profileId);
        }
    }

    /**
     * Sets whether, and where, a person's own app asks before it changes anything
     * (WHIT-1892, WHIT-2352). Read on every call, so it applies to the key the app holds.
     *
     * @param AskFirst::CHAT|AskFirst::WHITY|AskFirst::NEVER $mode
     */
    public function setAsks(string $jti, int $profileId, int $tenantId, string $mode): void
    {
        // Not asking leaves where it asked, for when it asks again.
        $never = $mode === AskFirst::NEVER;
        $this->db->prepare('UPDATE mcp_tokens SET ' . ($never ? 'asks_first = FALSE' : 'asks_first = TRUE, asks_how = ?') . " WHERE jti = ? AND profile_id = ? AND tenant_id = ? AND principal_kind = 'user'")
            ->execute([...($never ? [] : [$mode]), $jti, $profileId, $tenantId]);
    }

    /**
     * Record that a token reached the server (WHIT-697).
     *
     * Throttled to one write per token per {@see self::LAST_USED_RESOLUTION_SECONDS}:
     * the column answers "is this app connected / still in use", which a
     * minute's precision answers as well as a millisecond's, and an agent can
     * make dozens of calls a minute. The cutoff is computed here rather than in
     * SQL so the statement is the same on PostgreSQL and SQLite.
     */
    public function recordUse(string $jti, int $tenantId, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        $stmt = $this->db->prepare('
            UPDATE mcp_tokens SET last_used_at = ?
            WHERE  jti = ?
              AND  tenant_id = ?
              AND  (last_used_at IS NULL OR last_used_at < ?)
        ');
        $stmt->execute([
            $now->format('Y-m-d H:i:s'),
            $jti,
            $tenantId,
            $now->modify('-' . self::LAST_USED_RESOLUTION_SECONDS . ' seconds')->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Revoke a token by inserting its JTI into revoked_tokens.
     *
     * Returns false when the JTI does not exist or belongs to a different
     * profile/tenant (authorization guard).
     */
    public function revoke(string $jti, int $profileId, int $tenantId): bool
    {
        // Ownership check: only the issuing profile + tenant can revoke
        $stmt = $this->db->prepare("
            SELECT expires_at FROM mcp_tokens
            WHERE jti = ? AND profile_id = ? AND tenant_id = ?
            LIMIT 1
        ");
        $stmt->execute([$jti, $profileId, $tenantId]);
        $row = $stmt->fetch();

        if ($row === false) {
            return false;
        }

        // Insert into the shared revocation table (idempotent: UNIQUE(jti) already there)
        $stmt = $this->db->prepare("
            INSERT INTO revoked_tokens (jti, expires_at)
            VALUES (?, ?)
            ON CONFLICT (jti) DO NOTHING
        ");
        $stmt->execute([$jti, (string) $row['expires_at']]);
        if ($stmt->rowCount() === 1) {
            $this->events?->revoked($jti, $tenantId, $profileId, McpConnectionEvents::BY_OWNER);
        }

        return true;
    }
}
