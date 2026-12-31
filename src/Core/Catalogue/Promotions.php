<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Calendar\Interval;
use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\Customer;
use Whity\Sdk\Promotions\Discount;
use Whity\Sdk\Promotions\Discounts;
use Whity\Sdk\Promotions\Promotion;
use Whity\Sdk\Promotions\PromotionCondition;
use Whity\Sdk\Promotions\PromotionRejected;
use Whity\Sdk\Promotions\PromotionRules;

/**
 * The coupons and offers a workspace runs on what it sells, and who used them
 * (WHIT-1520, design section 45 §6.2). What comes off is decided by
 * {@see PromotionRules}; this class keeps the promotions and counts the uses.
 *
 * NOT THE INSTALLATION'S OWN promotions on its plans: those are
 * {@see \Whity\Core\Promotion\PromotionRepository} and share the same rules.
 *
 * A USE belongs to whatever was bought, `(subject_type, subject_id)`: `order`
 * when orders come (MK4), a plugin's booking until then. The limits are looked
 * at with the promotion's row locked, and one thing counts once.
 *
 * TENANT-OWNED: every statement binds `tenant_id`. A platform's promotion
 * (MK1) will belong to the platform's own workspace, with `platform_id` set;
 * until then every read asks for the shop's own.
 */
final class Promotions
{
    public const MAX_PERCENT_BP = 10_000;
    public const MAX_TARGETS = 200;
    /** What a workspace makes itself; a sponsored place is sold by a platform. */
    public const KINDS = [Promotion::CODE, Promotion::AUTOMATIC, Promotion::FREE_DELIVERY];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param \Closure(int): string $currencyFor the workspace's currency
     * @param \Closure(int): list<PromotionCondition> $conditionsIn of the plugins on in this workspace
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Listings $listings,
        private readonly Categories $categories,
        private readonly \Closure $currencyFor,
        private readonly \Closure $conditionsIn,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    // ── keeping them ─────────────────────────────────────────────────────

    /**
     * Newest first, with how much each was used. Not the coupons given to one
     * customer: those are {@see IssuedCoupons}, and may be thousands.
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, int $limit = 50, int $offset = 0): array
    {
        $total = $this->db->one(
            'SELECT COUNT(*) AS n FROM promo_rules WHERE tenant_id = :tenant_id AND platform_id IS NULL AND archived_at IS NULL AND source_type IS NULL',
            [':tenant_id' => $tenantId]
        );

        return [
            'data' => $this->present($tenantId, $this->db->all(
                'SELECT * FROM promo_rules WHERE tenant_id = :tenant_id AND platform_id IS NULL AND archived_at IS NULL AND source_type IS NULL ORDER BY id DESC LIMIT :limit OFFSET :offset',
                [':tenant_id' => $tenantId, ':limit' => $limit, ':offset' => $offset]
            )),
            'total' => (int) ($total['n'] ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    public function show(int $tenantId, int $id): array
    {
        return $this->present($tenantId, [$this->row($tenantId, $id)])[0];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(int $tenantId, array $input, ?int $actor): array
    {
        $kind = $input['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            throw CatalogueRejectedException::field('kind', 'Choose a code, an automatic offer or free delivery.', code: 'kind_needed');
        }
        $values = $this->values($tenantId, $input, $kind, null) + ['currency' => ($this->currencyFor)($tenantId), 'kind' => $kind, 'created_by_profile_id' => $actor];
        $columns = array_keys($values);
        $id = self::unique(fn (): int => $this->db->insert(
            'INSERT INTO promo_rules (tenant_id, ' . implode(', ', $columns) . ') VALUES (:tenant_id, :' . implode(', :', $columns) . ')',
            [':tenant_id' => $tenantId] + self::bind($values)
        ));

        return $this->show($tenantId, $id);
    }

    /**
     * Fields left out keep their value. Its kind and currency never change.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $id, array $input): array
    {
        $row = $this->row($tenantId, $id);
        $now = self::promotion($row);
        $values = $this->values($tenantId, $input + self::written($now), $now->kind, $now);
        self::unique(fn (): mixed => $this->db->run(
            'UPDATE promo_rules SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = :' . $c, array_keys($values))) . ', updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id] + self::bind($values)
        ));

        return $this->show($tenantId, $id);
    }

    /** Its uses stay: they say why somebody paid less. The code is free again. */
    public function delete(int $tenantId, int $id): void
    {
        $this->row($tenantId, $id);
        $this->db->run('UPDATE promo_rules SET archived_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
    }

    /** @return list<array{key: string, label: array<string, string>}> what plugins add here that a promotion may ask for */
    public function conditions(int $tenantId): array
    {
        return array_map(static fn (PromotionCondition $c): array => ['key' => $c->key(), 'label' => $c->label()], ($this->conditionsIn)($tenantId));
    }

    // ── using them ───────────────────────────────────────────────────────

    public function discounts(int $tenantId, Basket $basket): Discounts
    {
        $rows = $this->db->all(
            'SELECT * FROM promo_rules WHERE tenant_id = :tenant_id AND platform_id IS NULL AND archived_at IS NULL AND (code IS NULL OR code = :code) ORDER BY id',
            [':tenant_id' => $tenantId, ':code' => PromotionRules::normalizeCode($basket->code) ?? '']
        );

        return PromotionRules::choose(
            array_map(self::promotion(...), $rows),
            $basket,
            fn (Promotion $p): array => $this->uses($tenantId, $p->id, $basket->customer),
            ($this->conditionsIn)($tenantId),
            ($this->clock)()
        );
    }

    /** @throws PromotionRejected when one can no longer be used; nothing is counted then */
    public function redeem(int $tenantId, Discounts $discounts, string $subjectType, int $subjectId, Customer $customer): void
    {
        self::assertSubject($subjectType, $subjectId);
        $all = $discounts->all();
        // Always locked in the same order, so two orders never wait for each other.
        usort($all, static fn (Discount $a, Discount $b): int => $a->promotion->id <=> $b->promotion->id);
        $this->db->transaction(function () use ($tenantId, $all, $subjectType, $subjectId, $customer): void {
            foreach ($all as $discount) {
                $row = $this->db->one(
                    'SELECT * FROM promo_rules WHERE tenant_id = :tenant_id AND id = :id AND platform_id IS NULL AND archived_at IS NULL' . ($this->db->isPostgres() ? ' FOR UPDATE' : ''),
                    [':tenant_id' => $tenantId, ':id' => $discount->promotion->id]
                ) ?? throw PromotionRules::rejected(PromotionRejected::NOT_FOUND);
                $promotion = self::promotion($row);
                $subject = [':tenant_id' => $tenantId, ':rule' => $promotion->id, ':type' => $subjectType, ':subject' => $subjectId];
                if ($this->db->one('SELECT id FROM promo_redemptions WHERE tenant_id = :tenant_id AND rule_id = :rule AND subject_type = :type AND subject_id = :subject AND voided_at IS NULL', $subject) !== null) {
                    continue;
                }
                $why = PromotionRules::refusal($promotion, $this->uses($tenantId, $promotion->id, $customer), $customer, ($this->clock)());
                if ($why !== null) {
                    throw PromotionRules::rejected($why, $promotion);
                }
                $this->db->run(
                    'INSERT INTO promo_redemptions (tenant_id, rule_id, subject_type, subject_id, profile_id, contact_id, guest_hash, amount_minor, currency)
                     VALUES (:tenant_id, :rule, :type, :subject, :profile, :contact, :guest, :amount, :currency)',
                    $subject + [':profile' => $customer->profileId, ':contact' => $customer->contactId, ':guest' => $customer->guestHash(), ':amount' => $discount->amountMinor, ':currency' => $discount->currency]
                );
            }
        });
    }

    public function release(int $tenantId, string $subjectType, int $subjectId): int
    {
        self::assertSubject($subjectType, $subjectId);

        return $this->db->run(
            'UPDATE promo_redemptions SET voided_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND subject_type = :type AND subject_id = :subject AND voided_at IS NULL',
            [':tenant_id' => $tenantId, ':type' => $subjectType, ':subject' => $subjectId]
        )->rowCount();
    }

    /** @return array{0: int, 1: int} how often it was used, and by this customer */
    private function uses(int $tenantId, int $id, Customer $customer): array
    {
        $row = $this->db->one(
            'SELECT COUNT(*) AS used,
                    COALESCE(SUM(CASE WHEN profile_id = :profile OR contact_id = :contact OR guest_hash = :guest THEN 1 ELSE 0 END), 0) AS theirs
               FROM promo_redemptions WHERE tenant_id = :tenant_id AND rule_id = :rule AND voided_at IS NULL',
            // Nobody has id 0 or an empty hash, so an unknown customer matches nothing.
            [':tenant_id' => $tenantId, ':rule' => $id, ':profile' => $customer->profileId ?? 0, ':contact' => $customer->contactId ?? 0, ':guest' => $customer->guestHash() ?? '']
        );

        return [(int) ($row['used'] ?? 0), (int) ($row['theirs'] ?? 0)];
    }

    private static function assertSubject(string $type, int $id): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,29}(\.[a-z][a-z0-9_]{0,29})?$/D', $type) !== 1 || $id <= 0) {
            throw new \InvalidArgumentException('What was bought is a type such as rentals.booking, and its id');
        }
    }

    // ── one row ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $id): array
    {
        return $this->db->one(
            'SELECT * FROM promo_rules WHERE tenant_id = :tenant_id AND id = :id AND platform_id IS NULL AND archived_at IS NULL',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw CatalogueRejectedException::notFound('Promotion');
    }

    /** @param array<string, mixed> $row */
    private static function promotion(array $row): Promotion
    {
        $for = json_decode((string) $row['applies_to'], true);
        $for = is_array($for) ? $for : [];
        $ids = static fn (string $key): array => array_values(array_map(static fn (mixed $id): int => (int) $id, (array) ($for[$key] ?? [])));
        $at = static fn (mixed $v): ?\DateTimeImmutable => $v === null ? null : new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC'));

        return new Promotion(
            (int) $row['id'],
            (string) $row['kind'],
            LocalizedText::decode($row['names']),
            $row['code'] === null ? null : (string) $row['code'],
            InventoryDb::int($row['percent_bp']),
            InventoryDb::int($row['amount_minor']),
            (string) $row['currency'],
            $ids('listings'),
            $ids('categories'),
            ($for['first_order'] ?? false) === true,
            array_values(array_filter((array) ($for['conditions'] ?? []), is_string(...))),
            InventoryDb::int($row['min_subtotal_minor']),
            $at($row['starts_at']),
            $at($row['ends_at']),
            InventoryDb::int($row['max_uses']),
            InventoryDb::int($row['max_per_customer']),
            DbBool::of($row['paused']),
            // A coupon given to one customer (WHIT-1552): theirs alone.
            InventoryDb::int($row['issued_to_profile_id'] ?? null),
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(int $tenantId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $used = [];
        $ids = implode(',', array_map(static fn (array $r): int => (int) $r['id'], $rows));
        foreach ($this->db->all(
            'SELECT rule_id, COUNT(*) AS n, SUM(amount_minor) AS total FROM promo_redemptions
              WHERE tenant_id = :tenant_id AND voided_at IS NULL AND rule_id IN (' . $ids . ') GROUP BY rule_id',
            [':tenant_id' => $tenantId]
        ) as $row) {
            $used[(int) $row['rule_id']] = [(int) $row['n'], (int) $row['total']];
        }
        $now = ($this->clock)()->getTimestamp();

        return array_map(static function (array $row) use ($used, $now): array {
            $p = self::promotion($row);
            [$uses, $total] = $used[$p->id] ?? [0, 0];
            $why = PromotionRules::outsideWindow($p->startsAt?->getTimestamp(), $p->endsAt?->getTimestamp(), $now);

            return [
                'id' => $p->id,
                'kind' => $p->kind,
                'currency' => $p->currency,
                'state' => match (true) {
                    $why === PromotionRejected::EXPIRED => 'ended',
                    $p->maxUses !== null && $uses >= $p->maxUses => 'used_up',
                    $p->paused => 'paused',
                    $why === PromotionRejected::NOT_STARTED => 'scheduled',
                    default => 'running',
                },
                'used_count' => $uses,
                'discounted_minor' => $total,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ] + self::written($p);
        }, $rows);
    }

    /** @return array<string, mixed> as a request writes it */
    private static function written(Promotion $p): array
    {
        $iso = static fn (?\DateTimeImmutable $at): ?string => $at?->format('Y-m-d\TH:i:s\Z');

        return [
            'name' => $p->name,
            'code' => $p->code,
            'percent_bp' => $p->percentBp,
            'amount_minor' => $p->amountMinor,
            'listing_ids' => $p->listingIds,
            'category_ids' => $p->categoryIds,
            'first_order' => $p->firstOrderOnly,
            'conditions' => $p->conditions,
            'min_subtotal_minor' => $p->minSubtotalMinor,
            'starts_at' => $iso($p->startsAt),
            'ends_at' => $iso($p->endsAt),
            'max_uses' => $p->maxUses,
            'max_per_customer' => $p->maxPerCustomer,
            'paused' => $p->paused,
        ];
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, int|string|bool|null>
     */
    private function values(int $tenantId, array $in, string $kind, ?Promotion $had): array
    {
        $name = CatalogueRejectedException::text($in['name'] ?? null, 'name', 100);
        $code = self::code($in['code'] ?? null);
        if ($kind === Promotion::CODE && $code === null) {
            throw CatalogueRejectedException::field('code', 'What do people type?', code: 'code_needed');
        }
        if ($kind === Promotion::AUTOMATIC && $code !== null) {
            throw CatalogueRejectedException::field('code', 'An automatic offer has no code.', code: 'code_not_allowed');
        }
        $percent = self::number($in['percent_bp'] ?? null, 'percent_bp', self::MAX_PERCENT_BP, 'Between 0.01% and 100%.', 'percent_range');
        $amount = self::number($in['amount_minor'] ?? null, 'amount_minor', Listings::MAX_PRICE, 'More than nothing.', 'amount_wrong');
        if ($kind === Promotion::FREE_DELIVERY && ($percent ?? $amount) !== null) {
            throw CatalogueRejectedException::field('percent_bp', 'Free delivery has no amount.', code: 'free_delivery_amount');
        }
        if ($kind !== Promotion::FREE_DELIVERY && ($percent === null) === ($amount === null)) {
            throw CatalogueRejectedException::field('percent_bp', 'Say how much comes off: a percentage or an amount.', code: 'off_needed');
        }
        $starts = self::time($in['starts_at'] ?? null, 'starts_at');
        $ends = self::time($in['ends_at'] ?? null, 'ends_at');
        if ($starts !== null && $ends !== null && $ends <= $starts) {
            throw CatalogueRejectedException::field('ends_at', 'It ends before it starts.', code: 'ends_first');
        }

        return [
            'name' => LocalizedText::resolve($name, 'en'),
            'names' => LocalizedText::encode($name),
            'code' => $code,
            'percent_bp' => $percent,
            'amount_minor' => $amount,
            'applies_to' => json_encode([
                'listings' => self::ids($in['listing_ids'] ?? [], 'listing_ids', $had->listingIds ?? [], fn (int $id): bool => $this->listings->exists($tenantId, $id)),
                'categories' => self::ids($in['category_ids'] ?? [], 'category_ids', $had->categoryIds ?? [], fn (int $id): bool => $this->categories->exists($tenantId, $id)),
                'first_order' => self::yes($in['first_order'] ?? false, 'first_order'),
                'conditions' => self::keys($in['conditions'] ?? [], [...($had->conditions ?? []), ...array_column($this->conditions($tenantId), 'key')]),
            ], JSON_THROW_ON_ERROR),
            'min_subtotal_minor' => self::number($in['min_subtotal_minor'] ?? null, 'min_subtotal_minor', Listings::MAX_PRICE, 'More than nothing, or leave it empty.', 'minimum_wrong'),
            'starts_at' => $starts,
            'ends_at' => $ends,
            'max_uses' => self::number($in['max_uses'] ?? null, 'max_uses', 1_000_000_000, 'At least 1, or leave it empty for no limit.', 'limit_wrong'),
            'max_per_customer' => self::number($in['max_per_customer'] ?? null, 'max_per_customer', 1_000_000, 'At least 1, or leave it empty for no limit.', 'limit_wrong'),
            'paused' => self::yes($in['paused'] ?? false, 'paused'),
        ];
    }

    private static function code(mixed $raw): ?string
    {
        $code = is_string($raw) || $raw === null ? PromotionRules::normalizeCode($raw) : '';
        if ($code !== null && preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D', $code) !== 1) {
            throw CatalogueRejectedException::field('code', 'A code is 3 to 32 letters and digits, such as WELCOME10.', code: 'code_wrong');
        }

        return $code;
    }

    private static function yes(mixed $raw, string $field): bool
    {
        return is_bool($raw) ? $raw : throw CatalogueRejectedException::field($field, 'Yes or no.');
    }

    private static function number(mixed $raw, string $field, int $max, string $why, string $code): ?int
    {
        if ($raw !== null && (!is_int($raw) || $raw < 1 || $raw > $max)) {
            throw CatalogueRejectedException::field($field, $why, code: $code);
        }

        return $raw;
    }

    /** An instant with its offset, kept in UTC. */
    private static function time(mixed $raw, string $field): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $at = is_string($raw) ? Interval::fromApi($raw) : null;

        return $at?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
            ?? throw CatalogueRejectedException::field($field, 'Send a time with its offset, such as 2027-01-10T00:00:00+03:00.', code: 'time_wrong');
    }

    /**
     * @param list<int> $had already on it: one deleted since may stay, and matches nothing
     * @param \Closure(int): bool $exists
     * @return list<int>
     */
    private static function ids(mixed $raw, string $field, array $had, \Closure $exists): array
    {
        if (!is_array($raw) || count($raw) > self::MAX_TARGETS) {
            throw CatalogueRejectedException::field($field, 'Choose up to ' . self::MAX_TARGETS . '.', code: 'targets_many', values: ['max' => self::MAX_TARGETS]);
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_int($id) || (!in_array($id, $had, true) && !$exists($id))) {
                throw CatalogueRejectedException::field($field, 'One of these is not on the menu.', code: 'target_gone');
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * @param list<string> $known
     * @return list<string>
     */
    private static function keys(mixed $raw, array $known): array
    {
        $keys = [];
        foreach (is_array($raw) ? $raw : [null] as $key) {
            if (!is_string($key) || !in_array($key, $known, true)) {
                throw CatalogueRejectedException::field('conditions', 'One of these conditions is not here any more.', code: 'condition_gone');
            }
            $keys[$key] = $key;
        }

        return array_values($keys);
    }

    /**
     * @param array<string, int|string|bool|null> $values
     * @return array<string, int|string|bool|null>
     */
    private static function bind(array $values): array
    {
        return array_combine(array_map(static fn (string $c): string => ':' . $c, array_keys($values)), $values);
    }

    /**
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    private static function unique(\Closure $write): mixed
    {
        try {
            return $write();
        } catch (\PDOException $e) {
            if (InventoryDb::isUniqueViolation($e)) {
                throw CatalogueRejectedException::field('code', 'Another promotion has this code.', code: 'code_taken');
            }

            throw $e;
        }
    }
}
