<?php

declare(strict_types=1);

namespace Whity\Core\Calendar;

use DateTimeZone;
use PDO;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Payments;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Sdk\Hooks\Events;

/**
 * Make invoice from a booking, with its deposit as a payment (WHIT-1449,
 * design section 39 §9.3, AP.26, MO.1; owner, 28 November 2026).
 *
 * - **The invoice** is a draft sales invoice for the booking's customer,
 *   one line for each service at the price the booking kept, made once
 *   (`external_ref` `booking:{id}`). A person issues it in Money as any other.
 * - **The deposit**, when it is applied (they came, or the visit was
 *   finished), is a received payment: Whity Pay, the provider's reference,
 *   paid on the day it was paid, recorded once (`external_ref`
 *   `booking-deposit:{id}`). It settles the invoice as soon as the invoice
 *   is issued, here or on `accounting.invoice.issued`, so the invoice shows
 *   it as paid and the rest as due. A deposit that was kept or refunded
 *   never goes on the invoice.
 * - **Currency:** invoices and payments are in the books' currency. A
 *   booking in another currency is refused with a plain message until
 *   multi-currency accounting (A7); nothing is converted.
 *
 * No migration: the link is the `external_ref` on both rows.
 */
final class BookingInvoices
{
    public const DEPOSIT_ON_INVOICE = 'on_invoice';
    public const DEPOSIT_WHEN_ISSUED = 'when_issued';
    public const DEPOSIT_CREDIT = 'credit';
    public const DEPOSIT_NOT_YET = 'not_yet';
    public const DEPOSIT_NONE = 'none';

    /** @param \Closure(int): DateTimeZone $zone the workspace's calendar time zone */
    public function __construct(
        private readonly PDO $db,
        private readonly BookingRepository $bookings,
        private readonly ServiceRepository $services,
        private readonly AccountingWorkspace $books,
        private readonly Invoices $invoices,
        private readonly Payments $payments,
        private readonly \Closure $zone,
    ) {
    }

    /** Settle a booking's deposit on its invoice when that invoice is issued. */
    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(Events::ACCOUNTING_INVOICE_ISSUED, function (array $data): array {
            $tenantId = (int) ($data['tenant_id'] ?? 0);
            $invoiceId = (int) ($data['invoice_id'] ?? 0);
            $actor = is_int($data['acting_profile_id'] ?? null) ? $data['acting_profile_id'] : null;
            if ($tenantId > 0 && $invoiceId > 0) {
                try {
                    $this->onIssued($tenantId, $invoiceId, $actor);
                } catch (\Throwable $e) {
                    // The invoice stands; the deposit stays a payment to allocate by hand.
                    \Whity\Core\Log\ScrubbedErrorLog::failure('[calendar] a booking deposit was not settled on its issued invoice', $e);
                }
            }

            return $data;
        });
        // WHIT-1518: a reserved deposit is money only once it is taken, which is after the visit.
        $hooks->listen(Events::PAYMENT_CAPTURED, function (array $data): array {
            $tenantId = (int) ($data['tenant_id'] ?? 0);
            $bookingId = ($data['subject_type'] ?? null) === 'booking' ? (int) ($data['subject_id'] ?? 0) : 0;
            if ($tenantId > 0 && $bookingId > 0) {
                try {
                    $this->onTaken($tenantId, $bookingId);
                } catch (\Throwable $e) {
                    \Whity\Core\Log\ScrubbedErrorLog::failure('[calendar] a booking deposit was not settled on its invoice when it was taken', $e);
                }
            }

            return $data;
        });
    }

    /**
     * The booking's invoice, made now or found, and what happened to its deposit.
     *
     * @return array{invoice: array{id: int, number: ?string, status: string}, repeated: bool, deposit: string}
     */
    public function make(int $tenantId, int $bookingId, int $actor): array
    {
        $booking = $this->bookings->find($tenantId, $bookingId) ?? throw CalendarRejectedException::notFound('Booking');
        if ($booking['status'] !== BookingRepository::STATUS_CONFIRMED) {
            throw new CalendarRejectedException('Only a booking that is going ahead or happened can be invoiced.', 409, ['code' => 'not_invoiceable']);
        }
        $contactId = isset($booking['contact_id']) ? (int) $booking['contact_id'] : 0;
        $name = trim((string) ($booking['customer_name'] ?? ''));
        if ($contactId <= 0 && $name === '') {
            throw new CalendarRejectedException('Link this booking to a customer first, then make its invoice.', 422, ['code' => 'no_customer']);
        }
        $base = (string) $this->books->books($tenantId)['base_currency'];
        $currency = strtoupper(trim((string) $booking['currency']));
        if ($currency !== '' && $currency !== $base) {
            throw new CalendarRejectedException(
                'This booking is in ' . $currency . ' and your books are in ' . $base . '. Invoices in other currencies come later, so make this one by hand.',
                409,
                ['code' => 'other_currency', 'currency' => $currency, 'books_currency' => $base],
            );
        }

        if ($contactId <= 0) {
            $contactId = $this->customerByName($tenantId, $bookingId, $name, $actor);
        }

        try {
            $made = $this->invoices->create($tenantId, $actor, [
                'contact_id' => $contactId,
                'notes' => $this->note($tenantId, $booking),
                'lines' => $this->lines($tenantId, $booking),
            ], ['external_ref' => self::invoiceRef($bookingId)]);
        } catch (AccountingRejectedException $e) {
            // A contact who isn't marked as a customer is the one refusal a person fixes on the contact.
            $extra = ($e->extra['field'] ?? null) === 'contact_id' ? $e->extra + ['code' => 'not_customer'] : $e->extra;
            throw new CalendarRejectedException($e->clientMessage, $e->status, $extra);
        }
        $invoice = $made['invoice'];
        if ($invoice['status'] === 'cancelled') {
            throw new CalendarRejectedException('The invoice made for this booking was cancelled. Make a new one in Money › Invoices.', 409, ['code' => 'invoice_cancelled']);
        }

        return [
            'invoice' => self::summary($invoice),
            'repeated' => $made['repeated'],
            'deposit' => $this->settleDeposit($tenantId, $booking, $invoice, $actor),
        ];
    }

    /**
     * Someone who walked in and gave only a name still pays: they become a
     * customer with that name, and the booking keeps them. Never matched to a
     * contact of the same name, which may be another person's.
     */
    private function customerByName(int $tenantId, int $bookingId, string $name, int $actor): int
    {
        $contactId = (new ContactRepository($this->db))->insert($tenantId, ['name' => mb_substr($name, 0, 200), 'is_customer' => true], $actor);
        $this->db->prepare('UPDATE calendar_bookings SET contact_id = :contact_id WHERE tenant_id = :tenant_id AND id = :id AND contact_id IS NULL')
            ->execute([':contact_id' => $contactId, ':tenant_id' => $tenantId, ':id' => $bookingId]);

        return $contactId;
    }

    /**
     * The booking's invoice, if one was made (and not cancelled).
     *
     * @return array{id: int, number: ?string, status: string}|null
     */
    public function invoiceFor(int $tenantId, int $bookingId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT id, number, status FROM acc_invoices WHERE tenant_id = :tenant_id AND external_ref = :ref AND status <> 'cancelled'"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':ref' => self::invoiceRef($bookingId)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::summary($row) : null;
    }

    /** An issued invoice made from a booking takes its applied deposit. */
    public function onIssued(int $tenantId, int $invoiceId, ?int $actor): void
    {
        $stmt = $this->db->prepare('SELECT external_ref FROM acc_invoices WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $invoiceId]);
        $ref = $stmt->fetchColumn();
        if (!is_string($ref) || preg_match('/^booking:(\d+)$/', $ref, $m) !== 1) {
            return;
        }
        $booking = $this->bookings->find($tenantId, (int) $m[1]);
        if ($booking === null) {
            return;
        }
        $this->settleDeposit($tenantId, $booking, $this->invoices->get($tenantId, $invoiceId), $actor);
    }

    private function onTaken(int $tenantId, int $bookingId): void
    {
        $invoice = $this->invoiceFor($tenantId, $bookingId);
        $booking = $invoice !== null ? $this->bookings->find($tenantId, $bookingId) : null;
        if ($invoice !== null && $booking !== null) {
            $this->settleDeposit($tenantId, $booking, $this->invoices->get($tenantId, $invoice['id']), null);
        }
    }

    /**
     * Record an applied deposit once, and settle the invoice with it when
     * the invoice is open.
     *
     * @param array<string, mixed> $booking a calendar_bookings row
     * @param array<string, mixed> $invoice
     */
    private function settleDeposit(int $tenantId, array $booking, array $invoice, ?int $actor): string
    {
        $state = Deposits::state($booking);
        if ($state === Deposits::NONE || in_array($state, [Deposits::KEPT, Deposits::REFUNDED, Deposits::TO_REFUND, Deposits::NOT_PAID], true)) {
            return self::DEPOSIT_NONE;
        }
        if ($state !== Deposits::APPLIED || ($booking['payment_state'] ?? null) === 'authorised') {
            return self::DEPOSIT_NOT_YET;
        }
        $bookingId = (int) $booking['id'];
        // What was really taken: someone may take or give back only a part of it.
        $taken = (int) ($booking['payment_taken_minor'] ?? $booking['deposit_minor']);
        if ($taken <= 0) {
            return self::DEPOSIT_NONE;
        }
        $paidOn = substr((string) $booking['deposit_paid_at'], 0, 10);
        try {
            $recorded = $this->payments->receive($tenantId, $actor, [
                'contact_id' => (int) $invoice['contact_id'],
                'paid_on' => $paidOn,
                'amount_minor' => $taken,
                'method' => 'whity_pay',
                'reference' => mb_substr(trim((string) ($booking['payment_ref'] ?? '')), 0, 200),
                'notes' => 'Deposit paid online for the booking',
            ], ['external_ref' => 'booking-deposit:' . $bookingId]);
        } catch (AccountingRejectedException $e) {
            throw new CalendarRejectedException($e->clientMessage, $e->status, $e->extra);
        }
        $payment = $recorded['payment'];
        if (!in_array($invoice['status'], Invoices::OPEN, true)) {
            return in_array($invoice['status'], ['draft', 'waiting_approval'], true) ? self::DEPOSIT_WHEN_ISSUED : self::DEPOSIT_CREDIT;
        }
        if ((int) ($payment['unallocated_minor'] ?? 0) <= 0) {
            return self::DEPOSIT_ON_INVOICE;
        }
        try {
            $this->payments->allocate($tenantId, (int) $payment['id'], (int) $invoice['id'], null, $actor);
        } catch (AccountingRejectedException) {
            // More than the invoice owes, or it was settled since: the rest is the customer's credit.
            return self::DEPOSIT_CREDIT;
        }

        return self::DEPOSIT_ON_INVOICE;
    }

    /**
     * One line for each service, at the price the booking kept; the service's
     * item when it has one, so the invoice sells what the price list sells.
     *
     * @param array<string, mixed> $booking
     * @return list<array<string, mixed>>
     */
    private function lines(int $tenantId, array $booking): array
    {
        $parts = $this->bookings->itemsFor($tenantId, [(int) $booking['id']])[(int) $booking['id']] ?? [];
        if ($parts === []) {
            $parts = [['service_id' => $booking['service_id'], 'price_minor' => $booking['price_minor']]];
        }
        $lines = [];
        foreach ($parts as $part) {
            $service = $this->services->find($tenantId, (int) $part['service_id']);
            $names = is_array($service['name'] ?? null) ? array_filter($service['name'], static fn (mixed $v): bool => is_string($v) && trim($v) !== '') : [];
            $name = (string) ($names['en'] ?? (reset($names) ?: ''));
            $line = ['quantity' => '1'];
            if ($part['price_minor'] !== null) {
                $line['unit_price_minor'] = (int) $part['price_minor'];
            }
            $variant = is_int($service['item_id'] ?? null) ? $this->variantOf($tenantId, $service['item_id']) : null;
            if ($variant !== null) {
                // The item's own name and tax, as the price list sells it.
                $line['variant_id'] = $variant;
            } elseif (!isset($line['unit_price_minor'])) {
                throw new CalendarRejectedException('This service has no price, so its invoice can\'t be made from the booking.', 422, ['code' => 'no_price']);
            } else {
                $line['description'] = $name !== '' ? $name : 'Service';
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private function variantOf(int $tenantId, int $itemId): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM inv_variants WHERE tenant_id = :tenant_id AND item_id = :item_id AND archived_at IS NULL ORDER BY sort_order, id LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':item_id' => $itemId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @param array<string, mixed> $booking */
    private function note(int $tenantId, array $booking): string
    {
        $zone = ($this->zone)($tenantId);
        $at = Interval::fromDb((string) $booking['starts_at'])->setTimezone($zone);

        // @date-display-ignore: an invoice note, written once in the workspace's zone with its name.
        return 'Booking on ' . $at->format('Y-m-d H:i') . ' (' . $zone->getName() . ')';
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array{id: int, number: ?string, status: string}
     */
    private static function summary(array $invoice): array
    {
        return [
            'id' => (int) $invoice['id'],
            'number' => is_string($invoice['number'] ?? null) ? $invoice['number'] : null,
            'status' => (string) $invoice['status'],
        ];
    }

    private static function invoiceRef(int $bookingId): string
    {
        return 'booking:' . $bookingId;
    }
}
