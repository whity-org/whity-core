<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use DateTimeImmutable;

/**
 * What a payment is for, when core itself has to do something once it is paid
 * (WHIT-1518): a booking today, an order's checkout later. Each method may be
 * called again for the same payment and must then answer the same.
 *
 * @phpstan-import-type Intent from PaymentStore
 */
interface PaymentSubject
{
    public const TAKE = 'take';
    public const LET_GO = 'let_go';

    /**
     * The money is taken, or reserved. False when it can no longer be kept for this.
     *
     * @param Intent $intent
     */
    public function paid(array $intent): bool;

    /**
     * It will not be paid: it failed, ran out or was let go.
     *
     * @param Intent $intent
     */
    public function notPaid(array $intent): void;

    /**
     * It had been paid, and all of it went back: refunded, or a reservation let go.
     *
     * @param Intent $intent
     */
    public function returned(array $intent, ?int $actor, string $ref): void;

    /**
     * What to do with reserved money now: {@see TAKE}, {@see LET_GO}, or null to wait.
     *
     * @param Intent $intent
     */
    public function holdShould(array $intent, DateTimeImmutable $now): ?string;
}
