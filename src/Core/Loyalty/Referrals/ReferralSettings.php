<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty\Referrals;

use Whity\Core\Db\DbBool;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Loyalty\LoyaltyPrograms;
use Whity\Core\Loyalty\LoyaltyRejectedException;

/**
 * How one workspace runs referrals (WHIT-1551): one row, made the first time it
 * is read, off until someone turns it on.
 *
 * A perk is `{kind, ...}`:
 * - `points` or `stamps`, with `value`: added to the loyalty programme, whose
 *   kind it must match;
 * - `loyalty_reward`, with `reward_id`: as many as the programme's reward
 *   costs, so it can be handed over at once;
 * - `discount`, with `percent_bp` (1000 is 10%) or `amount_minor`, and
 *   `valid_days`: a coupon of their own, through the coupon SDK (WHIT-1552);
 * - `none`: this side gets nothing.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 *
 * @phpstan-type Perk array{kind: string, value?: int, reward_id?: int, percent_bp?: int, amount_minor?: int, valid_days?: int|null}
 * @phpstan-type Settings array{enabled: bool, program_id: int|null, referrer_perk: Perk, friend_perk: Perk, min_amount_minor: int, currency: string, qualify_days: int, monthly_cap: int|null, code_valid_days: int|null, point_value_minor: int, approval: string, updated_at: string|null}
 */
final class ReferralSettings
{
    public const APPROVALS = ['off', 'ask_first', 'allowed'];
    public const PERK_KINDS = ['none', 'points', 'stamps', 'loyalty_reward', 'discount'];
    private const MOST_DAYS = 3_650;

    /** @param \Closure(int): string $currencyFor the workspace's currency */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly LoyaltyPrograms $programs,
        private readonly \Closure $currencyFor,
    ) {
    }

    /** @return Settings */
    public function get(int $tenantId): array
    {
        $row = $this->db->one('SELECT * FROM referral_settings WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId]);
        if ($row === null) {
            return [
                'enabled' => false, 'program_id' => null,
                'referrer_perk' => ['kind' => 'none'], 'friend_perk' => ['kind' => 'none'],
                'min_amount_minor' => 0, 'currency' => ($this->currencyFor)($tenantId), 'qualify_days' => 30,
                'monthly_cap' => null, 'code_valid_days' => null, 'point_value_minor' => 0, 'approval' => 'ask_first', 'updated_at' => null,
            ];
        }

        return [
            'enabled' => DbBool::of($row['enabled']),
            'program_id' => InventoryDb::int($row['program_id']),
            'referrer_perk' => self::decode($row['referrer_perk']),
            'friend_perk' => self::decode($row['friend_perk']),
            'min_amount_minor' => (int) $row['min_amount_minor'],
            'currency' => is_string($row['currency']) && $row['currency'] !== '' ? $row['currency'] : ($this->currencyFor)($tenantId),
            'qualify_days' => (int) $row['qualify_days'],
            'monthly_cap' => InventoryDb::int($row['monthly_cap']),
            'code_valid_days' => InventoryDb::int($row['code_valid_days']),
            'point_value_minor' => (int) $row['point_value_minor'],
            'approval' => (string) $row['approval'],
            'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at'],
        ];
    }

    /**
     * Change what is given; what is left out stays. Refused when the result
     * doesn't hold together, such as stamps for a points programme.
     *
     * @param array<array-key, mixed> $data
     * @return Settings
     */
    public function update(int $tenantId, array $data, ?int $actor): array
    {
        $now = $this->get($tenantId);
        $next = $now;
        if (array_key_exists('enabled', $data)) {
            $next['enabled'] = is_bool($data['enabled']) ? $data['enabled'] : throw LoyaltyRejectedException::field('enabled', 'enabled is true or false');
        }
        if (array_key_exists('program_id', $data)) {
            $id = $data['program_id'];
            $next['program_id'] = $id === null ? null : (is_int($id) && $id > 0 ? $this->programs->get($tenantId, $id)['id'] : throw LoyaltyRejectedException::field('program_id', 'Choose a loyalty programme', 'choose_program'));
        }
        foreach (['referrer_perk', 'friend_perk'] as $side) {
            if (array_key_exists($side, $data)) {
                $next[$side] = self::perk($data[$side], $side);
            }
        }
        if (array_key_exists('min_amount_minor', $data)) {
            $next['min_amount_minor'] = LoyaltyPrograms::whole($data['min_amount_minor'], 'min_amount_minor', 'Say the least the friend must spend', 0, 1_000_000_000_000);
        }
        if (array_key_exists('currency', $data)) {
            $currency = $data['currency'];
            $next['currency'] = is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : throw LoyaltyRejectedException::field('currency', 'A currency is three capital letters, such as USD', 'currency_wrong');
        }
        if (array_key_exists('qualify_days', $data)) {
            $next['qualify_days'] = LoyaltyPrograms::whole($data['qualify_days'], 'qualify_days', 'Say within how many days the friend must buy', 1, self::MOST_DAYS);
        }
        foreach (['monthly_cap' => 'Say the most one customer earns in a month, or leave it empty', 'code_valid_days' => 'Say how many days a code lasts, or leave it empty'] as $field => $message) {
            if (array_key_exists($field, $data)) {
                $next[$field] = $data[$field] === null ? null : LoyaltyPrograms::whole($data[$field], $field, $message, 1, $field === 'monthly_cap' ? 10_000 : self::MOST_DAYS);
            }
        }
        if (array_key_exists('point_value_minor', $data)) {
            $next['point_value_minor'] = LoyaltyPrograms::whole($data['point_value_minor'], 'point_value_minor', 'Say what one stamp or point is worth', 0, 1_000_000_000);
        }
        if (array_key_exists('approval', $data)) {
            $next['approval'] = in_array($data['approval'], self::APPROVALS, true) ? (string) $data['approval'] : throw LoyaltyRejectedException::field('approval', 'approval is off, ask_first or allowed');
        }
        $this->check($tenantId, $next);

        $params = [
            ':tenant_id' => $tenantId,
            ':program_id' => $next['program_id'],
            ':enabled' => $next['enabled'],
            ':referrer' => json_encode($next['referrer_perk'], JSON_THROW_ON_ERROR),
            ':friend' => json_encode($next['friend_perk'], JSON_THROW_ON_ERROR),
            ':min' => $next['min_amount_minor'],
            ':currency' => $next['currency'],
            ':days' => $next['qualify_days'],
            ':cap' => $next['monthly_cap'],
            ':valid' => $next['code_valid_days'],
            ':value' => $next['point_value_minor'],
            ':approval' => $next['approval'],
            ':actor' => $actor,
        ];
        $this->db->run(
            'INSERT INTO referral_settings (tenant_id, program_id, enabled, referrer_perk, friend_perk, min_amount_minor, currency, qualify_days, monthly_cap, code_valid_days, point_value_minor, approval, updated_by_profile_id, created_at, updated_at)
             VALUES (:tenant_id, :program_id, :enabled, :referrer, :friend, :min, :currency, :days, :cap, :valid, :value, :approval, :actor, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON CONFLICT (tenant_id) DO UPDATE SET program_id = EXCLUDED.program_id, enabled = EXCLUDED.enabled, referrer_perk = EXCLUDED.referrer_perk,
                friend_perk = EXCLUDED.friend_perk, min_amount_minor = EXCLUDED.min_amount_minor, currency = EXCLUDED.currency, qualify_days = EXCLUDED.qualify_days,
                monthly_cap = EXCLUDED.monthly_cap, code_valid_days = EXCLUDED.code_valid_days, point_value_minor = EXCLUDED.point_value_minor,
                approval = EXCLUDED.approval, updated_by_profile_id = EXCLUDED.updated_by_profile_id, updated_at = CURRENT_TIMESTAMP',
            $params
        );

        return $this->get($tenantId);
    }

    /**
     * What a stamp or point of a perk adds, for the ledger: 0 for a discount or
     * nothing.
     *
     * @param Perk $perk
     */
    public function pointsOf(int $tenantId, array $perk): int
    {
        return match ($perk['kind']) {
            'points', 'stamps' => (int) ($perk['value'] ?? 0),
            'loyalty_reward' => $this->programs->reward($tenantId, (int) ($perk['reward_id'] ?? 0))['cost'],
            default => 0,
        };
    }

    /** @param Settings $s */
    private function check(int $tenantId, array $s): void
    {
        $program = $s['program_id'] === null ? null : $this->programs->get($tenantId, $s['program_id']);
        foreach (['referrer_perk', 'friend_perk'] as $side) {
            $perk = $s[$side];
            if (in_array($perk['kind'], ['points', 'stamps', 'loyalty_reward'], true) && $program === null) {
                throw LoyaltyRejectedException::field('program_id', 'Choose the loyalty programme the perks go to', 'choose_program');
            }
            if ($program !== null && in_array($perk['kind'], ['points', 'stamps'], true) && $perk['kind'] !== $program['kind']) {
                throw LoyaltyRejectedException::field($side, 'This programme collects ' . $program['kind'] . ', so the perk is ' . $program['kind'] . ' too', 'perk_' . $program['kind']);
            }
            if ($perk['kind'] === 'loyalty_reward') {
                $reward = $this->programs->reward($tenantId, (int) ($perk['reward_id'] ?? 0));
                if ($reward['program_id'] !== $program['id'] || $reward['archived']) {
                    throw LoyaltyRejectedException::field($side, 'Choose one of this programme\'s rewards', 'choose_reward');
                }
            }
        }
        if ($s['enabled'] && $s['referrer_perk']['kind'] === 'none' && $s['friend_perk']['kind'] === 'none') {
            throw LoyaltyRejectedException::field('referrer_perk', 'Say what the customer or their friend gets', 'no_perk');
        }
    }

    /** @return Perk */
    private static function perk(mixed $raw, string $field): array
    {
        if (!is_array($raw) || !in_array($raw['kind'] ?? null, self::PERK_KINDS, true)) {
            throw LoyaltyRejectedException::field($field, 'A perk is none, points, stamps, a loyalty reward or a discount');
        }
        $kind = (string) $raw['kind'];

        return match ($kind) {
            'none' => ['kind' => 'none'],
            'points', 'stamps' => ['kind' => $kind, 'value' => LoyaltyPrograms::whole($raw['value'] ?? null, $field, 'Say how many', 1, 100_000)],
            'loyalty_reward' => ['kind' => $kind, 'reward_id' => LoyaltyPrograms::whole($raw['reward_id'] ?? null, $field, 'Choose a reward', 1, PHP_INT_MAX, 'choose_reward')],
            default => self::discount($raw, $field),
        };
    }

    /**
     * @param array<array-key, mixed> $raw
     * @return Perk
     */
    private static function discount(array $raw, string $field): array
    {
        $percent = $raw['percent_bp'] ?? null;
        $amount = $raw['amount_minor'] ?? null;
        if (($percent === null) === ($amount === null)) {
            throw LoyaltyRejectedException::field($field, 'Say how much comes off: a percentage or an amount', 'no_discount');
        }
        $perk = ['kind' => 'discount'];
        if ($percent !== null) {
            $perk['percent_bp'] = LoyaltyPrograms::whole($percent, $field, 'A percentage is more than 0 and up to 100', 1, 10_000, 'percent_range');
        } else {
            $perk['amount_minor'] = LoyaltyPrograms::whole($amount, $field, 'Say how much comes off', 1, 1_000_000_000, 'amount_range');
        }
        $days = $raw['valid_days'] ?? null;
        $perk['valid_days'] = $days === null ? null : LoyaltyPrograms::whole($days, $field, 'Say how many days the coupon lasts', 1, self::MOST_DAYS);

        return $perk;
    }

    /** @return Perk */
    private static function decode(mixed $json): array
    {
        try {
            return self::perk(is_string($json) ? json_decode($json, true) : null, 'perk');
        } catch (LoyaltyRejectedException) {
            return ['kind' => 'none'];
        }
    }
}
