<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use Whity\Sdk\Payments\GatewayCapabilities;
use Whity\Sdk\Payments\IntentRef;
use Whity\Sdk\Payments\IntentRequest;
use Whity\Sdk\Payments\IntentResult;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\IntentStatus;
use Whity\Sdk\Payments\PaymentGateway;
use Whity\Sdk\Payments\PaymentGatewayException;
use Whity\Sdk\Payments\RefundResult;

/**
 * Cash (WHIT-1518, design section 45 §7.1, register MK.13): core's own gateway,
 * because it is not an outside service. The customer promises it, so a cash
 * payment starts `authorised`, and is `captured` when whoever took the money
 * marks it paid. Nothing is reserved anywhere, so it can't be chosen where the
 * money has to be held.
 */
final class CashGateway implements PaymentGateway
{
    public const KEY = 'cash';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): array
    {
        return ['en' => 'Cash', 'ar' => 'نقدًا'];
    }

    public function isReady(int $tenantId): bool
    {
        return true;
    }

    public function capabilities(int $tenantId): GatewayCapabilities
    {
        return new GatewayCapabilities(partialCapture: true, refunds: true, partialRefund: true);
    }

    public function createIntent(IntentRequest $request): IntentResult
    {
        return new IntentResult($request->reference, IntentState::Authorised);
    }

    public function capture(IntentRef $intent, int $amountMinor, string $idempotencyKey): IntentStatus
    {
        return new IntentStatus(IntentState::Captured, $amountMinor, $intent->currency);
    }

    public function void(IntentRef $intent, string $idempotencyKey): IntentStatus
    {
        return new IntentStatus(IntentState::Voided);
    }

    public function refund(IntentRef $intent, int $amountMinor, string $reason, string $idempotencyKey): RefundResult
    {
        return new RefundResult('cash:' . $idempotencyKey);
    }

    public function status(IntentRef $intent): IntentStatus
    {
        throw PaymentGatewayException::unsupported('Nobody outside knows about cash');
    }

    public function receive(int $tenantId, string $rawBody, array $headers): array
    {
        throw PaymentGatewayException::unverified('Cash sends no notifications');
    }
}
