<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources\Writers;

use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Db\DbBool;
use Whity\Core\Import\ImportUndo;
use Whity\Core\Import\Sources\SourceFile;
use Whity\Core\Import\Sources\SourceImportRejectedException;
use Whity\Core\Import\Sources\SourceValues;
use Whity\Core\Import\Sources\SourceWriter;
use Whity\Core\Money\Currency;

/**
 * Open invoices from Odoo and QuickBooks (WHIT-1585): what customers (and,
 * from Odoo, suppliers) still owe, as draft invoices with one line for that
 * amount, so someone looks at them before they are issued and go into the
 * books. Paid, cancelled and draft invoices and credit notes stay out.
 *
 * The customer must be in Whity already, by name: bring the contacts in
 * first. Each invoice carries `{source}:{file}:{id}` as its external
 * reference, the books' own guard against making it twice. Undo removes the
 * drafts it made while they are still drafts; one somebody worked on stays.
 */
final class InvoiceWriter implements SourceWriter
{
    private const TOOLS = ['hubspot' => 'HubSpot', 'odoo' => 'Odoo', 'quickbooks' => 'QuickBooks'];

    public function __construct(
        private readonly AccountingDb $db,
        private readonly Invoices $invoices,
    ) {
    }

    public function entityType(): string
    {
        return 'accounting.invoice';
    }

    public function plan(int $tenantId, SourceFile $file, array $cells, array $options, array &$memory): array
    {
        $number = mb_substr($cells['number'] ?? '', 0, 60);
        $who = $cells['contact'] ?? '';
        $name = trim($number . ' ' . $who);
        if ($number === '') {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'No invoice number'];
        }
        $type = mb_strtolower($cells['move_type'] ?? '');
        if ($type !== '' && (str_contains($type, 'credit') || str_contains($type, 'refund') || str_contains($type, 'payment') || str_contains($type, 'journal'))) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'Not an invoice (' . $cells['move_type'] . ')'];
        }
        $kind = $type !== '' && (str_contains($type, 'bill') || str_contains($type, 'vendor') || str_contains($type, 'purchase')) ? 'purchase' : 'sale';
        // A bill needs what entering one by hand needs (`bills:write`).
        if ($kind === 'purchase' && ($options['bills'] ?? false) !== true) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'You can’t enter supplier bills'];
        }
        $status = mb_strtolower($cells['status'] ?? '');
        if ($status !== '' && (str_contains($status, 'cancel') || str_contains($status, 'draft') || $status === 'paid' || str_contains($status, 'reversed'))) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'It is ' . $status . ' there; only open invoices come in'];
        }
        if ($who === '') {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'No customer or supplier'];
        }

        $memory['currency'] ??= $this->invoices->baseCurrency($tenantId);
        $currency = (string) $memory['currency'];
        try {
            $total = SourceValues::amount($cells['total'] ?? '', $currency);
            $owed = SourceValues::amount($cells['amount_due'] ?? '', $currency) ?? $total;
            $dates = (string) ($options['dates'] ?? 'mdy');
            $issue = SourceValues::date($cells['issue_date'] ?? '', $dates);
            $due = SourceValues::date($cells['due_date'] ?? '', $dates);
        } catch (\InvalidArgumentException $e) {
            return ['action' => 'skip', 'name' => $name, 'reason' => $e->getMessage()];
        }
        if ($owed === null) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'No amount'];
        }
        if ($owed <= 0) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'Nothing is owed on it'];
        }
        if ($issue !== null && $due !== null && $due < $issue) {
            $due = $issue;
        }

        $flag = $kind === 'sale' ? 'is_customer' : 'is_supplier';
        $contact = $this->db->one(
            'SELECT id, name, is_customer, is_supplier FROM contacts WHERE tenant_id = :tenant_id AND archived_at IS NULL AND LOWER(name) = LOWER(:name)
              ORDER BY CASE WHEN ' . $flag . ' = :yes THEN 0 ELSE 1 END, id LIMIT 1',
            [':tenant_id' => $tenantId, ':name' => $who, ':yes' => true]
        );
        if ($contact === null) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'No contact named ' . $who . ' in Whity; bring in your ' . ($kind === 'sale' ? 'customers' : 'suppliers') . ' first'];
        }
        if (!DbBool::of($contact[$flag])) {
            return ['action' => 'skip', 'name' => $name, 'reason' => $contact['name'] . ' isn’t marked as a ' . ($kind === 'sale' ? 'customer' : 'supplier')];
        }

        $category = ($options['tax'] ?? 'standard') === 'zero' ? 'zero' : 'standard';
        $direction = $kind === 'sale' ? 'output' : 'input';
        if (!isset($memory['tax:' . $direction])) {
            $memory['tax:' . $direction] = $this->db->one(
                'SELECT 1 AS hit FROM acc_tax_codes WHERE tenant_id = :tenant_id AND direction = :direction AND category = :category AND archived_at IS NULL',
                [':tenant_id' => $tenantId, ':direction' => $direction, ':category' => $category]
            ) !== null;
        }
        if ($memory['tax:' . $direction] !== true) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'The books have no ' . $category . ' tax code for ' . ($kind === 'sale' ? 'sales' : 'purchases') . '; add one, or choose the other way the amounts are written'];
        }

        $tool = self::TOOLS[$file->source];
        $description = $tool . ' ' . ($kind === 'sale' ? 'invoice ' : 'bill ') . $number;
        if ($total !== null && $total !== $owed) {
            $description .= ', still owed of ' . Currency::format($total, $currency);
        }
        $data = [
            'kind' => $kind,
            'contact_id' => (int) $contact['id'],
            'prices_include_tax' => true,
            'notes' => 'Brought in from ' . $tool . ' (' . $number . ').',
            'lines' => [['description' => $description, 'quantity' => '1', 'unit_price_minor' => $owed, 'tax_category' => $category]],
        ];
        if ($issue !== null) {
            $data['issue_date'] = $issue;
        }
        if ($due !== null) {
            $data['due_date'] = $due;
        }
        if ($kind === 'purchase') {
            $data['supplier_number'] = $number;
        }
        $ref = self::ref($file, $cells, $number);
        $existing = $this->db->one('SELECT id FROM acc_invoices WHERE tenant_id = :tenant_id AND external_ref = :ref', [':tenant_id' => $tenantId, ':ref' => $ref]);
        $row = ['name' => $name, 'data' => $data + ['external_ref' => $ref], 'key' => $kind . ':' . mb_strtolower($number)];
        if ($existing !== null) {
            return ['action' => 'update', 'entity_id' => (int) $existing['id'], 'changes' => []] + $row;
        }

        return ['action' => 'create'] + $row;
    }

    public function exists(int $tenantId, int $id): bool
    {
        return $this->invoices->row($tenantId, $id) !== null;
    }

    public function apply(int $tenantId, ?int $actor, SourceFile $file, array $row): array
    {
        if ($row['action'] !== 'create') {
            return ['entity_id' => (int) $row['entity_id'], 'before' => []];
        }
        $data = $row['data'];
        $ref = (string) $data['external_ref'];
        unset($data['external_ref']);
        $made = $this->invoices->create($tenantId, $actor, $data, ['external_ref' => $ref]);

        return ['entity_id' => (int) $made['invoice']['id'], 'before' => null];
    }

    public function undo(int $tenantId, string $action, int $entityId, ?array $before, ?array $written, ImportUndo $undo): void
    {
        if ($action !== 'created') {
            return;
        }
        $invoice = $this->invoices->row($tenantId, $entityId);
        if ($invoice === null || $invoice['status'] === 'cancelled') {
            return;
        }
        // Taking a bill back needs what bringing it in needed (`bills:write`).
        if ($invoice['kind'] === 'purchase' && !$undo->bills) {
            throw new SourceImportRejectedException('This import made supplier bills, and you can’t change those. Ask somebody who enters bills to undo it.', 403, ['code' => 'bills']);
        }
        if ($invoice['status'] !== 'draft') {
            throw new SourceImportRejectedException(
                'An invoice this import made has been issued since, so the import can no longer be undone. Credit the invoices you don’t need instead.',
                409,
                ['code' => 'invoice_issued', 'invoice_id' => $entityId],
            );
        }
        if ($undo->since((string) $invoice['updated_at'])) {
            $contact = $this->db->one('SELECT name FROM contacts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => (int) $invoice['contact_id']]);
            $undo->staysChanged(($invoice['kind'] === 'purchase' ? 'Draft bill, ' : 'Draft invoice, ') . (string) ($contact['name'] ?? ''), 'Changed after the import, so the draft stays');

            return;
        }
        $this->db->run("DELETE FROM acc_invoices WHERE tenant_id = :tenant_id AND id = :id AND status = 'draft'", [':tenant_id' => $tenantId, ':id' => $entityId]);
    }

    /** @param array<string, string> $cells */
    private static function ref(SourceFile $file, array $cells, string $number): string
    {
        $id = ($cells[$file->idTarget] ?? '') !== '' ? $cells[$file->idTarget] : $number;

        return mb_substr($file->source . ':' . $file->file . ':' . $id, 0, 160);
    }
}
