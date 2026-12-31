<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\Outcome;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Money\Currency;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\LongWork;
use Whity\Database\QueryLimits;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Payments\CaptureMode;
use Whity\Sdk\Payments\GatewayEvent;
use Whity\Sdk\Payments\IntentRef;
use Whity\Sdk\Payments\IntentRequest;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\IntentStatus;
use Whity\Sdk\Payments\PaymentGateway;
use Whity\Sdk\Payments\PaymentGatewayException;
use Whity\Sdk\Payments\RefundResult;
use Whity\Sdk\Payments\RefundState;

/**
 * A workspace takes money from its customers (WHIT-1518, design section 45
 * §7.1, §7.2, register MK.12 to MK.14, MK.16).
 *
 * The gateway moves the money; everything else is decided here: what may
 * happen next, that it happens once, and who is told. A payment is always
 * changed with its row locked, so two people, or a person and a notification,
 * take turns.
 *
 * - A payment is kept BEFORE the gateway is asked for it, and a refund too. If
 *   the answer never comes, the same request is made again with the same key.
 * - What the provider says it took is checked against what was asked for. A
 *   different amount is kept as it is, and waits for a person.
 * - What a payment is for (a booking) is told after the payment is saved, and
 *   again by {@see sweep()} until it heard.
 *
 * @phpstan-import-type Intent from PaymentStore
 * @phpstan-import-type Refund from PaymentStore
 * @phpstan-type NewPayment array{
 *     gateway: string, amount_minor: int, currency: string, capture?: CaptureMode, description?: string,
 *     contact_id?: ?int, subject_type?: ?string, subject_id?: ?int, email?: ?string,
 *     return_url?: ?string, cancel_url?: ?string, expires_at?: ?DateTimeImmutable
 * }
 */
final class PaymentIntents
{
    /** The payment did what it was for. */
    public const KEPT = 'kept';
    /** It was paid when it was too late for what it was for. */
    public const LATE = 'late';
    /** It was not paid. */
    public const RELEASED = 'released';
    /** It was, and all of it went back. */
    public const RETURNED = 'returned';

    /** Asked again by itself for this long after a refund nobody answered. Providers forget a key after a day. */
    private const RETRY_HOURS = 20;

    /** How long a customer has when nobody said. */
    private const OPEN_DAYS = 7;

    private const OPEN = [IntentState::Created, IntentState::RequiresAction, IntentState::Authorised];
    private const TAKEN = [IntentState::Captured, IntentState::PartlyRefunded, IntentState::Refunded];
    private const OVER = [IntentState::Voided, IntentState::Failed, IntentState::Expired];

    /** @var array<string, PaymentSubject> */
    private array $subjects = [];

    /** @param (Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly PaymentStore $store,
        private readonly Gateways $gateways,
        private readonly ?HookManager $hooks = null,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?Closure $clock = null,
    ) {
    }

    /** What core does when a payment for this is paid, or isn't. */
    public function setSubject(string $type, PaymentSubject $subject): void
    {
        $this->subjects[$type] = $subject;
    }

    /** A subject core itself handles, so nobody else may say a payment is for one. */
    public function isCoreSubject(string $type): bool
    {
        return isset($this->subjects[$type]);
    }

    /** @return Intent */
    public function get(int $tenantId, int $id): array
    {
        return $this->store->find($tenantId, $id) ?? throw PaymentRejectedException::notFound();
    }

    // ---- taking money ----

    /**
     * Ask for the money.
     *
     * @param NewPayment $payment
     * @return Intent with `pay_url` or `instructions` when the customer has something to do
     */
    public function create(int $tenantId, array $payment, ?int $actor): array
    {
        $later = ($payment['capture'] ?? CaptureMode::Now) === CaptureMode::Later;
        $gateway = $this->gateways->usable($tenantId, $payment['gateway'])
            ?? throw PaymentRejectedException::field('gateway', 'This way of paying is not turned on, or not set up.')->because('way_off');
        $can = $gateway->capabilities($tenantId);
        if ($later && !$can->holds) {
            throw PaymentRejectedException::field('capture', 'This way of paying can\'t reserve money and take it later.')->because('cannot_reserve');
        }
        if (!$can->accepts($payment['currency'], $payment['amount_minor'])) {
            throw PaymentRejectedException::field('amount_minor', 'This way of paying doesn\'t take this amount in ' . $payment['currency'] . '.')->because('amount_not_taken', ['currency' => (string) $payment['currency']]);
        }
        if ($can->redirect && ($payment['return_url'] ?? null) === null) {
            throw PaymentRejectedException::field('return_url', 'Say where the customer comes back to after paying.');
        }
        $reference = 'pi_' . bin2hex(random_bytes(12));
        $now = $this->now();
        $expires = $payment['expires_at'] ?? null;
        $until = $expires ?? $now->modify('+' . self::OPEN_DAYS . ' days');
        $description = mb_substr(trim($payment['description'] ?? ''), 0, 200);
        $id = $this->store->db->transaction(function () use ($tenantId, $payment, $later, $reference, $until, $description, $actor, $now): int {
            $id = $this->store->insertIntent([
                'tenant_id' => $tenantId,
                'reference' => $reference,
                'gateway' => $payment['gateway'],
                'subject_type' => $payment['subject_type'] ?? null,
                'subject_id' => $payment['subject_id'] ?? null,
                'contact_id' => $payment['contact_id'] ?? null,
                'description' => $description,
                'amount_minor' => $payment['amount_minor'],
                'currency' => $payment['currency'],
                'capture_mode' => $later ? CaptureMode::Later->value : CaptureMode::Now->value,
                'state' => IntentState::Created->value,
                'expires_at' => $payment['gateway'] === CashGateway::KEY ? null : self::utc($until),
                'created_by_profile_id' => $actor,
                'created_at' => self::utc($now),
                'updated_at' => self::utc($now),
            ]);
            $this->store->happened($this->get($tenantId, $id), IntentState::Created->value, self::utc($now), $payment['amount_minor'], $actor);

            return $id;
        });
        Outcome::done();
        try {
            $result = $gateway->createIntent(new IntentRequest(
                $tenantId,
                $reference,
                $payment['amount_minor'],
                $payment['currency'],
                $later ? CaptureMode::Later : CaptureMode::Now,
                $description,
                $payment['return_url'] ?? null,
                $payment['cancel_url'] ?? null,
                $payment['email'] ?? null,
                $expires,
            ));
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[payments] ' . $gateway->key() . ' could not start a payment', $e);
            // The customer was given nothing to pay with, so nothing can be taken.
            $this->change($tenantId, $id, fn (array $intent): array => $this->moveTo($intent, new IntentStatus(IntentState::Failed), $actor));
            throw PaymentRejectedException::coded('not_started', 'The payment couldn\'t be started. Try again, or check the gateway in its settings.', 502);
        }

        return $this->change($tenantId, $id, function (array $intent) use ($result, $actor, $tenantId): array {
            $kept = [
                'gateway_ref' => $result->gatewayRef,
                'pay_url' => $result->redirectUrl !== null && strlen($result->redirectUrl) <= 2048 ? $result->redirectUrl : null,
                'instructions' => $result->instructions !== [] ? json_encode($result->instructions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            ];
            if ($result->state === IntentState::RequiresAction) {
                $kept['state'] = IntentState::RequiresAction->value;
            }
            $this->store->update($tenantId, $intent['id'], $kept, self::utc($this->now()));
            if ($result->state === IntentState::RequiresAction) {
                return $this->get($tenantId, $intent['id']);
            }
            $paid = in_array($result->state, [IntentState::Authorised, IntentState::Captured], true);

            return $this->moveTo(
                $this->get($tenantId, $intent['id']),
                new IntentStatus($result->state, $paid ? $intent['amount_minor'] : null, $paid ? $intent['currency'] : null, $result->captureBy),
                $actor
            );
        });
    }

    /**
     * Take money that was reserved, or say that cash was paid.
     *
     * @return Intent
     */
    public function capture(int $tenantId, int $id, ?int $amountMinor, ?int $actor): array
    {
        $captured = $this->change($tenantId, $id, function (array $intent) use ($amountMinor, $actor): array {
            if ($intent['state'] !== IntentState::Authorised) {
                throw self::notNow($intent);
            }
            $amount = $amountMinor ?? $intent['amount_minor'];
            if ($amount <= 0 || $amount > $intent['amount_minor']) {
                throw PaymentRejectedException::field('amount_minor', 'Take more than nothing, and no more than was reserved.')->because('take_range');
            }
            $gateway = $this->gateway($intent);
            if ($amount !== $intent['amount_minor'] && !$gateway->capabilities($intent['tenant_id'])->partialCapture) {
                throw PaymentRejectedException::field('amount_minor', 'This way of paying takes all of what was reserved, or none of it.')->because('take_all');
            }
            $ref = self::ref($intent);

            return $this->moveTo($intent, $this->ask(
                $gateway,
                $ref,
                static fn (): IntentStatus => $gateway->capture($ref, $amount, $intent['reference'] . ':capture'),
                [IntentState::Captured],
                'The money wasn\'t taken. Try again, or look at the payment at your provider.'
            ), $actor);
        });
        $this->record('payment.captured', $captured, $actor, ['amount_minor' => $captured['captured_minor']]);

        return $captured;
    }

    /**
     * Let the money go, or stop a payment nobody made yet.
     *
     * @return Intent
     */
    public function void(int $tenantId, int $id, ?int $actor): array
    {
        $voided = $this->change($tenantId, $id, function (array $intent) use ($actor): array {
            if (!in_array($intent['state'], self::OPEN, true) || $intent['gateway_ref'] === null) {
                throw self::notNow($intent);
            }
            $gateway = $this->gateway($intent);
            $ref = self::ref($intent);

            // It may turn out to have been paid a moment ago. Then that is what it is.
            return $this->moveTo($intent, $this->ask(
                $gateway,
                $ref,
                static fn (): IntentStatus => $gateway->void($ref, $intent['reference'] . ':void'),
                [...self::OVER, IntentState::Captured],
                'The payment wasn\'t stopped. Try again, or look at it at your provider.'
            ), $actor);
        });
        if (in_array($voided['state'], self::OVER, true)) {
            $this->record('payment.voided', $voided, $actor, []);
        }

        return $voided;
    }

    /**
     * Ask the provider where a payment is.
     *
     * @return Intent
     */
    public function check(int $tenantId, int $id): array
    {
        $intent = $this->get($tenantId, $id);
        if (!in_array($intent['state'], self::OPEN, true) || $intent['gateway_ref'] === null || $intent['gateway'] === CashGateway::KEY) {
            return $intent;
        }
        try {
            $status = $this->gateway($intent)->status(self::ref($intent));
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[payments] ' . $intent['gateway'] . ' did not say where a payment is', $e);
            throw PaymentRejectedException::coded('not_reached', 'The provider didn\'t answer. Try again in a moment.', 502);
        }

        return $this->change($tenantId, $id, fn (array $now): array => $this->moveTo($now, $status, null));
    }

    /**
     * A person looked at what was wrong and dealt with it.
     *
     * @return Intent
     */
    public function dealtWith(int $tenantId, int $id, int $actor): array
    {
        $was = null;
        $intent = $this->change($tenantId, $id, function (array $intent) use ($tenantId, $actor, &$was): array {
            $was = $intent['problem'];
            if ($was === null) {
                return $intent;
            }
            // A wrong amount was never told to what it is for, and a person has now decided about it.
            $this->store->update($tenantId, $intent['id'], ['problem' => null] + ($intent['outcome'] === null ? ['outcome' => self::LATE] : []), self::utc($this->now()));
            $this->store->happened($intent, 'dealt_with', self::utc($this->now()), null, $actor);

            return $this->get($tenantId, $intent['id']);
        });
        if ($was !== null) {
            $this->record('payment.dealt_with', $intent, $actor, ['problem' => $was]);
        }

        return $intent;
    }

    // ---- giving it back ----

    /** What can still be given back. A refund counts from the moment it is asked for. */
    public function refundable(int $tenantId, int $id): int
    {
        $intent = $this->get($tenantId, $id);

        return $intent['captured_minor'] - self::spoken($this->store->refunds($tenantId, $id));
    }

    /**
     * Give money back the way it came (MK.16). `$requestKey` makes one press one
     * refund: asked again with the same key, it is the same refund, tried again
     * when nobody knows whether it happened. `$outside` only records one made at
     * the provider.
     *
     * @return Refund
     */
    public function refund(int $tenantId, int $id, ?int $amountMinor, string $reason, string $requestKey, ?int $actor, bool $outside = false): array
    {
        if ($requestKey === '' || strlen($requestKey) > 80) {
            throw PaymentRejectedException::field('request_key', 'request_key is up to 80 characters, new for each refund.');
        }
        $refund = $this->store->db->transaction(function () use ($tenantId, $id, $amountMinor, $reason, $requestKey, $actor, $outside): array {
            $intent = $this->store->lock($tenantId, $id) ?? throw PaymentRejectedException::notFound();
            $refunds = $this->store->refunds($tenantId, $id);
            foreach ($refunds as $one) {
                if ($one['request_key'] === $requestKey) {
                    return $one;
                }
            }
            if (!in_array($intent['state'], self::TAKEN, true)) {
                throw self::notNow($intent);
            }
            $left = $intent['captured_minor'] - self::spoken($refunds);
            if ($left <= 0) {
                throw PaymentRejectedException::coded('nothing_left', 'All of it was given back already.');
            }
            $amount = $amountMinor ?? $left;
            if ($amount <= 0 || $amount > $left) {
                throw PaymentRejectedException::field('amount_minor', 'No more than ' . Currency::format($left, $intent['currency']) . ' can be given back.')->because('refund_range', ['amount' => Currency::format($left, $intent['currency'])]);
            }
            if (!$outside) {
                $can = $this->gateway($intent)->capabilities($tenantId);
                if (!$can->refunds) {
                    throw PaymentRejectedException::coded('refund_outside', 'This provider can\'t give money back from here. Do it there, then record it.');
                }
                if ($amount !== $intent['captured_minor'] && !$can->partialRefund) {
                    throw PaymentRejectedException::field('amount_minor', 'This provider gives back all of it or nothing.')->because('refund_all');
                }
            }
            $refundId = $this->store->insertRefund([
                'tenant_id' => $tenantId,
                'intent_id' => $id,
                'amount_minor' => $amount,
                'reason' => mb_substr(trim($reason), 0, 200),
                'by_profile_id' => $actor,
                'request_key' => $requestKey,
                'outside' => $outside,
                'state' => RefundState::Pending->value,
                'created_at' => self::utc($this->now()),
                'updated_at' => self::utc($this->now()),
            ]);

            return $this->refundOf($tenantId, $id, $refundId);
        });
        if ($refund['state'] === RefundState::Pending && $refund['gateway_ref'] === null) {
            $refund = $refund['outside']
                ? $this->refunded($tenantId, $id, $refund['id'], new RefundResult('outside:' . $refund['id']), $actor)
                : $this->askRefund($tenantId, $id, $refund, $actor);
        }
        if ($refund['state'] === RefundState::Failed) {
            throw PaymentRejectedException::coded('refund_failed', 'The provider refused the refund. Nothing was given back. Try again, or do it there and record it.', 502);
        }

        return $refund;
    }

    /**
     * A person looked at the provider and knows what became of a refund nobody
     * answered about.
     *
     * @return Refund
     */
    public function settleRefund(int $tenantId, int $id, int $refundId, bool $happened, int $actor): array
    {
        $refund = $this->refundOf($tenantId, $id, $refundId);
        if ($refund['state'] !== RefundState::Pending) {
            return $refund;
        }

        return $this->refunded($tenantId, $id, $refundId, new RefundResult($refund['gateway_ref'] ?? 'outside:' . $refundId, $happened ? RefundState::Done : RefundState::Failed), $actor);
    }

    /**
     * The key for giving back everything that is left: the same while one is
     * under way, and a new one after a refusal.
     */
    public function nextRequestKey(int $tenantId, int $id, string $for): string
    {
        $over = array_filter($this->store->refunds($tenantId, $id), static fn (array $refund): bool => $refund['state'] !== RefundState::Pending);

        return $for . ':' . (count($over) + 1);
    }

    // ---- what the provider tells us ----

    /**
     * Verify and apply a notification. Everything it says is applied at most
     * once, however often it is sent.
     *
     * @param array<string, string> $headers
     * @return bool whether it was about a payment here
     * @throws PaymentGatewayException `unverified`, or `unreachable` when it has to be sent again
     */
    public function receive(int $tenantId, string $gatewayKey, string $rawBody, array $headers): bool
    {
        $gateway = $this->gateways->get($gatewayKey) ?? throw PaymentGatewayException::unverified('no such gateway');
        $hash = hash('sha256', $rawBody);

        return $this->within($tenantId, function () use ($gateway, $tenantId, $rawBody, $headers, $hash): bool {
            $ours = false;
            foreach ($gateway->receive($tenantId, $rawBody, $headers) as $event) {
                $ours = $this->apply($tenantId, $gateway->key(), $event, $hash) || $ours;
            }

            return $ours;
        });
    }

    private function apply(int $tenantId, string $gateway, GatewayEvent $event, string $hash): bool
    {
        $found = $this->store->db->transaction(fn (): ?array => $this->store->lockByGatewayRef($tenantId, $gateway, $event->gatewayRef));
        if ($found === null) {
            if ($this->store->isAskingNow($tenantId, $gateway, self::utc($this->now()->modify('-10 minutes')))) {
                throw PaymentGatewayException::unreachable('the payment it is about may still be being saved');
            }

            return false;
        }
        $this->change($tenantId, $found['id'], function (array $intent) use ($event, $hash): array {
            $type = $event->state !== null ? 'provider_' . $event->state->value : 'provider_refund';
            if (!$this->store->happened($intent, $type, self::utc($this->now()), $event->amountMinor, null, $event->id, $hash)) {
                return $intent;
            }

            return $event->state !== null
                ? $this->moveTo($intent, new IntentStatus($event->state, $event->amountMinor, $event->currency, $event->captureBy), null)
                : $this->applyRefund($intent, $event);
        });

        return true;
    }

    /**
     * A refund the provider tells us about: one we know, one we asked for and
     * never heard back about, or one made over there.
     *
     * @param Intent $intent
     * @return Intent
     */
    private function applyRefund(array $intent, GatewayEvent $event): array
    {
        if ($event->currency !== $intent['currency'] || $event->refundState === null) {
            return $this->problem($intent, 'currency');
        }
        $refunds = $this->store->refunds($intent['tenant_id'], $intent['id']);
        $match = null;
        foreach ($refunds as $one) {
            if ($one['gateway_ref'] === $event->refundRef) {
                $match = $one;
                break;
            }
            if ($match === null && $one['state'] === RefundState::Pending && $one['gateway_ref'] === null && $one['amount_minor'] === $event->amountMinor) {
                $match = $one;
            }
        }
        if ($match === null) {
            if ($event->refundState === RefundState::Failed) {
                return $intent;
            }
            if ((int) $event->amountMinor > $intent['captured_minor'] - self::spoken($refunds)) {
                return $this->problem($intent, 'refund');
            }
            $id = $this->store->insertRefund([
                'tenant_id' => $intent['tenant_id'],
                'intent_id' => $intent['id'],
                'amount_minor' => (int) $event->amountMinor,
                'request_key' => 'provider:' . hash('sha1', (string) $event->refundRef),
                'outside' => true,
                'state' => RefundState::Pending->value,
                'created_at' => self::utc($this->now()),
                'updated_at' => self::utc($this->now()),
            ]);
            $match = $this->refundOf($intent['tenant_id'], $intent['id'], $id);
        }

        return $this->refundIs($intent, $match, (string) $event->refundRef, $event->refundState, null);
    }

    // ---- what nobody is waiting for ----

    /**
     * Finish what was left: payments that ran out, holds that came to an end,
     * refunds nobody answered about, and whatever a payment is for that hasn't
     * heard yet. Safe to run at any time, and twice.
     *
     * @return int how many payments were looked at
     */
    public function sweep(int $page = 200): int
    {
        $now = $this->now();
        $looked = 0;
        $after = 0;
        do {
            $rows = $this->store->needingAttention($after, self::utc($now->modify('-1 minute')), self::utc($now), self::utc($now->modify('-1 hour')), $page);
            foreach ($rows as $row) {
                $after = $row['id'];
                $looked++;
                try {
                    $this->within($row['tenant_id'], function () use ($row, $now): void {
                        $this->lookAfter($row['tenant_id'], $row['id'], $now);
                    });
                } catch (Throwable $e) {
                    // One that can't be finished now must not stop the others.
                    ScrubbedErrorLog::failure('[payments] could not finish payment ' . $row['id'], $e);
                    $this->store->update($row['tenant_id'], $row['id'], [], self::utc($now));
                }
            }
        } while (count($rows) === $page);

        return $looked;
    }

    private function lookAfter(int $tenantId, int $id, DateTimeImmutable $now): void
    {
        $intent = $this->get($tenantId, $id);
        foreach ($this->store->refunds($tenantId, $id) as $refund) {
            if ($refund['state'] === RefundState::Pending && $refund['gateway_ref'] === null && self::at($refund['created_at']) > $now->modify('-' . self::RETRY_HOURS . ' hours')) {
                $this->askRefund($tenantId, $id, $refund, $refund['by_profile_id']);
            }
        }
        if ($intent['state'] === IntentState::Created) {
            // Nobody was given anything to pay with.
            $this->change($tenantId, $id, fn (array $it): array => $it['state'] === IntentState::Created ? $this->moveTo($it, new IntentStatus(IntentState::Expired), null) : $it);

            return;
        }
        if ($intent['state'] === IntentState::RequiresAction) {
            if ($this->check($tenantId, $id)['state'] === IntentState::RequiresAction) {
                $this->void($tenantId, $id, null);
            }

            return;
        }
        if ($intent['state'] === IntentState::Authorised && $intent['outcome'] === self::KEPT && $intent['problem'] === null) {
            $next = $this->subject($intent)?->holdShould($intent, $now);
            if ($next === PaymentSubject::TAKE) {
                $this->capture($tenantId, $id, null, null);
            } elseif ($next === PaymentSubject::LET_GO) {
                $this->void($tenantId, $id, null);
            } elseif ($intent['capture_by'] !== null && self::at($intent['capture_by']) <= $now) {
                $this->check($tenantId, $id);
            }

            return;
        }
        $this->settle($intent);
    }

    // ---- one change ----

    /**
     * Change a payment with its row locked, and then tell what it is for.
     *
     * @param Closure(Intent): Intent $work
     * @return Intent
     */
    private function change(int $tenantId, int $id, Closure $work): array
    {
        return $this->within($tenantId, function () use ($tenantId, $id, $work): array {
            [$before, $after] = $this->store->db->transaction(function () use ($tenantId, $id, $work): array {
                QueryLimits::duringTransaction($this->store->db->pdo, LongWork::Payments);
                $before = $this->store->lock($tenantId, $id) ?? throw PaymentRejectedException::notFound();
                $after = $work($before);
                foreach (self::news($before, $after) as $event => $payload) {
                    $this->hooks?->dispatchAsync($event . '.async', $payload);
                }

                return [$before, $after];
            });
            foreach (self::news($before, $after) as $event => $payload) {
                try {
                    $this->hooks?->dispatch($event, $payload);
                } catch (Throwable $e) {
                    ScrubbedErrorLog::failure('[payments] a listener on ' . $event . ' failed', $e);
                }
            }

            return $this->settle($after);
        });
    }

    /**
     * Where the provider says it is, when that can follow from where we have it.
     *
     * @param Intent $intent
     * @return Intent
     */
    private function moveTo(array $intent, IntentStatus $to, ?int $by): array
    {
        $now = self::utc($this->now());
        if ($to->state === IntentState::Authorised || $to->state === IntentState::Captured) {
            $taken = $to->state === IntentState::Captured;
            // A reservation that was let go stays so: the news of it can arrive late.
            $from = $taken ? [...self::OPEN, ...self::OVER] : [IntentState::Created, IntentState::RequiresAction, IntentState::Failed, IntentState::Expired];
            if (!in_array($intent['state'], $from, true)) {
                return $intent;
            }
            $right = $to->currency === $intent['currency'];
            $exact = $to->amountMinor === $intent['amount_minor'] || ($intent['state'] === IntentState::Authorised && $taken && $to->amountMinor < $intent['amount_minor']);
            $this->store->update($intent['tenant_id'], $intent['id'], [
                'state' => $to->state->value,
                'captured_minor' => $taken && $right ? (int) $to->amountMinor : 0,
                'capture_by' => !$taken && $to->captureBy !== null ? self::utc($to->captureBy) : null,
                'pay_url' => null,
                'problem' => match (true) {
                    !$right => 'currency',
                    !$exact => 'amount',
                    default => $intent['problem'],
                },
                // One that had failed and was then paid after all starts again.
                'outcome' => in_array($intent['state'], self::OVER, true) ? null : $intent['outcome'],
            ], $now);
            $this->store->happened($intent, $to->state->value, $now, $to->amountMinor, $by);
        } elseif (in_array($to->state, self::OVER, true)) {
            if (!in_array($intent['state'], self::OPEN, true)) {
                return $intent;
            }
            // A reservation someone counted on ran out by itself.
            $lost = $to->state !== IntentState::Voided && $intent['state'] === IntentState::Authorised && $intent['outcome'] === self::KEPT;
            $this->store->update($intent['tenant_id'], $intent['id'], [
                'state' => $to->state->value,
                'capture_by' => null,
                'pay_url' => null,
                'problem' => $lost ? 'hold' : null,
            ], $now);
            $this->store->happened($intent, $to->state->value, $now, null, $by);
        } else {
            return $intent;
        }

        return $this->get($intent['tenant_id'], $intent['id']);
    }

    /**
     * Tell what it is for, once. Kept when that answers; asked again otherwise.
     *
     * @param Intent $intent
     * @return Intent
     */
    private function settle(array $intent): array
    {
        if (in_array($intent['problem'], ['amount', 'currency'], true)) {
            return $intent;
        }
        $paid = in_array($intent['state'], [IntentState::Authorised, IntentState::Captured, IntentState::PartlyRefunded], true);
        $back = in_array($intent['state'], [IntentState::Refunded, IntentState::Voided], true);
        if ($intent['outcome'] === null && ($paid || $back || in_array($intent['state'], self::OVER, true))) {
            try {
                $subject = $this->subject($intent);
                if ($paid) {
                    $outcome = $subject === null || $subject->paid($intent) ? self::KEPT : self::LATE;
                } else {
                    $subject?->notPaid($intent);
                    $outcome = self::RELEASED;
                }
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[payments] payment ' . $intent['id'] . ' could not be settled yet', $e);

                return $intent;
            }
            $late = $outcome === self::LATE;
            $this->store->update($intent['tenant_id'], $intent['id'], ['outcome' => $outcome] + ($late ? ['problem' => 'late'] : []), self::utc($this->now()));
            $intent = $this->get($intent['tenant_id'], $intent['id']);
            if ($late && $intent['state'] === IntentState::Authorised) {
                // Nothing was taken yet, so nobody has to decide anything.
                try {
                    $intent = $this->void($intent['tenant_id'], $intent['id'], null);
                    if ($intent['state'] === IntentState::Voided) {
                        $this->store->update($intent['tenant_id'], $intent['id'], ['problem' => null], self::utc($this->now()));
                        $intent = $this->get($intent['tenant_id'], $intent['id']);
                    }
                } catch (PaymentRejectedException) {
                    return $intent;
                }
            }
        }
        if ($intent['outcome'] === self::KEPT && $back) {
            $refunds = $this->store->refunds($intent['tenant_id'], $intent['id']);
            $last = $refunds === [] ? null : $refunds[count($refunds) - 1];
            try {
                $this->subject($intent)?->returned($intent, $last['by_profile_id'] ?? null, $last['gateway_ref'] ?? $intent['reference']);
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[payments] payment ' . $intent['id'] . ' went back, and what it was for has not heard yet', $e);

                return $intent;
            }
            $this->store->update($intent['tenant_id'], $intent['id'], ['outcome' => self::RETURNED], self::utc($this->now()));
            $intent = $this->get($intent['tenant_id'], $intent['id']);
        }

        return $intent;
    }

    // ---- refunds, inside ----

    /**
     * @param Refund $refund
     * @return Refund
     */
    private function askRefund(int $tenantId, int $id, array $refund, ?int $actor): array
    {
        $intent = $this->get($tenantId, $id);
        if (self::at($refund['created_at']) <= $this->now()->modify('-' . self::RETRY_HOURS . ' hours')) {
            throw PaymentRejectedException::coded('refund_unknown', 'It is too long ago to ask again. Look at your provider, then say here whether it happened.');
        }
        Outcome::done();
        try {
            $result = $this->gateway($intent)->refund(self::ref($intent), $refund['amount_minor'], $refund['reason'], $intent['reference'] . ':refund:' . $refund['id']);
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[payments] ' . $intent['gateway'] . ' did not refund', $e);
            if (!$e instanceof PaymentGatewayException || $e->mayHaveHappened()) {
                // It may have happened, so the money stays spoken for and the same refund is asked for again.
                return $refund;
            }
            $result = new RefundResult('refused:' . $refund['id'], RefundState::Failed);
        }

        return $this->refunded($tenantId, $id, $refund['id'], $result, $actor);
    }

    /** @return Refund */
    private function refunded(int $tenantId, int $id, int $refundId, RefundResult $result, ?int $actor): array
    {
        $intent = $this->change($tenantId, $id, function (array $intent) use ($tenantId, $id, $refundId, $result, $actor): array {
            $refund = $this->refundOf($tenantId, $id, $refundId);

            // A notification may have said so first.
            return $refund['state'] === RefundState::Pending ? $this->refundIs($intent, $refund, $result->gatewayRef, $result->state, $actor) : $intent;
        });
        $refund = $this->refundOf($tenantId, $id, $refundId);
        if ($refund['state'] === RefundState::Done) {
            $this->record('payment.refunded', $intent, $actor, ['amount_minor' => $refund['amount_minor'], 'outside' => $refund['outside'], 'reason' => $refund['reason']]);
        }

        return $refund;
    }

    /**
     * @param Intent $intent
     * @param Refund $refund
     * @return Intent
     */
    private function refundIs(array $intent, array $refund, string $gatewayRef, RefundState $state, ?int $by): array
    {
        if ($refund['state'] === $state && $refund['gateway_ref'] !== null) {
            return $intent;
        }
        if ($refund['state'] === RefundState::Failed) {
            return $intent;
        }
        $now = self::utc($this->now());
        $this->store->updateRefund($intent['tenant_id'], $refund['id'], ['gateway_ref' => $gatewayRef, 'state' => $state->value], $now);
        // Providers can take a refund back days later: the customer's account was closed.
        $undone = $refund['state'] === RefundState::Done && $state === RefundState::Failed;
        $done = $refund['state'] !== RefundState::Done && $state === RefundState::Done;
        if ($done || $undone) {
            $total = $intent['refunded_minor'] + ($done ? 1 : -1) * $refund['amount_minor'];
            $this->store->update($intent['tenant_id'], $intent['id'], [
                'refunded_minor' => $total,
                'state' => match (true) {
                    $total <= 0 => IntentState::Captured->value,
                    $total < $intent['captured_minor'] => IntentState::PartlyRefunded->value,
                    default => IntentState::Refunded->value,
                },
            ] + ($undone ? ['problem' => 'refund'] : ($total >= $intent['captured_minor'] ? ['problem' => null] : [])), $now);
        }
        $this->store->happened($intent, 'refund_' . $state->value, $now, $refund['amount_minor'], $by ?? $refund['by_profile_id']);

        return $this->get($intent['tenant_id'], $intent['id']);
    }

    /** @return Refund */
    private function refundOf(int $tenantId, int $id, int $refundId): array
    {
        foreach ($this->store->refunds($tenantId, $id) as $refund) {
            if ($refund['id'] === $refundId) {
                return $refund;
            }
        }
        throw new PaymentRejectedException('Refund not found', 404);
    }

    /** @param list<Refund> $refunds */
    private static function spoken(array $refunds): int
    {
        return array_sum(array_map(static fn (array $refund): int => $refund['state'] === RefundState::Failed ? 0 : $refund['amount_minor'], $refunds));
    }

    // ---- helpers ----

    /**
     * Ask the gateway for something, and when it doesn't answer, ask what
     * became of it.
     *
     * @param Closure(): IntentStatus $what
     * @param list<IntentState> $expected
     */
    private function ask(PaymentGateway $gateway, IntentRef $ref, Closure $what, array $expected, string $message): IntentStatus
    {
        Outcome::done();
        try {
            $status = $what();
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[payments] ' . $gateway->key() . ' did not do what it was asked', $e);
            try {
                $status = $gateway->status($ref);
            } catch (Throwable) {
                $status = null;
            }
        }
        if ($status === null || !in_array($status->state, $expected, true)) {
            throw PaymentRejectedException::coded('gateway_failed', $message, 502);
        }

        return $status;
    }

    /** @param Intent $intent */
    private function gateway(array $intent): PaymentGateway
    {
        return $this->gateways->get($intent['gateway'])
            ?? throw PaymentRejectedException::coded('no_gateway', 'The plugin this was paid with isn\'t installed any more. Do it at the provider.');
    }

    /** @param Intent $intent */
    private function subject(array $intent): ?PaymentSubject
    {
        return $this->subjects[$intent['subject_type'] ?? ''] ?? null;
    }

    /**
     * @param Intent $intent
     * @return Intent
     */
    private function problem(array $intent, string $problem): array
    {
        $this->store->update($intent['tenant_id'], $intent['id'], ['problem' => $problem], self::utc($this->now()));

        return $this->get($intent['tenant_id'], $intent['id']);
    }

    /**
     * What to tell the rest of the app about a change.
     *
     * @param Intent $before
     * @param Intent $after
     * @return array<string, array<string, mixed>>
     */
    private static function news(array $before, array $after): array
    {
        $about = [
            'id' => $after['id'],
            'tenant_id' => $after['tenant_id'],
            'reference' => $after['reference'],
            'gateway' => $after['gateway'],
            'subject_type' => $after['subject_type'],
            'subject_id' => $after['subject_id'],
            'currency' => $after['currency'],
        ];
        $news = [];
        // One that paid something else than was asked is for a person first.
        $right = !in_array($after['problem'], ['amount', 'currency'], true);
        if ($after['state'] !== $before['state'] && ($right || in_array($after['state'], self::OVER, true))) {
            $news = match ($after['state']) {
                IntentState::Authorised => [Events::PAYMENT_AUTHORISED => $about + ['amount_minor' => $after['amount_minor']]],
                IntentState::Failed, IntentState::Expired => [Events::PAYMENT_FAILED => $about + ['amount_minor' => $after['amount_minor']]],
                IntentState::Captured => $before['captured_minor'] === 0 ? [Events::PAYMENT_CAPTURED => $about + ['amount_minor' => $after['captured_minor']]] : [],
                default => [],
            };
        }
        if ($after['refunded_minor'] > $before['refunded_minor']) {
            $news[Events::PAYMENT_REFUNDED] = $about + ['amount_minor' => $after['refunded_minor'] - $before['refunded_minor']];
        }

        return $news;
    }

    /** @param Intent $intent */
    private static function notNow(array $intent): PaymentRejectedException
    {
        return new PaymentRejectedException(match ($intent['state']) {
            IntentState::Created, IntentState::RequiresAction => 'The customer hasn\'t paid yet.',
            IntentState::Authorised => 'The money is reserved and not taken yet.',
            IntentState::Captured, IntentState::PartlyRefunded => 'The money was taken already.',
            IntentState::Refunded => 'All of it was given back already.',
            default => 'This payment is over, and nothing was taken.',
        }, 409, ['code' => 'state', 'state' => $intent['state']->value]);
    }

    /** @param Intent $intent */
    private static function ref(array $intent): IntentRef
    {
        return new IntentRef($intent['tenant_id'], (string) $intent['gateway_ref'], $intent['reference'], $intent['amount_minor'], $intent['currency']);
    }

    /**
     * @param Intent $intent
     * @param array<string, mixed> $more
     */
    private function record(string $action, array $intent, ?int $actor, array $more): void
    {
        try {
            $this->audit?->record($action, [
                'tenant_id' => $intent['tenant_id'],
                'actor_user_id' => $actor,
                'target_type' => 'payment',
                'target_id' => $intent['id'],
                'metadata' => ['reference' => $intent['reference'], 'gateway' => $intent['gateway'], 'currency' => $intent['currency']] + $more,
            ]);
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[payments] could not audit ' . $action, $e);
        }
    }

    /**
     * Do it in the payment's own workspace: a provider's notification and the
     * sweep come from none.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function within(int $tenantId, Closure $work): mixed
    {
        $was = TenantContext::getTenantId();
        if ($was === $tenantId) {
            return $work();
        }
        TenantContext::reset();
        TenantContext::setTenantId($tenantId, askGate: false);
        try {
            return $work();
        } finally {
            TenantContext::reset();
            if ($was !== null) {
                TenantContext::setTenantId($was, askGate: false);
            }
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function at(string $at): DateTimeImmutable
    {
        return new DateTimeImmutable($at, new DateTimeZone('UTC'));
    }
}
