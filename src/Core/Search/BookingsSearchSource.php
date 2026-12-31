<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Core\RBAC\CorePermissions;

/**
 * Bookings (WHIT-2300): who comes, for what, and how to reach them. A time
 * that was only held and never booked is left out.
 */
final class BookingsSearchSource extends RecordSource
{
    /** @param \Closure(int): DateTimeZone $zone the workspace's own clock, so the link opens the right day */
    public function __construct(PDO $db, private readonly \Closure $zone)
    {
        parent::__construct($db);
    }

    public function type(): string
    {
        return 'booking';
    }

    public function label(): array
    {
        return ['en' => 'Bookings', 'ar' => 'المواعيد'];
    }

    public function permission(): string
    {
        return CorePermissions::CALENDAR_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        $zone = ($this->zone)($context->tenantId);

        return new SearchableRecords(
            'booking',
            'calendar_bookings b LEFT JOIN calendar_services s ON s.tenant_id = b.tenant_id AND s.id = b.service_id',
            'b.id',
            [
                'customer_name'  => ['b.customer_name', SearchableRecords::TITLE],
                'service'        => ['s.name', SearchableRecords::SUBTITLE, true],
                'customer_email' => ['b.customer_email', SearchableRecords::DETAIL],
                'customer_phone' => ['b.customer_phone', SearchableRecords::DETAIL],
            ],
            "b.tenant_id = :tenant_id AND b.status <> 'expired'",
            [':tenant_id' => $context->tenantId],
            static function (array $row) use ($zone): SearchHit {
                $names = json_decode((string) $row['service'], true);
                $day = (new DateTimeImmutable((string) $row['starts_at'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
                $service = is_array($names) ? ($names['en'] ?? reset($names)) : null;

                return new SearchHit(
                    'booking',
                    (string) $row['id'],
                    (string) $row['customer_name'],
                    is_string($service) && $service !== '' ? $service : null,
                    '/calendar?date=' . $day . '&booking=' . $row['id'],
                );
            },
            also: ['starts_at' => 'b.starts_at'],
            at: 'b.starts_at',
            states: [
                'waiting'   => "b.status IN ('requested', 'pending_payment')",
                'accepted'  => "b.status = 'confirmed'",
                'cancelled' => "b.status = 'cancelled'",
            ],
            links: ['service' => new SearchLink('calendar_services', 'name', 'id', ['b.service_id'])],
            table: ['calendar_bookings', 'b'],
        );
    }
}
