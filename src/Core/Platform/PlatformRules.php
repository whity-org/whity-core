<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;
use Whity\Sdk\Platform\PlatformRule;

/**
 * A platform's rules and commission, as they are now and as they were (WHIT-1519,
 * design section 45 §4.3, register MK.6).
 *
 * APPEND-ONLY: setting a rule adds a row that counts from a moment on, never
 * before now, so nothing already sold changes its terms. Reading takes a moment
 * and answers with what counted then; the newest row wins when two start together.
 *
 * The commission is looked for at the vendor, then at its plan, then in the
 * platform's own rule. A vendor's or a plan's is kept as a rule too, under
 * `commission.vendor.<id>` and `commission.plan.<id>`; null there means "no
 * longer its own".
 *
 * These rows hold no vendor's data, so they are read by platform id.
 */
final class PlatformRules
{
    private const FUTURE_DAYS = 366;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly PlatformRuleRegistry $registry,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * Every rule the owner can set, with its value now and the next one waiting.
     *
     * @return list<array<string, mixed>>
     */
    public function list(OwnedPlatform $platform): array
    {
        $rows = $this->db->all(
            'SELECT key, value, effective_from FROM platform_rules WHERE platform_id = :platform_id ORDER BY effective_from, id',
            [':platform_id' => $platform->id]
        );
        $now = $this->stamp($this->now());
        $current = $next = [];
        foreach ($rows as $row) {
            $key = (string) $row['key'];
            if (self::second($row['effective_from']) <= $now) {
                $current[$key] = $row;
            } elseif (!isset($next[$key]) || self::second($row['effective_from']) === self::second($next[$key]['effective_from'])) {
                $next[$key] = $row;
            }
        }
        $out = [];
        foreach ($this->registry->all($platform->ownerTenantId) as ['rule' => $rule, 'source' => $source, 'inUse' => $inUse]) {
            if (!$inUse) {
                continue;
            }
            $out[] = [
                'key' => $rule->key,
                'source' => $source,
                'type' => $rule->type,
                'label' => $rule->label,
                'help' => $rule->help === [] ? null : $rule->help,
                'unit' => $rule->unit,
                'min' => $rule->min,
                'max' => $rule->max,
                'choices' => array_map(static fn (string $value, array $label): array => ['value' => $value, 'label' => $label], array_keys($rule->choices), $rule->choices),
                'default' => $rule->default,
                'value' => $this->valid($rule->key, $current[$rule->key]['value'] ?? null) ?? $rule->default,
                'is_default' => !isset($current[$rule->key]),
                'since' => isset($current[$rule->key]) ? PlatformInput::iso($current[$rule->key]['effective_from']) : null,
                'next' => isset($next[$rule->key]) ? ['value' => self::decode($next[$rule->key]['value']), 'from' => PlatformInput::iso($next[$rule->key]['effective_from'])] : null,
            ];
        }

        return $out;
    }

    /**
     * What a rule is, or was at a moment.
     *
     * @throws \InvalidArgumentException for a key nothing registered
     */
    public function value(int $platformId, string $key, ?\DateTimeImmutable $at = null): int|bool|string
    {
        $rule = $this->registry->get($key) ?? throw new \InvalidArgumentException("No platform rule is called {$key}");

        return $this->valid($key, $this->row($platformId, $key, $at)['value'] ?? null) ?? $rule->default;
    }

    /**
     * Set a rule from a moment on (now when null).
     *
     * @return array{id: int, value: int|bool|string, from: string} the new row
     */
    public function set(OwnedPlatform $platform, string $key, mixed $value, ?int $actor, mixed $from = null): array
    {
        $rule = null;
        foreach ($this->registry->all($platform->ownerTenantId) as $one) {
            $rule = $one['rule']->key === $key ? $one['rule'] : $rule;
        }
        $problem = $rule === null ? throw PlatformRejectedException::notFound('Rule') : $rule->problem($value);
        if ($problem !== null || (!is_int($value) && !is_bool($value) && !is_string($value))) {
            [$code, $values] = match (true) {
                $rule->type === PlatformRule::CHOICE => ['choice_wrong', []],
                $rule->type !== PlatformRule::INT || !is_int($value) => ['number_wrong', []],
                $rule->min !== null && $value < $rule->min => ['value_low', ['min' => $rule->min, 'unit' => (string) $rule->unit]],
                default => ['value_high', ['max' => (int) $rule->max, 'unit' => (string) $rule->unit]],
            };
            throw PlatformRejectedException::field('value', $problem ?? 'This can\'t be its value.', code: $code, values: $values);
        }
        $starts = $this->from($from);

        return ['id' => $this->append($platform->id, $key, $value, $actor, $starts), 'value' => $value, 'from' => (string) PlatformInput::iso($this->stamp($starts))];
    }

    /**
     * Every value a rule has had, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $platformId, string $key, int $limit = 50): array
    {
        if ($this->registry->get($key) === null) {
            throw PlatformRejectedException::notFound('Rule');
        }
        $rows = $this->db->all(
            'SELECT r.id, r.value, r.effective_from, r.created_at, r.created_by_profile_id, p.display_name
               FROM platform_rules r LEFT JOIN profiles p ON p.id = r.created_by_profile_id
              WHERE r.platform_id = :platform_id AND r.key = :key
              ORDER BY r.effective_from DESC, r.id DESC LIMIT :limit',
            [':platform_id' => $platformId, ':key' => $key, ':limit' => max(1, min(200, $limit))]
        );

        return array_map(static fn (array $r): array => [
            'value' => self::decode($r['value']),
            'from' => PlatformInput::iso($r['effective_from']),
            'set_at' => PlatformInput::iso($r['created_at']),
            'set_by' => $r['display_name'] === null ? null : ['id' => (int) $r['created_by_profile_id'], 'name' => (string) $r['display_name']],
        ], $rows);
    }

    // ---- commission ----

    /** The commission that counts for a vendor, in basis points, now or at a moment. */
    public function commission(int $platformId, ?int $vendorId, ?int $planId, ?\DateTimeImmutable $at = null): int
    {
        foreach ([self::vendorKey($vendorId), self::planKey($planId)] as $key) {
            $own = $key === null ? null : self::basisPoints($this->row($platformId, $key, $at)['value'] ?? null);
            if ($own !== null) {
                return $own;
            }
        }

        return (int) $this->value($platformId, PlatformRuleRegistry::COMMISSION, $at);
    }

    /** A vendor's own commission from now on; null goes back to its plan's. */
    public function setVendorCommission(OwnedPlatform $platform, int $vendorId, ?int $basisPoints, ?int $actor): ?int
    {
        return $this->setOwn($platform, self::vendorKey($vendorId) ?? '', $basisPoints, $actor);
    }

    /** A plan's commission from now on; null goes back to the platform's. */
    public function setPlanCommission(OwnedPlatform $platform, int $planId, ?int $basisPoints, ?int $actor): ?int
    {
        return $this->setOwn($platform, self::planKey($planId) ?? '', $basisPoints, $actor);
    }

    /** A vendor that comes back does not bring its old commission with it. */
    public function endVendorCommission(int $platformId, int $vendorId): void
    {
        $key = self::vendorKey($vendorId) ?? '';
        if (self::basisPoints($this->row($platformId, $key, null)['value'] ?? null) !== null) {
            $this->append($platformId, $key, null, null, $this->now());
        }
    }

    /** The percentage a stored commission rule holds, or null when it holds none. */
    public static function basisPoints(mixed $stored): ?int
    {
        $value = self::decode($stored);

        return is_int($value) ? $value : null;
    }

    // ---- helpers ----

    /** @return int|null the rule the plan or vendor now points at; null when it has none of its own */
    private function setOwn(OwnedPlatform $platform, string $key, ?int $basisPoints, ?int $actor): ?int
    {
        $row = $this->row($platform->id, $key, null);
        if ($row !== null ? self::decode($row['value']) === $basisPoints : $basisPoints === null) {
            return $basisPoints === null ? null : (int) ($row['id'] ?? 0);
        }
        $id = $this->append($platform->id, $key, $basisPoints, $actor, $this->now());

        return $basisPoints === null ? null : $id;
    }

    private static function vendorKey(?int $vendorId): ?string
    {
        return $vendorId === null ? null : 'commission.vendor.' . $vendorId;
    }

    private static function planKey(?int $planId): ?string
    {
        return $planId === null ? null : 'commission.plan.' . $planId;
    }

    /** @return array<string, mixed>|null */
    private function row(int $platformId, string $key, ?\DateTimeImmutable $at): ?array
    {
        return $this->db->one(
            'SELECT id, value, effective_from FROM platform_rules
              WHERE platform_id = :platform_id AND key = :key AND effective_from <= :at
              ORDER BY effective_from DESC, id DESC LIMIT 1',
            [':platform_id' => $platformId, ':key' => $key, ':at' => $this->stamp($at ?? $this->now())]
        );
    }

    private function append(int $platformId, string $key, mixed $value, ?int $actor, \DateTimeImmutable $from): int
    {
        return $this->db->insert(
            'INSERT INTO platform_rules (platform_id, key, value, effective_from, created_by_profile_id, created_at)
             VALUES (:platform_id, :key, :value, :from, :actor, :now)',
            [
                ':platform_id' => $platformId, ':key' => $key, ':value' => json_encode($value, JSON_THROW_ON_ERROR),
                ':from' => $this->stamp($from), ':actor' => $actor, ':now' => $this->stamp(min($from, $this->now())),
            ]
        );
    }

    /** A stored value its rule still accepts: a plugin may have narrowed it since. */
    private function valid(string $key, mixed $stored): int|bool|string|null
    {
        $value = is_string($stored) ? self::decode($stored) : null;
        $rule = $this->registry->get($key);

        return $value !== null && $rule !== null && $rule->problem($value) === null ? $value : null;
    }

    private function from(mixed $raw): \DateTimeImmutable
    {
        $now = $this->now();
        if ($raw === null || $raw === '') {
            return $now;
        }
        $from = is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $raw) === 1 ? date_create_immutable($raw) : false;
        if ($from === false) {
            throw PlatformRejectedException::field('from', 'from is a date and time, such as 2027-01-01T00:00:00Z', code: 'day_wrong');
        }
        $from = $from->setTimezone(new \DateTimeZone('UTC'));
        if ($from < $now->modify('-1 minute')) {
            throw PlatformRejectedException::field('from', 'A rule can\'t start in the past: what was sold then keeps its terms.', code: 'from_past');
        }
        if ($from > $now->modify('+' . self::FUTURE_DAYS . ' days')) {
            throw PlatformRejectedException::field('from', 'A rule can start at most a year from now', code: 'from_far');
        }

        return $from < $now ? $now : $from;
    }

    private function now(): \DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('UTC'));
    }

    private function stamp(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function second(mixed $stored): string
    {
        return substr((string) $stored, 0, 19);
    }

    private static function decode(mixed $stored): int|bool|string|null
    {
        $value = is_string($stored) ? json_decode($stored, true) : null;

        return is_int($value) || is_bool($value) || is_string($value) ? $value : null;
    }
}
