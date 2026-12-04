<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Events\EventRecords;
use Whity\Core\Events\PublicEvents;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Tenant\TenantContext;

/**
 * Tells other programs when something happens (WHIT-1505, design section 46 §4).
 *
 * The outbox gives each event to {@see happened()}, which only writes down what
 * to send. `queue:work` then calls {@see sendNext()} whenever it has no job to
 * run, for one delivery at a time, so a slow program can't hold up the rest.
 *
 * - A delivery that isn't taken is tried again for {@see TRY_DAYS} days, further
 *   and further apart. A program that answers nothing, "too many" or a 5xx is
 *   left alone in between. If nothing got through in all that time the webhook
 *   is paused, and waits in the Inbox of the people who can fix it.
 * - What is sent is what the webhook's owner may see at that moment. An owner who
 *   can no longer see one of its records pauses it too.
 *
 * Deliveries are at least once and may come out of order; `webhook-id` is the
 * same each time one is sent.
 *
 * @phpstan-import-type Webhook from WebhookStore
 * @phpstan-import-type Delivery from WebhookStore
 */
final class WebhookSender
{
    public const TRY_DAYS = 3;
    /** Seconds before each next try; the last one is used over and over. */
    private const GAPS = [60, 300, 1800, 7200, 18000, 36000, 50400, 57600, 86400];
    private const LONGEST_HOLD = 3600;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(
        private readonly PDO $db,
        private readonly WebhookStore $store,
        private readonly WebhookTransport $transport,
        private readonly WebhookRecords $records,
        private readonly WebhookMessages $messages,
        private readonly RoleChecker $roles,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * One of the public events happened: write down what to send, and to whom.
     *
     * @param array<string, mixed> $payload what the hook carried
     * @param string $eventId the same each time the outbox delivers this event
     */
    public function happened(string $name, array $payload, string $eventId): void
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        if ($tenantId <= 0 || $eventId === '' || PublicEvents::about($name, $payload) === null) {
            return;
        }
        $webhooks = $this->store->toldAbout($tenantId, $name);
        $record = $webhooks === [] ? null : (new EventRecords($this->db))->of($tenantId, $name, $payload);
        if ($record === null) {
            return;
        }
        foreach ($webhooks as $webhookId) {
            $this->store->add($tenantId, $webhookId, $eventId, $name, PublicEvents::ALL[$name]['record'], $record, $this->now());
        }
    }

    /** Send one delivery that is due, in any workspace. False when there is none. */
    public function sendNext(): bool
    {
        self::clean();
        $turn = $this->store->claim($this->now());
        if ($turn === null) {
            return false;
        }
        [$tenantId, $webhookId] = [$turn['tenant_id'], $turn['id']];
        TenantContext::setTenantId($tenantId);
        AuditContext::setJob('webhooks');
        try {
            $webhook = $this->store->get($tenantId, $webhookId);
            $delivery = $webhook === null ? null : $this->store->due($tenantId, $webhookId, $this->now());
            if ($webhook !== null && $delivery !== null) {
                $this->deliver($webhook, $delivery);
            }
            $this->store->release($tenantId, $webhookId);
        } catch (\Throwable $e) {
            // Not released: its turn comes again once this one is stale.
            ScrubbedErrorLog::failure('[webhooks] a delivery could not be sent', $e);
        } finally {
            self::clean();
        }

        return true;
    }

    /**
     * Send the test a person asked for, now and once.
     *
     * @param Webhook $webhook
     * @return Delivery
     */
    public function test(array $webhook): array
    {
        $id = $this->store->addTest($webhook['tenant_id'], $webhook['id'], WebhookMessages::TEST, $this->now());

        return $this->byHand($webhook, $this->store->find($webhook['tenant_id'], $webhook['id'], $id) ?? throw new \RuntimeException('The test was not saved'));
    }

    /**
     * Send a delivery once more because a person asked. It keeps its id.
     *
     * @param Webhook $webhook
     * @param Delivery $delivery
     * @return Delivery
     */
    public function byHand(array $webhook, array $delivery): array
    {
        $answer = $this->post($webhook, $delivery);
        $this->store->attempted($webhook['tenant_id'], $delivery, $answer, $this->now(), null);
        if ($answer->taken()) {
            $this->store->succeeded($webhook['tenant_id'], $webhook['id'], $this->now());
        }

        return $this->store->find($webhook['tenant_id'], $webhook['id'], $delivery['id']) ?? $delivery;
    }

    /** Whether this person may see what the event is about. */
    public function maySee(int $tenantId, ?int $profileId, string $event): bool
    {
        return $profileId !== null && isset(PublicEvents::ALL[$event])
            && $this->roles->hasPermissionForProfile($profileId, PublicEvents::ALL[$event]['permission'], $tenantId);
    }

    /**
     * @param Webhook $webhook
     * @param Delivery $delivery
     */
    private function deliver(array $webhook, array $delivery): void
    {
        $tenantId = $webhook['tenant_id'];
        if (!$this->maySee($tenantId, $webhook['profile_id'], $delivery['event'])) {
            $this->pause($webhook, WebhookStore::OWNER);

            return;
        }
        $answer = $this->post($webhook, $delivery);
        $now = $this->now();
        if ($answer->taken()) {
            $this->store->attempted($tenantId, $delivery, $answer, $now, null);
            $this->store->succeeded($tenantId, $webhook['id'], $now);

            return;
        }
        $last = WebhookStore::later($delivery['created_at'], self::TRY_DAYS * 86400);
        $next = $answer->gone() || $now >= $last ? null : min($last, WebhookStore::later($now, self::gap(count($delivery['attempts']))));
        $this->store->attempted($tenantId, $delivery, $answer, $now, $next);
        if ($answer->gone()) {
            $this->pause($webhook, WebhookStore::GONE);
        } elseif ($next === null && ($webhook['last_success_at'] === null || $webhook['last_success_at'] < $delivery['created_at'])) {
            $this->pause($webhook, WebhookStore::FAILING);
        } elseif ($answer->everythingWaits()) {
            $this->store->hold($tenantId, $webhook['id'], $webhook['failures'] + 1, WebhookStore::later($now, min(self::LONGEST_HOLD, self::gap($webhook['failures']))));
        }
    }

    /**
     * @param Webhook $webhook
     * @param Delivery $delivery
     */
    private function post(array $webhook, array $delivery): WebhookAnswer
    {
        $tenantId = $webhook['tenant_id'];
        $details = $webhook['full_record'] && $webhook['profile_id'] !== null && $delivery['record'] !== null && $delivery['record_id'] !== null
            ? $this->records->read($tenantId, $webhook['profile_id'], $delivery['record'], $delivery['record_id'])
            : null;
        $body = $this->messages->body($tenantId, $delivery['event'], $delivery['happened_at'], $delivery['record'], $delivery['record_id'], $details);
        $headers = WebhookSignature::headers($delivery['message_id'], $this->time(), $body, $this->store->secrets($tenantId, $webhook['id'], $this->now()));

        return $this->transport->post($webhook['url'], ['content-type' => 'application/json', 'user-agent' => 'Whity-Webhooks/1'] + $headers, $body);
    }

    /** @param Webhook $webhook */
    private function pause(array $webhook, string $reason): void
    {
        if ($this->store->pause($webhook['tenant_id'], $webhook['id'], $reason, $this->now())) {
            $this->audit?->record('webhook.paused', [
                'tenant_id' => $webhook['tenant_id'],
                'target_type' => 'webhook',
                'target_id' => $webhook['id'],
                'metadata' => ['name' => $webhook['name'], 'host' => self::host($webhook['url']), 'reason' => $reason],
            ]);
        }
    }

    public static function host(string $url): string
    {
        return (string) parse_url($url, PHP_URL_HOST);
    }

    private static function gap(int $attempts): int
    {
        return self::GAPS[min($attempts, count(self::GAPS) - 1)];
    }

    private static function clean(): void
    {
        TenantContext::reset();
        AuditContext::reset();
        RoleChecker::clearCache();
    }

    private function time(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->time());
    }
}
