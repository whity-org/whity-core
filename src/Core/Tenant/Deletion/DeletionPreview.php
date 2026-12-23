<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use PDO;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Usage\StorageUsage;

/**
 * What an owner sees before they delete a workspace (WHIT-1368, design section
 * 36, 4.6): how much goes, and the bookings that fall inside its last 14 days,
 * which are theirs to handle (MW.11).
 */
final class DeletionPreview
{
    private const BOOKINGS_SHOWN = 20;

    /** name => what is counted. Each names its workspace. */
    private const COUNTS = [
        'members' => "SELECT COUNT(DISTINCT profile_id) FROM memberships WHERE tenant_id = :t AND status = 'active' AND kind = 'member'",
        'contacts' => 'SELECT COUNT(*) FROM contacts WHERE tenant_id = :t',
        'documents' => 'SELECT COUNT(*) FROM documents WHERE tenant_id = :t',
        'conversations' => 'SELECT COUNT(*) FROM conversations WHERE tenant_id = :t',
        'invoices' => 'SELECT COUNT(*) FROM acc_invoices WHERE tenant_id = :t',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{members: int, contacts: int, documents: int, conversations: int, invoices: int, bookings: int, file_bytes: int} */
    public function counts(int $tenantId): array
    {
        $count = function (string $sql) use ($tenantId): int {
            $stmt = $this->db->prepare($sql);
            $stmt->execute([':t' => $tenantId]);

            return (int) $stmt->fetchColumn();
        };

        return [
            'members' => $count(self::COUNTS['members']),
            'contacts' => $count(self::COUNTS['contacts']),
            'documents' => $count(self::COUNTS['documents']),
            'conversations' => $count(self::COUNTS['conversations']),
            'invoices' => $count(self::COUNTS['invoices']),
            'bookings' => $this->toCome($tenantId, null),
            'file_bytes' => StorageUsage::bytes($this->db, $tenantId),
        ];
    }

    /**
     * The bookings from now until the deletion, the first ones in full.
     *
     * @return array{count: int, first: list<array{id: int, starts_at: string, customer_name: string, service_name: array<string, string>}>}
     */
    public function bookingsUntil(int $tenantId, string $until): array
    {
        $stmt = $this->db->prepare(
            'SELECT b.id, b.starts_at, b.customer_name, s.name AS service_name
               FROM calendar_bookings b
               JOIN calendar_services s ON s.id = b.service_id AND s.tenant_id = b.tenant_id
              WHERE b.tenant_id = :t AND b.starts_at > :now AND b.starts_at <= :until AND b.status IN (' . self::live() . ')
              ORDER BY b.starts_at, b.id LIMIT ' . self::BOOKINGS_SHOWN
        );
        $stmt->execute([':t' => $tenantId, ':now' => gmdate('Y-m-d H:i:s'), ':until' => $until]);

        return [
            'count' => $this->toCome($tenantId, $until),
            'first' => array_map(static fn (array $b): array => [
                'id' => (int) $b['id'],
                'starts_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($b['starts_at'] . ' UTC')),
                'customer_name' => (string) $b['customer_name'],
                'service_name' => LocalizedText::decode((string) $b['service_name'], languages: LocalizedText::BILINGUAL),
            ], array_values($stmt->fetchAll(PDO::FETCH_ASSOC))),
        ];
    }

    private function toCome(int $tenantId, ?string $until): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM calendar_bookings WHERE tenant_id = :t AND starts_at > :now AND starts_at <= :until AND status IN (' . self::live() . ')'
        );
        $stmt->execute([':t' => $tenantId, ':now' => gmdate('Y-m-d H:i:s'), ':until' => $until ?? '9999-12-31 00:00:00']);

        return (int) $stmt->fetchColumn();
    }

    private static function live(): string
    {
        return "'" . implode("', '", BookingRepository::LIVE) . "'";
    }
}
