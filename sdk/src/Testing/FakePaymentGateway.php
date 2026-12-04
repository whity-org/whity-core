<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use DateTimeImmutable;
use Whity\Sdk\Payments\CaptureMode;
use Whity\Sdk\Payments\GatewayCapabilities;
use Whity\Sdk\Payments\GatewayEvent;
use Whity\Sdk\Payments\IntentRef;
use Whity\Sdk\Payments\IntentRequest;
use Whity\Sdk\Payments\IntentResult;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\IntentStatus;
use Whity\Sdk\Payments\PaymentGateway;
use Whity\Sdk\Payments\PaymentGatewayException;
use Whity\Sdk\Payments\RefundResult;
use Whity\Sdk\Payments\RefundState;

/**
 * A card gateway that lives in memory (SDK 1.193), so a plugin's tests take,
 * hold and refund money without an outside service. It keeps the promises
 * {@see PaymentGatewayContractTestCase} asks of a real one, and its
 * notifications are signed.
 *
 * {@see customerPays()} is the customer on the payment page: it answers the
 * notification the provider would send. {@see failNext()} makes the next call
 * fail, before or after the money moved.
 */
final class FakePaymentGateway implements PaymentGateway
{
    public const SIGNATURE = 'X-Fake-Signature';

    /** @var array<string, array{request: IntentRequest, state: IntentState, captured: int, refunded: int}> */
    private array $intents = [];
    /** @var array<string, IntentResult> */
    private array $made = [];
    /** @var array<string, array{args: string, result: RefundResult}> */
    private array $refunds = [];
    private ?PaymentGatewayException $failure = null;
    private bool $failAfter = false;
    private int $next = 1;

    /**
     * Every call that moves or asks for money, such as `refund fake_1 500`.
     *
     * @var list<string>
     */
    public array $calls = [];

    /** @param list<int>|null $workspaces the ones that set it up; null is all of them */
    public function __construct(
        private readonly string $key = 'fake',
        private readonly ?GatewayCapabilities $capabilities = null,
        private readonly ?array $workspaces = null,
        private readonly string $secret = 'fake-signing-secret',
    ) {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): array
    {
        return ['en' => 'Test card', 'ar' => 'بطاقة تجريبية'];
    }

    public function isReady(int $tenantId): bool
    {
        return $this->workspaces === null || in_array($tenantId, $this->workspaces, true);
    }

    public function capabilities(int $tenantId): GatewayCapabilities
    {
        return $this->capabilities ?? new GatewayCapabilities(
            redirect: true,
            cards: true,
            holds: true,
            partialCapture: true,
            refunds: true,
            partialRefund: true,
            holdDays: 7,
        );
    }

    public function createIntent(IntentRequest $request): IntentResult
    {
        if (!$this->isReady($request->tenantId)) {
            throw PaymentGatewayException::notReady('not set up');
        }
        $once = $request->tenantId . ':' . $request->reference;
        $after = $this->failing('create ' . $request->reference);
        if (!isset($this->made[$once])) {
            $ref = $this->key . '_' . $this->next++;
            $this->intents[$ref] = ['request' => $request, 'state' => IntentState::RequiresAction, 'captured' => 0, 'refunded' => 0];
            $this->made[$once] = new IntentResult($ref, IntentState::RequiresAction, 'https://pay.example.com/' . $ref);
        }
        $this->failed($after);

        return $this->made[$once];
    }

    public function capture(IntentRef $intent, int $amountMinor, string $idempotencyKey): IntentStatus
    {
        $now = $this->find($intent);
        $after = $this->failing('capture ' . $intent->gatewayRef . ' ' . $amountMinor);
        if ($now['state'] !== IntentState::Captured) {
            if ($now['state'] !== IntentState::Authorised || $amountMinor > $now['request']->amountMinor) {
                throw PaymentGatewayException::refused('nothing to capture');
            }
            $this->intents[$intent->gatewayRef] = ['state' => IntentState::Captured, 'captured' => $amountMinor] + $now;
        }
        $this->failed($after);

        return $this->status($intent);
    }

    public function void(IntentRef $intent, string $idempotencyKey): IntentStatus
    {
        $now = $this->find($intent);
        $after = $this->failing('void ' . $intent->gatewayRef);
        if ($now['state'] === IntentState::Captured) {
            throw PaymentGatewayException::refused('already taken');
        }
        $this->intents[$intent->gatewayRef] = ['state' => IntentState::Voided] + $now;
        $this->failed($after);

        return $this->status($intent);
    }

    public function refund(IntentRef $intent, int $amountMinor, string $reason, string $idempotencyKey): RefundResult
    {
        $now = $this->find($intent);
        $after = $this->failing('refund ' . $intent->gatewayRef . ' ' . $amountMinor);
        $args = $intent->gatewayRef . ':' . $amountMinor;
        $done = $this->refunds[$idempotencyKey] ?? null;
        if ($done !== null && $done['args'] !== $args) {
            throw PaymentGatewayException::refused('that key was used for another refund');
        }
        if ($done === null) {
            if ($amountMinor <= 0 || $amountMinor > $now['captured'] - $now['refunded']) {
                throw PaymentGatewayException::refused('more than is left');
            }
            $this->intents[$intent->gatewayRef]['refunded'] += $amountMinor;
            $done = ['args' => $args, 'result' => new RefundResult('refund_' . $this->next++, RefundState::Done)];
            $this->refunds[$idempotencyKey] = $done;
        }
        $this->failed($after);

        return $done['result'];
    }

    public function status(IntentRef $intent): IntentStatus
    {
        $now = $this->find($intent);

        return new IntentStatus($now['state'], $now['captured'] > 0 ? $now['captured'] : $now['request']->amountMinor, $now['request']->currency);
    }

    public function receive(int $tenantId, string $rawBody, array $headers): array
    {
        $signature = '';
        foreach ($headers as $name => $value) {
            $signature = strcasecmp($name, self::SIGNATURE) === 0 ? $value : $signature;
        }
        if (!hash_equals($this->sign($tenantId, $rawBody), $signature)) {
            throw PaymentGatewayException::unverified('signature');
        }
        $body = json_decode($rawBody, true);
        if (!is_array($body) || !is_string($body['ref'] ?? null) || !is_string($body['id'] ?? null)) {
            return [];
        }
        $amount = is_int($body['amount'] ?? null) ? $body['amount'] : null;
        $currency = is_string($body['currency'] ?? null) ? $body['currency'] : null;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        if (is_string($body['refund'] ?? null)) {
            return [GatewayEvent::refund($body['id'], $body['ref'], $body['refund'], (int) $amount, (string) $currency, RefundState::from($state))];
        }
        $paid = IntentState::tryFrom($state);
        $captureBy = is_string($body['capture_by'] ?? null) ? new DateTimeImmutable($body['capture_by']) : null;

        return $paid === null ? [] : [GatewayEvent::payment($body['id'], $body['ref'], $paid, $amount, $currency, $captureBy)];
    }

    // ---- the outside world ----

    /**
     * The customer pays. With capture later the money is only reserved.
     *
     * @return array{body: string, headers: array<string, string>} the notification
     */
    public function customerPays(string $gatewayRef, ?int $amountMinor = null, ?string $currency = null): array
    {
        $now = $this->intents[$gatewayRef];
        $request = $now['request'];
        $later = $request->capture === CaptureMode::Later;
        $amount = $amountMinor ?? $request->amountMinor;
        $state = $later ? IntentState::Authorised : IntentState::Captured;
        $this->intents[$gatewayRef] = ['state' => $state, 'captured' => $later ? 0 : $amount] + $now;

        return $this->notification($request->tenantId, [
            'ref' => $gatewayRef,
            'state' => $state->value,
            'amount' => $amount,
            'currency' => $currency ?? $request->currency,
        ] + ($later ? ['capture_by' => gmdate(DATE_ATOM, time() + 7 * 86400)] : []));
    }

    /** @return array{body: string, headers: array<string, string>} */
    public function customerGivesUp(string $gatewayRef, IntentState $state = IntentState::Failed): array
    {
        $now = $this->intents[$gatewayRef];
        $this->intents[$gatewayRef] = ['state' => $state] + $now;

        return $this->notification($now['request']->tenantId, ['ref' => $gatewayRef, 'state' => $state->value]);
    }

    /**
     * Someone refunds it at the provider, not in the app.
     *
     * @return array{body: string, headers: array<string, string>}
     */
    public function refundedAtTheProvider(string $gatewayRef, int $amountMinor): array
    {
        $this->intents[$gatewayRef]['refunded'] += $amountMinor;

        return $this->refundNotification($gatewayRef, 'refund_' . $this->next++, $amountMinor);
    }

    /** @return array{body: string, headers: array<string, string>} */
    public function refundNotification(string $gatewayRef, string $refundRef, int $amountMinor, RefundState $state = RefundState::Done): array
    {
        $request = $this->intents[$gatewayRef]['request'];

        return $this->notification($request->tenantId, [
            'ref' => $gatewayRef, 'refund' => $refundRef, 'amount' => $amountMinor, 'currency' => $request->currency, 'state' => $state->value,
        ]);
    }

    /**
     * A signed notification saying anything at all.
     *
     * @param array<string, mixed> $body
     * @return array{body: string, headers: array<string, string>}
     */
    public function notification(int $tenantId, array $body): array
    {
        $raw = json_encode($body + ['id' => 'event_' . $this->next++], JSON_THROW_ON_ERROR);

        return ['body' => $raw, 'headers' => [self::SIGNATURE => $this->sign($tenantId, $raw)]];
    }

    /** The next call that moves money fails; with `$afterItHappened`, it fails only in telling us. */
    public function failNext(PaymentGatewayException $failure, bool $afterItHappened = false): void
    {
        $this->failure = $failure;
        $this->failAfter = $afterItHappened;
    }

    public function refundedMinor(string $gatewayRef): int
    {
        return $this->intents[$gatewayRef]['refunded'];
    }

    public function capturedMinor(string $gatewayRef): int
    {
        return $this->intents[$gatewayRef]['captured'];
    }

    private function sign(int $tenantId, string $rawBody): string
    {
        return hash_hmac('sha256', $rawBody, $this->secret . ':' . $tenantId);
    }

    /** @return array{request: IntentRequest, state: IntentState, captured: int, refunded: int} */
    private function find(IntentRef $intent): array
    {
        $found = $this->intents[$intent->gatewayRef] ?? null;
        if ($found === null || $found['request']->tenantId !== $intent->tenantId || $found['request']->reference !== $intent->reference) {
            throw PaymentGatewayException::refused('no such payment');
        }

        return $found;
    }

    private function failing(string $call): ?PaymentGatewayException
    {
        $this->calls[] = $call;
        $failure = $this->failure;
        $this->failure = null;
        if ($failure !== null && !$this->failAfter) {
            throw $failure;
        }

        return $failure;
    }

    private function failed(?PaymentGatewayException $after): void
    {
        if ($after !== null) {
            throw $after;
        }
    }
}
