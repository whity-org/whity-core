<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Accounts`: the chart of accounts (WHIT-1469, design section 43 §4.2),
 * gated on `accounting:read`. `name` is the account's own name and `name_ar`
 * its Arabic name where it has one.
 */
final class AccountsDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Accounts';
    }

    public function entityType(): string
    {
        return 'Account';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::ACCOUNTING_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Chart of accounts', 'ar' => 'دليل الحسابات'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Account', 'الحساب', 'a.id'),
            FeedColumn::string('code', 'Code', 'الرمز', 'a.code', true),
            FeedColumn::string('name', 'Name', 'الاسم'),
            FeedColumn::string('name_ar', 'Arabic name', 'الاسم بالعربية'),
            FeedColumn::string('type', 'Type', 'النوع', 'a.type', true),
            FeedColumn::string('subtype', 'Subtype', 'النوع الفرعي', 'a.subtype', true),
            FeedColumn::boolean('is_group', 'Group of accounts', 'مجموعة حسابات', 'a.is_group', true),
            FeedColumn::int('parent_id', 'Parent account', 'الحساب الأب', 'a.parent_id', true),
            FeedColumn::string('parent_code', 'Parent code', 'رمز الحساب الأب'),
            FeedColumn::branch('branch_id', 'Branch', 'الفرع', 'a.ou_id'),
            FeedColumn::string('currency', 'Currency', 'العملة', 'a.currency', true),
            FeedColumn::boolean('archived', 'Archived', 'مؤرشف'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء'),
            FeedColumn::changed('a.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT a.id AS __key, a.updated_at AS __changed, a.id, a.code, a.name, a.names, a.type, a.subtype, a.is_group,
                       a.parent_id, pa.code AS parent_code, a.ou_id, a.currency, a.archived_at, a.created_at
                  FROM acc_accounts a
                  LEFT JOIN acc_accounts pa ON pa.id = a.parent_id AND pa.tenant_id = a.tenant_id
                 WHERE a.tenant_id = :tenant_id';
    }

    protected function present(array $row): array
    {
        $names = is_string($row['names']) ? json_decode($row['names'], true) : null;
        $arabic = is_array($names) && is_string($names['ar'] ?? null) && $names['ar'] !== '' ? $names['ar'] : null;

        return [
            'id' => (int) $row['id'],
            'code' => self::text($row['code']),
            'name' => self::text($row['name']),
            'name_ar' => $arabic,
            'type' => self::text($row['type']),
            'subtype' => self::text($row['subtype']),
            'is_group' => self::bool($row['is_group']),
            'parent_id' => self::int($row['parent_id']),
            'parent_code' => self::text($row['parent_code']),
            'branch_id' => self::int($row['ou_id']),
            'currency' => self::text($row['currency']),
            'archived' => $row['archived_at'] !== null,
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
