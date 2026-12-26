<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources\Writers;

use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\ChartOfAccounts;
use Whity\Core\Import\ImportUndo;
use Whity\Core\Import\Sources\SourceFile;
use Whity\Core\Import\Sources\SourceImportRejectedException;
use Whity\Core\Import\Sources\SourceWriter;

/**
 * A QuickBooks chart of accounts (WHIT-1585). Each row's QuickBooks type
 * (Bank, Accounts receivable (A/R), Cost of Goods Sold, …) says its type and
 * kind in Whity. An account already in Whity, found by number and then by
 * name, is linked and stays as it is: the books' own accounts are never
 * changed by an import.
 *
 * QuickBooks writes a sub-account as `Parent:Child`. It goes under a heading
 * of the parent's name when Whity has one of the same type, else at the top.
 * An account without a number gets the next free `QB-0001`.
 *
 * Undo removes the accounts it made while nothing is posted to them; one
 * somebody changed or chose somewhere since stays.
 */
final class AccountWriter implements SourceWriter
{
    /** QuickBooks' types (Online and Desktop), lower case => [type, subtype]. */
    private const TYPES = [
        'bank' => ['asset', 'bank'],
        'accounts receivable (a/r)' => ['asset', 'receivable'],
        'accounts receivable' => ['asset', 'receivable'],
        'other current assets' => ['asset', 'current_asset'],
        'other current asset' => ['asset', 'current_asset'],
        'fixed assets' => ['asset', 'fixed_asset'],
        'fixed asset' => ['asset', 'fixed_asset'],
        'other assets' => ['asset', 'other'],
        'other asset' => ['asset', 'other'],
        'accounts payable (a/p)' => ['liability', 'payable'],
        'accounts payable' => ['liability', 'payable'],
        'credit card' => ['liability', 'current_liability'],
        'other current liabilities' => ['liability', 'current_liability'],
        'other current liability' => ['liability', 'current_liability'],
        'long term liabilities' => ['liability', 'long_term_liability'],
        'long term liability' => ['liability', 'long_term_liability'],
        'equity' => ['equity', 'other'],
        'income' => ['income', 'other'],
        'other income' => ['income', 'other'],
        'cost of goods sold' => ['expense', 'cost_of_sales'],
        'expenses' => ['expense', 'other'],
        'expense' => ['expense', 'other'],
        'other expense' => ['expense', 'other'],
    ];

    public function __construct(
        private readonly AccountingDb $db,
        private readonly ChartOfAccounts $chart,
    ) {
    }

    public function entityType(): string
    {
        return 'accounting.account';
    }

    public function plan(int $tenantId, SourceFile $file, array $cells, array $options, array &$memory): array
    {
        $full = $cells['name'] ?? '';
        $parts = array_values(array_filter(array_map('trim', explode(':', $full)), static fn (string $p): bool => $p !== ''));
        $name = mb_substr($parts === [] ? '' : $parts[count($parts) - 1], 0, 200);
        if ($name === '') {
            return ['action' => 'skip', 'name' => '', 'reason' => 'No account name'];
        }
        $typeWord = mb_strtolower(trim($cells['type'] ?? ''));
        $type = self::TYPES[$typeWord] ?? null;
        if ($type === null) {
            return ['action' => 'skip', 'name' => $name, 'reason' => $typeWord === '' ? 'No account type' : 'The type ' . $cells['type'] . ' isn’t one Whity knows'];
        }
        $detail = mb_strtolower($cells['detail_type'] ?? '');
        if ($type[0] === 'asset' && str_contains($detail, 'cash on hand')) {
            $type[1] = 'cash';
        } elseif ($type[0] === 'asset' && str_contains($detail, 'inventory')) {
            $type[1] = 'inventory';
        } elseif ($type[0] === 'liability' && str_contains($detail, 'tax')) {
            $type[1] = 'tax';
        }
        $number = $cells['number'] ?? '';
        if ($number !== '' && preg_match('/^[0-9A-Za-z][0-9A-Za-z.\-]{0,19}$/', $number) !== 1) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'The account number ' . $number . ' is more than 20 letters, digits, dots or dashes'];
        }
        if (!isset($memory['books'])) {
            $this->chart->list($tenantId); // makes the workspace's books when it has none yet
            $memory['books'] = true;
        }
        $existing = $number !== '' ? $this->chart->byCode($tenantId, $number) : null;
        $existing ??= $this->named($tenantId, $name, $type[0]);
        $key = $number !== '' ? 'code:' . mb_strtolower($number) : 'name:' . mb_strtolower($name);
        $data = [
            'code' => $number !== '' ? $number : null,
            'name' => $name,
            'type' => $type[0],
            'subtype' => $type[1],
            'parent' => count($parts) > 1 ? $parts[count($parts) - 2] : null,
        ];
        if ($existing !== null) {
            return ['action' => 'update', 'name' => $name, 'entity_id' => (int) $existing['id'], 'data' => $data, 'changes' => [], 'key' => $key];
        }

        return ['action' => 'create', 'name' => $name, 'data' => $data, 'key' => $key];
    }

    public function exists(int $tenantId, int $id): bool
    {
        return $this->db->one('SELECT 1 AS hit FROM acc_accounts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) !== null;
    }

    public function apply(int $tenantId, ?int $actor, SourceFile $file, array $row): array
    {
        if ($row['action'] !== 'create') {
            return ['entity_id' => (int) $row['entity_id'], 'before' => []];
        }
        /** @var array{code: ?string, name: string, type: string, subtype: string, parent: ?string} $data */
        $data = $row['data'];
        $body = [
            'code' => $data['code'] ?? $this->nextCode($tenantId),
            'name' => $data['name'],
            'type' => $data['type'],
            'subtype' => $data['subtype'],
        ];
        if ($data['parent'] !== null) {
            $heading = $this->db->one(
                'SELECT id FROM acc_accounts WHERE tenant_id = :tenant_id AND is_group = :yes AND archived_at IS NULL AND type = :type AND LOWER(name) = LOWER(:name) ORDER BY id LIMIT 1',
                [':tenant_id' => $tenantId, ':yes' => true, ':type' => $data['type'], ':name' => $data['parent']]
            );
            if ($heading !== null) {
                $body['parent_id'] = (int) $heading['id'];
            }
        }
        $account = $this->chart->create($tenantId, $body);

        return ['entity_id' => (int) $account['id'], 'before' => null];
    }

    public function undo(int $tenantId, string $action, int $entityId, ?array $before, ?array $written, ImportUndo $undo): void
    {
        if ($action !== 'created' || !$this->exists($tenantId, $entityId)) {
            return;
        }
        $used = $this->db->one(
            'SELECT 1 AS hit FROM acc_lines WHERE tenant_id = :tenant_id AND account_id = :id
             UNION ALL SELECT 1 AS hit FROM acc_accounts WHERE tenant_id = :tenant_id2 AND parent_id = :id2
             UNION ALL SELECT 1 AS hit FROM acc_invoice_lines WHERE tenant_id = :tenant_id3 AND account_id = :id3',
            [':tenant_id' => $tenantId, ':id' => $entityId, ':tenant_id2' => $tenantId, ':id2' => $entityId, ':tenant_id3' => $tenantId, ':id3' => $entityId]
        );
        if ($used !== null) {
            throw new SourceImportRejectedException(
                'An account this import made is used in the books now, so the import can no longer be undone. Archive the accounts you don’t need instead.',
                409,
                ['code' => 'account_in_use', 'account_id' => $entityId],
            );
        }
        $account = $this->db->one('SELECT code, name, updated_at FROM acc_accounts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $entityId]);
        if ($account !== null && ($undo->since((string) $account['updated_at']) || $undo->isUsed('acc_accounts', $entityId))) {
            $undo->staysChanged($account['code'] . ' ' . $account['name'], 'Changed or used after the import, so the account stays');

            return;
        }
        $this->db->run('DELETE FROM acc_accounts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $entityId]);
    }

    /** @return array<string, mixed>|null */
    private function named(int $tenantId, string $name, string $type): ?array
    {
        return $this->db->one(
            'SELECT id FROM acc_accounts WHERE tenant_id = :tenant_id AND type = :type AND LOWER(name) = LOWER(:name) ORDER BY id LIMIT 1',
            [':tenant_id' => $tenantId, ':type' => $type, ':name' => $name]
        );
    }

    private function nextCode(int $tenantId): string
    {
        $codes = $this->db->all("SELECT code FROM acc_accounts WHERE tenant_id = :tenant_id AND code LIKE 'QB-%'", [':tenant_id' => $tenantId]);
        $max = 0;
        foreach ($codes as $row) {
            if (preg_match('/^QB-(\d+)$/', (string) $row['code'], $m) === 1) {
                $max = max($max, (int) $m[1]);
            }
        }

        return sprintf('QB-%04d', $max + 1);
    }
}
