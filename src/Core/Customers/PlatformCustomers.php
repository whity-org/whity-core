<?php

declare(strict_types=1);

namespace Whity\Core\Customers;

use Whity\Core\Db\DbBool;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Platform\OwnedPlatform;

/**
 * A person's place on platforms (WHIT-1593, design section 45 §5.1).
 *
 * A person becomes a platform's customer the first time they become a customer
 * of its owner or of one of its approved vendors ({@see self::joinThrough()}).
 * The row is kept: leaving a vendor does not take them off the platform, and
 * the platform's owner reads its own customers for support (§5.3).
 *
 * Reads for the person bind their own `profile_id`, from the session. Reads for
 * an owner take an {@see OwnedPlatform}, never an id from a request.
 */
final class PlatformCustomers
{
    public function __construct(private readonly InventoryDb $db)
    {
    }

    /**
     * The platform a workspace sells on as an approved vendor, or owns, with its
     * owner; null when it is on none.
     *
     * @return array{platform_id: int, owner_tenant_id: int}|null
     */
    public function platformOf(int $tenantId): ?array
    {
        if ($tenantId <= 0) {
            return null;
        }
        $owned = $this->db->one('SELECT id FROM platforms WHERE owner_tenant_id = :tenant_id', [':tenant_id' => $tenantId]);
        if ($owned !== null) {
            return ['platform_id' => (int) $owned['id'], 'owner_tenant_id' => $tenantId];
        }
        $row = $this->db->one(
            "SELECT v.platform_id, p.owner_tenant_id FROM platform_vendors v JOIN platforms p ON p.id = v.platform_id WHERE v.tenant_id = :tenant_id AND v.status = 'approved'",
            [':tenant_id' => $tenantId]
        );

        return $row === null ? null : ['platform_id' => (int) $row['platform_id'], 'owner_tenant_id' => (int) $row['owner_tenant_id']];
    }

    /**
     * Make the person a customer of the platform the workspace is on, if it is
     * on one. Returns where they joined only when they are NEW there, so a
     * caller tells it once.
     *
     * @return array{platform_id: int, owner_tenant_id: int}|null
     */
    public function joinThrough(int $tenantId, int $profileId): ?array
    {
        $at = $this->platformOf($tenantId);
        if ($at === null || $profileId <= 0) {
            return null;
        }
        $made = $this->db->run(
            'INSERT INTO platform_customers (platform_id, profile_id) VALUES (:platform_id, :profile_id) ON CONFLICT DO NOTHING',
            [':platform_id' => $at['platform_id'], ':profile_id' => $profileId]
        )->rowCount();

        return $made > 0 ? $at : null;
    }

    /** Whether the person is an active customer of the platform. */
    public function isCustomer(int $platformId, int $profileId): bool
    {
        return $this->db->one(
            "SELECT id FROM platform_customers WHERE platform_id = :platform_id AND profile_id = :profile_id AND status = 'active'",
            [':platform_id' => $platformId, ':profile_id' => $profileId]
        ) !== null;
    }

    /**
     * The platforms the person is a customer of, newest first.
     *
     * @return list<array{platform_id: int, name: string, handle: string, owner_tenant_id: int, status: string, joined_at: string, marketing: bool, marketing_since: ?string, share: bool}>
     */
    public function forProfile(int $profileId): array
    {
        // @tenant-guard-ignore: the person's own platforms, bound to the session's profile; a platform's name and its owner's @handle are public (GET /api/public/platforms/{handle})
        $rows = $this->db->all(
            'SELECT c.platform_id, c.status, c.joined_at, c.marketing_consent_at, c.share_consent, p.name, p.owner_tenant_id, o.slug
               FROM platform_customers c
               JOIN platforms p ON p.id = c.platform_id
               JOIN tenants o ON o.id = p.owner_tenant_id
              WHERE c.profile_id = :profile_id
              ORDER BY c.joined_at DESC, c.id DESC',
            [':profile_id' => $profileId]
        );

        return array_map(static fn (array $r): array => [
            'platform_id' => (int) $r['platform_id'],
            'name' => (string) $r['name'],
            'handle' => (string) $r['slug'],
            'owner_tenant_id' => (int) $r['owner_tenant_id'],
            'status' => (string) $r['status'],
            'joined_at' => self::moment($r['joined_at']) ?? '',
            'marketing' => $r['marketing_consent_at'] !== null,
            'marketing_since' => self::moment($r['marketing_consent_at']),
            'share' => DbBool::of($r['share_consent']),
        ], $rows);
    }

    /**
     * The platform's customers, for its owner (§5.3: name and contact details,
     * for support), newest first.
     *
     * @return list<array{profile_id: int, name: string, email: ?string, status: string, joined_at: string, marketing: bool}>
     */
    public function ofPlatform(OwnedPlatform $platform, string $status, int $limit, int $offset): array
    {
        $rows = $this->db->all(
            'SELECT c.profile_id, c.status, c.joined_at, c.marketing_consent_at, pr.display_name
               FROM platform_customers c
               JOIN profiles pr ON pr.id = c.profile_id
              WHERE c.platform_id = :platform_id AND c.status LIKE :status
              ORDER BY c.joined_at DESC, c.id DESC
              LIMIT :limit OFFSET :offset',
            [':platform_id' => $platform->id, ':status' => $status === '' ? '%' : $status, ':limit' => max(1, min(100, $limit)), ':offset' => max(0, $offset)]
        );
        $emails = $this->primaryEmails(array_map(static fn (array $r): int => (int) $r['profile_id'], $rows));

        return array_map(static fn (array $r): array => [
            'profile_id' => (int) $r['profile_id'],
            'name' => (string) $r['display_name'],
            'email' => $emails[(int) $r['profile_id']] ?? null,
            'status' => (string) $r['status'],
            'joined_at' => self::moment($r['joined_at']) ?? '',
            'marketing' => $r['marketing_consent_at'] !== null,
        ], $rows);
    }

    public function countOf(OwnedPlatform $platform, string $status): int
    {
        $row = $this->db->one(
            'SELECT COUNT(*) AS n FROM platform_customers c WHERE c.platform_id = :platform_id AND c.status LIKE :status',
            [':platform_id' => $platform->id, ':status' => $status === '' ? '%' : $status]
        );

        return (int) ($row['n'] ?? 0);
    }

    /**
     * The row, locked until the transaction ends, so two answers to the
     * platform never leave the mirrored columns behind the record.
     */
    public function lock(int $platformId, int $profileId): bool
    {
        return $this->db->one(
            $this->db->isPostgres()
                ? "SELECT id FROM platform_customers WHERE platform_id = :platform_id AND profile_id = :profile_id AND status = 'active' FOR UPDATE"
                : "SELECT id FROM platform_customers WHERE platform_id = :platform_id AND profile_id = :profile_id AND status = 'active'",
            [':platform_id' => $platformId, ':profile_id' => $profileId]
        ) !== null;
    }

    /** Keep what the person last said to the platform on their row. */
    public function mirrorMarketing(int $platformId, int $profileId, ?string $since, string $now): void
    {
        $this->db->run(
            'UPDATE platform_customers SET marketing_consent_at = :since, updated_at = :now WHERE platform_id = :platform_id AND profile_id = :profile_id',
            [':since' => $since, ':now' => $now, ':platform_id' => $platformId, ':profile_id' => $profileId]
        );
    }

    public function mirrorShare(int $platformId, int $profileId, bool $share, string $now): void
    {
        $this->db->run(
            'UPDATE platform_customers SET share_consent = :share, updated_at = :now WHERE platform_id = :platform_id AND profile_id = :profile_id',
            [':share' => $share, ':now' => $now, ':platform_id' => $platformId, ':profile_id' => $profileId]
        );
    }

    /**
     * @param list<int> $profileIds
     * @return array<int, string>
     */
    private function primaryEmails(array $profileIds): array
    {
        $out = [];
        foreach (array_unique($profileIds) as $id) {
            // profile_emails is a sanctioned GLOBAL identity table (ADR 0005); the ids are the platform's own customers, read above.
            $row = $this->db->one(
                'SELECT email FROM profile_emails WHERE profile_id = :profile_id ORDER BY is_primary DESC, verified DESC, id ASC LIMIT 1',
                [':profile_id' => $id]
            );
            if ($row !== null) {
                $out[$id] = (string) $row['email'];
            }
        }

        return $out;
    }

    private static function moment(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $at = date_create_immutable($value, new \DateTimeZone('UTC'));

        return $at === false ? null : $at->format('Y-m-d\TH:i:s\Z');
    }
}
