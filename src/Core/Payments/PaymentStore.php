<?php

declare(strict_types=1);

namespace Whity\Core\Payments;

use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Db\DbBool;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\RefundState;

/**
 * The payments a workspace takes, as rows (WHIT-1518, design section 45 §7.1).
 * {@see PaymentIntents} decides; this only reads and writes. Every statement
 * binds the workspace, but for {@see needingAttention()}, which is the sweep's.
 *
 * @phpstan-type Intent array{
 *     id: int, tenant_id: int, reference: string, gateway: string, gateway_ref: ?string,
 *     subject_type: ?string, subject_id: ?int, contact_id: ?int, description: string,
 *     amount_minor: int, captured_minor: int, refunded_minor: int, currency: string,
 *     capture_mode: string, state: IntentState, capture_by: ?string, expires_at: ?string,
 *     pay_url: ?string, instructions: array<string, string>, outcome: ?string, problem: ?string,
 *     created_by_profile_id: ?int, created_at: string, updated_at: string
 * }
 * @phpstan-type Refund array{
 *     id: int, intent_id: int, amount_minor: int, reason: string, by_profile_id: ?int, by_name: ?string,
 *     request_key: string, gateway_ref: ?string, outside: bool, state: RefundState, created_at: string
 * }
 */
final class PaymentStore
{
    private const COLUMNS = 'id, tenant_id, reference, gateway, gateway_ref, subject_type, subject_id, contact_id, description,
        amount_minor, captured_minor, refunded_minor, currency, capture_mode, state, capture_by, expires_at,
        pay_url, instructions, outcome, problem, created_by_profile_id, created_at, updated_at';

    public function __construct(public readonly AccountingDb $db)
    {
    }

    /** @param array<string, int|string|bool|null> $values */
    public function insertIntent(array $values): int
    {
        return $this->insert('pay_intents', $values);
    }

    /** @return Intent|null */
    public function find(int $tenantId, int $id): ?array
    {
        return self::intent($this->db->one('SELECT ' . self::COLUMNS . ' FROM pay_intents WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]));
    }

    /**
     * The payment, with every other change to it waiting until this transaction ends.
     *
     * @return Intent|null
     */
    public function lock(int $tenantId, int $id): ?array
    {
        return self::intent($this->db->one(
            'SELECT ' . self::COLUMNS . ' FROM pay_intents WHERE tenant_id = :tenant_id AND id = :id' . $this->forUpdate(),
            [':tenant_id' => $tenantId, ':id' => $id]
        ));
    }

    /** @return Intent|null */
    public function lockByGatewayRef(int $tenantId, string $gateway, string $gatewayRef): ?array
    {
        return self::intent($this->db->one(
            'SELECT ' . self::COLUMNS . ' FROM pay_intents WHERE tenant_id = :tenant_id AND gateway = :gateway AND gateway_ref = :ref' . $this->forUpdate(),
            [':tenant_id' => $tenantId, ':gateway' => $gateway, ':ref' => $gatewayRef]
        ));
    }

    /** Whether a payment is being asked for right now, so its reference isn't kept yet. */
    public function isAskingNow(int $tenantId, string $gateway, string $since): bool
    {
        return $this->db->one(
            "SELECT id FROM pay_intents WHERE tenant_id = :tenant_id AND gateway = :gateway AND state = 'created' AND gateway_ref IS NULL AND created_at >= :since LIMIT 1",
            [':tenant_id' => $tenantId, ':gateway' => $gateway, ':since' => $since]
        ) !== null;
    }

    /** @param array<string, int|string|bool|null> $values */
    public function update(int $tenantId, int $id, array $values, string $now): void
    {
        $set = ['updated_at = :updated_at'];
        $params = [':tenant_id' => $tenantId, ':id' => $id, ':updated_at' => $now];
        foreach ($values as $column => $value) {
            $set[] = $column . ' = :' . $column;
            $params[':' . $column] = $value;
        }
        $this->db->run('UPDATE pay_intents SET ' . implode(', ', $set) . ' WHERE tenant_id = :tenant_id AND id = :id', $params);
    }

    /**
     * Keep what happened. False when this notification was already kept.
     *
     * @param Intent $intent
     */
    public function happened(array $intent, string $type, string $now, ?int $amountMinor = null, ?int $by = null, ?string $gatewayEventId = null, ?string $payloadHash = null): bool
    {
        return $this->db->run(
            'INSERT INTO pay_events (tenant_id, intent_id, gateway, type, amount_minor, by_profile_id, gateway_event_id, payload_hash, at)
             VALUES (:tenant_id, :intent_id, :gateway, :type, :amount, :by, :event, :hash, :at)
             ON CONFLICT (tenant_id, gateway, gateway_event_id) DO NOTHING',
            [
                ':tenant_id' => $intent['tenant_id'], ':intent_id' => $intent['id'], ':gateway' => $intent['gateway'], ':type' => $type,
                ':amount' => $amountMinor, ':by' => $by, ':event' => $gatewayEventId, ':hash' => $payloadHash, ':at' => $now,
            ]
        )->rowCount() === 1;
    }

    /** @return list<array{type: string, amount_minor: ?int, by: ?string, from_provider: bool, at: string}> */
    public function events(int $tenantId, int $intentId): array
    {
        return array_map(static fn (array $row): array => [
            'type' => (string) $row['type'],
            'amount_minor' => AccountingDb::int($row['amount_minor']),
            'by' => is_string($row['by_name']) && $row['by_name'] !== '' ? $row['by_name'] : null,
            'from_provider' => $row['gateway_event_id'] !== null,
            'at' => self::toApi((string) $row['at']),
        ], $this->db->all(
            'SELECT e.type, e.amount_minor, e.gateway_event_id, e.at, p.display_name AS by_name
               FROM pay_events e LEFT JOIN profiles p ON p.id = e.by_profile_id
              WHERE e.tenant_id = :tenant_id AND e.intent_id = :intent_id ORDER BY e.id',
            [':tenant_id' => $tenantId, ':intent_id' => $intentId]
        ));
    }

    // ---- refunds ----

    /** @param array<string, int|string|bool|null> $values */
    public function insertRefund(array $values): int
    {
        return $this->insert('pay_refunds', $values);
    }

    /** @param array<string, int|string|bool|null> $values */
    public function updateRefund(int $tenantId, int $id, array $values, string $now): void
    {
        $set = ['updated_at = :updated_at'];
        $params = [':tenant_id' => $tenantId, ':id' => $id, ':updated_at' => $now];
        foreach ($values as $column => $value) {
            $set[] = $column . ' = :' . $column;
            $params[':' . $column] = $value;
        }
        $this->db->run('UPDATE pay_refunds SET ' . implode(', ', $set) . ' WHERE tenant_id = :tenant_id AND id = :id', $params);
    }

    /** @return list<Refund> oldest first */
    public function refunds(int $tenantId, int $intentId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'intent_id' => (int) $row['intent_id'],
            'amount_minor' => (int) $row['amount_minor'],
            'reason' => (string) $row['reason'],
            'by_profile_id' => AccountingDb::int($row['by_profile_id']),
            'by_name' => is_string($row['by_name']) && $row['by_name'] !== '' ? $row['by_name'] : null,
            'request_key' => (string) $row['request_key'],
            'gateway_ref' => is_string($row['gateway_ref']) ? $row['gateway_ref'] : null,
            'outside' => DbBool::of($row['outside']),
            'state' => RefundState::from((string) $row['state']),
            'created_at' => (string) $row['created_at'],
        ], $this->db->all(
            'SELECT r.id, r.intent_id, r.amount_minor, r.reason, r.by_profile_id, p.display_name AS by_name, r.request_key,
                    r.gateway_ref, r.outside, r.state, r.created_at
               FROM pay_refunds r LEFT JOIN profiles p ON p.id = r.by_profile_id
              WHERE r.tenant_id = :tenant_id AND r.intent_id = :intent_id ORDER BY r.id',
            [':tenant_id' => $tenantId, ':intent_id' => $intentId]
        ));
    }

    // ---- reading ----

    /**
     * Newest first, with who paid.
     *
     * @param array{q?: string, state?: string, gateway?: string, problem?: bool, subject_type?: string, subject_id?: int, contact_id?: int} $filter
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, array $filter, int $limit, int $offset): array
    {
        $where = ['i.tenant_id = :tenant_id'];
        $params = [':tenant_id' => $tenantId];
        foreach (['state', 'gateway', 'subject_type', 'subject_id', 'contact_id'] as $column) {
            if (isset($filter[$column])) {
                $where[] = 'i.' . $column . ' = :' . $column;
                $params[':' . $column] = $filter[$column];
            }
        }
        if ($filter['problem'] ?? false) {
            $where[] = 'i.problem IS NOT NULL';
        }
        if (($filter['q'] ?? '') !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($filter['q'])) . '%';
            $match = [];
            foreach (['i.reference', 'i.gateway_ref', 'i.description', 'c.name', 'b.customer_name'] as $n => $column) {
                $match[] = 'LOWER(' . $column . ') LIKE :q' . $n . " ESCAPE '\\'";
                $params[':q' . $n] = $like;
            }
            $where[] = '(' . implode(' OR ', $match) . ')';
        }
        $from = " FROM pay_intents i
                  LEFT JOIN contacts c ON c.id = i.contact_id AND c.tenant_id = i.tenant_id
                  LEFT JOIN calendar_bookings b ON i.subject_type = 'booking' AND b.id = i.subject_id AND b.tenant_id = i.tenant_id
                 WHERE " . implode(' AND ', $where);
        $total = (int) ($this->db->one('SELECT COUNT(*) AS n' . $from, $params)['n'] ?? 0);
        $rows = $this->db->all(
            'SELECT i.' . str_replace([', ', ",\n        "], ', i.', self::COLUMNS) . ", COALESCE(c.name, b.customer_name, '') AS customer" . $from . ' ORDER BY i.id DESC LIMIT :limit OFFSET :offset',
            $params + [':limit' => $limit, ':offset' => $offset]
        );

        return ['rows' => $rows, 'total' => $total];
    }

    public function customerOf(int $tenantId, int $intentId): string
    {
        return (string) ($this->db->one(
            "SELECT COALESCE(c.name, b.customer_name, '') AS customer
               FROM pay_intents i
               LEFT JOIN contacts c ON c.id = i.contact_id AND c.tenant_id = i.tenant_id
               LEFT JOIN calendar_bookings b ON i.subject_type = 'booking' AND b.id = i.subject_id AND b.tenant_id = i.tenant_id
              WHERE i.tenant_id = :tenant_id AND i.id = :id",
            [':tenant_id' => $tenantId, ':id' => $intentId]
        )['customer'] ?? '');
    }

    /**
     * What a person has to look at: a problem, a hold about to run out, and a
     * refund nobody heard back about.
     *
     * @return list<array{intent: Intent, customer: string, why: string}>
     */
    public function waiting(int $tenantId, string $holdsBefore, string $refundsBefore): array
    {
        $rows = $this->db->all(
            'SELECT i.' . str_replace([', ', ",\n        "], ', i.', self::COLUMNS) . ", COALESCE(c.name, b.customer_name, '') AS customer,
                    CASE WHEN i.problem IS NOT NULL THEN i.problem WHEN i.state = 'authorised' THEN 'hold_ending' ELSE 'refund_pending' END AS why
               FROM pay_intents i
               LEFT JOIN contacts c ON c.id = i.contact_id AND c.tenant_id = i.tenant_id
               LEFT JOIN calendar_bookings b ON i.subject_type = 'booking' AND b.id = i.subject_id AND b.tenant_id = i.tenant_id
              WHERE i.tenant_id = :tenant_id
                AND (i.problem IS NOT NULL
                     OR (i.state = 'authorised' AND i.capture_by IS NOT NULL AND i.capture_by <= :holds)
                     OR EXISTS (SELECT 1 FROM pay_refunds r WHERE r.tenant_id = i.tenant_id AND r.intent_id = i.id AND r.state = 'pending' AND r.created_at <= :refunds))
              ORDER BY i.updated_at DESC, i.id DESC LIMIT 200",
            [':tenant_id' => $tenantId, ':holds' => $holdsBefore, ':refunds' => $refundsBefore]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = ['intent' => self::intent($row), 'customer' => (string) $row['customer'], 'why' => (string) $row['why']];
        }

        return $items;
    }

    /**
     * Payments the sweep may have work on, in every workspace, by id. One that
     * ran out is tried as soon as it does, and then once an hour.
     *
     * @return list<array{tenant_id: int, id: int}>
     */
    public function needingAttention(int $after, string $settledBefore, string $now, string $hourAgo, int $limit): array
    {
        // Every workspace's, as the job queue does; each row is handed to PaymentIntents under its own workspace.
        $rows = $this->db->all(
            "SELECT i.tenant_id, i.id FROM pay_intents i
              WHERE i.id > :after AND i.updated_at <= :settled AND (
                    (i.state = 'created' AND i.updated_at <= :hour)
                 OR (i.state = 'requires_action' AND i.expires_at <= :now AND (i.updated_at < i.expires_at OR i.updated_at <= :hour2))
                 OR (i.state = 'authorised' AND (i.outcome IS NULL OR i.subject_type IS NOT NULL OR i.capture_by <= :now2))
                 OR (i.outcome IS NULL AND i.state IN ('captured', 'partly_refunded', 'refunded', 'voided', 'failed', 'expired') AND (i.problem IS NULL OR i.problem NOT IN ('amount', 'currency')))
                 OR (i.outcome = 'kept' AND i.state IN ('refunded', 'voided'))
                 OR EXISTS (SELECT 1 FROM pay_refunds r WHERE r.tenant_id = i.tenant_id AND r.intent_id = i.id AND r.state = 'pending' AND r.gateway_ref IS NULL))
              ORDER BY i.id LIMIT :limit",
            [':after' => $after, ':settled' => $settledBefore, ':hour' => $hourAgo, ':now' => $now, ':hour2' => $hourAgo, ':now2' => $now, ':limit' => $limit]
        );

        return array_map(static fn (array $row): array => ['tenant_id' => (int) $row['tenant_id'], 'id' => (int) $row['id']], $rows);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return ($row is null ? null : Intent)
     */
    public static function intent(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $text = static fn (string $column): ?string => is_string($row[$column] ?? null) && $row[$column] !== '' ? $row[$column] : null;
        $instructions = json_decode((string) ($row['instructions'] ?? ''), true);

        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'reference' => (string) $row['reference'],
            'gateway' => (string) $row['gateway'],
            'gateway_ref' => $text('gateway_ref'),
            'subject_type' => $text('subject_type'),
            'subject_id' => AccountingDb::int($row['subject_id']),
            'contact_id' => AccountingDb::int($row['contact_id']),
            'description' => (string) $row['description'],
            'amount_minor' => (int) $row['amount_minor'],
            'captured_minor' => (int) $row['captured_minor'],
            'refunded_minor' => (int) $row['refunded_minor'],
            'currency' => trim((string) $row['currency']),
            'capture_mode' => (string) $row['capture_mode'],
            'state' => IntentState::from((string) $row['state']),
            'capture_by' => $text('capture_by'),
            'expires_at' => $text('expires_at'),
            'pay_url' => $text('pay_url'),
            'instructions' => is_array($instructions) ? array_map('strval', array_filter($instructions, 'is_scalar')) : [],
            'outcome' => $text('outcome'),
            'problem' => $text('problem'),
            'created_by_profile_id' => AccountingDb::int($row['created_by_profile_id']),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /** A UTC time from the database as the API gives it. */
    public static function toApi(string $at): string
    {
        return (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    /** @param array<string, int|string|bool|null> $values */
    private function insert(string $table, array $values): int
    {
        $params = [];
        foreach ($values as $column => $value) {
            $params[':' . $column] = $value;
        }

        return $this->db->insert('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_keys($params)) . ')', $params);
    }

    private function forUpdate(): string
    {
        return $this->db->isPostgres() ? ' FOR UPDATE' : '';
    }
}
