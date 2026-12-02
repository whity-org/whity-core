<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Keys;

use PDO;

/**
 * Feed keys: how Power BI, Excel and other tools sign in to the data feed
 * (WHIT-1470, design section 43 §6, DF.11–DF.14).
 *
 * - A key is `wfk_` and 40 random base32 characters. Only its SHA-256 is
 *   stored, with the first 8 characters to recognise it by; the key itself is
 *   returned once, by {@see create()}, and never again.
 * - A key belongs to one person in one workspace and reads with that person's
 *   permissions at the time of each request, never a copy made with the key.
 * - It may be limited to some datasets (`datasets` is `*` or a list).
 * - It expires after 90 days, a year (the default) or never; never is for
 *   owners and admins only, which the caller of {@see create()} decides.
 *
 * TENANT-OWNED. Every statement binds `tenant_id`, except {@see findBySecret()},
 * which is how a request with no workspace yet finds the key that names one.
 */
final class FeedKeys
{
    public const PREFIX = 'wfk_';
    public const EXPIRY_90_DAYS = '90d';
    public const EXPIRY_1_YEAR = '1y';
    public const EXPIRY_NEVER = 'never';
    public const EXPIRIES = [self::EXPIRY_90_DAYS, self::EXPIRY_1_YEAR, self::EXPIRY_NEVER];
    public const ALL_DATASETS = '*';

    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly PDO $pdo, private readonly ?\Closure $clock = null)
    {
    }

    /** Whether a string has the shape of a feed key (not whether it is one). */
    public static function looksLikeKey(string $value): bool
    {
        return preg_match('/^wfk_[a-z2-7]{40}$/', $value) === 1;
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Makes a key and returns it with its secret, the only time the secret exists.
     *
     * @param list<string>|null $datasets null for every dataset the person may read
     * @return array{key: array<string, mixed>, secret: string}
     */
    public function create(int $tenantId, int $profileId, string $name, ?array $datasets, string $expiry): array
    {
        if (!in_array($expiry, self::EXPIRIES, true)) {
            throw new \InvalidArgumentException('expiry is 90d, 1y or never');
        }
        $secret = self::PREFIX . self::randomBase32(40);
        $now = $this->now();
        $expiresAt = match ($expiry) {
            self::EXPIRY_90_DAYS => $now->modify('+90 days'),
            self::EXPIRY_1_YEAR => $now->modify('+1 year'),
            default => null,
        };
        $stmt = $this->pdo->prepare(
            'INSERT INTO feed_keys (tenant_id, profile_id, name, key_hash, prefix, datasets, expires_at, created_at)
             VALUES (:tenant_id, :profile_id, :name, :key_hash, :prefix, :datasets, :expires_at, :created_at) RETURNING id'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':profile_id' => $profileId,
            ':name' => $name,
            ':key_hash' => self::hash($secret),
            ':prefix' => substr($secret, 0, 8),
            ':datasets' => $datasets === null ? self::ALL_DATASETS : (string) json_encode($datasets),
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
        if (!self::looksLikeKey($secret)) {
            return null;
        }
        // @tenant-guard-ignore: a feed request carries a key and nothing else; the key's own row names the workspace, the same shape as a token lookup by its hash
        $stmt = $this->pdo->prepare(
            'SELECT id, tenant_id, profile_id, name, prefix, datasets, expires_at, last_used_at, revoked_at
               FROM feed_keys WHERE key_hash = :key_hash'
        );
        $stmt->execute([':key_hash' => self::hash($secret)]);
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
     * Keys in a workspace, newest first: one person's, or everyone's (owners).
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId, ?int $profileId, string $today): array
    {
        $sql = 'SELECT k.id, k.tenant_id, k.profile_id, k.name, k.prefix, k.datasets, k.expires_at, k.last_used_at,
                       k.last_used_agent, k.revoked_at, k.created_at, p.display_name AS made_by,
                       COALESCE(u.requests, 0) AS requests_today
                  FROM feed_keys k
                  LEFT JOIN profiles p ON p.id = k.profile_id
                  LEFT JOIN feed_usage_daily u ON u.feed_key_id = k.id AND u.tenant_id = k.tenant_id AND u.day = :today
                 WHERE k.tenant_id = :tenant_id';
        $params = [':tenant_id' => $tenantId, ':today' => $today];
        if ($profileId !== null) {
            $sql .= ' AND k.profile_id = :profile_id';
            $params[':profile_id'] = $profileId;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY k.revoked_at IS NOT NULL, k.id DESC');
        $stmt->execute($params);

        return array_values(array_map(fn (array $r): array => $this->shape($r), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<string, mixed>|null */
    public function get(int $tenantId, int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT k.id, k.tenant_id, k.profile_id, k.name, k.prefix, k.datasets, k.expires_at, k.last_used_at,
                    k.last_used_agent, k.revoked_at, k.revoked_by, k.created_at, p.display_name AS made_by,
                    rp.display_name AS revoked_by_name
               FROM feed_keys k
               LEFT JOIN profiles p ON p.id = k.profile_id
               LEFT JOIN profiles rp ON rp.id = k.revoked_by
              WHERE k.tenant_id = :tenant_id AND k.id = :id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->shape($row) : null;
    }

    public function rename(int $tenantId, int $id, string $name): bool
    {
        $stmt = $this->pdo->prepare('UPDATE feed_keys SET name = :name WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':name' => $name, ':tenant_id' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** Revokes a key for good. False when it was already revoked or is not this workspace's. */
    public function revoke(int $tenantId, int $id, int $by): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE feed_keys SET revoked_at = :at, revoked_by = :by WHERE tenant_id = :tenant_id AND id = :id AND revoked_at IS NULL'
        );
        $stmt->execute([':at' => $this->now()->format('Y-m-d H:i:s'), ':by' => $by, ':tenant_id' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Counts one request and its rows against the key's day, and notes who
     * used it last. Answers whether this was the key's first use that day.
     */
    public function recordUse(int $tenantId, int $id, string $day, int $rows, ?string $ipHash, ?string $agent): bool
    {
        $existing = $this->pdo->prepare('SELECT requests FROM feed_usage_daily WHERE tenant_id = :tenant_id AND feed_key_id = :id AND day = :day');
        $existing->execute([':tenant_id' => $tenantId, ':id' => $id, ':day' => $day]);
        $first = $existing->fetchColumn() === false;
        $existing->closeCursor();

        $upsert = $this->pdo->prepare(
            'INSERT INTO feed_usage_daily (tenant_id, feed_key_id, day, requests, row_count)
             VALUES (:tenant_id, :id, :day, 1, :rows)
             ON CONFLICT (feed_key_id, day) DO UPDATE
                SET requests = feed_usage_daily.requests + 1, row_count = feed_usage_daily.row_count + :rows_again'
        );
        $upsert->execute([':tenant_id' => $tenantId, ':id' => $id, ':day' => $day, ':rows' => $rows, ':rows_again' => $rows]);

        $touch = $this->pdo->prepare(
            'UPDATE feed_keys SET last_used_at = :at, last_used_ip_hash = :ip, last_used_agent = :agent WHERE tenant_id = :tenant_id AND id = :id'
        );
        $touch->execute([
            ':at' => $this->now()->format('Y-m-d H:i:s'),
            ':ip' => $ipHash,
            ':agent' => $agent === null ? null : mb_substr($agent, 0, 200),
            ':tenant_id' => $tenantId,
            ':id' => $id,
        ]);

        return $first;
    }

    /**
     * Requests and rows per day, oldest first, for the days that had any.
     *
     * @return list<array{day: string, requests: int, rows: int}>
     */
    public function usage(int $tenantId, int $id, string $from): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT day, requests, row_count FROM feed_usage_daily
              WHERE tenant_id = :tenant_id AND feed_key_id = :id AND day >= :from ORDER BY day'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id, ':from' => $from]);

        return array_values(array_map(static fn (array $r): array => [
            'day' => substr((string) $r['day'], 0, 10),
            'requests' => (int) $r['requests'],
            'rows' => (int) $r['row_count'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shape(array $row): array
    {
        $datasets = (string) ($row['datasets'] ?? self::ALL_DATASETS);
        $list = $datasets === self::ALL_DATASETS ? null : json_decode($datasets, true);

        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'profile_id' => (int) $row['profile_id'],
            'name' => (string) $row['name'],
            'prefix' => (string) $row['prefix'],
            'datasets' => is_array($list) ? array_values(array_filter($list, 'is_string')) : null,
            'expires_at' => $row['expires_at'] ?? null,
            'last_used_at' => $row['last_used_at'] ?? null,
            'last_used_agent' => $row['last_used_agent'] ?? null,
            'revoked_at' => $row['revoked_at'] ?? null,
            'revoked_by_name' => $row['revoked_by_name'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'made_by' => isset($row['made_by']) ? (string) $row['made_by'] : null,
            'requests_today' => isset($row['requests_today']) ? (int) $row['requests_today'] : null,
        ];
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private static function randomBase32(int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, 31)];
        }

        return $out;
    }
}
