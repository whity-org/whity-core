<?php

declare(strict_types=1);

namespace Whity\Core\Calendar;

use PDO;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Contacts\PhoneNumber;
use Whity\Core\Db\DbBool;

/**
 * Who a booking is billed to, when the person gave only a name at the desk
 * (WHIT-2361). Someone in Contacts with the same name or phone is offered
 * first, and a person says whether it is them: a name alone may be another
 * person's, and a second contact for the same one splits their history. With
 * nobody like them, or when the person says it is someone new, they become a
 * customer with that name and phone, and the booking keeps them.
 *
 * Only the end of a phone is answered: whoever asks may not read Contacts.
 */
final class BookingCustomers
{
    /** How much of a number two ways of writing it share: 0791234567 and +962791234567. */
    private const SAME_DIGITS = 8;
    private const OFFERED = 5;

    private readonly AccountingDb $db;
    private readonly ContactRepository $contacts;

    public function __construct(PDO $pdo)
    {
        $this->db = new AccountingDb($pdo);
        $this->contacts = new ContactRepository($pdo);
    }

    /**
     * The booking's contact, linked now when it had none.
     *
     * @param ?int $chosen the one offered that it is
     * @param bool $new it is none of those offered
     */
    public function resolve(int $tenantId, int $bookingId, int $actor, ?int $chosen = null, bool $new = false): int
    {
        return $this->db->transaction(function () use ($tenantId, $bookingId, $actor, $chosen, $new): int {
            // Held, so two presses at once make one contact.
            $booking = $this->db->one(
                'SELECT contact_id, customer_name, customer_phone FROM calendar_bookings WHERE tenant_id = :tenant_id AND id = :id'
                    . ($this->db->isPostgres() ? ' FOR UPDATE' : ''),
                [':tenant_id' => $tenantId, ':id' => $bookingId]
            ) ?? throw CalendarRejectedException::notFound('Booking');
            if ((int) ($booking['contact_id'] ?? 0) > 0) {
                return (int) $booking['contact_id'];
            }
            $name = trim((string) $booking['customer_name']);
            if ($name === '') {
                throw new CalendarRejectedException('Link this booking to a customer first, then make its invoice.', 422, ['code' => 'no_customer']);
            }
            $phone = trim((string) $booking['customer_phone']);
            $like = $this->like($tenantId, $name, $phone);
            if ($chosen !== null) {
                if (!in_array($chosen, array_column($like, 'id'), true)) {
                    throw new CalendarRejectedException('That contact does not have this customer\'s name or phone.', 422, ['code' => 'not_offered']);
                }
                if (array_column($like, 'is_customer', 'id')[$chosen] === false) {
                    throw new CalendarRejectedException('Mark this contact as a customer on their contact page first.', 422, ['code' => 'not_customer']);
                }
                $contactId = $chosen;
            } elseif ($like !== [] && !$new) {
                throw new CalendarRejectedException('Someone in Contacts has this name or phone. Say whether it is them.', 409, ['code' => 'contact_exists', 'contacts' => $like]);
            } else {
                $number = PhoneNumber::tidy($phone);
                $contactId = $this->contacts->insert($tenantId, [
                    'name' => mb_substr($name, 0, 200),
                    'mobile' => $number['value'] ?? '',
                    'is_customer' => true,
                ], $actor);
            }
            $this->db->run(
                'UPDATE calendar_bookings SET contact_id = :contact_id, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id AND contact_id IS NULL',
                [':contact_id' => $contactId, ':tenant_id' => $tenantId, ':id' => $bookingId]
            );

            return $contactId;
        });
    }

    /**
     * Contacts with this name, or this phone however it is written; the same phone first.
     *
     * @return list<array{id: int, name: string, phone_end: string, same_phone: bool, is_customer: bool}>
     */
    private function like(int $tenantId, string $name, string $phone): array
    {
        $digits = (string) preg_replace('/\D/', '', PhoneNumber::tidy($phone)['value'] ?? '');
        $end = strlen($digits) >= self::SAME_DIGITS ? substr($digits, -self::SAME_DIGITS) : null;
        $params = [':tenant_id' => $tenantId, ':name' => $name];
        if ($end !== null) {
            $params += [':mobile' => '%' . $end, ':phone' => '%' . $end];
        }
        $rows = $this->db->all(
            'SELECT id, name, mobile, phone, is_customer FROM contacts
              WHERE tenant_id = :tenant_id AND archived_at IS NULL
                AND (LOWER(name) = LOWER(:name)' . ($end !== null ? ' OR mobile LIKE :mobile OR phone LIKE :phone' : '') . ')
              ORDER BY id DESC LIMIT 50',
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $numbers = array_values(array_filter([(string) $row['mobile'], (string) $row['phone']], static fn (string $n): bool => $n !== ''));
            $same = $end !== null && array_filter($numbers, static fn (string $n): bool => str_ends_with($n, $end)) !== [];
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'phone_end' => $same ? substr($digits, -4) : substr($numbers[0] ?? '', -4),
                'same_phone' => $same,
                'is_customer' => DbBool::of($row['is_customer']),
            ];
        }
        usort($out, static fn (array $a, array $b): int => $b['same_phone'] <=> $a['same_phone']);

        return array_slice($out, 0, self::OFFERED);
    }
}
