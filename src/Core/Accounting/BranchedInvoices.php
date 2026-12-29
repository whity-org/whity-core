<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

use PDO;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Branch\BranchScope;
use Whity\Core\RBAC\CorePermissions;

/**
 * Whose an invoice or a bill is, for the places outside Money that show one
 * (WHIT-2184): a deal, a contact's timeline, a chat card, an approval. Its
 * lines say the branch, as {@see BranchScope::recordSql()} reads them; a
 * payment goes with what it settles ({@see BranchedPayments}).
 */
final class BranchedInvoices
{
    public function __construct(private readonly PDO $pdo, private readonly BranchAccess $branches)
    {
    }

    /** ` AND …` for an invoice under `$invoice`, or nothing for the whole company. */
    public static function sql(BranchScope $branches, string $invoice): string
    {
        return $branches->recordSql('acc_invoice_lines', 'invoice_id', $invoice);
    }

    /** ` AND …` for the invoices (or bills) this person reads. */
    public function readable(int $tenantId, ?int $profileId, string $invoice, bool $bills = false): string
    {
        return self::sql($this->branches->scope($tenantId, $profileId, $bills ? CorePermissions::BILLS_READ : CorePermissions::INVOICES_READ), $invoice);
    }

    /**
     * Whether a record belongs to a branch other than this person's, so its
     * number, customer and total are not named to them. False for somebody
     * who reads the whole company, and for somebody who reads no invoices at
     * all: what they are shown is for the caller to say.
     *
     * @param string $record `invoice` (a bill too) or `payment`
     */
    public function hidden(int $tenantId, int $profileId, string $record, int $id): bool
    {
        $theirs = $this->filter($tenantId, $profileId, $record, $id, 'r');

        return $theirs !== '' && !$this->exists($record === 'payment' ? 'acc_payments' : 'acc_invoices', $tenantId, $id, $theirs);
    }

    /**
     * ` AND …` for records like this one that are this person's, with the
     * meaning of nothing as in {@see hidden()}.
     */
    public function filter(int $tenantId, int $profileId, string $record, int $id, string $alias): string
    {
        if ($record === 'payment') {
            $scope = $this->held($tenantId, $profileId, CorePermissions::PAYMENTS_READ, CorePermissions::PAYMENTS_WRITE);

            return $scope === null ? '' : BranchedPayments::sql($scope, $alias);
        }
        $stmt = $this->pdo->prepare('SELECT kind FROM acc_invoices WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);
        $scope = Invoices::sideOf((string) $stmt->fetchColumn()) === 'purchase'
            ? $this->held($tenantId, $profileId, CorePermissions::BILLS_READ, CorePermissions::BILLS_WRITE)
            : $this->held($tenantId, $profileId, CorePermissions::INVOICES_READ, CorePermissions::INVOICES_WRITE);

        return $scope === null ? '' : self::sql($scope, $alias);
    }

    /** The branches of somebody who works with some; null when nothing is left out, or nothing is held. */
    private function held(int $tenantId, int $profileId, string ...$permissions): ?BranchScope
    {
        foreach ($permissions as $permission) {
            $scope = $this->branches->scope($tenantId, $profileId, $permission);
            if ($scope->covers() !== []) {
                return $scope->isLimited() ? $scope : null;
            }
        }

        return null;
    }

    private function exists(string $table, int $tenantId, int $id, string $theirs): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM {$table} r WHERE r.tenant_id = :tenant_id AND r.id = :id{$theirs}");
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);

        return $stmt->fetchColumn() !== false;
    }
}
