<?php

declare(strict_types=1);

namespace Whity\Core\ApiKeys;

use PDO;
use Whity\Core\Keys\KeySecret;

/**
 * API keys: how another program calls the API (WHIT-1497, design section 46 §3).
 *
 * - A personal key acts as the person who made it. A service key acts as a
 *   service account ({@see ServiceAccounts}) and outlives whoever made it.
 *   `profile_id` is who the key acts as in both cases, and the key has their
 *   permissions at the time of each call, narrowed by its scopes
 *   ({@see ApiKeyScopes}); never a copy made with the key.
 * - Only the key's hash is stored ({@see KeySecret}); the key itself is
 *   returned once, by {@see create()}.
 *
 * TENANT-OWNED. Every statement binds `tenant_id`, except {@see findBySecret()},
 * which is how a call with no workspace yet finds the key that names one.
 */
final class ApiKeys
{
    public const PREFIX = 'wak_';
    public const PERSONAL = 'personal';
    public const SERVICE = 'service';
    public const KINDS = [self::PERSONAL, self::SERVICE];

    private const COLUMNS = 'k.id, k.tenant_id, k.profile_id, k.kind, k.created_by, k.name, k.prefix, k.scopes, k.expires_at,
        k.last_used_at, k.last_used_agent, k.revoked_at, k.created_at, p.display_name AS acts_as, c.display_name AS made_by,
        r.display_name AS revoked_by_name';
    private const JOINS = 'LEFT JOIN profiles p ON p.id = k.profile_id
        LEFT JOIN profiles c ON c.id = k.created_by
        LEFT JOIN profiles r ON r.id = k.revoked_by';

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly PDO $pdo, private readonly ?\Closure $clock = null)
    {
    }

    /**
     * Makes a key and returns it with its secret, the only time the secret exists.
     *
     * @param array<string, string> $scopes area => read|write
     * @return array{key: array<string, mixed>, secret: string}
     */
    public function create(int $tenantId, int $actsAs, string $kind, int $madeBy, string $name, array $scopes, string $expiry): array
    {
        $now = $this->now();
        $expiresAt = KeySecret::expiresAt($expiry, $now);
        $secret = KeySecret::make(self::PREFIX);
        $stmt = $this->pdo->prepare(
            'INSERT INTO api_keys (tenant_id, profile_id, kind, created_by, name, key_hash, prefix, scopes, expires_at, created_at)
             VALUES (:tenant_id, :profile_id, :kind, :created_by, :name, :key_hash, :prefix, :scopes, :expires_at, :created_at)
             RETURNING id'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':profile_id' => $actsAs,
            ':kind' => $kind,
            ':created_by' => $madeBy,
            ':name' => $name,
            ':key_hash' => KeySecret::hash($secret),
            ':prefix' => KeySecret::shown($secret),
            ':scopes' => (string) json_encode($scopes),
            ':expires_at' => $expiresAt?->format('Y-m-d H:i:s'),
            ':created_at' => $now->format('Y-m-d H:i:s'),
        ]);
        $id = (int) $stmt->fetchColumn();

        return ['key' => $this->get($tenantId, $id) ?? throw new \RuntimeException('The key was not saved'), 'secret' => $secret];
    }

    /**
     * The live key a secret names, in any workspace, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findBySecret(string $secret): ?array
    {
        if (!KeySecret::matches(self::PREFIX, $secret)) {
            return null;
        }
        // @tenant-guard-ignore: a call carries a key and nothing else; the key's own row names the workspace, the same shape as a token lookup by its hash
        $stmt = $this->pdo->prepare(
            'SELECT id, tenant_id, profile_id, kind, name, prefix, scopes, expires_at, revoked_at FROM api_keys WHERE key_hash = :key_hash'
        );
        $stmt->execute([':key_hash' => KeySecret::hash($secret)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['revoked_at'] !== null) {
            return null;
        }
        if ($row['expires_at'] !== null && (string) $row['expires_at'] <= $this->now()->format('Y-m-d H:i:s')) {
            return null;
        }

        return $this->shape($row);
    }

    /**
     * Keys in a workspace, live ones first and newest first: the ones one person
     * made, or everyone's.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId, ?int $madeBy, string $today): array
    {
        $sql = 'SELECT ' . self::COLUMNS . ', COALESCE(u.calls, 0) AS calls_today
                  FROM api_keys k ' . self::JOINS . '
                  LEFT JOIN api_key_usage_daily u ON u.api_key_id = k.id AND u.tenant_id = k.tenant_id AND u.day = :today
                 WHERE k.tenant_id = :tenant_id';
        $params = [':tenant_id' => $tenantId, ':today' => $today];
        if ($madeBy !== null) {
            $sql .= " AND k.kind = 'personal' AND k.profile_id = :made_by";
            $params[':made_by'] = $madeBy;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY k.revoked_at IS NOT NULL, k.id DESC');
        $stmt->execute($params);

        return array_values(array_map(fn (array $r): array => $this->shape($r), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<string, mixed>|null */
    public function get(int $tenantId, int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM api_keys k ' . self::JOINS . ' WHERE k.tenant_id = :tenant_id AND k.id = :id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->shape($row) : null;
    }

    public function rename(int $tenantId, int $id, string $name): bool
    {
        $stmt = $this->pdo->prepare('UPDATE api_keys SET name = :name WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':name' => $name, ':tenant_id' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** Revokes a key for good. False when it was already revoked or is not this workspace's. */
    public function revoke(int $tenantId, int $id, int $by): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE api_keys SET revoked_at = :at, revoked_by = :by WHERE tenant_id = :tenant_id AND id = :id AND revoked_at IS NULL'
        );
        $stmt->execute([':at' => $this->now()->format('Y-m-d H:i:s'), ':by' => $by, ':tenant_id' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Counts one call against the key's day, and notes when and with what it was
     * last used. Answers whether this was the key's first call that day.
     */
    public function recordUse(int $tenantId, int $id, string $day, ?string $ipHash, ?string $agent): bool
    {
        $upsert = $this->pdo->prepare(
            'INSERT INTO api_key_usage_daily (tenant_id, api_key_id, day, calls) VALUES (:tenant_id, :id, :day, 1)
             ON CONFLICT (api_key_id, day) DO UPDATE SET calls = api_key_usage_daily.calls + 1
             RETURNING calls'
        );
        $upsert->execute([':tenant_id' => $tenantId, ':id' => $id, ':day' => $day]);
        $first = (int) $upsert->fetchColumn() === 1;
        $upsert->closeCursor();

        $touch = $this->pdo->prepare(
            'UPDATE api_keys SET last_used_at = :at, last_used_ip_hash = :ip, last_used_agent = :agent WHERE tenant_id = :tenant_id AND id = :id'
        );
        $touch->execute([
            ':at' => $this->now()->format('Y-m-d H:i:s'),
            ':ip' => $ipHash,
            ':agent' => $agent === null ? null : mb_substr(mb_scrub($agent, 'UTF-8'), 0, 200),
            ':tenant_id' => $tenantId,
            ':id' => $id,
        ]);

        return $first;
    }

    /**
     * Calls per day, oldest first, for the days that had any.
     *
     * @return array<string, int> day => calls
     */
    public function usage(int $tenantId, int $id, string $from): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT day, calls FROM api_key_usage_daily WHERE tenant_id = :tenant_id AND api_key_id = :id AND day >= :from ORDER BY day'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id, ':from' => $from]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[substr((string) $row['day'], 0, 10)] = (int) $row['calls'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shape(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'profile_id' => (int) $row['profile_id'],
            'kind' => (string) $row['kind'],
            'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : null,
            'name' => (string) $row['name'],
            'prefix' => (string) $row['prefix'],
            'scopes' => ApiKeyScopes::parse(json_decode((string) $row['scopes'], true)) ?? [],
            'expires_at' => $row['expires_at'] ?? null,
            'last_used_at' => $row['last_used_at'] ?? null,
            'last_used_agent' => $row['last_used_agent'] ?? null,
            'revoked_at' => $row['revoked_at'] ?? null,
            'revoked_by_name' => $row['revoked_by_name'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'acts_as' => isset($row['acts_as']) ? (string) $row['acts_as'] : null,
            'made_by' => isset($row['made_by']) ? (string) $row['made_by'] : null,
            'calls_today' => isset($row['calls_today']) ? (int) $row['calls_today'] : null,
        ];
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
