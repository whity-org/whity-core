<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\Inventory\InventoryDb;

/**
 * A workspace's loyalty programmes and their rewards (WHIT-1522, design section
 * 45 §11, MK.29): stamps or points, how they are earned, tiers by lifetime
 * points, and how long they last.
 *
 * A programme is a draft until someone makes it live; only then do customers
 * see it. Paused: nothing new is earned, rewards are still given. Ended: kept to
 * look back at, and can be made live again.
 *
 * A change counts from now on. What someone was given keeps the last day it was
 * given with, and an entry keeps the name of the reward as it was.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 *
 * @phpstan-type Earn array{points: int, per_amount_minor: int, currency: string}
 * @phpstan-type Tier array{names: array<string, string>, from: int, earn_percent: int}
 * @phpstan-type Wanted array{names: array<string, string>, descriptions: array<string, string>, status: string, earn: Earn|null, most_at_once: int, tiers: list<Tier>, expire_days: int|null}
 * @phpstan-type Program array{id: int, kind: string, name: string, names: array<string, string>, descriptions: array<string, string>|null, status: string, earn: Earn|null, most_at_once: int, tiers: list<Tier>, expire_days: int|null, created_at: string}
 * @phpstan-type Reward array{id: int, program_id: int, name: string, names: array<string, string>, cost: int, archived: bool}
 */
final class LoyaltyPrograms
{
    public const STATUSES = ['draft', 'live', 'paused', 'ended'];
    public const MOST_PROGRAMS = 20;
    public const MOST_REWARDS = 50;
    public const MOST_TIERS = 6;
    /** The most one entry gives or takes. */
    public const MOST_POINTS = 1_000_000;
    /** What a new programme lets someone add at once. */
    private const MOST_AT_ONCE = ['stamps' => 10, 'points' => 1000];

    /** @param (\Closure(int, int): void)|null $changed told the workspace and the programme when what customers see of it changed */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly ?\Closure $changed = null,
    ) {
    }

    /** @return list<Program> live ones first, ended ones last */
    public function list(int $tenantId): array
    {
        return array_map(self::present(...), $this->db->all(
            "SELECT * FROM loy_programs WHERE tenant_id = :tenant_id
              ORDER BY CASE status WHEN 'live' THEN 0 WHEN 'paused' THEN 1 WHEN 'draft' THEN 2 ELSE 3 END, id",
            [':tenant_id' => $tenantId]
        ));
    }

    /** @return Program */
    public function get(int $tenantId, int $id): array
    {
        $row = $this->db->one('SELECT * FROM loy_programs WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);

        return $row === null ? throw LoyaltyRejectedException::notFound('Programme') : self::present($row);
    }

    /** @return array<int, int> how many people collect in each programme */
    public function members(int $tenantId): array
    {
        $counts = [];
        foreach ($this->db->all('SELECT program_id, COUNT(*) AS n FROM loy_accounts WHERE tenant_id = :tenant_id GROUP BY program_id', [':tenant_id' => $tenantId]) as $row) {
            $counts[(int) $row['program_id']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return Program
     */
    public function create(int $tenantId, array $data, ?int $actor): array
    {
        $kind = $data['kind'] ?? null;
        if ($kind !== 'stamps' && $kind !== 'points') {
            throw LoyaltyRejectedException::field('kind', 'Choose stamps or points', 'program_kind');
        }
        $count = (int) ($this->db->one("SELECT COUNT(*) AS n FROM loy_programs WHERE tenant_id = :tenant_id AND status <> 'ended'", [':tenant_id' => $tenantId])['n'] ?? 0);
        if ($count >= self::MOST_PROGRAMS) {
            throw LoyaltyRejectedException::conflict('most_programs', 'A workspace can have ' . self::MOST_PROGRAMS . ' programmes. End one you no longer use first.');
        }
        $id = $this->db->insert(
            'INSERT INTO loy_programs (tenant_id, kind, name, names, descriptions, status, earn_rules, tiers, points_expire_days, created_by_profile_id)
             VALUES (:tenant_id, :kind, :name, :names, :descriptions, :status, :earn_rules, :tiers, :days, :actor)',
            [':tenant_id' => $tenantId, ':kind' => $kind, ':actor' => $actor] + self::columns(self::wanted($kind, $data, null))
        );

        return $this->get($tenantId, $id);
    }

    /**
     * What is left out stays as it is. Stamps stay stamps and points stay points.
     *
     * @param array<array-key, mixed> $data
     * @return Program
     */
    public function update(int $tenantId, int $id, array $data): array
    {
        $now = $this->get($tenantId, $id);
        if (array_key_exists('kind', $data) && $data['kind'] !== $now['kind']) {
            throw LoyaltyRejectedException::field('kind', 'A programme can\'t change between stamps and points. Make a new one.', 'kind_fixed');
        }
        $wanted = self::wanted($now['kind'], $data, $now);
        if ($wanted['status'] === 'draft' && $now['status'] !== 'draft') {
            throw LoyaltyRejectedException::field('status', 'Customers have seen this programme. Pause or end it instead.', 'already_seen');
        }
        $this->db->run(
            'UPDATE loy_programs SET name = :name, names = :names, descriptions = :descriptions, status = :status, earn_rules = :earn_rules,
                    tiers = :tiers, points_expire_days = :days, updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id] + self::columns($wanted)
        );
        $this->changed($tenantId, $id);

        return $this->get($tenantId, $id);
    }

    // ── rewards ──────────────────────────────────────────────────────────

    /** @return list<Reward> a programme's, or every one, the cheapest first */
    public function rewards(int $tenantId, ?int $programId = null, bool $archived = false): array
    {
        return array_map(self::presentReward(...), $this->db->all(
            'SELECT * FROM loy_rewards WHERE tenant_id = :tenant_id'
            . ($programId === null ? '' : ' AND program_id = :program_id') . ($archived ? '' : ' AND archived_at IS NULL')
            . ' ORDER BY program_id, cost_points, id',
            [':tenant_id' => $tenantId] + ($programId === null ? [] : [':program_id' => $programId])
        ));
    }

    /** @return Reward */
    public function reward(int $tenantId, int $id): array
    {
        $row = $this->db->one('SELECT * FROM loy_rewards WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);

        return $row === null ? throw LoyaltyRejectedException::notFound('Reward') : self::presentReward($row);
    }

    /**
     * @param array<array-key, mixed> $data `name`, `cost`
     * @return Reward
     */
    public function addReward(int $tenantId, int $programId, array $data): array
    {
        $this->get($tenantId, $programId);
        $this->roomForReward($tenantId, $programId);
        $id = $this->db->insert(
            'INSERT INTO loy_rewards (tenant_id, program_id, name, names, cost_points) VALUES (:tenant_id, :program_id, :name, :names, :cost)',
            [':tenant_id' => $tenantId, ':program_id' => $programId] + self::rewardColumns(self::names($data['name'] ?? null), self::cost($data['cost'] ?? null))
        );
        $this->changed($tenantId, $programId);

        return $this->reward($tenantId, $id);
    }

    /**
     * @param array<array-key, mixed> $data `name`, `cost`, `archived`
     * @return Reward
     */
    public function updateReward(int $tenantId, int $id, array $data): array
    {
        $now = $this->reward($tenantId, $id);
        $archived = $data['archived'] ?? $now['archived'];
        if (!is_bool($archived)) {
            throw LoyaltyRejectedException::field('archived', 'archived is true or false');
        }
        if ($now['archived'] && !$archived) {
            $this->roomForReward($tenantId, $now['program_id']);
        }
        $this->db->run(
            'UPDATE loy_rewards SET name = :name, names = :names, cost_points = :cost, updated_at = CURRENT_TIMESTAMP,
                    archived_at = ' . ($archived ? 'COALESCE(archived_at, CURRENT_TIMESTAMP)' : 'NULL') . '
              WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id] + self::rewardColumns(
                array_key_exists('name', $data) ? self::names($data['name']) : $now['names'],
                array_key_exists('cost', $data) ? self::cost($data['cost']) : $now['cost'],
            )
        );
        $this->changed($tenantId, $now['program_id']);

        return $this->reward($tenantId, $id);
    }

    private function changed(int $tenantId, int $programId): void
    {
        if ($this->changed !== null) {
            ($this->changed)($tenantId, $programId);
        }
    }

    private function roomForReward(int $tenantId, int $programId): void
    {
        if (count($this->rewards($tenantId, $programId)) >= self::MOST_REWARDS) {
            throw LoyaltyRejectedException::conflict('most_rewards', 'A programme can have ' . self::MOST_REWARDS . ' rewards. Remove one first.');
        }
    }

    // ── what a programme says ────────────────────────────────────────────

    /**
     * The tier someone who collected this many is in, and the next one.
     *
     * @param Program $program
     * @return array{now: Tier|null, next: Tier|null}
     */
    public static function tier(array $program, int $lifetime): array
    {
        $now = null;
        foreach ($program['tiers'] as $tier) {
            if ($tier['from'] > $lifetime) {
                return ['now' => $now, 'next' => $tier];
            }
            $now = $tier;
        }

        return ['now' => $now, 'next' => null];
    }

    /**
     * The points a purchase earns, with what the customer's tier adds; 0 when it
     * is too small for one.
     *
     * @param Program $program
     */
    public static function pointsFor(array $program, int $amountMinor, int $lifetime): int
    {
        $earn = $program['earn'] ?? throw LoyaltyRejectedException::field('amount_minor', 'This programme doesn\'t count what a customer spends. Say how many to add.', 'counts_no_spend');
        $percent = self::tier($program, $lifetime)['now']['earn_percent'] ?? 100;

        return intdiv(intdiv($amountMinor, $earn['per_amount_minor']) * $earn['points'] * $percent, 100);
    }

    /** A whole number in a range, from a request. */
    public static function whole(mixed $value, string $field, string $message, int $least, int $most, string $code = 'number_range'): int
    {
        if (!is_int($value) || $value < $least || $value > $most) {
            throw LoyaltyRejectedException::field($field, $message . ', from ' . number_format($least) . ' to ' . number_format($most) . '.', $code, ['least' => $least, 'most' => $most]);
        }

        return $value;
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * What was asked for, checked; what was left out stays as it was.
     *
     * @param array<array-key, mixed> $data
     * @param Program|null $now
     * @return Wanted
     */
    private static function wanted(string $kind, array $data, ?array $now): array
    {
        $status = $data['status'] ?? $now['status'] ?? 'draft';
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            throw LoyaltyRejectedException::field('status', 'status is draft, live, paused or ended');
        }
        $days = array_key_exists('expire_days', $data) ? $data['expire_days'] : ($now['expire_days'] ?? null);

        return [
            'names' => $now === null || array_key_exists('name', $data) ? self::names($data['name'] ?? null) : $now['names'],
            'descriptions' => array_key_exists('description', $data) ? self::text($data['description'], 'description', 500) : ($now['descriptions'] ?? []),
            'status' => $status,
            'earn' => array_key_exists('earn', $data) ? self::earn($kind, $data['earn']) : ($now['earn'] ?? null),
            'most_at_once' => array_key_exists('most_at_once', $data)
                ? self::whole($data['most_at_once'], 'most_at_once', 'Say the most that can be added at once', 1, self::MOST_POINTS)
                : ($now['most_at_once'] ?? self::MOST_AT_ONCE[$kind]),
            'tiers' => array_key_exists('tiers', $data) ? self::tiers($data['tiers']) : ($now['tiers'] ?? []),
            'expire_days' => $days === null ? null : self::whole($days, 'expire_days', 'Say after how many days they expire', 1, 3650),
        ];
    }

    /** @return Earn|null */
    private static function earn(string $kind, mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if ($kind !== 'points' || !is_array($value)) {
            throw LoyaltyRejectedException::field('earn', 'Only a points programme counts what a customer spends');
        }
        $currency = is_string($value['currency'] ?? null) ? strtoupper($value['currency']) : '';
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw LoyaltyRejectedException::field('earn.currency', 'Give the currency\'s three letters, such as USD', 'currency_wrong');
        }

        return [
            'points' => self::whole($value['points'] ?? null, 'earn.points', 'Say how many points a purchase earns', 1, 10_000),
            'per_amount_minor' => self::whole($value['per_amount_minor'] ?? null, 'earn.per_amount_minor', 'Say for how much spent', 1, 100_000_000),
            'currency' => $currency,
        ];
    }

    /** @return list<Tier> the lowest first */
    private static function tiers(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MOST_TIERS) {
            throw LoyaltyRejectedException::field('tiers', 'A programme can have up to ' . self::MOST_TIERS . ' tiers', 'tiers_many', ['most' => self::MOST_TIERS]);
        }
        $tiers = [];
        foreach ($value as $i => $tier) {
            if (!is_array($tier)) {
                throw LoyaltyRejectedException::field("tiers.{$i}", 'Each tier has a name and where it starts', 'tier_incomplete');
            }
            $from = self::whole($tier['from'] ?? null, "tiers.{$i}.from", 'Say from how many collected this tier starts', 0, 1_000_000_000);
            if (isset($tiers[$from])) {
                throw LoyaltyRejectedException::field("tiers.{$i}.from", 'Two tiers can\'t start at the same number', 'tiers_same');
            }
            $tiers[$from] = [
                'names' => self::names($tier['name'] ?? null, "tiers.{$i}.name"),
                'from' => $from,
                'earn_percent' => self::whole($tier['earn_percent'] ?? 100, "tiers.{$i}.earn_percent", 'Say what this tier earns, in percent', 100, 1000),
            ];
        }
        ksort($tiers);

        return array_values($tiers);
    }

    private static function cost(mixed $value): int
    {
        return self::whole($value, 'cost', 'Say how many it costs', 1, self::MOST_POINTS);
    }

    /** @return array<string, string> */
    private static function names(mixed $value, string $field = 'name'): array
    {
        $names = self::text($value, $field, 100);

        return $names === [] ? throw LoyaltyRejectedException::field($field, 'Give it a name', 'no_name') : $names;
    }

    /** @return array<string, string> */
    private static function text(mixed $value, string $field, int $most): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        try {
            return LocalizedText::normalize($value, $field, 'en', LocalizedText::BILINGUAL, $most);
        } catch (LocalizedTextRejected $e) {
            throw LoyaltyRejectedException::field($field, $e->getMessage(), $e->details['code'] ?? null, isset($e->details['max']) ? ['most' => $e->details['max']] : []);
        }
    }

    /**
     * @param array<string, string> $names
     * @return array<string, int|string>
     */
    private static function rewardColumns(array $names, int $cost): array
    {
        return [':name' => LocalizedText::resolve($names), ':names' => LocalizedText::encode($names), ':cost' => $cost];
    }

    /**
     * @param Wanted $wanted
     * @return array<string, int|string|null>
     */
    private static function columns(array $wanted): array
    {
        $json = static fn (array $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return [
            ':name' => LocalizedText::resolve($wanted['names']),
            ':names' => LocalizedText::encode($wanted['names']),
            ':descriptions' => LocalizedText::encode($wanted['descriptions']),
            ':status' => $wanted['status'],
            ':earn_rules' => $json(['most_at_once' => $wanted['most_at_once'], 'spend' => $wanted['earn']]),
            ':tiers' => $json($wanted['tiers']),
            ':days' => $wanted['expire_days'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return Program
     */
    private static function present(array $row): array
    {
        /** @var array{most_at_once: int, spend: Earn|null} $rules */
        $rules = json_decode((string) $row['earn_rules'], true, 16, JSON_THROW_ON_ERROR);
        /** @var list<Tier> $tiers */
        $tiers = json_decode((string) $row['tiers'], true, 16, JSON_THROW_ON_ERROR);

        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'name' => (string) $row['name'],
            'names' => LocalizedText::decode($row['names']),
            'descriptions' => LocalizedText::decode($row['descriptions']) ?: null,
            'status' => (string) $row['status'],
            'earn' => $rules['spend'],
            'most_at_once' => $rules['most_at_once'],
            'tiers' => $tiers,
            'expire_days' => InventoryDb::int($row['points_expire_days']),
            'created_at' => LoyaltyAccounts::iso((string) $row['created_at']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return Reward
     */
    private static function presentReward(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'program_id' => (int) $row['program_id'],
            'name' => (string) $row['name'],
            'names' => LocalizedText::decode($row['names']),
            'cost' => (int) $row['cost_points'],
            'archived' => $row['archived_at'] !== null,
        ];
    }
}
