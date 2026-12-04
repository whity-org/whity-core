<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Events\PublicEvents;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Webhooks\WebhookMessages;
use Whity\Core\Webhooks\WebhookSender;
use Whity\Core\Webhooks\WebhookStore;
use Whity\Http\JsonBody;
use Whity\Sdk\Http\Outbound\AddressPolicy;
use Whity\Sdk\Http\Outbound\HttpFailure;

/**
 * Outgoing webhooks (WHIT-1505, design section 46 §4, §9, CN.7). Every route
 * needs `webhooks:manage`.
 *
 *   GET    /api/connections/webhooks                         the workspace's webhooks
 *   GET    /api/connections/webhooks/events                  the events, each with its schema and an example
 *   POST   /api/connections/webhooks                         make one; its secret is in this answer only
 *   GET    /api/connections/webhooks/{id}                    one, with what it was sent lately
 *   GET    /api/connections/webhooks/{id}/deliveries         more of what it was sent
 *   PATCH  /api/connections/webhooks/{id}                    change it
 *   DELETE /api/connections/webhooks/{id}                    delete it and its log
 *   POST   /api/connections/webhooks/{id}/secret             a new secret; the old one signs too for 3 days
 *   POST   /api/connections/webhooks/{id}/pause, /resume
 *   POST   /api/connections/webhooks/{id}/test               send a test now
 *   POST   /api/connections/webhooks/{id}/deliveries/{delivery}/send   send one again now
 *
 * A webhook sends what its owner may see: whoever made it, or last changed its
 * address, its events or how much it sends. So nobody can point someone else's
 * webhook at an address of their own and be sent what they can't see themselves.
 *
 * Agents may read the state and the log, with the address shortened to its host
 * (the rest of it is often a secret). Only people change anything. API keys
 * reach none of this.
 *
 * @phpstan-import-type Webhook from WebhookStore
 * @phpstan-import-type Delivery from WebhookStore
 */
final class WebhooksApiHandler
{
    private const NAME_MAX = 120;
    private const URL_MAX = 2000;
    private const MOST = 20;
    private const LOG_PAGE = 25;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(
        private readonly WebhookStore $store,
        private readonly WebhookSender $sender,
        private readonly WebhookMessages $messages,
        private readonly AddressPolicy $addresses,
        private readonly RoleChecker $roles,
        private readonly ?SharedStoreInterface $limits = null,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function list(Request $request): Response
    {
        $ctx = $this->context($request, false);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, , $whole] = $ctx;

        return Response::json([
            'data' => array_map(fn (array $w): array => $this->present($w, $whole), $this->store->list($tenantId)),
            'meta' => ['most' => self::MOST],
        ]);
    }

    public function events(Request $request): Response
    {
        $ctx = $this->context($request, false);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId] = $ctx;

        return Response::json(['data' => array_map(
            fn (array $event): array => ['can_choose' => $this->sender->maySee($tenantId, $profileId, $event['name'])] + $event,
            $this->messages->catalogue($tenantId)
        )]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->context($request, true);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId] = $ctx;
        if ($this->store->count($tenantId) >= self::MOST) {
            return Response::error('A workspace can have ' . self::MOST . ' webhooks. Delete one you no longer use first.', 409);
        }
        $wanted = $this->wanted($tenantId, $profileId, JsonBody::parsed($request), null);
        if ($wanted instanceof Response) {
            return $wanted;
        }
        $made = $this->store->create($tenantId, $profileId, $wanted['name'], $wanted['url'], $wanted['events'], $wanted['full_record'], $this->now());
        $this->record('webhook.created', $profileId, $made['webhook'], ['events' => $wanted['events'], 'full_record' => $wanted['full_record']]);

        return Response::json(['data' => $this->present($made['webhook'], true) + ['secret' => $made['secret']]], 201);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->with($request, $params, false, function (array $webhook, int $profileId, bool $whole): Response {
            return Response::json(['data' => $this->present($webhook, $whole) + $this->page($webhook, null)]);
        });
    }

    /** @param array<string, string> $params */
    public function deliveries(Request $request, array $params): Response
    {
        return $this->with($request, $params, false, function (array $webhook) use ($request): Response {
            parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $inPath);
            $before = $_GET['before'] ?? $inPath['before'] ?? null;

            return Response::json(['data' => $this->page($webhook, is_string($before) && ctype_digit($before) ? (int) $before : null)]);
        });
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, function (array $webhook, int $profileId) use ($request): Response {
            $tenantId = $webhook['tenant_id'];
            $wanted = $this->wanted($tenantId, $profileId, JsonBody::parsed($request), $webhook);
            if ($wanted instanceof Response) {
                return $wanted;
            }
            $changed = array_keys(array_filter($wanted, static fn (mixed $value, string $key): bool => $value !== $webhook[$key], ARRAY_FILTER_USE_BOTH));
            if ($changed !== []) {
                // From here it sends what this person may see, unless only its name changed.
                $owner = $changed === ['name'] ? $webhook['profile_id'] : $profileId;
                $this->store->update($tenantId, $webhook['id'], $owner, $wanted['name'], $wanted['url'], $wanted['events'], $wanted['full_record'], $this->now());
            }
            $after = $this->store->get($tenantId, $webhook['id']) ?? $webhook;
            if ($changed !== []) {
                $this->record('webhook.changed', $profileId, $after, ['changed' => $changed, 'events' => $after['events'], 'full_record' => $after['full_record'], 'host_before' => WebhookSender::host($webhook['url'])]);
            }

            return Response::json(['data' => $this->present($after, true)]);
        });
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, function (array $webhook, int $profileId): Response {
            $this->store->delete($webhook['tenant_id'], $webhook['id']);
            $this->record('webhook.deleted', $profileId, $webhook);

            return Response::json(['data' => ['id' => $webhook['id'], 'deleted' => true]]);
        });
    }

    /** @param array<string, string> $params */
    public function replaceSecret(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, function (array $webhook, int $profileId): Response {
            $secret = $this->store->replaceSecret($webhook['tenant_id'], $webhook['id'], $this->now());
            $this->record('webhook.secret_replaced', $profileId, $webhook);

            return Response::json(['data' => $this->present($this->store->get($webhook['tenant_id'], $webhook['id']) ?? $webhook, true) + ['secret' => $secret]]);
        });
    }

    /** @param array<string, string> $params */
    public function pause(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, function (array $webhook, int $profileId): Response {
            if ($this->store->pause($webhook['tenant_id'], $webhook['id'], WebhookStore::PERSON, $this->now())) {
                $this->record('webhook.paused', $profileId, $webhook, ['reason' => WebhookStore::PERSON]);
            }

            return Response::json(['data' => $this->present($this->store->get($webhook['tenant_id'], $webhook['id']) ?? $webhook, true)]);
        });
    }

    /** @param array<string, string> $params */
    public function resume(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, function (array $webhook, int $profileId): Response {
            if ($webhook['status'] !== 'paused') {
                return Response::json(['data' => $this->present($webhook, true)]);
            }
            // One whose owner can't see its records any more goes on as the person resuming it.
            $owner = $this->unseen($webhook['tenant_id'], $webhook['profile_id'], $webhook['events']) === null ? $webhook['profile_id'] : $profileId;
            if ($this->unseen($webhook['tenant_id'], $owner, $webhook['events']) !== null) {
                return Response::error('This webhook is told about things you cannot see yourself. Change its events first, or ask someone who can see them to resume it.', 403);
            }
            $this->store->resume($webhook['tenant_id'], $webhook['id'], $owner, $this->now());
            $this->record('webhook.resumed', $profileId, $webhook);

            return Response::json(['data' => $this->present($this->store->get($webhook['tenant_id'], $webhook['id']) ?? $webhook, true)]);
        });
    }

    /** @param array<string, string> $params */
    public function test(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, fn (array $webhook): Response => $this->limited($webhook)
            ?? Response::json(['data' => self::presentDelivery($this->sender->test($webhook))]));
    }

    /** @param array<string, string> $params */
    public function sendAgain(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, function (array $webhook) use ($params): Response {
            $delivery = $this->store->find($webhook['tenant_id'], $webhook['id'], (int) ($params['delivery'] ?? 0));
            if ($delivery === null) {
                return Response::error('Delivery not found', 404);
            }
            if ($delivery['event'] === WebhookMessages::TEST) {
                return Response::error('Send a new test instead.', 409);
            }
            if ($delivery['status'] === 'pending') {
                return Response::error('Whity is still trying to send this one.', 409);
            }
            if (!$this->sender->maySee($webhook['tenant_id'], $webhook['profile_id'], $delivery['event'])) {
                return Response::error('This webhook\'s owner can no longer see what this was about, so it is not sent.', 409);
            }

            return $this->limited($webhook) ?? Response::json(['data' => self::presentDelivery($this->sender->byHand($webhook, $delivery))]);
        });
    }

    // ---- helpers ----

    /**
     * What the caller asked for, checked; what they left out stays as it was.
     *
     * @param array<array-key, mixed> $body
     * @param Webhook|null $now
     * @return array{name: string, url: string, events: list<string>, full_record: bool}|Response
     */
    private function wanted(int $tenantId, int $profileId, array $body, ?array $now): array|Response
    {
        $name = $body['name'] ?? $now['name'] ?? null;
        $name = is_string($name) ? trim($name) : '';
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            return Response::error('Give the webhook a name of up to 120 characters, such as "Website orders".', 422, ['field' => 'name']);
        }
        $url = $body['url'] ?? $now['url'] ?? null;
        $url = is_string($url) ? trim($url) : '';
        $wrong = $url === ($now['url'] ?? null) ? null : $this->wrongAddress($url);
        if ($wrong !== null) {
            return Response::error($wrong, 422, ['field' => 'url']);
        }
        $asked = $body['events'] ?? $now['events'] ?? [];
        $events = [];
        foreach (is_array($asked) ? $asked : [null] as $event) {
            if (!is_string($event) || !isset(PublicEvents::ALL[$event])) {
                return Response::error('Choose events from the list.', 422, ['field' => 'events']);
            }
            $events[$event] = $event;
        }
        if ($events === []) {
            return Response::error('Choose at least one thing to be told about.', 422, ['field' => 'events']);
        }
        // In the list's own order, however they came.
        $events = array_values(array_intersect(array_keys(PublicEvents::ALL), $events));
        $full = $body['full_record'] ?? $now['full_record'] ?? false;
        if (!is_bool($full)) {
            return Response::error('full_record is true or false', 422, ['field' => 'full_record']);
        }
        $wanted = ['name' => $name, 'url' => $url, 'events' => $events, 'full_record' => $full];
        $sameButName = $now !== null && $url === $now['url'] && $events === $now['events'] && $full === $now['full_record'];
        $unseen = $sameButName ? null : $this->unseen($tenantId, $profileId, $events);

        return $unseen === null ? $wanted : Response::error(
            'You can only choose things you can see yourself. You cannot see: ' . PublicEvents::ALL[$unseen]['words'] . '.',
            403,
            ['field' => 'events', 'event' => $unseen]
        );
    }

    private function wrongAddress(string $url): ?string
    {
        $parts = strlen($url) > self::URL_MAX || filter_var($url, FILTER_VALIDATE_URL) === false ? false : parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return 'Give the program\'s address in full, starting with https://';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return 'Leave the name, password and # part out of the address.';
        }
        try {
            $this->addresses->resolve($parts['host']);
        } catch (HttpFailure) {
            return 'Whity can\'t send to ' . $parts['host'] . '. It must be a name on the public internet.';
        }

        return null;
    }

    /**
     * The first of these events whose record this person can't see.
     *
     * @param list<string> $events
     */
    private function unseen(int $tenantId, ?int $profileId, array $events): ?string
    {
        foreach ($events as $event) {
            if (!$this->sender->maySee($tenantId, $profileId, $event)) {
                return $event;
            }
        }

        return null;
    }

    /** @param Webhook $webhook */
    private function limited(array $webhook): ?Response
    {
        return $this->limits === null ? null : RateLimits::webhookByHand()->hit($this->limits, 'webhook:by_hand:' . $webhook['id']);
    }

    /**
     * @param Webhook $webhook
     * @return array{deliveries: list<array<string, mixed>>, more: bool}
     */
    private function page(array $webhook, ?int $before): array
    {
        $rows = $this->store->log($webhook['tenant_id'], $webhook['id'], self::LOG_PAGE + 1, $before);

        return ['deliveries' => array_map(self::presentDelivery(...), array_slice($rows, 0, self::LOG_PAGE)), 'more' => count($rows) > self::LOG_PAGE];
    }

    /**
     * @param Webhook $w
     * @return array<string, mixed>
     */
    private function present(array $w, bool $whole): array
    {
        return [
            'id' => $w['id'],
            'name' => $w['name'],
            'host' => WebhookSender::host($w['url']),
            'url' => $whole ? $w['url'] : null,
            'events' => $w['events'],
            'full_record' => $w['full_record'],
            'owner' => $w['profile_id'] === null ? null : ['profile_id' => $w['profile_id'], 'name' => $w['owner'] ?? ''],
            'status' => $w['status'] === 'active' && $w['failures'] > 0 ? 'failing' : $w['status'],
            'paused_at' => self::iso($w['paused_at']),
            'pause_reason' => $w['pause_reason'],
            'old_secret_until' => $w['previous_until'] !== null && $w['previous_until'] > $this->now() ? self::iso($w['previous_until']) : null,
            'last_attempt_at' => self::iso($w['last_attempt_at']),
            'last_success_at' => self::iso($w['last_success_at']),
            'created_at' => self::iso($w['created_at']),
        ];
    }

    /**
     * @param Delivery $d
     * @return array<string, mixed>
     */
    private static function presentDelivery(array $d): array
    {
        return [
            'id' => $d['id'],
            'message_id' => $d['message_id'],
            'event' => $d['event'],
            'record' => $d['record'],
            'record_id' => $d['record_id'],
            'status' => $d['status'],
            'attempts' => array_map(static fn (array $a): array => ['at' => self::iso($a['at'])] + $a, $d['attempts']),
            'next_attempt_at' => self::iso($d['next_attempt_at']),
            'happened_at' => self::iso($d['happened_at']),
        ];
    }

    /**
     * @param array<string, string> $params
     * @param \Closure(Webhook, int, bool): Response $then
     */
    private function with(Request $request, array $params, bool $change, \Closure $then): Response
    {
        $ctx = $this->context($request, $change);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $webhook = $this->store->get($ctx[0], (int) ($params['id'] ?? 0));

        return $webhook === null ? Response::error('Webhook not found', 404) : $then($webhook, $ctx[1], $ctx[2]);
    }

    /** @return array{0: int, 1: int, 2: bool}|Response workspace, person, whether they see the whole address */
    private function context(Request $request, bool $change): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $tenantId === 0 || $profileId === null) {
            return Response::error('Authentication required', 401);
        }
        // Agents look and never touch (section 46 §9), through MCP or with their
        // own credential; API keys reach none of this.
        $agent = \Whity\Mcp\Auth\McpCallerScope::active() !== null || $request->isAgent() || ($actor->type ?? null) === 'mcp';
        if (ActiveApiKey::current() !== null || ($actor->type ?? null) === ApiKeyGate::CLAIM_TYPE || ($agent && $change)
            || !$this->roles->hasPermissionForProfile($profileId, CorePermissions::WEBHOOKS_MANAGE, $tenantId)) {
            return Response::error('Forbidden', 403);
        }

        return [$tenantId, $profileId, !$agent];
    }

    /**
     * @param Webhook $webhook
     * @param array<string, mixed> $metadata
     */
    private function record(string $action, int $actor, array $webhook, array $metadata = []): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $webhook['tenant_id'],
            'actor_user_id' => $actor,
            'target_type' => 'webhook',
            'target_id' => $webhook['id'],
            'metadata' => ['name' => $webhook['name'], 'host' => WebhookSender::host($webhook['url'])] + $metadata,
        ]);
    }

    private static function iso(?string $at): ?string
    {
        return $at === null || $at === '' ? null : WebhookMessages::iso($at);
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->clock === null ? time() : ($this->clock)());
    }
}
