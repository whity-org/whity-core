<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\i18n\LocalizedText;

/**
 * The plans a platform sells its vendors (WHIT-1519, design section 45 §4.3).
 * They are the platform's, apart from the installation's own plans: what a plan
 * limits is read through {@see PlatformEntitlements}, beside the workspace's
 * entitlements, and neither raises the other.
 *
 * A plan a vendor is on, was on when it left, or has paid for keeps its price and how often
 * it is paid: that is what the vendor agreed to. Archive it and make another.
 *
 * @phpstan-type Plan array{id: int, key: string, name: array<string, string>, price_minor: int, currency: string, interval: string, limits: array<string, int>, commission_bp: ?int, sort: int, archived: bool}
 */
final class PlatformPlans
{
    public const INTERVALS = ['month', 'year'];
    private const MOST = 50;
    private const PRICE_MAX = 100_000_000_000;

    public function __construct(private readonly InventoryDb $db, private readonly PlatformRules $rules)
    {
    }

    /** @return list<Plan> */
    public function list(int $platformId, bool $archived = false): array
    {
        $rows = $this->db->all(
            'SELECT pl.id, pl.key, pl.name, pl.price_minor, pl.currency, pl.interval, pl.limits, pl.sort, pl.archived_at, r.value AS commission
               FROM platform_plans pl LEFT JOIN platform_rules r ON r.platform_id = pl.platform_id AND r.id = pl.commission_rule_id
              WHERE pl.platform_id = :platform_id ORDER BY pl.sort, pl.id',
            [':platform_id' => $platformId]
        );

        return array_values(array_map(self::present(...), array_filter($rows, static fn (array $r): bool => $archived || $r['archived_at'] === null)));
    }

    /** @return Plan */
    public function get(int $platformId, int $id): array
    {
        return array_column($this->list($platformId, true), null, 'id')[$id] ?? throw PlatformRejectedException::notFound('Plan');
    }

    /**
     * How many vendors are on each plan now.
     *
     * @return array<int, int> by plan id
     */
    public function vendorCounts(OwnedPlatform $platform): array
    {
        $rows = $this->db->all(
            "SELECT v.plan_id, COUNT(*) AS n FROM platform_vendors v
              WHERE v.platform_id = :platform_id AND v.plan_id IS NOT NULL AND v.status IN ('approved', 'suspended') GROUP BY v.plan_id",
            [':platform_id' => $platform->id]
        );

        return array_map('intval', array_column($rows, 'n', 'plan_id'));
    }

    /**
     * @param array<string, mixed> $data `key`, `name`, `price_minor`, `interval`, `limits` (key => whole number), `commission_bp`, `sort`
     * @return Plan
     */
    public function create(OwnedPlatform $platform, array $data, ?int $actor): array
    {
        $params = [
            ':platform_id' => $platform->id,
            ':key' => PlatformInput::key($data['key'] ?? null),
            ':name' => LocalizedText::encode(PlatformInput::name($data['name'] ?? null, 'name')),
            ':price' => self::price($data['price_minor'] ?? 0),
            ':interval' => self::interval($data['interval'] ?? 'month'),
            ':limits' => PlatformInput::encode(self::limits($data['limits'] ?? [])),
        ];
        $commission = PlatformInput::commission($data['commission_bp'] ?? null);
        $sort = isset($data['sort']) ? PlatformInput::sort($data['sort']) : null;
        $id = $this->db->transaction(function () use ($platform, $params, $sort, $commission, $actor): int {
            $currency = $platform->alone($this->db);
            $has = count($this->list($platform->id, true));
            if ($has >= self::MOST) {
                throw new PlatformRejectedException('A platform can have up to ' . self::MOST . ' plans', extra: ['code' => 'plans_many', 'max' => self::MOST]);
            }
            try {
                $id = $this->db->insert(
                    'INSERT INTO platform_plans (platform_id, key, name, price_minor, currency, interval, limits, sort)
                     VALUES (:platform_id, :key, :name, :price, :currency, :interval, :limits, :sort)',
                    $params + [':currency' => $currency, ':sort' => $sort ?? $has]
                );
            } catch (\PDOException $e) {
                throw InventoryDb::isUniqueViolation($e) ? PlatformRejectedException::field('key', 'Another plan already has this key', 409, 'key_taken') : $e;
            }
            $this->setCommission($platform, $id, $commission, $actor);

            return $id;
        });

        return $this->get($platform->id, $id);
    }

    /**
     * @param array<string, mixed> $changes what `create()` takes but the key, and `archived`
     * @return Plan
     */
    public function update(OwnedPlatform $platform, int $id, array $changes, ?int $actor): array
    {
        $this->db->transaction(function () use ($platform, $id, $changes, $actor): void {
            // A vendor being put on this plan right now waits, so its price can't change under it.
            $platform->alone($this->db);
            $now = $this->get($platform->id, $id);
            $price = array_key_exists('price_minor', $changes) ? self::price($changes['price_minor']) : $now['price_minor'];
            $interval = array_key_exists('interval', $changes) ? self::interval($changes['interval']) : $now['interval'];
            if (($price !== $now['price_minor'] || $interval !== $now['interval']) && $this->agreedTo($platform, $id)) {
                throw PlatformRejectedException::conflict('in_use', 'Vendors are on this plan, so its price stays. Archive it and make a new one instead.', ['by' => 'plan']);
            }
            $archived = $changes['archived'] ?? $now['archived'];
            if (!is_bool($archived)) {
                throw PlatformRejectedException::field('archived', 'archived is true or false');
            }
            $this->db->run(
                'UPDATE platform_plans SET name = :name, price_minor = :price, interval = :interval, limits = :limits, sort = :sort,
                        archived_at = ' . ($archived ? 'COALESCE(archived_at, CURRENT_TIMESTAMP)' : 'NULL') . ', updated_at = CURRENT_TIMESTAMP
                  WHERE platform_id = :platform_id AND id = :id',
                [
                    ':name' => LocalizedText::encode(array_key_exists('name', $changes) ? PlatformInput::name($changes['name'], 'name', $now['name']) : $now['name']),
                    ':price' => $price,
                    ':interval' => $interval,
                    ':limits' => PlatformInput::encode(array_key_exists('limits', $changes) ? self::limits($changes['limits']) : $now['limits']),
                    ':sort' => array_key_exists('sort', $changes) ? PlatformInput::sort($changes['sort']) : $now['sort'],
                    ':platform_id' => $platform->id,
                    ':id' => $id,
                ]
            );
            if (array_key_exists('commission_bp', $changes)) {
                $this->setCommission($platform, $id, PlatformInput::commission($changes['commission_bp']), $actor);
            }
        });

        return $this->get($platform->id, $id);
    }

    /**
     * A plan a vendor may be put on now: this platform's, and not archived. One
     * already on an archived plan stays on it.
     */
    public function chosen(OwnedPlatform $platform, mixed $raw, ?int $isOn = null): ?int
    {
        if ($raw === null) {
            return null;
        }
        foreach ($this->list($platform->id, true) as $plan) {
            if ($plan['id'] === $raw && (!$plan['archived'] || $raw === $isOn)) {
                return $plan['id'];
            }
        }
        throw PlatformRejectedException::field('plan_id', 'Choose one of this platform\'s plans', code: 'plan_gone');
    }

    // ---- helpers ----

    private function setCommission(OwnedPlatform $platform, int $id, ?int $basisPoints, ?int $actor): void
    {
        $this->db->run(
            'UPDATE platform_plans SET commission_rule_id = :rule WHERE platform_id = :platform_id AND id = :id',
            [':rule' => $this->rules->setPlanCommission($platform, $id, $basisPoints, $actor), ':platform_id' => $platform->id, ':id' => $id]
        );
    }

    private function agreedTo(OwnedPlatform $platform, int $id): bool
    {
        $plan = [':platform_id' => $platform->id, ':plan' => $id];

        return $this->db->one('SELECT v.id FROM platform_vendors v WHERE v.platform_id = :platform_id AND v.plan_id = :plan LIMIT 1', $plan) !== null
            || $this->db->one('SELECT s.id FROM platform_subscriptions s WHERE s.platform_id = :platform_id AND s.plan_id = :plan LIMIT 1', $plan) !== null;
    }

    /**
     * @param array<string, mixed> $row
     * @return Plan
     */
    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'key' => (string) $row['key'],
            'name' => LocalizedText::decode($row['name']),
            'price_minor' => (int) $row['price_minor'],
            'currency' => (string) $row['currency'],
            'interval' => (string) $row['interval'],
            'limits' => array_filter(PlatformInput::json($row['limits']), 'is_int'),
            'commission_bp' => PlatformRules::basisPoints($row['commission']),
            'sort' => (int) $row['sort'],
            'archived' => $row['archived_at'] !== null,
        ];
    }

    private static function price(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > self::PRICE_MAX) {
            throw PlatformRejectedException::field('price_minor', 'The price is an amount from 0', code: 'price_wrong');
        }

        return $value;
    }

    private static function interval(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::INTERVALS, true)) {
            throw PlatformRejectedException::field('interval', 'interval is month or year');
        }

        return $value;
    }

    /** @return array<string, int> */
    private static function limits(mixed $value): array
    {
        if (!is_array($value) || count($value) > 50) {
            throw PlatformRejectedException::field('limits', 'limits is an object of names and whole numbers');
        }
        $out = [];
        foreach ($value as $key => $limit) {
            if ($limit === null) {
                continue; // No limit.
            }
            if (!is_string($key) || strlen($key) > 100 || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $key) !== 1 || !is_int($limit) || $limit < 0) {
                throw PlatformRejectedException::field('limits', 'A limit is a name such as listings.max and a whole number from 0', code: 'limit_wrong');
            }
            $out[$key] = $limit;
        }

        return $out;
    }
}
