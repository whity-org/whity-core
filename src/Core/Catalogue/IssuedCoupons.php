<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Sdk\Promotions\IssuedCoupon;
use Whity\Sdk\Promotions\NewCoupon;
use Whity\Sdk\Promotions\PromotionRejected;

/**
 * Coupons given to one customer by a plugin or a core feature (WHIT-1552, SDK
 * 1.204, migration 419). Each is a `code` row of `promo_rules` with the person
 * it is for, so {@see Promotions} takes it off like any coupon and
 * {@see \Whity\Sdk\Promotions\PromotionRules} keeps it theirs alone.
 *
 * ONCE PER SOURCE: `(tenant_id, source_type, source_id)` is unique, also after
 * a revoke. Two calls at once both insert with ON CONFLICT DO NOTHING, and the
 * one that loses reads the winner's, so neither fails nor gives two; nothing
 * here aborts the caller's transaction.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class IssuedCoupons
{
    /** No 0/O, 1/I: read aloud at a counter. */
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const CODE_LENGTH = 8;
    private const MAX_PER_PAGE = 200;
    private const SELECT = 'SELECT r.*, p.display_name AS profile_name,
            (SELECT COUNT(*) FROM promo_redemptions u WHERE u.tenant_id = r.tenant_id AND u.rule_id = r.id AND u.voided_at IS NULL) AS uses
          FROM promo_rules r
          LEFT JOIN profiles p ON p.id = r.issued_to_profile_id
         WHERE r.tenant_id = :tenant_id AND r.source_type IS NOT NULL';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param \Closure(int): string $currencyFor the workspace's currency
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $currencyFor,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    /** @throws PromotionRejected `not_a_customer` when the person isn't the workspace's */
    public function issue(int $tenantId, NewCoupon $coupon): IssuedCoupon
    {
        $had = $this->find($tenantId, $coupon->sourceType, $coupon->sourceId);
        if ($had !== null) {
            return $had;
        }
        if (!$this->belongs($tenantId, $coupon->profileId)) {
            throw new PromotionRejected('This person isn\'t a customer here.', PromotionRejected::NOT_A_CUSTOMER);
        }
        $now = ($this->clock)();
        if ($coupon->expiresAt !== null && ($coupon->expiresAt <= $now || $coupon->expiresAt > $now->modify('+' . NewCoupon::MAX_DAYS . ' days'))) {
            throw new \InvalidArgumentException('A coupon ends in the future, within ' . NewCoupon::MAX_DAYS . ' days');
        }
        if (max($coupon->amountMinor ?? 0, $coupon->minSubtotalMinor ?? 0) > Listings::MAX_PRICE) {
            throw new \InvalidArgumentException('That amount is more than anything can cost');
        }
        $workspace = ($this->currencyFor)($tenantId);
        $values = [
            ':tenant_id' => $tenantId,
            ':name' => LocalizedText::resolve($coupon->name, 'en'),
            ':names' => LocalizedText::encode($coupon->name),
            ':percent_bp' => $coupon->percentBp,
            ':amount_minor' => $coupon->amountMinor,
            ':currency' => $coupon->amountMinor === null ? $workspace : ($coupon->currency ?? $workspace),
            ':min_subtotal_minor' => $coupon->minSubtotalMinor,
            ':ends_at' => $coupon->expiresAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ':max_uses' => $coupon->singleUse ? 1 : null,
            ':single_use' => $coupon->singleUse,
            ':profile' => $coupon->profileId,
            ':source_type' => $coupon->sourceType,
            ':source_id' => $coupon->sourceId,
        ];
        for ($try = 0; $try < 5; $try++) {
            $id = $this->db->insert(
                'INSERT INTO promo_rules (tenant_id, kind, name, names, code, percent_bp, amount_minor, currency, min_subtotal_minor, ends_at, max_uses, single_use, issued_to_profile_id, source_type, source_id)
                 VALUES (:tenant_id, \'code\', :name, :names, :code, :percent_bp, :amount_minor, :currency, :min_subtotal_minor, :ends_at, :max_uses, :single_use, :profile, :source_type, :source_id)
                 ON CONFLICT DO NOTHING',
                $values + [':code' => self::code($coupon->codePrefix)]
            );
            if ($id > 0) {
                return $this->byId($tenantId, $id) ?? throw new \LogicException('The coupon just made is not there');
            }
            // Either this source won elsewhere a moment ago, or the code was taken: then another code.
            $had = $this->find($tenantId, $coupon->sourceType, $coupon->sourceId);
            if ($had !== null) {
                return $had;
            }
        }

        throw new \RuntimeException('No free coupon code was found; try again');
    }

    public function revoke(int $tenantId, string $sourceType, int $sourceId): ?IssuedCoupon
    {
        $this->db->run(
            'UPDATE promo_rules SET revoked_at = CURRENT_TIMESTAMP, archived_at = COALESCE(archived_at, CURRENT_TIMESTAMP), updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND source_type = :type AND source_id = :id AND revoked_at IS NULL',
            [':tenant_id' => $tenantId, ':type' => $sourceType, ':id' => $sourceId]
        );

        return $this->find($tenantId, $sourceType, $sourceId);
    }

    public function find(int $tenantId, string $sourceType, int $sourceId): ?IssuedCoupon
    {
        $row = $this->db->one(
            self::SELECT . ' AND r.source_type = :type AND r.source_id = :id',
            [':tenant_id' => $tenantId, ':type' => $sourceType, ':id' => $sourceId]
        );

        return $row === null ? null : self::coupon($row);
    }

    public function byId(int $tenantId, int $id): ?IssuedCoupon
    {
        $row = $this->db->one(self::SELECT . ' AND r.id = :id', [':tenant_id' => $tenantId, ':id' => $id]);

        return $row === null ? null : self::coupon($row);
    }

    /**
     * For the people who keep coupons: newest first, with who has each.
     *
     * @param array{profile_id?: int|null, source_type?: string|null, state?: string|null} $filter
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $where = '';
        $params = [':tenant_id' => $tenantId];
        if (($filter['profile_id'] ?? null) !== null) {
            $where .= ' AND r.issued_to_profile_id = :profile';
            $params[':profile'] = $filter['profile_id'];
        }
        if (($filter['source_type'] ?? null) !== null) {
            $where .= ' AND r.source_type = :type';
            $params[':type'] = $filter['source_type'];
        }
        $state = $filter['state'] ?? null;
        $rows = $this->shown($tenantId, $this->db->all(self::SELECT . $where . ' ORDER BY r.id DESC', $params));
        $now = ($this->clock)();
        $all = [];
        foreach ($rows as $row) {
            $shown = $this->present(self::coupon($row), $row, $now);
            if ($state === null || $shown['state'] === $state) {
                $all[] = $shown;
            }
        }

        return ['data' => array_slice($all, $offset, min($limit, self::MAX_PER_PAGE)), 'total' => count($all)];
    }

    /** @return array<string, mixed>|null */
    public function show(int $tenantId, int $id): ?array
    {
        $row = $this->db->one(self::SELECT . ' AND r.id = :id', [':tenant_id' => $tenantId, ':id' => $id]);

        return $row === null ? null : $this->present(self::coupon($row), $this->shown($tenantId, [$row])[0], ($this->clock)());
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function shown(int $tenantId, array $rows): array
    {
        return \Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $rows, $tenantId, ['profile_name' => 'issued_to_profile_id']);
    }

    /**
     * A customer's own, for their area: the ones they can use, and the ones
     * used or ended in the last 90 days. Revoked ones are not shown.
     *
     * @return list<array<string, mixed>>
     */
    public function forCustomer(int $tenantId, int $profileId): array
    {
        $now = ($this->clock)();
        $since = $now->modify('-90 days');
        $out = [];
        foreach ($this->db->all(self::SELECT . ' AND r.issued_to_profile_id = :profile AND r.revoked_at IS NULL AND r.archived_at IS NULL ORDER BY r.id DESC', [':tenant_id' => $tenantId, ':profile' => $profileId]) as $row) {
            $coupon = self::coupon($row);
            $state = $coupon->state($now);
            if ($state !== IssuedCoupon::LIVE && max($coupon->issuedAt, $coupon->expiresAt ?? $coupon->issuedAt) < $since) {
                continue;
            }
            $out[] = [
                'code' => $coupon->code,
                'names' => $coupon->name,
                'percent_bp' => $coupon->percentBp,
                'amount_minor' => $coupon->amountMinor,
                'currency' => $coupon->currency,
                'min_subtotal_minor' => $coupon->minSubtotalMinor,
                'expires_at' => self::iso($coupon->expiresAt),
                'single_use' => $coupon->singleUse,
                'state' => $state,
            ];
        }

        // What they can use first.
        usort($out, static fn (array $a, array $b): int => ($a['state'] !== IssuedCoupon::LIVE) <=> ($b['state'] !== IssuedCoupon::LIVE));

        return $out;
    }


    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(IssuedCoupon $c, array $row, \DateTimeImmutable $now): array
    {
        return [
            'id' => $c->id,
            'code' => $c->code,
            'profile' => ['id' => $c->profileId, 'name' => (string) ($row['profile_name'] ?? '')],
            'source_type' => $c->sourceType,
            'source_id' => $c->sourceId,
            'names' => $c->name,
            'percent_bp' => $c->percentBp,
            'amount_minor' => $c->amountMinor,
            'currency' => $c->currency,
            'min_subtotal_minor' => $c->minSubtotalMinor,
            'expires_at' => self::iso($c->expiresAt),
            'single_use' => $c->singleUse,
            'used_count' => $c->uses,
            'state' => $c->state($now),
            'issued_at' => self::iso($c->issuedAt),
            'revoked_at' => self::iso($c->revokedAt),
        ];
    }

    /** @param array<string, mixed> $row */
    private static function coupon(array $row): IssuedCoupon
    {
        $at = static fn (mixed $v): ?\DateTimeImmutable => $v === null ? null : new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC'));
        $revoked = $at($row['revoked_at']) ?? $at($row['archived_at']);

        return new IssuedCoupon(
            (int) $row['id'],
            (string) $row['code'],
            (int) $row['issued_to_profile_id'],
            (string) $row['source_type'],
            (int) $row['source_id'],
            LocalizedText::decode($row['names']),
            InventoryDb::int($row['percent_bp']),
            InventoryDb::int($row['amount_minor']),
            (string) $row['currency'],
            $at($row['ends_at']),
            DbBool::of($row['single_use']),
            InventoryDb::int($row['min_subtotal_minor']),
            (int) $row['uses'],
            $revoked,
            $at($row['created_at']) ?? new \DateTimeImmutable(),
        );
    }

    private static function iso(?\DateTimeImmutable $at): ?string
    {
        return $at?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** A member of the workspace, or the person behind one of its contacts. */
    private function belongs(int $tenantId, int $profileId): bool
    {
        return $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile AND status = 'active'
             UNION ALL
             SELECT 1 AS hit FROM contacts WHERE tenant_id = :tenant_id2 AND profile_id = :profile2 AND archived_at IS NULL",
            [':tenant_id' => $tenantId, ':profile' => $profileId, ':tenant_id2' => $tenantId, ':profile2' => $profileId]
        ) !== null;
    }

    private static function code(?string $prefix): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return ($prefix ?? 'C') . '-' . $code;
    }
}
