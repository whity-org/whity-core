<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/**
 * A way for a workspace to take money from ITS customers (SDK 1.193, design
 * section 45 §7.1, register MK.12): a card provider, a bank's push payment, or
 * core's own cash. Offer one with
 * {@see \Whity\Sdk\Contribute\PluginPaymentGatewaysInterface}.
 *
 * A gateway TRANSLATES and nothing else. Core keeps the payment, decides who
 * may capture or refund it, makes sure each happens once, and tells the rest of
 * the app. A gateway never writes a core table and never decides that a booking
 * or an order is paid.
 *
 * Every call names the workspace, because the provider's account is the
 * workspace's own. Never fall back to the operator's account.
 *
 * Throw {@see PaymentGatewayException} when something is refused or the
 * provider can't be reached, and say which: core lets a refused refund be asked
 * for again, and keeps one it can't be sure about.
 *
 * Run {@see \Whity\Sdk\Testing\PaymentGatewayContractTestCase} against yours.
 * In the tests of a plugin that uses payments,
 * {@see \Whity\Sdk\Testing\FakePaymentGateway} stands in for the outside
 * service.
 */
interface PaymentGateway
{
    /** Kept with every payment, so it never changes: lowercase letters, digits and `-`, 2 to 40 of them. */
    public function key(): string;

    /**
     * What people read in settings and on a payment, by language: `en` and `ar`.
     *
     * @return array<string, string>
     */
    public function label(): array;

    /** Whether this workspace has set it up, so it can take money now. */
    public function isReady(int $tenantId): bool;

    /** What it can do for this workspace. One plugin may serve several providers. */
    public function capabilities(int $tenantId): GatewayCapabilities;

    /** Ask for the money, or reserve it when the request says capture later. */
    public function createIntent(IntentRequest $request): IntentResult;

    /**
     * Take money that was reserved: all of it, or less where the gateway can.
     * The rest of the reservation is let go.
     */
    public function capture(IntentRef $intent, int $amountMinor, string $idempotencyKey): IntentStatus;

    /** Let a reservation go, or stop a payment nobody has made yet. No money is taken. */
    public function void(IntentRef $intent, string $idempotencyKey): IntentStatus;

    /**
     * Give money back the way it came. The same `$idempotencyKey` must never
     * give it back twice, however often it is called.
     */
    public function refund(IntentRef $intent, int $amountMinor, string $reason, string $idempotencyKey): RefundResult;

    /** What the provider says about it now. */
    public function status(IntentRef $intent): IntentStatus;

    /**
     * Read a notification the provider sent. Check its signature over
     * `$rawBody`, with this workspace's own secret, BEFORE decoding it, and
     * throw {@see PaymentGatewayException::unverified()} when it isn't the
     * provider's. Return nothing for one that isn't about a payment.
     *
     * @param array<string, string> $headers
     * @return list<GatewayEvent>
     */
    public function receive(int $tenantId, string $rawBody, array $headers): array;
}
