<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Bookings`: one row per appointment (WHIT-1554, design section 43 §4.2).
 *
 * Gated on `calendar:read`, the permission of the calendar, which shows every
 * person's bookings. The customer is named and linked to their contact; their
 * email, phone and note are not in the feed (§5.5). `attended` is true for an
 * attended booking, false for a no-show, and empty until marked. Times are
 * UTC; the tool shows them in its own zone.
 */
final class BookingsDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Bookings';
    }

    public function entityType(): string
    {
        return 'Booking';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::CALENDAR_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Bookings', 'ar' => 'الحجوزات'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Booking', 'الحجز', 'b.id'),
            FeedColumn::int('service_id', 'Service', 'الخدمة', 'b.service_id', true),
            FeedColumn::string('service_name', 'Service name', 'اسم الخدمة'),
            FeedColumn::int('staff_id', 'With', 'مع', 'b.profile_id', true),
            FeedColumn::string('staff_name', 'With (name)', 'مع (الاسم)'),
            FeedColumn::int('contact_id', 'Customer', 'العميل', 'b.contact_id', true),
            FeedColumn::string('customer_name', 'Customer name', 'اسم العميل'),
            FeedColumn::dateTime('starts_at', 'Starts', 'يبدأ', 'b.starts_at', true),
            FeedColumn::dateTime('ends_at', 'Ends', 'ينتهي'),
            FeedColumn::string('status', 'Status', 'الحالة', 'b.status', true),
            FeedColumn::string('source', 'Booked through', 'طريقة الحجز', 'b.source', true),
            FeedColumn::string('attendance', 'Attendance', 'الحضور', 'b.attendance', true),
            FeedColumn::boolean('attended', 'Attended', 'حضر'),
            FeedColumn::string('currency', 'Currency', 'العملة', 'b.currency', true),
            FeedColumn::decimal('price', 'Price', 'السعر'),
            FeedColumn::int('room_id', 'Room', 'الغرفة', 'b.room_id', true),
            FeedColumn::dateTime('checked_in_at', 'Checked in', 'وقت تسجيل الوصول'),
            FeedColumn::string('cancelled_by', 'Cancelled by', 'ألغاه'),
            FeedColumn::dateTime('cancelled_at', 'Cancelled', 'وقت الإلغاء', 'b.cancelled_at', true),
            FeedColumn::dateTime('created_at', 'Booked', 'وقت الحجز', 'b.created_at', true),
            FeedColumn::changed('b.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT b.id AS __key, b.updated_at AS __changed, b.id, b.service_id, s.name AS service_name, b.profile_id,
                       p.display_name AS staff_name, b.contact_id, b.customer_name, b.starts_at, b.ends_at, b.status, b.source,
                       b.attendance, b.currency, b.price_minor, b.room_id, b.checked_in_at, b.cancelled_by, b.cancelled_at,
                       b.created_at
                  FROM calendar_bookings b
                  LEFT JOIN calendar_services s ON s.id = b.service_id AND s.tenant_id = b.tenant_id
                  LEFT JOIN profiles p ON p.id = b.profile_id
                 WHERE b.tenant_id = :tenant_id';
    }

    protected function present(array $row): array
    {
        $currency = is_string($row['currency']) ? trim($row['currency']) : null;
        $attendance = self::text($row['attendance']);

        return [
            'id' => (int) $row['id'],
            'service_id' => self::int($row['service_id']),
            'service_name' => self::serviceName($row['service_name']),
            'staff_id' => self::int($row['profile_id']),
            'staff_name' => self::text($row['staff_name']),
            'contact_id' => self::int($row['contact_id']),
            'customer_name' => self::text($row['customer_name']),
            'starts_at' => self::timestamp($row['starts_at']),
            'ends_at' => self::timestamp($row['ends_at']),
            'status' => self::text($row['status']),
            'source' => self::text($row['source']),
            'attendance' => $attendance,
            'attended' => match ($attendance) {
                'attended' => true,
                'no_show' => false,
                default => null,
            },
            'currency' => $currency,
            'price' => self::money($row['price_minor'], $currency),
            'room_id' => self::int($row['room_id']),
            'checked_in_at' => self::timestamp($row['checked_in_at']),
            'cancelled_by' => self::text($row['cancelled_by']),
            'cancelled_at' => self::timestamp($row['cancelled_at']),
            'created_at' => self::timestamp($row['created_at']),
        ];
    }

    /** A service's name is stored as `{"en": …, "ar": …}` or as plain text; the feed answers the English one. */
    private static function serviceName(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            foreach (['en', 'ar'] as $language) {
                if (isset($decoded[$language]) && is_string($decoded[$language]) && $decoded[$language] !== '') {
                    return $decoded[$language];
                }
            }

            return null;
        }

        return $value;
    }
}
