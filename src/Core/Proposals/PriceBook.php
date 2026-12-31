<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * The provider price book (WHIT-1472, design section 44 §9, register
 * PQ.15-PQ.17; owner, 2 Dec 2026, Q6: warn when stale, ask once when sending).
 *
 * Each entry is one provider's item: its unit, price, free tier,
 * introductory months and renewal price, the size it is (to pick the
 * smallest that fits), and WHERE THE PRICE CAME FROM: a source URL and the
 * day it was checked. Every change of price, renewal, source or date writes
 * an append-only check, so a proposal can show what it was priced on.
 *
 * - STALE: checked more than {@see self::STALE_DAYS} days ago, or never.
 * - MISSING: no price yet. A missing price is an input a person fills in,
 *   never a guess; a proposal that needs it can't be sent (section 44 P3).
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class PriceBook
{
    public const UNITS = ['month', 'year', 'once', 'per_1000', 'per_unit'];
    public const STALE_DAYS = 90;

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

    /**
     * @param array<string, mixed> $filter `q` (provider or item), `stale` (true: only stale or missing), `archived`
     * @return array{data: list<array<string, mixed>>, stale: int, missing: int}
     */
    public function list(int $tenantId, array $filter = []): array
    {
        $where = '';
        $params = [':tenant_id' => $tenantId];
        if (($filter['archived'] ?? false) !== true) {
            $where .= ' AND e.archived_at IS NULL';
        }
        if (is_string($filter['q'] ?? null) && trim($filter['q']) !== '') {
            $q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($filter['q']))) . '%';
            $where .= " AND (LOWER(e.provider) LIKE :q ESCAPE '\\' OR LOWER(e.item) LIKE :q2 ESCAPE '\\')";
            $params += [':q' => $q, ':q2' => $q];
        }
        $rows = $this->db->all(
            'SELECT e.*, (SELECT COUNT(*) FROM prop_option_costs c JOIN prop_options o ON o.current_version_id = c.version_id AND o.tenant_id = c.tenant_id
                           WHERE c.tenant_id = e.tenant_id AND c.price_entry_id = e.id AND o.archived_at IS NULL) AS used_by
               FROM prop_price_entries e
              WHERE e.tenant_id = :tenant_id' . $where . '
              ORDER BY e.provider, e.item, e.capacity, e.id',
            $params
        );
        $entries = array_map(fn (array $r): array => $this->present($r), $rows);
        if (($filter['stale'] ?? false) === true) {
            $entries = array_values(array_filter($entries, static fn (array $e): bool => $e['stale'] || $e['missing_price']));
        }

        return [
            'data' => $entries,
            'stale' => count(array_filter($entries, static fn (array $e): bool => $e['stale'])),
            'missing' => count(array_filter($entries, static fn (array $e): bool => $e['missing_price'])),
        ];
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        $row = $this->db->one(
            'SELECT e.*, (SELECT COUNT(*) FROM prop_option_costs c JOIN prop_options o ON o.current_version_id = c.version_id AND o.tenant_id = c.tenant_id
                           WHERE c.tenant_id = e.tenant_id AND c.price_entry_id = e.id AND o.archived_at IS NULL) AS used_by
               FROM prop_price_entries e WHERE e.tenant_id = :tenant_id AND e.id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw ProposalsRejectedException::notFound('Price book entry');

        return $this->present($row);
    }

    /**
     * The sizes of one product to pick from, smallest first; the entry alone when it has none.
     *
     * @return non-empty-list<array<string, mixed>>
     */
    public function sizes(int $tenantId, int $id): array
    {
        $entry = $this->get($tenantId, $id);
        if ($entry['tier_group'] === null || $entry['capacity'] === null) {
            return [$entry];
        }
        $rows = $this->db->all(
            'SELECT * FROM prop_price_entries
              WHERE tenant_id = :tenant_id AND provider = :provider AND tier_group = :tier AND currency = :currency AND unit = :unit AND capacity_unit = :capacity_unit
                AND capacity IS NOT NULL AND (archived_at IS NULL OR id = :id)
              ORDER BY capacity, id',
            [
                ':tenant_id' => $tenantId, ':provider' => $entry['provider'], ':tier' => $entry['tier_group'], ':currency' => $entry['currency'], ':unit' => $entry['unit'],
                ':capacity_unit' => $entry['capacity_unit'], ':id' => $id,
            ]
        );

        return $rows === [] ? [$entry] : array_map(fn (array $r): array => $this->present($r), $rows);
    }

    /**
     * @param array<string, mixed> $data `provider`, `item` (text or {en, ar}), `unit`, `price_minor` (null: not known yet), `currency`, `free_quantity`, `free_unit`, `intro_months`, `renewal_price_minor`, `tier_group`, `capacity`, `capacity_unit`, `source_url`, `checked_on`, `note`
     * @return array<string, mixed>
     */
    public function create(int $tenantId, array $data, ?int $actor, ?int $agentId = null): array
    {
        $fields = $this->fields($data, []);
        $id = $this->db->transaction(function () use ($tenantId, $fields, $actor, $agentId): int {
            $id = $this->db->insert(
                'INSERT INTO prop_price_entries (tenant_id, provider, item, items, unit, price_minor, currency, free_quantity, free_unit, intro_months, renewal_price_minor,
                        tier_group, capacity, capacity_unit, source_url, checked_on, checked_by_profile_id, note, created_by_profile_id)
                 VALUES (:tenant_id, :provider, :item, :items, :unit, :price, :currency, :free_quantity, :free_unit, :intro_months, :renewal,
                        :tier_group, :capacity, :capacity_unit, :source_url, :checked_on, :checked_by, :note, :actor)',
                [':tenant_id' => $tenantId, ':checked_by' => $fields[':checked_on'] !== null ? $actor : null, ':actor' => $actor] + $fields
            );
            $this->check($tenantId, $id, null, $fields, $actor, $agentId);

            return $id;
        });

        return $this->get($tenantId, $id);
    }

    /**
     * Changes an entry. A new price, renewal price, source or checked date is
     * a check: it is recorded, and the person who made it checked it.
     *
     * @param array<string, mixed> $changes the entry's fields, `archived`
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $id, array $changes, ?int $actor, ?int $agentId = null): array
    {
        $row = $this->db->one('SELECT * FROM prop_price_entries WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw ProposalsRejectedException::notFound('Price book entry');
        if (array_key_exists('currency', $changes) && $changes['currency'] !== $row['currency']
            && $this->db->one('SELECT id FROM prop_option_costs WHERE tenant_id = :tenant_id AND price_entry_id = :id LIMIT 1', [':tenant_id' => $tenantId, ':id' => $id]) !== null) {
            throw ProposalsRejectedException::field('currency', 'Options use this price; add a new entry for another currency', code: 'currency_used');
        }
        $fields = $this->fields($changes, $row);
        $checked = $fields[':price'] !== InventoryDb::int($row['price_minor'])
            || $fields[':renewal'] !== InventoryDb::int($row['renewal_price_minor'])
            || $fields[':source_url'] !== (string) $row['source_url']
            || $fields[':checked_on'] !== (is_string($row['checked_on']) ? substr($row['checked_on'], 0, 10) : null);
        $archived = $row['archived_at'];
        if (array_key_exists('archived', $changes)) {
            if (!is_bool($changes['archived'])) {
                throw ProposalsRejectedException::field('archived', 'archived is true or false');
            }
            $archived = $changes['archived'] ? ($archived ?? $this->stamp()) : null;
        }
        $this->db->transaction(function () use ($tenantId, $id, $row, $fields, $checked, $archived, $actor, $agentId): void {
            $this->db->run(
                'UPDATE prop_price_entries SET provider = :provider, item = :item, items = :items, unit = :unit, price_minor = :price, currency = :currency,
                        free_quantity = :free_quantity, free_unit = :free_unit, intro_months = :intro_months, renewal_price_minor = :renewal,
                        tier_group = :tier_group, capacity = :capacity, capacity_unit = :capacity_unit, source_url = :source_url, checked_on = :checked_on,
                        checked_by_profile_id = :checked_by, note = :note, archived_at = :archived, updated_at = :now
                  WHERE tenant_id = :tenant_id AND id = :id',
                $fields + [
                    ':checked_by' => $checked ? $actor : InventoryDb::int($row['checked_by_profile_id']),
                    ':archived' => $archived, ':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id,
                ]
            );
            if ($checked) {
                $this->check($tenantId, $id, $row, $fields, $actor, $agentId);
            }
        });

        return $this->get($tenantId, $id);
    }

    /** @return list<array<string, mixed>> the entry's checks, newest first */
    public function checks(int $tenantId, int $id): array
    {
        $this->get($tenantId, $id);
        $rows = $this->db->all(
            'SELECT k.*, p.display_name AS checked_by_name FROM prop_price_checks k LEFT JOIN profiles p ON p.id = k.checked_by_profile_id
              WHERE k.tenant_id = :tenant_id AND k.entry_id = :id ORDER BY k.id DESC',
            [':tenant_id' => $tenantId, ':id' => $id]
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'old_price_minor' => InventoryDb::int($r['old_price_minor']),
            'new_price_minor' => InventoryDb::int($r['new_price_minor']),
            'old_renewal_price_minor' => InventoryDb::int($r['old_renewal_price_minor']),
            'new_renewal_price_minor' => InventoryDb::int($r['new_renewal_price_minor']),
            'currency' => (string) $r['currency'],
            'source_url' => (string) $r['source_url'],
            'checked_on' => is_string($r['checked_on']) ? substr($r['checked_on'], 0, 10) : null,
            'checked_by_profile_id' => InventoryDb::int($r['checked_by_profile_id']),
            'checked_by_name' => is_string($r['checked_by_name']) ? $r['checked_by_name'] : null,
            'agent_id' => InventoryDb::int($r['agent_id']),
            'created_at' => (string) $r['created_at'],
        ], $rows);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $old the entry before, or null for a new one
     * @param array<string, mixed> $fields
     */
    private function check(int $tenantId, int $entryId, ?array $old, array $fields, ?int $actor, ?int $agentId): void
    {
        $this->db->run(
            'INSERT INTO prop_price_checks (tenant_id, entry_id, old_price_minor, new_price_minor, old_renewal_price_minor, new_renewal_price_minor,
                    currency, source_url, checked_on, checked_by_profile_id, agent_id, created_at)
             VALUES (:tenant_id, :entry_id, :old_price, :new_price, :old_renewal, :new_renewal, :currency, :source_url, :checked_on, :actor, :agent_id, :now)',
            [
                ':tenant_id' => $tenantId, ':entry_id' => $entryId,
                ':old_price' => $old === null ? null : InventoryDb::int($old['price_minor']), ':new_price' => $fields[':price'],
                ':old_renewal' => $old === null ? null : InventoryDb::int($old['renewal_price_minor']), ':new_renewal' => $fields[':renewal'],
                ':currency' => $fields[':currency'], ':source_url' => $fields[':source_url'], ':checked_on' => $fields[':checked_on'],
                ':actor' => $actor, ':agent_id' => $agentId, ':now' => $this->stamp(),
            ]
        );
        $payload = [
            'tenant_id' => $tenantId, 'entry_id' => $entryId, 'provider' => $fields[':provider'], 'price_minor' => $fields[':price'],
            'renewal_price_minor' => $fields[':renewal'], 'currency' => $fields[':currency'], 'checked_on' => $fields[':checked_on'], 'acting_profile_id' => $actor,
        ];
        $this->hooks?->dispatch(Events::PROPOSALS_PRICE_CHECKED, $payload);
        try {
            $this->hooks?->dispatchAsync(Events::PROPOSALS_PRICE_CHECKED_ASYNC, $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[proposals] ' . Events::PROPOSALS_PRICE_CHECKED_ASYNC . ' could not be queued', $e);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $row the entry as stored, or [] for a new one
     * @return array<string, mixed> bound parameters
     */
    private function fields(array $data, array $row): array
    {
        $new = $row === [];
        $pick = static fn (string $key) => array_key_exists($key, $data) ? $data[$key] : ($new ? null : $row[$key]);

        $provider = $pick('provider');
        if (!is_string($provider) || trim($provider) === '' || mb_strlen($provider) > 120) {
            throw ProposalsRejectedException::field('provider', 'provider is the company\'s name, up to 120 characters', code: 'provider_name', more: ['max' => 120]);
        }
        $item = array_key_exists('item', $data) || $new ? ProposalText::required($data['item'] ?? null, 'item', 200) : ProposalText::decode($row['items']);
        if ($item === [] && !$new) {
            $item = ['en' => (string) $row['item']];
        }
        $unit = $pick('unit') ?? 'month';
        if (!in_array($unit, self::UNITS, true)) {
            throw ProposalsRejectedException::field('unit', 'unit is month, year, once, per_1000 or per_unit');
        }
        $currency = $pick('currency');
        if (!is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw ProposalsRejectedException::field('currency', 'currency is three capital letters, such as USD or JOD');
        }
        $money = static function (mixed $value, string $field): ?int {
            if ($value === null) {
                return null;
            }
            if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
                $value = (int) $value;
            }
            if (!is_int($value) || $value < 0) {
                throw ProposalsRejectedException::field($field, $field . ' is an amount in the currency\'s smallest unit, or null when not known yet', code: 'amount_wrong');
            }

            return $value;
        };
        $whole = static function (mixed $value, string $field): ?int {
            if ($value === null) {
                return null;
            }
            if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
                $value = (int) $value;
            }
            if (!is_int($value) || $value < 0) {
                throw ProposalsRejectedException::field($field, $field . ' is a whole number, or null', code: 'whole_number');
            }

            return $value;
        };
        $text = static function (mixed $value, string $field, int $max): string {
            $value ??= '';
            if (!is_string($value) || mb_strlen($value) > $max) {
                throw ProposalsRejectedException::field($field, $field . ' is text of up to ' . $max . ' characters', code: 'text_long', more: ['max' => $max]);
            }

            return trim($value);
        };
        $source = $text($pick('source_url'), 'source_url', 1000);
        if ($source !== '' && preg_match('#^https?://[^\s]+$#i', $source) !== 1) {
            throw ProposalsRejectedException::field('source_url', 'source_url is the web address the price was read from', code: 'web_address');
        }
        $checked = $pick('checked_on');
        if (is_string($checked)) {
            $checked = substr($checked, 0, 10);
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $checked, new \DateTimeZone('UTC'));
            if ($day === false || $day->format('Y-m-d') !== $checked) {
                throw ProposalsRejectedException::field('checked_on', 'checked_on is a day, YYYY-MM-DD', code: 'choose_day');
            }
            if ($day > ($this->now)()->setTime(0, 0)->modify('+1 day')) {
                throw ProposalsRejectedException::field('checked_on', 'A price can\'t have been checked on a day that hasn\'t come yet', code: 'day_ahead');
            }
        } elseif ($checked !== null) {
            throw ProposalsRejectedException::field('checked_on', 'checked_on is a day, YYYY-MM-DD', code: 'choose_day');
        }
        $tier = $pick('tier_group');
        if ($tier !== null && (!is_string($tier) || preg_match('/^[a-z0-9][a-z0-9_.-]{0,59}$/', $tier) !== 1)) {
            throw ProposalsRejectedException::field('tier_group', 'tier_group is a short key shared by the sizes of one product', code: 'key_wrong');
        }

        return [
            ':provider' => trim($provider),
            ':item' => $item['en'] ?? $item['ar'] ?? '',
            ':items' => ProposalText::encode($item),
            ':unit' => $unit,
            ':price' => $money($pick('price_minor'), 'price_minor'),
            ':currency' => $currency,
            ':free_quantity' => $whole($pick('free_quantity'), 'free_quantity'),
            ':free_unit' => $text($pick('free_unit'), 'free_unit', 40),
            ':intro_months' => $whole($pick('intro_months'), 'intro_months'),
            ':renewal' => $money($pick('renewal_price_minor'), 'renewal_price_minor'),
            ':tier_group' => $tier,
            ':capacity' => $whole($pick('capacity'), 'capacity'),
            ':capacity_unit' => $text($pick('capacity_unit'), 'capacity_unit', 40),
            ':source_url' => $source,
            ':checked_on' => $checked,
            ':note' => $text($pick('note'), 'note', 1000),
        ];
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function present(array $r): array
    {
        $checked = is_string($r['checked_on']) && $r['checked_on'] !== '' ? substr($r['checked_on'], 0, 10) : null;
        $age = null;
        if ($checked !== null) {
            $age = (int) (new \DateTimeImmutable($checked, new \DateTimeZone('UTC')))->diff(($this->now)()->setTime(0, 0))->days;
        }
        $items = ProposalText::decode($r['items']);

        return [
            'id' => (int) $r['id'],
            'provider' => (string) $r['provider'],
            'item' => (string) $r['item'],
            'items' => $items === [] ? ['en' => (string) $r['item']] : $items,
            'unit' => (string) $r['unit'],
            'price_minor' => InventoryDb::int($r['price_minor']),
            'currency' => (string) $r['currency'],
            'free_quantity' => InventoryDb::int($r['free_quantity']),
            'free_unit' => (string) $r['free_unit'],
            'intro_months' => InventoryDb::int($r['intro_months']),
            'renewal_price_minor' => InventoryDb::int($r['renewal_price_minor']),
            'tier_group' => is_string($r['tier_group']) ? $r['tier_group'] : null,
            'capacity' => InventoryDb::int($r['capacity']),
            'capacity_unit' => (string) $r['capacity_unit'],
            'source_url' => (string) $r['source_url'],
            'checked_on' => $checked,
            'checked_days_ago' => $age,
            'checked_by_profile_id' => InventoryDb::int($r['checked_by_profile_id']),
            'stale' => $checked === null || $age > self::STALE_DAYS,
            'missing_price' => $r['price_minor'] === null,
            'used_by' => (int) ($r['used_by'] ?? 0),
            'note' => (string) $r['note'],
            'archived_at' => is_string($r['archived_at']) && $r['archived_at'] !== '' ? $r['archived_at'] : null,
        ];
    }
}
