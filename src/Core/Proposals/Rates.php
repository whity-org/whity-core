<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * The hourly rate proposals are priced at (WHIT-1479, design section 44 §7,
 * register PQ.13). One approved rate per catalog; approving another replaces
 * it, and drafts keep the rate they started with until a person moves them.
 *
 * A person types it, or approves one worked out from costs and logged time
 * ({@see RateWorking}), whose working is kept on the row as it was that day
 * (WHIT-1484). The monthly job only proposes; a person decides.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Rates
{
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /** @param (\Closure(): \DateTimeImmutable)|null $now UTC now */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly ?HookManager $hooks = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** @return array<string, mixed>|null the rate new drafts use */
    public function current(int $tenantId, int $catalogId): ?array
    {
        $row = $this->db->one(
            "SELECT r.*, p.display_name AS approved_by_name FROM prop_rates r LEFT JOIN profiles p ON p.id = r.approved_by_profile_id
              WHERE r.tenant_id = :tenant_id AND r.catalog_id = :catalog_id AND r.status = 'approved'",
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
        );

        return $row === null ? null : self::present($row);
    }

    /** @return list<array<string, mixed>> the rates in use so far, newest first */
    public function history(int $tenantId, int $catalogId): array
    {
        $this->currency($tenantId, $catalogId);

        return array_map(self::present(...), $this->db->all(
            'SELECT r.*, p.display_name AS approved_by_name FROM prop_rates r LEFT JOIN profiles p ON p.id = r.approved_by_profile_id
              WHERE r.tenant_id = :tenant_id AND r.catalog_id = :catalog_id AND r.approved_at IS NOT NULL ORDER BY r.approved_at DESC, r.id DESC LIMIT 100',
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
        ));
    }

    /**
     * A person approves a rate for a catalog; the one before is replaced.
     *
     * @param array<string, mixed> $data `rate_minor`, `note`
     * @param array<string, mixed>|null $work how it was worked out ({@see RateWorking::work()}), or null for a typed rate
     * @return array<string, mixed>
     */
    public function approve(int $tenantId, int $catalogId, array $data, ?int $actor, ?array $work = null): array
    {
        $currency = $this->currency($tenantId, $catalogId);
        $rate = $data['rate_minor'] ?? null;
        if (!is_int($rate) || $rate < 1 || $rate > 1000000000) {
            throw ProposalsRejectedException::field('rate_minor', 'Type the rate for an hour, more than 0', code: 'rate_empty');
        }
        $note = $data['note'] ?? '';
        if (!is_string($note) || mb_strlen(trim($note)) > 500) {
            throw ProposalsRejectedException::field('note', 'The note is at most 500 characters', code: 'text_long', more: ['max' => 500]);
        }
        $id = $this->db->transaction(function () use ($tenantId, $catalogId, $currency, $rate, $note, $actor, $work): int {
            $this->replaceCurrent($tenantId, $catalogId);
            // Whatever waited was measured against the rate this one replaces.
            $this->db->run("UPDATE prop_rates SET status = 'replaced' WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND status = 'proposed'", [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]);
            $id = $this->insert($tenantId, $catalogId, 'approved', $rate, $currency, trim($note), $work, $actor);
            $this->lockTime($tenantId, $id);

            return $id;
        });

        return $this->approved($tenantId, $catalogId, $id, $actor);
    }

    /**
     * A rate worked out by the monthly job, waiting for a person. It takes the
     * place of one still waiting: only the latest figures are worth a decision.
     *
     * @param array<string, mixed> $work {@see RateWorking::work()}, with a rate
     * @return int the rate's id
     */
    public function propose(int $tenantId, int $catalogId, array $work, string $note): int
    {
        $currency = $this->currency($tenantId, $catalogId);
        $id = $this->db->transaction(function () use ($tenantId, $catalogId, $currency, $work, $note): int {
            $this->db->run(
                "UPDATE prop_rates SET status = 'replaced' WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND status = 'proposed'",
                [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
            );

            return $this->insert($tenantId, $catalogId, 'proposed', (int) $work['rate_minor'], $currency, $note, $work, null);
        });
        $this->event(Events::PROPOSALS_RATE_PROPOSED, [
            'tenant_id' => $tenantId, 'catalog_id' => $catalogId, 'rate_id' => $id, 'rate_minor' => (int) $work['rate_minor'], 'currency' => $currency,
            'current_rate_minor' => $this->current($tenantId, $catalogId)['rate_minor'] ?? null, 'period_from' => $work['period_from'], 'period_to' => $work['period_to'],
        ]);

        return $id;
    }

    /** Whether a rate for this period was already worked out, approved or turned down. */
    public function lookedAt(int $tenantId, int $catalogId, string $periodTo): bool
    {
        return $this->db->one(
            'SELECT id FROM prop_rates WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND period_to >= :period_to LIMIT 1',
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':period_to' => $periodTo]
        ) !== null;
    }

    /** @return array<string, mixed>|null the rate waiting for a person */
    public function proposed(int $tenantId, int $catalogId): ?array
    {
        $row = $this->db->one(
            "SELECT r.*, NULL AS approved_by_name FROM prop_rates r WHERE r.tenant_id = :tenant_id AND r.catalog_id = :catalog_id AND r.status = 'proposed'",
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
        );

        return $row === null ? null : self::present($row);
    }

    /**
     * A person approves the rate that was waiting.
     *
     * @return array<string, mixed> the rate, now the one in use
     */
    public function approveProposed(int $tenantId, int $rateId, ?int $actor): array
    {
        $catalogId = (int) $this->row($tenantId, $rateId)['catalog_id'];
        $this->db->transaction(function () use ($tenantId, $catalogId, $rateId, $actor): void {
            $this->replaceCurrent($tenantId, $catalogId);
            $this->decide($tenantId, $rateId, 'approved', $actor);
            $this->lockTime($tenantId, $rateId);
        });

        return $this->approved($tenantId, $catalogId, $rateId, $actor);
    }

    /** A person turns the waiting rate down; the one in use stays. */
    public function dismiss(int $tenantId, int $rateId, ?int $actor): void
    {
        $this->row($tenantId, $rateId);
        $this->decide($tenantId, $rateId, 'dismissed', $actor);
    }

    /**
     * How a rate was made, as it was that day, or null when a person typed it.
     * It names salaries: for `proposals:rates` with access to the books only.
     *
     * @return array<string, mixed>|null
     */
    public function working(int $tenantId, int $rateId): ?array
    {
        $r = $this->row($tenantId, $rateId);
        if ($r['period_from'] === null) {
            return null;
        }
        $list = static fn (mixed $json): array => is_string($json) ? (array) json_decode($json, true) : [];
        $costs = (int) $r['costs_minor'];
        $minutes = (int) $r['billable_minutes'];

        return [
            'period_from' => substr((string) $r['period_from'], 0, 10), 'period_to' => substr((string) $r['period_to'], 0, 10),
            'accounts' => $list($r['costs']), 'costs_minor' => $costs, 'people' => $list($r['hours']),
            'estimate' => is_string($r['estimate']) ? $list($r['estimate']) : null, 'billable_minutes' => $minutes,
            'margin_bp' => (int) $r['margin_bp'], 'markup_bp' => RateWorking::markup((int) $r['margin_bp']), 'step_minor' => (int) $r['step_minor'],
            'cost_per_hour_minor' => intdiv($costs * 60 + intdiv($minutes, 2), $minutes),
            'before_rounding_minor' => RateWorking::rate($costs, $minutes, (int) $r['margin_bp'], 1),
            'rate_minor' => (int) $r['rate_minor'],
        ];
    }

    private function replaceCurrent(int $tenantId, int $catalogId): void
    {
        $this->db->run(
            "UPDATE prop_rates SET status = 'replaced' WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND status = 'approved'",
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
        );
    }

    private function decide(int $tenantId, int $rateId, string $status, ?int $actor): void
    {
        $now = $this->stamp();
        $done = $this->quietly(fn (): int => $this->db->run(
            "UPDATE prop_rates SET status = :status, decided_by_profile_id = :decided_by, decided_at = :decided_at, approved_by_profile_id = :approved_by, approved_at = :approved_at
              WHERE tenant_id = :tenant_id AND id = :id AND status = 'proposed'",
            [
                ':status' => $status, ':decided_by' => $actor, ':decided_at' => $now, ':approved_by' => $status === 'approved' ? $actor : null,
                ':approved_at' => $status === 'approved' ? $now : null, ':tenant_id' => $tenantId, ':id' => $rateId,
            ]
        )->rowCount());
        if ($done !== 1) {
            throw ProposalsRejectedException::conflict('This rate was already decided, or a newer one took its place', 'decided');
        }
    }

    /** @param array<string, mixed>|null $work null for a rate a person typed */
    private function insert(int $tenantId, int $catalogId, string $status, int $rate, string $currency, string $note, ?array $work, ?int $actor): int
    {
        $json = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $kept = $work === null ? [] : array_map(static function (array $a): array {
            unset($a['included'], $a['kind']);

            return $a;
        }, array_values(array_filter($work['accounts'], static fn (array $a): bool => $a['included'])));

        return $this->quietly(fn (): int => $this->db->insert(
            'INSERT INTO prop_rates (tenant_id, catalog_id, rate_minor, currency, status, note, approved_by_profile_id, approved_at, created_at,
                    period_from, period_to, costs, costs_minor, hours, billable_minutes, estimate, margin_bp, step_minor)
             VALUES (:tenant_id, :catalog_id, :rate, :currency, :status, :note, :actor, :approved_at, :created_at,
                    :period_from, :period_to, :costs, :costs_minor, :hours, :billable_minutes, :estimate, :margin_bp, :step_minor)',
            [
                ':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':rate' => $rate, ':currency' => $currency, ':status' => $status, ':note' => $note,
                ':actor' => $actor, ':approved_at' => $status === 'approved' ? $this->stamp() : null, ':created_at' => $this->stamp(),
                ':period_from' => $work['period_from'] ?? null, ':period_to' => $work['period_to'] ?? null,
                ':costs' => $work === null ? null : $json($kept), ':costs_minor' => $work['costs_minor'] ?? null,
                // An estimate stands in for the logged hours, so those are not part of how it was made.
                ':hours' => $work === null ? null : $json($work['estimate'] === null ? $work['people'] : []), ':billable_minutes' => $work['billable_minutes'] ?? null,
                ':estimate' => ($work['estimate'] ?? null) === null ? null : $json($work['estimate']),
                ':margin_bp' => $work['margin_bp'] ?? null, ':step_minor' => $work['step_minor'] ?? null,
            ]
        ));
    }

    /** The logged time an approved rate was worked out from can't change under it (section 44 §6). */
    private function lockTime(int $tenantId, int $rateId): void
    {
        $r = $this->row($tenantId, $rateId);
        if ($r['period_from'] === null || $r['estimate'] !== null) {
            return;
        }
        $this->db->run(
            'UPDATE time_entries SET locked_at = :now WHERE tenant_id = :tenant_id AND locked_at IS NULL AND running_since IS NULL AND work_date >= :from AND work_date <= :to',
            [':now' => $this->stamp(), ':tenant_id' => $tenantId, ':from' => substr((string) $r['period_from'], 0, 10), ':to' => substr((string) $r['period_to'], 0, 10)]
        );
    }

    /** @return array<string, mixed> */
    private function approved(int $tenantId, int $catalogId, int $id, ?int $actor): array
    {
        $rate = $this->current($tenantId, $catalogId) ?? throw ProposalsRejectedException::notFound('Rate');
        $this->event(Events::PROPOSALS_RATE_APPROVED, [
            'tenant_id' => $tenantId, 'catalog_id' => $catalogId, 'rate_id' => $id, 'rate_minor' => $rate['rate_minor'], 'currency' => $rate['currency'], 'acting_profile_id' => $actor,
        ]);

        return $rate;
    }

    /** @param array<string, mixed> $payload */
    private function event(string $event, array $payload): void
    {
        $this->hooks?->dispatch($event, $payload);
        try {
            $this->hooks?->dispatchAsync($event . '.async', $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[proposals] ' . $event . '.async could not be queued', $e);
        }
    }

    /**
     * Two people deciding at once: the second is told, not shown an error.
     *
     * @param callable(): int $write
     */
    private function quietly(callable $write): int
    {
        try {
            return $write();
        } catch (\PDOException $e) {
            if (InventoryDb::isUniqueViolation($e)) {
                throw ProposalsRejectedException::conflict('Someone else just approved a rate. Look at it and try again.', 'exists');
            }
            throw $e;
        }
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $rateId): array
    {
        return $this->db->one('SELECT * FROM prop_rates WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $rateId])
            ?? throw ProposalsRejectedException::notFound('Rate');
    }

    private function currency(int $tenantId, int $catalogId): string
    {
        $row = $this->db->one('SELECT currency FROM prop_catalogs WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $catalogId])
            ?? throw ProposalsRejectedException::notFound('Catalog');

        return (string) $row['currency'];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function present(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'catalog_id' => (int) $r['catalog_id'],
            'rate_minor' => (int) $r['rate_minor'],
            'currency' => (string) $r['currency'],
            'status' => (string) $r['status'],
            'note' => (string) $r['note'],
            'approved_by_profile_id' => InventoryDb::int($r['approved_by_profile_id']),
            'approved_by_name' => is_string($r['approved_by_name']) ? $r['approved_by_name'] : null,
            'approved_at' => is_string($r['approved_at']) ? $r['approved_at'] : null,
            'worked_out' => $r['period_from'] !== null,
            'estimated' => $r['estimate'] !== null,
            'period_from' => is_string($r['period_from']) ? substr($r['period_from'], 0, 10) : null,
            'period_to' => is_string($r['period_to']) ? substr($r['period_to'], 0, 10) : null,
        ];
    }
}
