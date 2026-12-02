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
 * For now a person types the rate. Working it out from costs and logged time,
 * with the reasons beside it, comes with the rate page (P4).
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

    /** @return list<array<string, mixed>> newest first */
    public function history(int $tenantId, int $catalogId): array
    {
        $this->currency($tenantId, $catalogId);

        return array_map(self::present(...), $this->db->all(
            'SELECT r.*, p.display_name AS approved_by_name FROM prop_rates r LEFT JOIN profiles p ON p.id = r.approved_by_profile_id
              WHERE r.tenant_id = :tenant_id AND r.catalog_id = :catalog_id ORDER BY r.id DESC LIMIT 100',
            [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
        ));
    }

    /**
     * A person approves a rate for a catalog; the one before is replaced.
     *
     * @param array<string, mixed> $data `rate_minor`, `note`
     * @return array<string, mixed>
     */
    public function approve(int $tenantId, int $catalogId, array $data, ?int $actor): array
    {
        $currency = $this->currency($tenantId, $catalogId);
        $rate = $data['rate_minor'] ?? null;
        if (!is_int($rate) || $rate < 1 || $rate > 1000000000) {
            throw ProposalsRejectedException::field('rate_minor', 'Type the rate for an hour, more than 0');
        }
        $note = $data['note'] ?? '';
        if (!is_string($note) || mb_strlen(trim($note)) > 500) {
            throw ProposalsRejectedException::field('note', 'The note is at most 500 characters');
        }
        $id = $this->db->transaction(function () use ($tenantId, $catalogId, $currency, $rate, $note, $actor): int {
            $this->db->run(
                "UPDATE prop_rates SET status = 'replaced' WHERE tenant_id = :tenant_id AND catalog_id = :catalog_id AND status = 'approved'",
                [':tenant_id' => $tenantId, ':catalog_id' => $catalogId]
            );
            try {
                return $this->db->insert(
                    "INSERT INTO prop_rates (tenant_id, catalog_id, rate_minor, currency, status, note, approved_by_profile_id, approved_at)
                     VALUES (:tenant_id, :catalog_id, :rate, :currency, 'approved', :note, :actor, :now)",
                    [
                        ':tenant_id' => $tenantId, ':catalog_id' => $catalogId, ':rate' => $rate, ':currency' => $currency, ':note' => trim($note),
                        ':actor' => $actor, ':now' => ($this->now)()->format('Y-m-d H:i:s'),
                    ]
                );
            } catch (\PDOException $e) {
                if (InventoryDb::isUniqueViolation($e)) {
                    throw ProposalsRejectedException::conflict('Someone else just approved a rate. Look at it and try again.', 'exists');
                }
                throw $e;
            }
        });
        $payload = ['tenant_id' => $tenantId, 'catalog_id' => $catalogId, 'rate_id' => $id, 'rate_minor' => $rate, 'currency' => $currency, 'acting_profile_id' => $actor];
        $this->hooks?->dispatch(Events::PROPOSALS_RATE_APPROVED, $payload);
        try {
            $this->hooks?->dispatchAsync(Events::PROPOSALS_RATE_APPROVED_ASYNC, $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[proposals] ' . Events::PROPOSALS_RATE_APPROVED_ASYNC . ' could not be queued', $e);
        }

        return $this->current($tenantId, $catalogId) ?? throw ProposalsRejectedException::notFound('Rate');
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
        ];
    }
}
