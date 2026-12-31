<?php

declare(strict_types=1);

namespace Whity\Core\Events;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Tenant\TenantContext;

/**
 * Runs the listeners for events `HookManager::dispatchAsync()` persisted.
 *
 * THE GAP THIS FILLS. `dispatchAsync()` wrote an outbox row and ran nothing.
 * {@see DomainEventStore} already carried the whole relay API — `reserve()`,
 * `markRelayed()`, `fail()`, `reclaimExpired()` — and **nothing called any of
 * it**. So a listener bound to an async event name would have been written,
 * tested in isolation, merged, and silently done nothing in production, while
 * `event_outbox` grew without bound (#1063).
 *
 * That is the "stored intention that silently does nothing" pattern with a
 * persistence layer in front of it, which is worse than the plain version: the
 * row in the table looks like evidence that something happened.
 *
 * ONE EVENT PER CALL, by design. {@see relayNext()} claims one row, runs it, and
 * reports whether there was anything to do. The loop, the sleeping and the
 * recycling belong to the worker that calls it — the same split
 * {@see \Whity\Core\Queue\JobRunner} and `queue:work` already use, and the
 * reason both are testable without a process that runs forever.
 *
 * THE TENANT IS RESTORED BEFORE ANY LISTENER RUNS. An outbox row carries the
 * tenant it was raised in, because the relay claims across all tenants — it is
 * infrastructure, and a per-tenant relay would need a worker per tenant. A
 * listener that read `TenantContext` and got the previous event's tenant, or
 * none, would be a cross-tenant leak arriving through the back door of an
 * ordinary-looking event handler. `DomainEventStore::reserve()`'s own comments
 * promise this restore; this is where it happens.
 *
 * FAILURE IS RETRIED, THEN DEAD-LETTERED. A listener that throws does not lose
 * the event: `fail()` reschedules it after a backoff until `max_attempts`, then
 * marks it `dead` with the error on the row. A dead row is a question for an
 * operator, not a silent drop.
 *
 * EACH LISTENER ONCE (#3445). A listener that is done is written down before the
 * next one starts, and a retry passes it over. Only a worker that dies between
 * the two can run one again, which is why a listener also gets the event's id.
 * A listener that is gone by the retry, its plugin removed, holds up nothing.
 */
final class EventRelay
{
    private DomainEventStore $store;
    private HookManager $hooks;
    private LoggerInterface $logger;
    private int $backoffSeconds;

    public function __construct(
        DomainEventStore $store,
        HookManager $hooks,
        ?LoggerInterface $logger = null,
        int $backoffSeconds = 30,
    ) {
        $this->store = $store;
        $this->hooks = $hooks;
        $this->logger = $logger ?? new NullLogger();
        $this->backoffSeconds = $backoffSeconds;
    }

    /**
     * Claim and relay one event.
     *
     * @return bool True when an event was claimed (whether or not its listeners
     *              succeeded), false when the outbox had nothing due — which is
     *              what tells a worker to sleep rather than spin.
     */
    public function relayNext(): bool
    {
        $event = $this->store->reserve();
        if ($event === null) {
            return false;
        }

        $eventId = (string) ($event['event_id'] ?? '');
        $eventName = (string) ($event['event_name'] ?? '');
        $tenantId = (int) ($event['tenant_id'] ?? 0);

        if ($eventId === '' || $eventName === '') {
            // A reserved row whose event content is missing cannot be relayed and
            // must not be retried forever: there is nothing a later attempt would
            // find. Dead-lettered immediately, with the reason on the row.
            if ($eventId !== '') {
                $this->store->fail($eventId, PHP_INT_MAX, 0, 0, 'outbox row has no event content');
                $this->logger->error('[events:relay] outbox row has no event content', ['event_id' => $eventId]);
            }

            return true;
        }

        // Another worker may still be on it: one slow listener outlasts the
        // reservation. The event waits, and this doesn't count as a try.
        if (!$this->store->hold($eventId)) {
            $this->store->putBack($eventId, $this->backoffSeconds);

            return true;
        }
        try {
            // It may have been settled between the claim and the hold.
            if ($this->store->isReserved($eventId)) {
                $this->relay($event, $eventId, $eventName, $tenantId);
            }
        } finally {
            $this->store->letGo($eventId);
        }

        return true;
    }

    /** @param array<string, mixed> $event */
    private function relay(array $event, string $eventId, string $eventName, int $tenantId): void
    {
        $attempts = (int) ($event['attempts'] ?? 1);
        $payload = $event['payload'] ?? [];
        if (!is_array($payload)) {
            $payload = [];
        }

        // Restore the tenant the event was raised in BEFORE any listener runs,
        // and put back whatever this process had afterwards — a relay worker
        // walks many tenants in one loop, and leaking one into the next is the
        // failure this whole block exists to prevent.
        $previousTenantId = TenantContext::getTenantId();

        try {
            // reset() before set: `setTenantId()` LOCKS the context, and a locked
            // context refuses further mutation. That lock is deliberate — it
            // stops a plugin or handler switching tenants part-way through a
            // request — and a relay is the legitimate exception: it walks many
            // tenants in one process, one event at a time, and must unlock
            // between them. Resetting rather than adding a bypass keeps the
            // guard exactly as strict for everybody else.
            TenantContext::reset();
            TenantContext::setTenantId($tenantId);
            // Every event starts with no one's permissions and no audit actor
            // in memory (#2205). RoleChecker's cache lives as long as the
            // process, and `events:relay` runs for up to an hour: without this a
            // listener would keep honouring a permission revoked since the
            // relay started, and carry the previous event's actor into its
            // audit rows.
            self::resetPerEventState();
            // Then the event's own actor (WHIT-745): a listener that writes an
            // audit entry or a document record while handling the event
            // attributes it to the person or agent who raised it, not to the
            // system. An event with no actor leaves the context empty, which
            // reads as the system. The `finally` below clears it again, so it
            // never reaches the next event.
            $actor = self::actorOf($event);
            if ($actor !== null) {
                AuditContext::setActor($actor);
            }
            $failed = [];
            $first = null;
            $clean = !$this->store->inTransaction();
            $this->hooks->deliver($eventName, $payload, $eventId, $this->store->doneListeners($eventId), $attempts <= 1, function (string $listener, ?\Throwable $error) use ($eventId, $tenantId, $clean, &$failed, &$first): void {
                // Left open, it would take the next listeners' work and our own notes with it.
                if ($clean && $this->store->inTransaction()) {
                    $this->store->rollBack();
                    $error ??= new \RuntimeException('It left a database transaction open, so nothing it wrote was kept.');
                }
                if ($error === null) {
                    $this->store->listenerDone($eventId, $listener, $tenantId);

                    return;
                }
                $first ??= $error;
                $failed[] = $listener . ': ' . $error->getMessage();
            });
            if ($first !== null) {
                throw new \RuntimeException(implode("\n", $failed), 0, $first);
            }
            $this->store->markRelayed($eventId);

            $this->logger->info('[events:relay] relayed', [
                'event' => $eventName,
                'event_id' => $eventId,
                'tenant_id' => $tenantId,
            ]);
        } catch (\Throwable $e) {
            // \Throwable rather than \Exception: a listener with a type error
            // raises an \Error, and losing the event to a fatal would be the
            // silent drop this class exists to remove.
            $this->store->fail(
                $eventId,
                $attempts,
                (int) ($event['max_attempts'] ?? 1),
                $this->backoffSeconds,
                $e->getMessage(),
            );

            $this->logger->error('[events:relay] listener failed', [
                'event' => $eventName,
                'event_id' => $eventId,
                'tenant_id' => $tenantId,
                'attempts' => $event['attempts'] ?? null,
                'error' => $e->getMessage(),
            ]);
        } finally {
            // Always reset first, for the same lock reason as above: the event's
            // tenant is set and therefore locked by the time we get here.
            TenantContext::reset();
            if ($previousTenantId !== null) {
                TenantContext::setTenantId($previousTenantId);
            }
            // And nothing an event's listeners resolved outlives the event.
            self::resetPerEventState();
        }
    }

    /**
     * What one event's listeners may have left in process memory: resolved
     * permissions (the same reset `queue:work` makes after each job and the
     * web worker after each request) and the audit actor.
     */
    private static function resetPerEventState(): void
    {
        RoleChecker::clearCache();
        AuditContext::reset();
    }

    /**
     * Who raised the event, from the actor recorded on its row, or null for the
     * system (no actor recorded).
     *
     * - `agent` with its principal: the agent acting for its person.
     * - any other row with an actor id: that profile. This covers `person`,
     *   rows written before the actor columns existed (kind NULL), and
     *   `plugin`, whose slug the event row does not carry, so the plugin's
     *   service-account profile is kept rather than dropped to the system.
     *
     * @param array<string, mixed> $event
     */
    private static function actorOf(array $event): ?Actor
    {
        $kind = isset($event['actor_kind']) ? (string) $event['actor_kind'] : null;
        $userId = isset($event['actor_user_id']) ? (int) $event['actor_user_id'] : null;
        $principal = isset($event['agent_principal_id']) ? (string) $event['agent_principal_id'] : '';
        $onBehalfOf = isset($event['on_behalf_of_profile_id']) ? (int) $event['on_behalf_of_profile_id'] : $userId;

        if ($kind === Actor::AGENT && $principal !== '' && $onBehalfOf !== null) {
            return Actor::agent($principal, $onBehalfOf);
        }
        if ($kind === Actor::SYSTEM || $userId === null) {
            return null;
        }

        return Actor::person($userId);
    }

    /**
     * Return lease-expired reservations to pending — a relay worker that died
     * holding an event.
     */
    public function reclaimExpired(int $visibilitySeconds): int
    {
        return $this->store->reclaimExpired($visibilitySeconds);
    }
}
