<?php

declare(strict_types=1);

namespace Whity\Core\Apps;

use PDO;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Seat\SeatService;

/**
 * What this core tells Whity ID when it asks for the Whity Apps licence (WHIT-1602): how many
 * staff it has and which addresses its apps reach it on.
 *
 * Staff are members, not customers or service accounts, counted as the seat meter counts them
 * ({@see SeatService::STAFF_ONLY}), active only. For the whole installation a person who works in
 * three workspaces is one person.
 */
final class AppsLicenceFacts
{
    private const MAX_HOSTS = 10;

    /** @param list<string> $baseUrls this core's own addresses (FRONTEND_URL, APP_URL, extras) */
    public function __construct(
        private readonly PDO $db,
        private readonly array $baseUrls,
    ) {
    }

    public function staff(?int $tenantId): int
    {
        $sql = 'SELECT COUNT(DISTINCT m.profile_id) FROM memberships m JOIN profiles p ON p.id = m.profile_id
                 WHERE m.status = ? AND ' . SeatService::STAFF_ONLY;
        $args = [MembershipRepository::STATUS_ACTIVE];
        if ($tenantId !== null) {
            $sql .= ' AND m.tenant_id = ?';
            $args[] = $tenantId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);

        return (int) $stmt->fetchColumn();
    }

    /**
     * This core's own addresses, then the workspace's own address (its branding host), or every
     * workspace's for the whole installation; https origins only, at most ten.
     *
     * @return list<string>
     */
    public function hosts(?int $tenantId): array
    {
        $hosts = [];
        foreach ($this->baseUrls as $url) {
            $origin = self::origin($url);
            if ($origin !== null) {
                $hosts[$origin] = true;
            }
        }

        $sql = 'SELECT branding_host FROM tenants WHERE branding_host IS NOT NULL AND branding_host <> \'\'';
        $args = [];
        if ($tenantId !== null) {
            $sql .= ' AND id = ?';
            $args[] = $tenantId;
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY id LIMIT ' . self::MAX_HOSTS);
        $stmt->execute($args);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $host) {
            $origin = self::origin('https://' . (string) $host);
            if ($origin !== null) {
                $hosts[$origin] = true;
            }
        }

        return array_slice(array_keys($hosts), 0, self::MAX_HOSTS);
    }

    /** `https://host[:port]`, or `http://` on this machine; null for anything else. */
    public static function origin(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $loopback = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $loopback)) {
            return null;
        }
        $port = isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80) ? ':' . $parts['port'] : '';

        return $scheme . '://' . $host . $port;
    }
}
