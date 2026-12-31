<?php

declare(strict_types=1);

namespace Whity\Core\Contacts;

use PDO;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\RBAC\CorePermissionDescriptions;
use Whity\Core\RBAC\CorePermissions;

/**
 * Who may be made the person behind a contact. The link opens that customer's
 * quotes, orders, proposals, bills and receipts in the customer area, so the
 * rule is one for every way to it (the contact page, an AI app, a plugin, a
 * matching address, an invitation):
 *
 * - somebody on the staff is linked only on purpose, never by an address or an
 *   invitation, because staff write those;
 * - they link themselves only when they may read all of it anyway; for
 *   everybody else a colleague does it;
 * - once a contact has papers, only somebody who may read them all says who the
 *   person is. A new address typed by anybody else waits until such a colleague
 *   confirms it ({@see ContactRepository::update()}), and never the person whose
 *   address it is.
 *
 * A loyalty card with points on it counts as a paper: points are worth money.
 * Bookings are not among the papers: the customer area shows a person only those
 * made with their own address. Nor can a paper move to another contact: only a
 * draft or an unstarted order changes customer, by somebody it is shown to.
 */
final class ContactLinks
{
    /** What the link opens, asked for as staff. */
    public const OPENS = [
        CorePermissions::QUOTES_READ,
        CorePermissions::SALES_ORDERS_READ,
        CorePermissions::PROPOSALS_READ,
        CorePermissions::INVOICES_READ,
        CorePermissions::PAYMENTS_READ,
        // Under "own deals only", the papers of colleagues' deals.
        CorePermissions::DEALS_MANAGE,
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The person's permissions, where reading invoices or payments for some
     * branches is not reading them all.
     *
     * @param callable(string): bool $hasPermission
     * @return \Closure(string): bool
     */
    public static function everyBranch(callable $hasPermission, BranchAccess $branches, int $tenantId, int $profileId): \Closure
    {
        return static fn (string $permission): bool => $hasPermission($permission)
            && (!in_array($permission, [CorePermissions::INVOICES_READ, CorePermissions::PAYMENTS_READ, CorePermissions::SALES_ORDERS_READ], true)
                || $branches->seesAll($tenantId, $profileId, $permission));
    }

    /** @param (callable(string): bool)|null $hasPermission the caller's permissions; none known is none */
    public static function mayReadAll(?callable $hasPermission): bool
    {
        return self::missing($hasPermission) === [];
    }

    /**
     * The rights whoever asks lacks to read it all.
     *
     * @param (callable(string): bool)|null $hasPermission
     * @return list<string>
     */
    public static function missing(?callable $hasPermission): array
    {
        return array_values(array_filter(self::OPENS, static fn (string $p): bool => $hasPermission === null || !$hasPermission($p)));
    }

    /**
     * Says no: why, which rights are missing, and who can do it instead.
     *
     * @param (callable(string): bool)|null $hasPermission
     */
    public static function refusal(string $why, ?callable $hasPermission, string $field): ContactRejectedException
    {
        $missing = self::missing($hasPermission);
        $names = implode('”, “', array_map(static fn (string $p): string => CorePermissionDescriptions::for($p) ?? $p, $missing));

        return new ContactRejectedException(
            "{$why} You don’t have: “{$names}”. Ask a colleague who has all of these, such as an administrator.",
            422,
            ['field' => $field, 'missing' => $missing],
        );
    }

    /** Whether the contact has anything the link would open. */
    public function hasPapers(int $tenantId, int $contactId): bool
    {
        foreach (['sales_quotes', 'sales_orders', 'prop_proposals', 'acc_invoices', 'acc_payments'] as $table) {
            $stmt = $this->db->prepare("SELECT 1 FROM {$table} WHERE tenant_id = :tenant_id AND contact_id = :contact_id LIMIT 1");
            $stmt->execute([':tenant_id' => $tenantId, ':contact_id' => $contactId]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }
        $points = $this->db->prepare('SELECT 1 FROM loy_accounts WHERE tenant_id = :tenant_id AND contact_id = :contact_id AND balance > 0 LIMIT 1');
        $points->execute([':tenant_id' => $tenantId, ':contact_id' => $contactId]);

        return $points->fetchColumn() !== false;
    }

    /** Whether an address or an invitation may link this person: not somebody on the staff. */
    public function mayLinkByAddress(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND kind = 'member' AND status <> 'invited'"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->fetchColumn() === false;
    }
}
