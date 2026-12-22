<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use PDO;
use Whity\Core\Payments\CashGateway;

/**
 * What has to end before a workspace can be deleted (WHIT-1368, design section
 * 36, MW.6): asked when an owner wants to start, and again when the 14 days are
 * over. Each has a code for the page and a sentence for the operator.
 */
final class DeletionBlocks
{
    public const PLATFORM = 'platform';
    public const PAYMENT = 'payment';
    public const REFUND = 'refund';
    public const TAX_INVOICE = 'tax_invoice';
    /** It renews and Whity can't stop that: the owner cancels it first. */
    public const RENEWAL = 'renewal';

    public const ALL = [self::PLATFORM, self::PAYMENT, self::REFUND, self::TAX_INVOICE, self::RENEWAL];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array<string, string> code => the sentence for the operator */
    public function of(int $tenantId): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $asks = [
            // @tenant-guard-ignore: the vendors of the platforms this one workspace owns, bound as its owner.
            self::PLATFORM => ['It runs a platform that other workspaces sell on.', "SELECT COUNT(*) FROM platform_vendors v JOIN platforms p ON p.id = v.platform_id
                WHERE p.owner_tenant_id = :t AND v.tenant_id <> p.owner_tenant_id AND v.status IN ('applied', 'approved', 'suspended')"],
            self::PAYMENT => ["A customer's payment is still in progress.", "SELECT COUNT(*) FROM pay_intents WHERE tenant_id = :t AND gateway <> '" . CashGateway::KEY . "'
                AND (state IN ('requires_action', 'authorised') OR (state = 'created' AND expires_at > '{$now}'))"],
            self::REFUND => ['A refund is still in progress.', "SELECT COUNT(*) FROM pay_refunds WHERE tenant_id = :t AND state = 'pending'"],
            self::TAX_INVOICE => ['An invoice is on its way to the tax authority.', "SELECT COUNT(*) FROM acc_invoices WHERE tenant_id = :t AND einvoice_status = 'pending'"],
        ];
        $blocks = [];
        foreach ($asks as $code => [$says, $sql]) {
            $stmt = $this->db->prepare($sql);
            $stmt->execute([':t' => $tenantId]);
            if ((int) $stmt->fetchColumn() > 0) {
                $blocks[$code] = $says;
            }
        }

        return $blocks;
    }
}
