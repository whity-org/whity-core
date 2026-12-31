<?php

declare(strict_types=1);

namespace Whity\Api;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Branch\BranchRefusedException;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Payments\CashGateway;
use Whity\Core\Payments\Gateways;
use Whity\Core\Payments\PaymentIntents;
use Whity\Core\Payments\PaymentRejectedException;
use Whity\Core\Payments\PaymentStore;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\Validation\Field;
use Whity\Http\Validation\FieldValidator;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Sdk\Payments\CaptureMode;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\PaymentGateway;
use Whity\Sdk\Payments\RefundState;

/**
 * The payments a workspace takes from its customers (WHIT-1518, design section
 * 45 §7.1, §7.6): `/api/payments/intents` and `/api/payments/gateways`.
 *
 * Agents read. Money is asked for, taken and let go by a person or an API key,
 * and given back by a person only.
 *
 * @phpstan-import-type Intent from PaymentStore
 * @phpstan-import-type Refund from PaymentStore
 */
final class PaymentIntentsApiHandler
{
    private const PAGE_MAX = 100;

    /** @param string $base the app's address, without a slash at the end */
    public function __construct(
        private readonly PaymentIntents $payments,
        private readonly PaymentStore $store,
        private readonly Gateways $gateways,
        private readonly ContactRepository $contacts,
        private readonly RoleChecker $roles,
        private readonly string $base,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?BranchAccess $branches = null,
    ) {
    }

    public function list(Request $request): Response
    {
        return $this->run($request, 'list', function (int $tenantId) use ($request): Response {
            $q = self::query($request);
            $number = static fn (string $name): ?int => isset($q[$name]) && ctype_digit($q[$name]) ? (int) $q[$name] : null;
            $filter = array_filter([
                'state' => IntentState::tryFrom($q['state'] ?? '')?->value,
                'gateway' => ($q['gateway'] ?? '') !== '' ? $q['gateway'] : null,
                'subject_type' => ($q['subject_type'] ?? '') !== '' ? $q['subject_type'] : null,
                'subject_id' => $number('subject_id'),
                'contact_id' => $number('contact_id'),
                'q' => trim($q['q'] ?? ''),
                'problem' => ($q['problem'] ?? '') === '1' ? true : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '');
            $limit = max(1, min(self::PAGE_MAX, $number('limit') ?? 25));
            $offset = $number('offset') ?? 0;
            $found = $this->store->list($tenantId, $filter, $limit, $offset);
            $labels = $this->gateways->labels();

            return Response::json([
                'data' => array_map(fn (array $row): array => $this->present(PaymentStore::intent($row), (string) $row['customer'], $labels), $found['rows']),
                'meta' => ['total' => $found['total'], 'limit' => $limit, 'offset' => $offset],
            ]);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, 'show', fn (int $tenantId): Response => $this->whole($tenantId, (int) $params['id']));
    }

    public function create(Request $request): Response
    {
        return $this->run($request, 'create', function (int $tenantId, ?int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $gateway = $body['gateway'] ?? null;
            $amount = $body['amount_minor'] ?? null;
            $currency = $body['currency'] ?? null;
            $capture = CaptureMode::tryFrom(is_string($body['capture'] ?? null) ? $body['capture'] : CaptureMode::Now->value);
            if (!is_string($gateway) || $gateway === '') {
                throw PaymentRejectedException::field('gateway', 'Choose how the customer pays.')->because('way_missing');
            }
            if (!is_int($amount) || $amount <= 0) {
                throw PaymentRejectedException::field('amount_minor', 'The amount is a whole number of minor units above 0 (JOD 5.000 is 5000, $12.50 is 1250).')->because('amount_missing');
            }
            if (!is_string($currency) || preg_match('/^[A-Za-z]{3}$/', $currency) !== 1) {
                throw PaymentRejectedException::field('currency', 'The currency is a three-letter code such as JOD.')->because('currency_missing');
            }
            if ($capture === null) {
                throw PaymentRejectedException::field('capture', 'capture is now or later.');
            }
            $contactId = $body['contact_id'] ?? null;
            $contact = is_int($contactId) ? $this->contacts->find($tenantId, $contactId) : null;
            if ($contactId !== null && $contact === null) {
                throw PaymentRejectedException::field('contact_id', 'This contact isn\'t in your workspace.')->because('contact_gone');
            }
            [$subjectType, $subjectId] = $this->subject($body);
            $email = self::text($body, 'email', 255) ?? (is_string($contact['email'] ?? null) && $contact['email'] !== '' ? $contact['email'] : null);
            if ($email !== null && !FieldValidator::check(['email' => $email], ['email' => Field::email()])->ok()) {
                throw PaymentRejectedException::field('email', 'This isn\'t an email address.');
            }
            $intent = $this->payments->create($tenantId, [
                'gateway' => $gateway,
                'amount_minor' => $amount,
                'currency' => strtoupper($currency),
                'capture' => $capture,
                'description' => self::text($body, 'description', 200) ?? '',
                'contact_id' => is_int($contactId) ? $contactId : null,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'email' => $email,
                'return_url' => self::address($body, 'return_url') ?? ($this->base !== '' ? $this->base . '/paid' : null),
                'cancel_url' => self::address($body, 'cancel_url'),
                'expires_at' => self::when($body, 'expires_at'),
            ], $actor);

            return $this->whole($tenantId, $intent['id'], 201);
        }, true);
    }

    /** @param array<string, string> $params */
    public function capture(Request $request, array $params): Response
    {
        return $this->run($request, 'capture', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $this->payments->capture($tenantId, (int) $params['id'], self::amount(JsonBody::parsed($request)), $actor);

            return $this->whole($tenantId, (int) $params['id']);
        }, true);
    }

    /** @param array<string, string> $params */
    public function void(Request $request, array $params): Response
    {
        return $this->run($request, 'void', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->payments->void($tenantId, (int) $params['id'], $actor);

            return $this->whole($tenantId, (int) $params['id']);
        }, true);
    }

    /** @param array<string, string> $params */
    public function check(Request $request, array $params): Response
    {
        return $this->run($request, 'check', function (int $tenantId) use ($params): Response {
            $this->payments->check($tenantId, (int) $params['id']);

            return $this->whole($tenantId, (int) $params['id']);
        }, true);
    }

    /** @param array<string, string> $params */
    public function dealtWith(Request $request, array $params): Response
    {
        return $this->run($request, 'dealt with', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->payments->dealtWith($tenantId, (int) $params['id'], self::person($actor));

            return $this->whole($tenantId, (int) $params['id']);
        }, true);
    }

    /** @param array<string, string> $params */
    public function refund(Request $request, array $params): Response
    {
        return $this->run($request, 'refund', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $person = self::person($actor);
            $body = JsonBody::parsed($request);
            $key = $body['request_key'] ?? null;
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) !== 1) {
                throw PaymentRejectedException::field('request_key', 'request_key is 8 to 64 letters, digits, - or _: new for each refund, and the same when you send it again.');
            }
            $refund = $this->payments->refund(
                $tenantId,
                (int) $params['id'],
                self::amount($body),
                self::text($body, 'reason', 200) ?? '',
                'person:' . $key,
                $person,
                ($body['outside'] ?? false) === true,
            );

            return $this->whole($tenantId, (int) $params['id'], $refund['state'] === RefundState::Pending ? 202 : 201);
        }, true);
    }

    /** @param array<string, string> $params */
    public function settleRefund(Request $request, array $params): Response
    {
        return $this->run($request, 'settle refund', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $person = self::person($actor);
            $happened = JsonBody::parsed($request)['happened'] ?? null;
            if (!is_bool($happened)) {
                throw PaymentRejectedException::field('happened', 'happened is true when the money went back, and false when it didn\'t.');
            }
            $this->payments->settleRefund($tenantId, (int) $params['id'], (int) $params['refund'], $happened, $person);

            return $this->whole($tenantId, (int) $params['id']);
        }, true);
    }

    // ---- gateways ----

    public function gateways(Request $request): Response
    {
        return $this->run($request, 'gateways', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => array_map(
                fn (PaymentGateway $gateway): array => $this->presentGateway($tenantId, $gateway, $this->maySet($tenantId, $actor, $request) ? ODataFeedHandler::origin($request) : null),
                $this->gateways->offered($tenantId)
            ),
        ]));
    }

    /** @param array<string, string> $params */
    public function updateGateway(Request $request, array $params): Response
    {
        return $this->run($request, 'gateway settings', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $person = self::person($actor);
            $key = $params['gateway'];
            $gateway = $this->gateways->isOffered($tenantId, $key) ? $this->gateways->get($key) : null;
            if ($gateway === null) {
                return Response::error('There is no such way of paying here.', 404);
            }
            $body = JsonBody::parsed($request);
            if (array_key_exists('enabled', $body)) {
                if (!is_bool($body['enabled'])) {
                    throw PaymentRejectedException::field('enabled', 'enabled is true or false.');
                }
                if ($body['enabled'] && !$gateway->isReady($tenantId)) {
                    throw PaymentRejectedException::coded('not_ready', 'Set it up in its plugin first.');
                }
                $this->gateways->turn($tenantId, $key, $body['enabled']);
            }
            if (array_key_exists('deposits', $body)) {
                $deposits = $body['deposits'];
                if (!in_array($deposits, [null, 'now', 'hold'], true)) {
                    throw PaymentRejectedException::field('deposits', 'deposits is now, hold, or null for none.');
                }
                $can = $gateway->capabilities($tenantId);
                if ($deposits !== null && (!$can->redirect || $this->gateways->usable($tenantId, $key) === null)) {
                    throw PaymentRejectedException::field('deposits', 'Turn it on first. It also needs a page where the customer can pay on the spot.')->because('deposits_need');
                }
                if ($deposits === 'hold' && !$can->holds) {
                    throw PaymentRejectedException::field('deposits', 'This way of paying can\'t reserve money and take it later.')->because('cannot_reserve');
                }
                $this->gateways->setDeposits($tenantId, $key, $deposits);
            }
            $this->audit?->record('payment.settings_changed', [
                'tenant_id' => $tenantId,
                'actor_user_id' => $person,
                'target_type' => 'payment_gateway',
                'target_id' => null,
                'metadata' => ['gateway' => $key] + array_intersect_key($body, ['enabled' => true, 'deposits' => true]),
            ]);

            return Response::json(['data' => $this->presentGateway($tenantId, $gateway, ODataFeedHandler::origin($request))]);
        }, true);
    }

    // ---- helpers ----

    private function whole(int $tenantId, int $id, int $status = 200): Response
    {
        $intent = $this->payments->get($tenantId, $id);
        $refunds = $this->store->refunds($tenantId, $id);

        return Response::json(['data' => $this->present($intent, $this->store->customerOf($tenantId, $id), $this->gateways->labels()) + [
            'pay_url' => $intent['pay_url'],
            'instructions' => (object) $intent['instructions'],
            'can' => $this->can($intent, $refunds),
            'refunds' => array_map(static fn (array $refund): array => [
                'id' => $refund['id'],
                'amount_minor' => $refund['amount_minor'],
                'reason' => $refund['reason'],
                'state' => $refund['state']->value,
                'outside' => $refund['outside'],
                'by' => $refund['by_name'],
                'gateway_ref' => $refund['gateway_ref'],
                'created_at' => PaymentStore::toApi($refund['created_at']),
            ], $refunds),
            'events' => $this->store->events($tenantId, $id),
        ]], $status);
    }

    /**
     * @param Intent $intent
     * @param array<string, array<string, string>> $labels
     * @return array<string, mixed>
     */
    private function present(array $intent, string $customer, array $labels): array
    {
        $at = static fn (?string $value): ?string => $value === null ? null : PaymentStore::toApi($value);

        return [
            'id' => $intent['id'],
            'reference' => $intent['reference'],
            'gateway' => $intent['gateway'],
            'gateway_label' => $labels[$intent['gateway']] ?? ['en' => $intent['gateway'], 'ar' => $intent['gateway']],
            'gateway_ref' => $intent['gateway_ref'],
            'subject_type' => $intent['subject_type'],
            'subject_id' => $intent['subject_id'],
            'contact_id' => $intent['contact_id'],
            'customer' => $customer,
            'description' => $intent['description'],
            'amount_minor' => $intent['amount_minor'],
            'captured_minor' => $intent['captured_minor'],
            'refunded_minor' => $intent['refunded_minor'],
            'currency' => $intent['currency'],
            'capture' => $intent['capture_mode'],
            'state' => $intent['state']->value,
            'problem' => $intent['problem'],
            'capture_by' => $at($intent['capture_by']),
            'expires_at' => $at($intent['expires_at']),
            'created_at' => PaymentStore::toApi($intent['created_at']),
        ];
    }

    /**
     * What is possible now, whoever asks.
     *
     * @param Intent $intent
     * @param list<Refund> $refunds
     * @return array<string, mixed>
     */
    private function can(array $intent, array $refunds): array
    {
        $can = $this->gateways->get($intent['gateway'])?->capabilities($intent['tenant_id']);
        $left = $this->payments->refundable($intent['tenant_id'], $intent['id']);

        return [
            'capture' => $can !== null && $intent['state'] === IntentState::Authorised,
            'capture_part' => $can !== null && $can->partialCapture && $intent['state'] === IntentState::Authorised,
            'void' => $can !== null && in_array($intent['state'], [IntentState::RequiresAction, IntentState::Authorised], true),
            'check' => $can !== null && $intent['gateway'] !== CashGateway::KEY && in_array($intent['state'], [IntentState::RequiresAction, IntentState::Authorised], true),
            'refund_minor' => max(0, $left),
            'refund_here' => $can !== null && $can->refunds,
            'refund_part' => $can === null || !$can->refunds || $can->partialRefund,
        ];
    }

    /** @return array<string, mixed> */
    private function presentGateway(int $tenantId, PaymentGateway $gateway, ?string $origin): array
    {
        $key = $gateway->key();
        $can = $gateway->capabilities($tenantId);

        return [
            'key' => $key,
            'label' => $gateway->label(),
            'enabled' => $this->gateways->isOn($tenantId, $key),
            'ready' => $gateway->isReady($tenantId),
            'deposits' => $this->gateways->depositsOf($tenantId, $key),
            'webhook_url' => $origin !== null && $key !== CashGateway::KEY && !$can->ownNotifications
                ? $origin . '/api/v1/webhooks/payments/' . $key . '?key=' . $this->gateways->webhookKey($tenantId, $key)
                : null,
            'can' => [
                'redirect' => $can->redirect,
                'push_payment' => $can->pushPayment,
                'holds' => $can->holds,
                'hold_days' => $can->holdDays,
                'partial_capture' => $can->partialCapture,
                'refunds' => $can->refunds,
                'partial_refund' => $can->partialRefund,
                'currencies' => $can->currencies,
            ],
        ];
    }

    private function maySet(int $tenantId, ?int $profileId, Request $request): bool
    {
        return $profileId !== null && !self::isAgent($request) && ActiveApiKey::current() === null
            && $this->roles->hasPermissionForProfile($profileId, CorePermissions::PAYMENTS_SETTINGS, $tenantId);
    }

    /**
     * What the payment is for. Core's own subjects are core's to say.
     *
     * @param array<array-key, mixed> $body
     * @return array{0: ?string, 1: ?int}
     */
    private function subject(array $body): array
    {
        $type = $body['subject_type'] ?? null;
        $id = $body['subject_id'] ?? null;
        if ($type === null && $id === null) {
            return [null, null];
        }
        if (!is_string($type) || preg_match('/^[a-z][a-z0-9_.:-]{1,39}$/', $type) !== 1 || !is_int($id) || $id <= 0) {
            throw PaymentRejectedException::field('subject_type', 'subject_type is a short lowercase name and subject_id its number.');
        }
        if ($this->payments->isCoreSubject($type)) {
            throw PaymentRejectedException::field('subject_type', 'Whity makes the payments for a ' . $type . ' itself.')->because('made_by_whity');
        }

        return [$type, $id];
    }

    /** @param array<array-key, mixed> $body */
    private static function amount(array $body): ?int
    {
        $amount = $body['amount_minor'] ?? null;
        if ($amount !== null && !is_int($amount)) {
            throw PaymentRejectedException::field('amount_minor', 'amount_minor is a whole number of minor units, or leave it out for all of it.');
        }

        return $amount;
    }

    /** @param array<array-key, mixed> $body */
    private static function text(array $body, string $field, int $max): ?string
    {
        $value = $body[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || mb_strlen($value) > $max) {
            throw PaymentRejectedException::field($field, $field . ' is text of up to ' . $max . ' characters.');
        }

        return trim($value);
    }

    /** @param array<array-key, mixed> $body */
    private static function address(array $body, string $field): ?string
    {
        $value = self::text($body, $field, 2000);
        if ($value !== null && (preg_match('#^https?://[^\s]+$#i', $value) !== 1 || filter_var($value, FILTER_VALIDATE_URL) === false)) {
            throw PaymentRejectedException::field($field, $field . ' is a whole web address.');
        }

        return $value;
    }

    /** @param array<array-key, mixed> $body */
    private static function when(array $body, string $field): ?DateTimeImmutable
    {
        $value = self::text($body, $field, 40);
        if ($value === null) {
            return null;
        }
        $at = DateTimeImmutable::createFromFormat(DATE_ATOM, $value);
        if ($at === false || $at <= new DateTimeImmutable()) {
            throw PaymentRejectedException::field($field, $field . ' is a time to come, such as 2026-12-31T18:00:00+00:00.');
        }

        return $at->setTimezone(new DateTimeZone('UTC'));
    }

    private static function person(?int $actor): int
    {
        if ($actor === null || ActiveApiKey::current() !== null) {
            throw new PaymentRejectedException('Only a person can do this.', 403);
        }

        return $actor;
    }

    private static function isAgent(Request $request): bool
    {
        $user = $request->user;

        return McpCallerScope::active() !== null || $request->isAgent()
            || (is_object($user) && (($user->type ?? null) === 'mcp' || ($user->principal_kind ?? null) === McpPrincipal::KIND_AGENT));
    }

    /** @param \Closure(int, ?int): Response $work */
    private function run(Request $request, string $what, \Closure $work, bool $change = false): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId === 0) {
            return Response::error('A workspace is needed for payments', 403);
        }
        if ($change && self::isAgent($request)) {
            return Response::error('Only a person can do this.', 403);
        }
        $user = $request->user;
        try {
            $actor = is_object($user) ? AccountingDb::int($user->profile_id ?? null) : null;
            // A payment online is the company's, with no branch; how customers can pay is not a payment.
            if ($actor !== null && !str_starts_with($what, 'gateway')) {
                $this->branches?->requireAll($tenantId, $actor, match (true) {
                    str_contains($what, 'refund') => CorePermissions::PAYMENTS_REFUND,
                    $change => CorePermissions::PAYMENTS_WRITE,
                    default => CorePermissions::PAYMENTS_READ,
                });
            }

            return $work($tenantId, $actor);
        } catch (PaymentRejectedException | BranchRefusedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[payments] ' . $what . ' failed', $e);

            return Response::error('Something went wrong with the payment. Look at where it is before you try again.', 500);
        }
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $inPath);

        $query = [];
        foreach ($inPath + $_GET as $name => $value) {
            if (is_string($value)) {
                $query[(string) $name] = $value;
            }
        }

        return $query;
    }
}
