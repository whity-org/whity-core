<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

use PDO;
use Whity\Core\Billing\InvoiceRepository;
use Whity\Core\Db\DbBool;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Subscription\SubscriptionService;

/**
 * Which of the workspaces a person owns count towards
 * `workspaces.max_owned_per_person` (WHIT-1817).
 *
 * Owner, 23 December 2026: "paid workspaces don't count towards people limit of
 * 3 workspaces max". A workspace is PAID, and counts for none of its owners,
 * when all of these hold:
 *
 *  - it isn't being deleted: a closing one counts until it is gone (section 36);
 *  - its plan state still grants access, by the payment wall's own reading
 *    ({@see SubscriptionService::isCurrentAt()}): `active`, or `past_due` within
 *    its grace time. A plan cancelled at the end of its period stays `active`
 *    until then; `canceled` means it has already ended;
 *  - it isn't a trial. A trial counts even with a card on file, or a person
 *    could open trials without end. One whose plan invoice has been paid is no
 *    longer a trial, although the local billing run leaves `trialing` on it;
 *  - its plan isn't a free one ({@see self::isFreePlan()}).
 *
 * WHAT AN OPERATOR GAVE FOR FREE. The database holds no "for free" mark. A plan
 * only assigned, with no status, is not billed and counts. One the operator
 * marked `active` reads exactly like one paid by contract, so it is paid.
 *
 * This is only the limit's count. The plan the next workspace starts on
 * ({@see AdditionalWorkspacePlan}) goes by ALL owned workspaces, from
 * {@see WorkspaceOwners::countOwnedBy()}: paying for one never makes the next
 * one free.
 */
final class WorkspacesTowardsLimit
{
    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
    ) {
    }

    public function countFor(int $profileId): int
    {
        // The person's OWN rows across every workspace, as WorkspaceOwners::countOwnedBy().
        $stmt = $this->db->prepare(
            'SELECT o.tenant_id, t.lifecycle, tp.status, tp.current_period_end, tp.grace_until, p.plan_key,
                    EXISTS (SELECT 1 FROM plan_prices pp
                             WHERE pp.plan_id = tp.plan_id AND pp.is_active = TRUE AND pp.unit_amount > 0) AS sells_for_money,
                    EXISTS (SELECT 1 FROM plan_prices pz
                             WHERE pz.plan_id = tp.plan_id AND pz.is_active = TRUE AND pz.unit_amount = 0) AS sells_for_nothing,
                    EXISTS (SELECT 1 FROM invoices i
                             WHERE i.tenant_id = o.tenant_id AND i.plan_id = tp.plan_id
                               AND i.status = :invoice_paid AND i.total_minor > 0) AS invoice_paid
               FROM workspace_owners o
               JOIN tenants t ON t.id = o.tenant_id
               LEFT JOIN tenant_plan tp ON tp.tenant_id = o.tenant_id
               LEFT JOIN plans p ON p.id = tp.plan_id
              WHERE o.profile_id = :p AND o.tenant_id <> 0'
        );
        $stmt->execute([':p' => $profileId, ':invoice_paid' => InvoiceRepository::STATUS_PAID]);

        $defaultPlan = trim((string) ($this->settings->getGlobal()[SettingsRegistry::BILLING_DEFAULT_PLAN] ?? ''));
        $now = time();
        $counted = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!self::isPaid($row, $defaultPlan, $now)) {
                $counted++;
            }
        }

        return $counted;
    }

    /** @param array<string, mixed> $row */
    private static function isPaid(array $row, string $defaultPlan, int $now): bool
    {
        $status = (string) ($row['status'] ?? '');
        if ($status === '' || (string) $row['lifecycle'] !== WorkspaceLifecycle::ACTIVE) {
            return false;
        }
        if (!SubscriptionService::isCurrentAt($status, $row, $now)) {
            return false;
        }
        if ($status === SubscriptionService::STATUS_TRIALING && !DbBool::of($row['invoice_paid'])) {
            return false;
        }

        return !self::isFreePlan($row, $defaultPlan);
    }

    /**
     * A plan is free when nothing it sells costs money and it is either priced
     * at 0 or the plan every new workspace gets. Any other plan without a price
     * is one agreed by contract; so is an active state with no plan named.
     *
     * @param array<string, mixed> $row
     */
    private static function isFreePlan(array $row, string $defaultPlan): bool
    {
        if (DbBool::of($row['sells_for_money'])) {
            return false;
        }

        return DbBool::of($row['sells_for_nothing'])
            || ($defaultPlan !== '' && (string) ($row['plan_key'] ?? '') === $defaultPlan);
    }
}
