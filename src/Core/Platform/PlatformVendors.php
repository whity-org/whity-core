<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\i18n\LocalizedText;

/**
 * The vendors of a platform, as its OWNER sees and decides about them
 * (WHIT-1519, design section 45 §4.1, §4.2, register MK.4–MK.6). The vendor's
 * own side is {@see PlatformMembership}.
 *
 * The owner sees each vendor's name, @handle, status, plan and what it sent to
 * join, through its {@see OwnedPlatform}. Nothing here reads a vendor's own
 * books, contacts, staff or chats, and the tenant guard refuses a query that
 * would.
 *
 *     invited ──accept──▶ approved ──suspend──▶ suspended ──resume──▶ approved
 *     applied ──approve─▶ approved, or ──refuse──▶ refused
 *     anything on the platform ──leave or removed──▶ left; left and refused may come back
 *
 * Every change names the status it expects in its UPDATE, so two people deciding
 * at once can't both win.
 *
 * @phpstan-type Person array{id: int, name: string}
 * @phpstan-type Vendor array{id: int, name: string, handle: string, status: string, plan: array{id: int, name: array<string, string>}|null, category_ids: list<int>, own_commission_bp: ?int, commission_bp: int, applied_at: ?string, decided_at: ?string, decided_by: Person|null, reason: ?string}
 */
final class PlatformVendors
{
    public const STATUSES = ['invited', 'applied', 'approved', 'suspended', 'refused', 'left'];

    /** A vendor in one category: `category_ids` is stored as `[3,7]`. */
    public const IN_CATEGORY = "REPLACE(REPLACE(v.category_ids, '[', ','), ']', ',') LIKE :category";

    private const SELECT = 'SELECT v.id, v.status, v.plan_id, v.category_ids, v.applied_at, v.decided_at, v.decided_by_profile_id, v.reason,
                   t.name AS vendor_name, t.slug AS vendor_handle, pl.name AS plan_name, r.value AS own_commission, pr.value AS plan_commission, d.display_name AS decided_by_name
              FROM platform_vendors v
              JOIN tenants t ON t.id = v.tenant_id
         LEFT JOIN platform_plans pl ON pl.platform_id = v.platform_id AND pl.id = v.plan_id
         LEFT JOIN platform_rules r ON r.platform_id = v.platform_id AND r.id = v.commission_rule_id
         LEFT JOIN platform_rules pr ON pr.platform_id = pl.platform_id AND pr.id = pl.commission_rule_id
         LEFT JOIN profiles d ON d.id = v.decided_by_profile_id
             WHERE v.platform_id = :platform_id';

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly PlatformPlans $plans,
        private readonly PlatformCategories $categories,
        private readonly PlatformRules $rules,
        private readonly ?\Closure $clock = null,
    ) {
    }

    // ---- reading ----

    /**
     * Those waiting for an answer first, then by name.
     *
     * @param array{status?: ?string, plan_id?: ?int, category_id?: ?int, q?: ?string} $filter `q` is in the name or @handle
     * @return array{data: list<Vendor>, total: int, counts: array<string, int>}
     */
    public function list(OwnedPlatform $platform, array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $where = '';
        $params = [':platform_id' => $platform->id];
        if (($filter['status'] ?? null) !== null) {
            if (!in_array($filter['status'], self::STATUSES, true)) {
                throw PlatformRejectedException::field('status', 'status is one of ' . implode(', ', self::STATUSES));
            }
            $where .= ' AND v.status = :status';
            $params[':status'] = $filter['status'];
        }
        if (($filter['plan_id'] ?? null) !== null) {
            $where .= ' AND v.plan_id = :plan';
            $params[':plan'] = $filter['plan_id'];
        }
        if (($filter['category_id'] ?? null) !== null) {
            $where .= ' AND ' . self::IN_CATEGORY;
            $params[':category'] = '%,' . $filter['category_id'] . ',%';
        }
        $words = mb_strtolower(ltrim(trim($filter['q'] ?? ''), '@'));
        if ($words !== '') {
            $where .= " AND (LOWER(t.name) LIKE :name ESCAPE '!' OR LOWER(t.slug) LIKE :handle ESCAPE '!')";
            $params[':name'] = $params[':handle'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $words) . '%';
        }
        $rows = $this->db->all(
            self::SELECT . $where . " ORDER BY CASE v.status WHEN 'applied' THEN 0 ELSE 1 END, LOWER(t.name), v.id LIMIT :limit OFFSET :offset",
            $params + [':limit' => max(1, min(200, $limit)), ':offset' => max(0, $offset)]
        );
        $total = $this->db->one('SELECT COUNT(*) AS n FROM platform_vendors v JOIN tenants t ON t.id = v.tenant_id WHERE v.platform_id = :platform_id' . $where, $params);
        $standard = $this->standard($platform);

        return [
            'data' => array_map(static fn (array $row): array => self::present($row, $standard), $rows),
            'total' => (int) ($total['n'] ?? 0),
            'counts' => $this->counts($platform),
        ];
    }

    /** @return array<string, int> how many vendors have each status */
    public function counts(OwnedPlatform $platform): array
    {
        $rows = $this->db->all('SELECT v.status, COUNT(*) AS n FROM platform_vendors v WHERE v.platform_id = :platform_id GROUP BY v.status', [':platform_id' => $platform->id]);

        return array_replace(array_fill_keys(self::STATUSES, 0), array_map('intval', array_column($rows, 'n', 'status')));
    }

    /** @return Vendor */
    public function get(OwnedPlatform $platform, int $id): array
    {
        $row = $this->db->one(self::SELECT . ' AND v.id = :id', [':platform_id' => $platform->id, ':id' => $id]);

        return $row === null ? throw PlatformRejectedException::notFound('Vendor') : self::present($row, $this->standard($platform));
    }

    /**
     * Each time this vendor applied, newest first.
     *
     * @return list<array{id: int, applicant: Person|null, form_submission_id: ?int, answers: array<string, mixed>, outcome: ?string, reason: ?string, applied_at: ?string, decided_at: ?string, decided_by: Person|null}>
     */
    public function applications(OwnedPlatform $platform, int $vendorId): array
    {
        $this->get($platform, $vendorId);
        $rows = $this->db->all(
            'SELECT a.id, a.form_submission_id, a.answers, a.outcome, a.reason, a.created_at, a.decided_at, a.applicant_profile_id, a.decided_by_profile_id,
                    w.display_name AS applicant_name, d.display_name AS decided_by_name
               FROM platform_applications a
          LEFT JOIN profiles w ON w.id = a.applicant_profile_id
          LEFT JOIN profiles d ON d.id = a.decided_by_profile_id
              WHERE a.platform_id = :platform_id AND a.platform_vendor_id = :vendor
              ORDER BY a.id DESC LIMIT 50',
            [':platform_id' => $platform->id, ':vendor' => $vendorId]
        );

        return array_map(static fn (array $a): array => [
            'id' => (int) $a['id'],
            'applicant' => self::person($a['applicant_profile_id'], $a['applicant_name']),
            'form_submission_id' => InventoryDb::int($a['form_submission_id']),
            'answers' => PlatformInput::json($a['answers']),
            'outcome' => $a['outcome'] === null ? null : (string) $a['outcome'],
            'reason' => $a['reason'] === null ? null : (string) $a['reason'],
            'applied_at' => PlatformInput::iso($a['created_at']),
            'decided_at' => PlatformInput::iso($a['decided_at']),
            'decided_by' => self::person($a['decided_by_profile_id'], $a['decided_by_name']),
        ], $rows);
    }

    // ---- deciding ----

    /**
     * Invite a workspace, with what it gets if it accepts. An invitation holds no
     * place, so it can't keep a workspace off another platform. Inviting it again
     * changes the terms.
     *
     * @param array<string, mixed> $terms `plan_id`, `category_ids`, `own_commission_bp`
     * @return Vendor
     */
    public function invite(OwnedPlatform $platform, int $tenantId, array $terms, ?int $actor): array
    {
        $id = $this->db->transaction(function () use ($platform, $tenantId, $terms, $actor): int {
            $id = PlatformMembership::place($this->db, $this->rules, $platform->id, $tenantId, 'invited', $this->now());
            $this->setTerms($platform, $this->get($platform, $id), $terms, $actor);

            return $id;
        });

        return $this->get($platform, $id);
    }

    /** Take back an invitation nobody accepted. */
    public function withdrawInvitation(OwnedPlatform $platform, int $id): void
    {
        $this->move($platform, $id, ['invited'], 'left', null, null);
    }

    /**
     * @param array<string, mixed> $terms as for `invite()`; what is left out stays
     * @return Vendor
     */
    public function approve(OwnedPlatform $platform, int $id, array $terms, ?int $actor): array
    {
        $this->db->transaction(function () use ($platform, $id, $terms, $actor): void {
            $this->move($platform, $id, ['applied'], 'approved', $actor, null);
            $this->answer($platform, $id, 'approved', null, $actor);
            $this->setTerms($platform, $this->get($platform, $id), $terms, $actor);
        });

        return $this->get($platform, $id);
    }

    /** @return Vendor */
    public function refuse(OwnedPlatform $platform, int $id, mixed $reason, ?int $actor): array
    {
        $why = PlatformInput::reason($reason, true);
        $this->db->transaction(function () use ($platform, $id, $why, $actor): void {
            $this->move($platform, $id, ['applied'], 'refused', $actor, $why);
            $this->answer($platform, $id, 'refused', $why, $actor);
        });

        return $this->get($platform, $id);
    }

    /** @return Vendor */
    public function suspend(OwnedPlatform $platform, int $id, mixed $reason, ?int $actor): array
    {
        $this->move($platform, $id, ['approved'], 'suspended', $actor, PlatformInput::reason($reason, true));

        return $this->get($platform, $id);
    }

    /** @return Vendor */
    public function resume(OwnedPlatform $platform, int $id, ?int $actor): array
    {
        $this->move($platform, $id, ['suspended'], 'approved', $actor, null);

        return $this->get($platform, $id);
    }

    /**
     * End a vendor's membership.
     *
     * @return Vendor
     */
    public function remove(OwnedPlatform $platform, int $id, mixed $reason, ?int $actor): array
    {
        $this->move($platform, $id, ['approved', 'suspended'], 'left', $actor, PlatformInput::reason($reason, true));

        return $this->get($platform, $id);
    }

    /**
     * Change a vendor's plan, categories or commission.
     *
     * @param array<string, mixed> $terms as for `invite()`; what is left out stays
     * @return Vendor
     */
    public function update(OwnedPlatform $platform, int $id, array $terms, ?int $actor): array
    {
        $now = $this->get($platform, $id);
        if (in_array($now['status'], ['refused', 'left'], true)) {
            throw PlatformRejectedException::conflict('wrong_status', 'This workspace is not on the platform.');
        }
        $this->db->transaction(fn () => $this->setTerms($platform, $now, $terms, $actor));

        return $this->get($platform, $id);
    }

    // ---- helpers ----

    /** @param list<string> $from */
    private function move(OwnedPlatform $platform, int $id, array $from, string $to, ?int $actor, ?string $reason): void
    {
        $was = $this->get($platform, $id)['status'];
        $changed = in_array($was, $from, true) ? $this->db->run(
            'UPDATE platform_vendors SET status = :status, decided_at = :now, decided_by_profile_id = :actor, reason = :reason, updated_at = :now2
              WHERE platform_id = :platform_id AND id = :id AND status = :was',
            [
                ':status' => $to, ':now' => $this->now(), ':actor' => $actor, ':reason' => $reason, ':now2' => $this->now(),
                ':platform_id' => $platform->id, ':id' => $id, ':was' => $was,
            ]
        )->rowCount() : 0;
        if ($changed === 0) {
            throw PlatformRejectedException::conflict('wrong_status', 'This vendor has changed since. Load it again to see how it is now.');
        }
    }

    /** Close the application that was waiting. */
    private function answer(OwnedPlatform $platform, int $vendorId, string $outcome, ?string $reason, ?int $actor): void
    {
        $this->db->run(
            'UPDATE platform_applications SET outcome = :outcome, reason = :reason, decided_at = :now, decided_by_profile_id = :actor
              WHERE platform_id = :platform_id AND platform_vendor_id = :vendor AND outcome IS NULL',
            [':outcome' => $outcome, ':reason' => $reason, ':now' => $this->now(), ':actor' => $actor, ':platform_id' => $platform->id, ':vendor' => $vendorId]
        );
    }

    /**
     * @param Vendor               $now
     * @param array<string, mixed> $terms
     */
    private function setTerms(OwnedPlatform $platform, array $now, array $terms, ?int $actor): void
    {
        $plan = $now['plan']['id'] ?? null;
        if (array_key_exists('plan_id', $terms)) {
            $plan = $this->plans->chosen($platform, $terms['plan_id'], $plan);
        }
        $categories = array_key_exists('category_ids', $terms) ? $this->categories->chosen($platform, $terms['category_ids']) : $now['category_ids'];
        $commission = array_key_exists('own_commission_bp', $terms) ? PlatformInput::commission($terms['own_commission_bp'], 'own_commission_bp') : $now['own_commission_bp'];
        $this->db->run(
            'UPDATE platform_vendors SET plan_id = :plan, category_ids = :categories, commission_rule_id = :rule, updated_at = :now WHERE platform_id = :platform_id AND id = :id',
            [
                ':plan' => $plan, ':categories' => PlatformInput::encode($categories), ':rule' => $this->rules->setVendorCommission($platform, $now['id'], $commission, $actor),
                ':now' => $this->now(), ':platform_id' => $platform->id, ':id' => $now['id'],
            ]
        );
    }

    /** The platform's own commission now, for vendors with no other. */
    private function standard(OwnedPlatform $platform): int
    {
        return (int) $this->rules->value($platform->id, PlatformRuleRegistry::COMMISSION);
    }

    /**
     * @param array<string, mixed> $row
     * @return Vendor
     */
    private static function present(array $row, int $standard): array
    {
        $own = PlatformRules::basisPoints($row['own_commission']);

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['vendor_name'],
            'handle' => (string) $row['vendor_handle'],
            'status' => (string) $row['status'],
            'plan' => $row['plan_id'] === null ? null : ['id' => (int) $row['plan_id'], 'name' => LocalizedText::decode($row['plan_name'])],
            'category_ids' => array_values(array_filter(PlatformInput::json($row['category_ids']), 'is_int')),
            'own_commission_bp' => $own,
            'commission_bp' => $own ?? PlatformRules::basisPoints($row['plan_commission']) ?? $standard,
            'applied_at' => PlatformInput::iso($row['applied_at']),
            'decided_at' => PlatformInput::iso($row['decided_at']),
            'decided_by' => self::person($row['decided_by_profile_id'], $row['decided_by_name']),
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
        ];
    }

    /** @return Person|null */
    private static function person(mixed $id, mixed $name): ?array
    {
        return $id === null || $name === null ? null : ['id' => (int) $id, 'name' => (string) $name];
    }

    private function now(): string
    {
        return PlatformInput::stamp($this->clock);
    }
}
