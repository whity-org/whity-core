<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Security\EncryptedSecretStore;

/**
 * The webhooks of a workspace and what each was sent (WHIT-1505, design section
 * 46 §4). `webhook_deliveries` is the queue as well as the log: a pending row is
 * one still to send.
 *
 * Times are written by PHP in UTC, so a test can move the clock.
 *
 * TENANT-OWNED. Every statement binds `tenant_id`, but for two: taking the next
 * webhook to send for, in any workspace, and deleting old log rows.
 *
 * @phpstan-type Webhook array{id: int, tenant_id: int, profile_id: ?int, owner: ?string, name: string, url: string, events: list<string>, full_record: bool, status: string, paused_at: ?string, pause_reason: ?string, failures: int, previous_until: ?string, last_attempt_at: ?string, last_success_at: ?string, created_at: string}
 * @phpstan-type Attempt array{at: string, code: ?int, ms: int, reason: ?string}
 * @phpstan-type Delivery array{id: int, subscription_id: int, message_id: string, event: string, record: ?string, record_id: ?int, status: string, attempts: list<Attempt>, next_attempt_at: ?string, happened_at: string, created_at: string}
 */
final class WebhookStore
{
    public const PERSON = 'person';
    public const FAILING = 'failing';
    public const GONE = 'gone';
    public const OWNER = 'owner';

    /** How long the secret before this one still signs. */
    public const OLD_SECRET_DAYS = 3;
    public const KEEP_DAYS = 30;
    /** A sender that stopped in the middle loses its turn after this. */
    private const TURN_SECONDS = 120;
    private const ATTEMPTS_KEPT = 50;

    private const SELECT = 'SELECT s.*, p.display_name AS owner FROM webhook_subscriptions s LEFT JOIN profiles p ON p.id = s.profile_id WHERE s.tenant_id = :tid';

    /** @param \Closure(): EncryptedSecretStore $secrets */
    public function __construct(private readonly PDO $db, private readonly \Closure $secrets)
    {
    }

    // ---- The webhooks ----

    /**
     * @param list<string> $events
     * @return array{webhook: Webhook, secret: string} the secret is in this answer only
     */
    public function create(int $tenantId, int $profileId, string $name, string $url, array $events, bool $fullRecord, string $now): array
    {
        $secret = WebhookSignature::newSecret();
        $stmt = $this->db->prepare(
            'INSERT INTO webhook_subscriptions (tenant_id, profile_id, name, url, events, full_record, secret_encrypted, created_at, updated_at)
             VALUES (:tid, :pid, :name, :url, :events, :full, :secret, :now, :now2) RETURNING id'
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':name', $name);
        $stmt->bindValue(':url', $url);
        $stmt->bindValue(':events', json_encode($events, JSON_THROW_ON_ERROR));
        $stmt->bindValue(':full', $fullRecord, PDO::PARAM_BOOL);
        $stmt->bindValue(':secret', ($this->secrets)()->encrypt($secret));
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':now2', $now);
        $stmt->execute();
        $id = (int) $stmt->fetchColumn();

        return ['webhook' => $this->get($tenantId, $id) ?? throw new \RuntimeException('The webhook was not saved'), 'secret' => $secret];
    }

    /** @return list<Webhook> */
    public function list(int $tenantId): array
    {
        $stmt = $this->db->prepare(self::SELECT . ' ORDER BY LOWER(s.name), s.id');
        $stmt->execute([':tid' => $tenantId]);

        return array_map(self::webhook(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return Webhook|null */
    public function get(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare(self::SELECT . ' AND s.id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::webhook($row) : null;
    }

    public function count(int $tenantId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM webhook_subscriptions WHERE tenant_id = :tid');
        $stmt->execute([':tid' => $tenantId]);

        return (int) $stmt->fetchColumn();
    }

    /** @param list<string> $events */
    public function update(int $tenantId, int $id, ?int $profileId, string $name, string $url, array $events, bool $fullRecord, string $now): void
    {
        $stmt = $this->db->prepare(
            'UPDATE webhook_subscriptions SET profile_id = :pid, name = :name, url = :url, events = :events, full_record = :full,
                    failures = 0, hold_until = NULL, updated_at = :now
              WHERE tenant_id = :tid AND id = :id'
        );
        $stmt->bindValue(':pid', $profileId, $profileId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':name', $name);
        $stmt->bindValue(':url', $url);
        $stmt->bindValue(':events', json_encode($events, JSON_THROW_ON_ERROR));
        $stmt->bindValue(':full', $fullRecord, PDO::PARAM_BOOL);
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** A new secret; the one before it signs too for {@see OLD_SECRET_DAYS}. */
    public function replaceSecret(int $tenantId, int $id, string $now): string
    {
        $secret = WebhookSignature::newSecret();
        $this->db->prepare(
            'UPDATE webhook_subscriptions SET previous_secret_encrypted = secret_encrypted, previous_until = :until, secret_encrypted = :secret, updated_at = :now
              WHERE tenant_id = :tid AND id = :id'
        )->execute([
            ':until' => self::later($now, self::OLD_SECRET_DAYS * 86400),
            ':secret' => ($this->secrets)()->encrypt($secret),
            ':now' => $now,
            ':tid' => $tenantId,
            ':id' => $id,
        ]);

        return $secret;
    }

    /**
     * The secrets that sign now, the newest first.
     *
     * @return list<string>
     */
    public function secrets(int $tenantId, int $id, string $now): array
    {
        $stmt = $this->db->prepare('SELECT secret_encrypted, previous_secret_encrypted, previous_until FROM webhook_subscriptions WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [];
        }
        $live = [(string) $row['secret_encrypted']];
        if ($row['previous_secret_encrypted'] !== null && (string) $row['previous_until'] > $now) {
            $live[] = (string) $row['previous_secret_encrypted'];
        }

        return array_map(fn (string $stored): string => ($this->secrets)()->decrypt($stored), $live);
    }

    /**
     * Stop sending, and give up on what was waiting; each of those can still be
     * sent again by hand. False when it was paused already.
     */
    public function pause(int $tenantId, int $id, string $reason, string $now): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE webhook_subscriptions SET status = 'paused', paused_at = :now, pause_reason = :reason, updated_at = :now2
              WHERE tenant_id = :tid AND id = :id AND status = 'active'"
        );
        $stmt->execute([':now' => $now, ':now2' => $now, ':reason' => $reason, ':tid' => $tenantId, ':id' => $id]);
        if ($stmt->rowCount() === 0) {
            return false;
        }
        $this->db->prepare("UPDATE webhook_deliveries SET status = 'failed', next_attempt_at = NULL WHERE tenant_id = :tid AND subscription_id = :id AND status = 'pending'")
            ->execute([':tid' => $tenantId, ':id' => $id]);

        return true;
    }

    /** Start again, as this person. */
    public function resume(int $tenantId, int $id, ?int $profileId, string $now): void
    {
        $this->db->prepare(
            "UPDATE webhook_subscriptions SET status = 'active', profile_id = :pid, paused_at = NULL, pause_reason = NULL, failures = 0, hold_until = NULL, updated_at = :now
              WHERE tenant_id = :tid AND id = :id"
        )->execute([':pid' => $profileId, ':now' => $now, ':tid' => $tenantId, ':id' => $id]);
    }

    public function delete(int $tenantId, int $id): void
    {
        $this->db->prepare('DELETE FROM webhook_subscriptions WHERE tenant_id = :tid AND id = :id')->execute([':tid' => $tenantId, ':id' => $id]);
    }

    // ---- What is sent ----

    /** @return list<int> the webhooks told about this event */
    public function toldAbout(int $tenantId, string $event): array
    {
        $stmt = $this->db->prepare("SELECT id, events FROM webhook_subscriptions WHERE tenant_id = :tid AND status = 'active' ORDER BY id");
        $stmt->execute([':tid' => $tenantId]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (in_array($event, (array) json_decode((string) $row['events'], true), true)) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /** Something for the sender to send. An event that was put here already is not put here twice. */
    public function add(int $tenantId, int $webhookId, string $eventId, string $event, string $record, int $recordId, string $now): void
    {
        $this->insert($tenantId, $webhookId, $eventId, $event, $record, $recordId, $now, $now);
    }

    /** A test, which the sender leaves alone: it is sent at once, by the person asking. */
    public function addTest(int $tenantId, int $webhookId, string $event, string $now): int
    {
        return $this->insert($tenantId, $webhookId, null, $event, null, null, $now, null) ?? throw new \RuntimeException('The test was not saved');
    }

    private function insert(int $tenantId, int $webhookId, ?string $eventId, string $event, ?string $record, ?int $recordId, string $now, ?string $due): ?int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO webhook_deliveries (tenant_id, subscription_id, message_id, event_id, event, record, record_id, status, next_attempt_at, happened_at, created_at)
             VALUES (:tid, :sid, :message, :event_id, :event, :record, :record_id, 'pending', :due, :now, :now2)
             ON CONFLICT (subscription_id, event_id) DO NOTHING RETURNING id"
        );
        $stmt->execute([
            ':tid' => $tenantId, ':sid' => $webhookId, ':message' => 'msg_' . bin2hex(random_bytes(16)), ':event_id' => $eventId, ':event' => $event,
            ':record' => $record, ':record_id' => $recordId, ':due' => $due, ':now' => $now, ':now2' => $now,
        ]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Take the next webhook with something to send, in any workspace. One sender
     * at a time has it, and the one that waited longest goes first, so a slow
     * program holds up nobody but itself.
     *
     * @return array{id: int, tenant_id: int}|null
     */
    public function claim(string $now): ?array
    {
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE OF s SKIP LOCKED' : '';
        $open = \Whity\Core\Tenant\WorkspaceLifecycle::open('s.tenant_id');
        // The sender takes the next webhook in any workspace, as the job queue does; the row names the workspace everything after it runs in
        $stmt = $this->db->prepare(
            "UPDATE webhook_subscriptions SET sending_since = :now, last_attempt_at = :now2
              WHERE id = (
                    SELECT s.id FROM webhook_subscriptions s
                     WHERE s.status = 'active'
                       AND (s.sending_since IS NULL OR s.sending_since < :stale)
                       AND (s.hold_until IS NULL OR s.hold_until <= :now3)
                       AND EXISTS (SELECT 1 FROM webhook_deliveries d
                                    WHERE d.tenant_id = s.tenant_id AND d.subscription_id = s.id AND d.status = 'pending' AND d.next_attempt_at <= :now4)
                       AND {$open}
                     ORDER BY COALESCE(s.last_attempt_at, s.created_at), s.id
                     LIMIT 1{$lock}
              ) RETURNING id, tenant_id"
        );
        $stmt->execute([':now' => $now, ':now2' => $now, ':now3' => $now, ':now4' => $now, ':stale' => self::later($now, -self::TURN_SECONDS)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['id' => (int) $row['id'], 'tenant_id' => (int) $row['tenant_id']] : null;
    }

    /** @return Delivery|null the oldest one that is due */
    public function due(int $tenantId, int $webhookId, string $now): ?array
    {
        return $this->delivery(
            "SELECT * FROM webhook_deliveries WHERE tenant_id = :tid AND subscription_id = :sid AND status = 'pending' AND next_attempt_at <= :now ORDER BY id LIMIT 1",
            [':tid' => $tenantId, ':sid' => $webhookId, ':now' => $now]
        );
    }

    /** @return Delivery|null */
    public function find(int $tenantId, int $webhookId, int $id): ?array
    {
        return $this->delivery('SELECT * FROM webhook_deliveries WHERE tenant_id = :tid AND subscription_id = :sid AND id = :id', [':tid' => $tenantId, ':sid' => $webhookId, ':id' => $id]);
    }

    /** @return list<Delivery> newest first, the ones before `$before` when given */
    public function log(int $tenantId, int $webhookId, int $limit, ?int $before = null): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM webhook_deliveries WHERE tenant_id = :tid AND subscription_id = :sid' . ($before === null ? '' : ' AND id < :before')
            . ' ORDER BY id DESC LIMIT ' . max(1, min(101, $limit))
        );
        $stmt->execute([':tid' => $tenantId, ':sid' => $webhookId] + ($before === null ? [] : [':before' => $before]));

        return array_map(self::toDelivery(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * What an attempt came to. `$next` is when to try again; null when this is
     * the end of it, taken or not.
     *
     * @param Delivery $delivery
     */
    public function attempted(int $tenantId, array $delivery, WebhookAnswer $answer, string $at, ?string $next): void
    {
        $attempts = $delivery['attempts'];
        $attempts[] = ['at' => $at, 'code' => $answer->code, 'ms' => $answer->ms, 'reason' => $answer->reason];
        $this->db->prepare(
            'UPDATE webhook_deliveries SET status = :status, attempts = :attempts, last_code = :code, next_attempt_at = :next WHERE tenant_id = :tid AND id = :id'
        )->execute([
            ':status' => $answer->taken() ? 'sent' : ($next === null ? 'failed' : 'pending'),
            ':attempts' => json_encode(array_slice($attempts, -self::ATTEMPTS_KEPT), JSON_THROW_ON_ERROR),
            ':code' => $answer->code,
            ':next' => $answer->taken() ? null : $next,
            ':tid' => $tenantId,
            ':id' => $delivery['id'],
        ]);
    }

    public function succeeded(int $tenantId, int $webhookId, string $now): void
    {
        $this->db->prepare('UPDATE webhook_subscriptions SET last_attempt_at = :now, last_success_at = :now2, failures = 0, hold_until = NULL WHERE tenant_id = :tid AND id = :id')
            ->execute([':now' => $now, ':now2' => $now, ':tid' => $tenantId, ':id' => $webhookId]);
    }

    /** Leave the program alone until then. */
    public function hold(int $tenantId, int $webhookId, int $failures, string $until): void
    {
        $this->db->prepare('UPDATE webhook_subscriptions SET failures = :failures, hold_until = :until WHERE tenant_id = :tid AND id = :id')
            ->execute([':failures' => $failures, ':until' => $until, ':tid' => $tenantId, ':id' => $webhookId]);
    }

    public function release(int $tenantId, int $webhookId): void
    {
        $this->db->prepare('UPDATE webhook_subscriptions SET sending_since = NULL WHERE tenant_id = :tid AND id = :id')->execute([':tid' => $tenantId, ':id' => $webhookId]);
    }

    /** Delete the log rows past {@see KEEP_DAYS}, in every workspace. */
    public function prune(string $now): int
    {
        // @tenant-guard-ignore: the log is kept 30 days everywhere; this deletes by age alone
        $stmt = $this->db->prepare('DELETE FROM webhook_deliveries WHERE created_at < :before');
        $stmt->execute([':before' => self::later($now, -self::KEEP_DAYS * 86400)]);

        return $stmt->rowCount();
    }

    public static function later(string $at, int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime($at . ' UTC') + $seconds);
    }

    /**
     * @param array<string, mixed> $params
     * @return Delivery|null
     */
    private function delivery(string $sql, array $params): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::toDelivery($row) : null;
    }

    /**
     * @param array<string, mixed> $r
     * @return Webhook
     */
    private static function webhook(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'tenant_id' => (int) $r['tenant_id'],
            'profile_id' => $r['profile_id'] === null ? null : (int) $r['profile_id'],
            'owner' => self::text($r['owner']),
            'name' => (string) $r['name'],
            'url' => (string) $r['url'],
            'events' => array_values(array_filter((array) json_decode((string) $r['events'], true), 'is_string')),
            'full_record' => DbBool::of($r['full_record']),
            'status' => (string) $r['status'],
            'paused_at' => self::text($r['paused_at']),
            'pause_reason' => self::text($r['pause_reason']),
            'failures' => (int) $r['failures'],
            'previous_until' => self::text($r['previous_until']),
            'last_attempt_at' => self::text($r['last_attempt_at']),
            'last_success_at' => self::text($r['last_success_at']),
            'created_at' => (string) $r['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return Delivery
     */
    private static function toDelivery(array $r): array
    {
        /** @var list<Attempt> $attempts */
        $attempts = (array) json_decode((string) $r['attempts'], true);

        return [
            'id' => (int) $r['id'],
            'subscription_id' => (int) $r['subscription_id'],
            'message_id' => (string) $r['message_id'],
            'event' => (string) $r['event'],
            'record' => self::text($r['record']),
            'record_id' => $r['record_id'] === null ? null : (int) $r['record_id'],
            'status' => (string) $r['status'],
            'attempts' => $attempts,
            'next_attempt_at' => self::text($r['next_attempt_at']),
            'happened_at' => (string) $r['happened_at'],
            'created_at' => (string) $r['created_at'],
        ];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
