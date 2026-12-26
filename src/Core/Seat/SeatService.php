<?php

declare(strict_types=1);

namespace Whity\Core\Seat;

use PDO;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * SEATS: how many people a tenant may have, and whether it may take one more.
 *
 * The limit itself already existed and was already sold. `members.max` is an
 * ENTITLEMENT — documented as "maximum number of active members the tenant may
 * have", assignable to a plan, asserted in the plans test — and it was read by
 * NOTHING. An operator could put 50 on a plan and a tenant could add five
 * thousand. This is the half that was missing.
 *
 * WHAT COUNTS AS A SEAT IS CONFIGURABLE, because instances genuinely differ.
 * `seats.count_invited` decides whether an outstanding invitation holds one.
 * True is the default and the honest reading — an invitation is a seat somebody
 * has been promised, and not counting it lets a tenant invite a thousand people
 * past a limit of ten and reach it the moment they accept. An instance that
 * means "people actually working" turns it off. A SUSPENDED membership never
 * counts either way: suspending somebody is how a tenant frees a seat.
 *
 * WHAT HAPPENS AT THE LIMIT IS ALSO CONFIGURABLE, and this is the question
 * nobody should answer by guessing. `seats.enforcement` is `off`, `warn` or
 * `block`. Three levels rather than the payment wall's four because a seat limit
 * is only ever consulted when something is being ADDED, so "block writes" and
 * "block everything" would be the same rule.
 *
 * BOTH SETTINGS ARE GLOBAL-ONLY, like the wall's own strictness. That is a
 * safety property rather than a limitation: a tenant-overridable
 * `seats.enforcement` would let any tenant admin holding `settings:write` set
 * their own instance to `off` and walk past the limit they were sold. Operator
 * policy has to live where the operator is. A genuine per-tenant exception
 * belongs on a column the operator writes — the shape `tenant_plan.
 * enforcement_mode` already uses for the payment wall — not on a key the tenant
 * can reach.
 *
 * IT NEVER REMOVES ANYBODY. Going over the limit — a plan downgraded beneath the
 * headcount, an entitlement lowered, invitations counted where they were not
 * before — leaves every existing member exactly as they are and only refuses the
 * NEXT addition. Auto-suspending to fit would lock real people out of their work
 * to satisfy a number an administrator changed, and no seat policy is worth
 * that. An operator who wants people removed removes them.
 */
final class SeatService
{
    /** The system tenant is never seat-limited, as it is never payment-walled. */
    public const SYSTEM_TENANT_ID = 0;

    /**
     * WHO IS STAFF (WHIT-932). A seat is a person working in the workspace:
     *
     * - a CUSTOMER membership (`memberships.kind = 'customer'`, WHIT-915) is
     *   somebody the workspace serves, counted by `customers.per_month`;
     * - a SERVICE principal (`profiles.auth_method = 'service'`) is a fixture
     *   nothing can sign in as;
     * - an AI AGENT is never a member at all: it is an `agents` row acting for
     *   a person through an `agent_assignments` grant, so it has no membership
     *   to count. The business model sells agents separately from staff.
     */
    public const STAFF_ONLY = "m.kind = 'member' AND p.auth_method <> 'service'";

    public const MODE_OFF = 'off';
    public const MODE_WARN = 'warn';
    public const MODE_BLOCK = 'block';

    public function __construct(
        private readonly PDO $db,
        private readonly EntitlementService $entitlements,
        private readonly SettingsService $settings,
    ) {
    }

    /**
     * How the instance treats this tenant's limit.
     *
     * Read through `effective()` so a future per-tenant column can slot in
     * without every caller changing, but the SETTING itself is global-only —
     * see the class note on why a tenant must not be able to lower its own.
     *
     * An unrecognised stored value falls back to `warn` rather than to `block`:
     * a value nobody meant must not be the one that starts refusing people.
     */
    public function enforcementMode(int $tenantId): string
    {
        $mode = $this->settings->effective($tenantId)[SettingsRegistry::SEATS_ENFORCEMENT] ?? self::MODE_WARN;

        return in_array($mode, [self::MODE_OFF, self::MODE_WARN, self::MODE_BLOCK], true)
            ? $mode
            : self::MODE_WARN;
    }

    /** Does an outstanding invitation hold a seat on this instance? */
    public function countsInvited(int $tenantId): bool
    {
        return ($this->settings->effective($tenantId)[SettingsRegistry::SEATS_COUNT_INVITED] ?? 'true') === 'true';
    }

    /**
     * Seats the tenant has bought, or {@see EntitlementRegistry::UNLIMITED}.
     */
    public function limit(int $tenantId): int
    {
        return $this->entitlements->limit($tenantId, EntitlementRegistry::MEMBERS_MAX);
    }

    /**
     * Seats currently held: one per PERSON.
     *
     * `memberships` carries UNIQUE (profile_id, tenant_id), so a person is in a
     * tenant at most once and DISTINCT changes no answer today. It is written
     * that way regardless, because the number this returns is what a tenant is
     * charged for — if that constraint is ever relaxed to let somebody hold two
     * roles as two rows, a plain count would start billing them twice, and it
     * would do it quietly.
     */
    public function used(int $tenantId): int
    {
        $statuses = [MembershipRepository::STATUS_ACTIVE];
        if ($this->countsInvited($tenantId)) {
            $statuses[] = MembershipRepository::STATUS_INVITED;
        }

        $count = $this->members($tenantId, $statuses);
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));

        if ($this->countsInvited($tenantId)) {
            // #2663: pending staff invitations live in `invitations` (not `memberships`),
            // so count them too — excluding emails that already belong to an active or
            // staged staff member in this tenant to avoid double counting.
            $now = gmdate('Y-m-d H:i:s');
            $invStmt = $this->db->prepare(
                "SELECT COUNT(DISTINCT LOWER(i.email))
                   FROM invitations i
                  WHERE i.tenant_id = ?
                    AND i.status = 'pending'
                    AND i.kind = 'member'
                    AND i.expires_at > ?
                    AND NOT EXISTS (
                        SELECT 1
                          FROM profile_emails pe
                          JOIN memberships m ON m.profile_id = pe.profile_id
                          JOIN profiles p ON p.id = m.profile_id
                         WHERE m.tenant_id = i.tenant_id
                           AND m.status IN ({$placeholders})
                           AND " . self::STAFF_ONLY . "
                           AND LOWER(pe.email) = LOWER(i.email)
                    )"
            );
            $invStmt->execute([$tenantId, $now, ...$statuses]);
            $count += (int) $invStmt->fetchColumn();
        }

        return $count;
    }

    /**
     * Serialize concurrent seat-consuming writes for a tenant inside an active
     * PostgreSQL transaction (#2663).
     */
    public function lockTenant(int $tenantId): void
    {
        if ($this->db->inTransaction() && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $this->db->prepare('SELECT id FROM tenants WHERE id = ? FOR UPDATE')->execute([$tenantId]);
        }
    }

    /**
     * Runs the work that adds a person while nobody else can add one to this
     * workspace: the seat asked for is the seat taken. False, and nothing
     * done, when there is none.
     *
     * @param callable(): void $add
     */
    public function takeSeat(int $tenantId, int $profileId, callable $add): bool
    {
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            $this->lockTenant($tenantId);
            $allowed = $this->decide($tenantId, $profileId)->allowed;
            if ($allowed) {
                $add();
            }
            if ($own) {
                $this->db->commit();
            }

            return $allowed;
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * May this tenant take one more person?
     *
     * @param int $profileId Pass it when the person may ALREADY hold a seat here
     *        — a repeated invitation, a caller that cannot tell an insert from
     *        an update — and they are not asked to find a second one. Omitted,
     *        the check is for somebody certainly new.
     *
     *        Note that re-activating a SUSPENDED member does need a seat: a
     *        suspended membership holds none, so bringing it back takes one.
     *        That is the same rule read from the other side, not an exception.
     * @param string|null $email The same, for a caller that knows only the
     *        address: a waiting invitation holds a place too (WHIT-2018).
     */
    public function decide(int $tenantId, ?int $profileId = null, ?string $email = null): SeatDecision
    {
        if ($tenantId === self::SYSTEM_TENANT_ID) {
            return SeatDecision::allowed(self::MODE_OFF, -1, 0);
        }

        $mode = $this->enforcementMode($tenantId);
        if ($mode === self::MODE_OFF) {
            return SeatDecision::allowed(self::MODE_OFF, -1, 0);
        }

        $limit = $this->limit($tenantId);
        if ($limit === EntitlementRegistry::UNLIMITED) {
            return SeatDecision::allowed($mode, $limit, $this->used($tenantId));
        }

        $used = $this->used($tenantId);

        // Somebody who already holds a seat here is not taking another one.
        if (($profileId !== null && $this->holdsSeat($tenantId, $profileId))
            || ($email !== null && $this->addressHoldsSeat($tenantId, $email))
        ) {
            return SeatDecision::allowed($mode, $limit, $used);
        }

        if ($used < $limit) {
            return SeatDecision::allowed($mode, $limit, $used);
        }

        // At or over. `warn` still reports — that is the whole difference
        // between it and `off`, and it is what lets an operator see the limit
        // biting before they turn blocking on.
        return $mode === self::MODE_BLOCK
            ? SeatDecision::blocked($mode, $limit, $used)
            : SeatDecision::warned($mode, $limit, $used);
    }

    /**
     * May somebody who was invited come in now?
     *
     * Whoever is in counts, and whoever an administrator added and has not signed in
     * yet, where those hold a place at all: nothing asks again when they come in.
     * Other open invitations have taken no place. With them counted, one free place
     * and two people invited to it let neither of them in (WHIT-2025).
     */
    public function mayComeIn(int $tenantId): bool
    {
        if ($tenantId === self::SYSTEM_TENANT_ID || $this->enforcementMode($tenantId) !== self::MODE_BLOCK) {
            return true;
        }
        $limit = $this->limit($tenantId);
        $statuses = [MembershipRepository::STATUS_ACTIVE];
        if ($this->countsInvited($tenantId)) {
            $statuses[] = MembershipRepository::STATUS_INVITED;
        }

        return $limit === EntitlementRegistry::UNLIMITED || $this->members($tenantId, $statuses) < $limit;
    }

    /**
     * The limit and what is used of it, to show before somebody invites; null
     * when nothing is limited here.
     *
     * @return array{limit: int, used: int}|null
     */
    public function places(int $tenantId): ?array
    {
        if ($tenantId === self::SYSTEM_TENANT_ID || $this->enforcementMode($tenantId) === self::MODE_OFF) {
            return null;
        }
        $limit = $this->limit($tenantId);

        return $limit === EntitlementRegistry::UNLIMITED ? null : ['limit' => $limit, 'used' => $this->used($tenantId)];
    }

    /** The same question for an address: {@see self::used()} already counts it, as a member or as invited. */
    private function addressHoldsSeat(int $tenantId, string $email): bool
    {
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $stmt = $this->db->prepare('SELECT DISTINCT profile_id FROM profile_emails WHERE LOWER(email) = LOWER(?)');
        $stmt->execute([$email]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $profileId) {
            if ($this->holdsSeat($tenantId, (int) $profileId)) {
                return true;
            }
        }
        if (!$this->countsInvited($tenantId)) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT 1 FROM invitations
              WHERE tenant_id = ? AND LOWER(email) = LOWER(?) AND status = 'pending' AND kind = 'member' AND expires_at > ?
              LIMIT 1"
        );
        $stmt->execute([$tenantId, $email, gmdate('Y-m-d H:i:s')]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param non-empty-list<string> $statuses */
    private function members(int $tenantId, array $statuses): int
    {
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        $stmt = $this->db->prepare(
            "SELECT COUNT(DISTINCT m.profile_id) FROM memberships m
               JOIN profiles p ON p.id = m.profile_id
              WHERE m.tenant_id = ? AND m.status IN ({$placeholders})
                AND " . self::STAFF_ONLY
        );
        $stmt->execute([$tenantId, ...$statuses]);

        return (int) $stmt->fetchColumn();
    }

    /** Does this profile already occupy a seat in this tenant? */
    private function holdsSeat(int $tenantId, int $profileId): bool
    {
        $statuses = [MembershipRepository::STATUS_ACTIVE];
        if ($this->countsInvited($tenantId)) {
            $statuses[] = MembershipRepository::STATUS_INVITED;
        }

        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        $stmt = $this->db->prepare(
            "SELECT 1 FROM memberships m
               JOIN profiles p ON p.id = m.profile_id
              WHERE m.tenant_id = ? AND m.profile_id = ? AND m.status IN ({$placeholders})
                AND " . self::STAFF_ONLY . "
              LIMIT 1"
        );
        $stmt->execute([$tenantId, $profileId, ...$statuses]);

        return $stmt->fetchColumn() !== false;
    }
}
