<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

use Whity\Core\Branch\BranchScope;

/**
 * Whose a payment is (WHIT-2181). A payment has no branch of its own: it
 * belongs with the invoices or bills it settles. A reader of some branches
 * sees it when it settles at least one they may see and none they may not;
 * money that settles nothing yet has no branch and is left out.
 */
final class BranchedPayments
{
    /** ` AND …` for a payment under `$payment`, or nothing for the whole company. */
    public static function sql(BranchScope $branches, string $payment): string
    {
        if ($branches->isWhole()) {
            return '';
        }
        $settles = "SELECT 1 FROM acc_allocations pa JOIN acc_invoices pi ON pi.id = pa.invoice_id AND pi.tenant_id = pa.tenant_id
                     WHERE pa.tenant_id = {$payment}.tenant_id AND pa.payment_id = {$payment}.id AND pa.reversed_at IS NULL";
        $theirs = $branches->recordSql('acc_invoice_lines', 'invoice_id', 'pi');

        return " AND EXISTS ({$settles}{$theirs}) AND NOT EXISTS ({$settles} AND NOT (1 = 1{$theirs}))";
    }
}
