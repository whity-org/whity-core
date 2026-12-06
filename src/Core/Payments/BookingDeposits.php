<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use Closure;
use DateTimeImmutable;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Calendar\Deposits;
use Whity\Core\Calendar\Interval;
use Whity\Sdk\Calendar\BookingPaymentStep;
use Whity\Sdk\Calendar\BookingQuote;
use Whity\Sdk\Calendar\PaymentHandoff;
use Whity\Sdk\Calendar\PaymentRequirement;
use Whity\Sdk\Calendar\PendingBooking;
use Whity\Sdk\Payments\CaptureMode;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\PaymentGateway;
use Whity\Sdk\Payments\RefundState;

/**
 * Booking deposits, taken with the gateway the workspace chose (WHIT-1518,
 * design section 45 §7.1, register AP.26, MK.14).
 *
 * Taken when the customer books, or reserved: then the money is taken when they
 * came, missed it or cancelled late, and let go when it is cancelled in time.
 * Letting go moves no money, so it needs nobody's press; a refund always does.
 *
 * A workspace that chose none keeps the payment step a plugin gives
 * ({@see \Whity\Sdk\PluginBookingPaymentInterface}), exactly as it was.
 *
 * @phpstan-import-type Intent from PaymentStore
 */
final class BookingDeposits implements BookingPaymentStep, PaymentSubject
{
    public const SUBJECT = 'booking';

    /**
     * @param Closure(): BookingService $bookings
     * @param (Closure(): DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly PaymentIntents $payments,
        private readonly Gateways $gateways,
        private readonly BookingRepository $rows,
        private readonly Closure $bookings,
        private readonly ?Closure $clock = null,
    ) {
    }

    /** Whether this workspace chose a gateway for its deposits. */
    public function isChosen(int $tenantId): bool
    {
        return $this->gateways->deposits($tenantId) !== null;
    }

    /** This step, when that gateway can take a deposit now. */
    public function step(int $tenantId): ?BookingPaymentStep
    {
        return $this->gateway($tenantId) !== null ? $this : null;
    }

    public function canRefund(int $tenantId): bool
    {
        return $this->gateway($tenantId)?->capabilities($tenantId)->refunds === true;
    }

    // ---- taking it ----

    public function requirement(BookingQuote $quote): ?PaymentRequirement
    {
        $gateway = $this->gateway($quote->tenantId);
        if ($quote->depositMinor === null || $gateway === null || !$gateway->capabilities($quote->tenantId)->accepts($quote->currency, $quote->depositMinor)) {
            return null;
        }

        return new PaymentRequirement($quote->depositMinor, $quote->currency, 'Deposit');
    }

    public function start(PendingBooking $booking, string $returnUrl): PaymentHandoff
    {
        $tenantId = $booking->tenantId;
        $gateway = $this->gateway($tenantId) ?? throw PaymentRejectedException::coded('no_gateway', 'Deposits are not set up.');
        $can = $gateway->capabilities($tenantId);
        // The visit has to be over a day before the reservation runs out.
        $hold = ($this->gateways->deposits($tenantId)['hold'] ?? false) && $can->holds
            && $booking->quote->endsAt < $this->now()->modify('+' . ((int) $can->holdDays - 1) . ' days');
        $row = $this->rows->find($tenantId, $booking->bookingId);
        $intent = $this->payments->create($tenantId, [
            'gateway' => $gateway->key(),
            'amount_minor' => $booking->requirement->amountMinor,
            'currency' => $booking->requirement->currency,
            'capture' => $hold ? CaptureMode::Later : CaptureMode::Now,
            'description' => 'Booking deposit',
            'contact_id' => isset($row['contact_id']) ? (int) $row['contact_id'] : null,
            'subject_type' => self::SUBJECT,
            'subject_id' => $booking->bookingId,
            'email' => $booking->quote->customerEmail !== '' ? $booking->quote->customerEmail : null,
            'return_url' => $returnUrl,
            'cancel_url' => $returnUrl,
            'expires_at' => $booking->holdExpiresAt,
        ], null);
        $this->rows->setPayment($tenantId, $booking->bookingId, $intent['id']);

        return new PaymentHandoff($intent['pay_url'] ?? throw PaymentRejectedException::coded('not_started', 'The gateway gave no page to pay on.', 502));
    }

    // ---- what became of it ----

    public function paid(array $intent): bool
    {
        $bookingId = (int) $intent['subject_id'];

        return ($this->bookings)()->confirmPaid($intent['tenant_id'], $bookingId, $intent['reference'])
            || ($this->rows->find($intent['tenant_id'], $bookingId)['payment_ref'] ?? null) === $intent['reference'];
    }

    public function notPaid(array $intent): void
    {
        ($this->bookings)()->releaseHold($intent['tenant_id'], (int) $intent['subject_id'], 'The deposit was not paid.');
    }

    public function returned(array $intent, ?int $actor, string $ref): void
    {
        $this->rows->markDepositRefunded($intent['tenant_id'], (int) $intent['subject_id'], $actor, $ref);
    }

    public function holdShould(array $intent, DateTimeImmutable $now): ?string
    {
        $row = $this->rows->find($intent['tenant_id'], (int) $intent['subject_id']);

        return match ($row === null ? Deposits::NONE : Deposits::state($row)) {
            Deposits::APPLIED, Deposits::KEPT => self::TAKE,
            // Moved to a later day: taken as agreed before the reservation is lost.
            Deposits::PAID => $intent['capture_by'] !== null && Interval::fromDb($intent['capture_by']) <= $now->modify('+1 day') ? self::TAKE : null,
            Deposits::DUE => null,
            default => self::LET_GO,
        };
    }

    // ---- giving it back ----

    /**
     * A person pressed Refund on the booking. Whatever is left goes back, and
     * the booking is marked by {@see returned()}.
     */
    public function giveBack(int $tenantId, int $bookingId, int $intentId, int $actor, bool $outside): void
    {
        try {
            $intent = $this->payments->get($tenantId, $intentId);
            if ($intent['state'] === IntentState::Authorised) {
                $this->payments->void($tenantId, $intentId, $actor);

                return;
            }
            // The same press twice is the same refund; a press after a refusal is a new one.
            $refund = $this->payments->refund($tenantId, $intentId, null, '', $this->payments->nextRequestKey($tenantId, $intentId, self::SUBJECT . ':' . $bookingId), $actor, $outside);
        } catch (PaymentRejectedException $e) {
            $code = $e->extra['code'] ?? null;
            // 409 asks the person to refund it at the provider and record it here.
            $there = in_array($code, ['refund_outside', 'no_gateway'], true);
            throw new CalendarRejectedException($e->clientMessage, $there ? 409 : ($e->status === 409 ? 422 : $e->status), $there ? ['code' => 'refund_outside'] : $e->extra);
        }
        if ($refund['state'] === RefundState::Pending) {
            throw new CalendarRejectedException('Your payment provider hasn\'t confirmed the refund yet. It finishes by itself; you can follow it on the payment.', 503, ['code' => 'refund_pending']);
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new DateTimeImmutable();
    }

    private function gateway(int $tenantId): ?PaymentGateway
    {
        $chosen = $this->gateways->deposits($tenantId);
        $gateway = $chosen !== null ? $this->gateways->usable($tenantId, $chosen['gateway']) : null;

        // A booking waits minutes for its deposit, so the customer has to be able to pay on the spot.
        return $gateway !== null && $gateway->capabilities($tenantId)->redirect ? $gateway : null;
    }
}
