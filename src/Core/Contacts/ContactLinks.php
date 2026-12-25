<?php

declare(strict_types=1);

namespace Whity\Core\Contacts;

use PDO;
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
 *   confirms it ({@see ContactRepository::update()}).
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

    /** @param (callable(string): bool)|null $hasPermission the caller's permissions; none known is none */
    public static function mayReadAll(?callable $hasPermission): bool
    {
        if ($hasPermission === null) {
            return false;
        }
        foreach (self::OPENS as $permission) {
            if (!$hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /** Whether the contact has anything the link would open. */
    public function hasPapers(int $tenantId, int $contactId): bool
    {
        foreach (['sales_quotes', 'sales_orders', 'acc_invoices', 'acc_payments'] as $table) {
            $stmt = $this->db->prepare("SELECT 1 FROM {$table} WHERE tenant_id = :tenant_id AND contact_id = :contact_id LIMIT 1");
            $stmt->execute([':tenant_id' => $tenantId, ':contact_id' => $contactId]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }

        return false;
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
