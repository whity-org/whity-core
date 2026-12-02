<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Contacts`: customers, suppliers and companies (WHIT-1469, design section
 * 43 §4.2). The only dataset with a customer's email and phone, and only with
 * `contacts:read`, the contacts screen's own permission (§5.5). The person who
 * looks after a contact appears by name.
 */
final class ContactsDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Contacts';
    }

    public function entityType(): string
    {
        return 'Contact';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::CONTACTS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Contacts', 'ar' => 'جهات الاتصال'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Contact', 'جهة الاتصال', 'c.id'),
            FeedColumn::string('name', 'Name', 'الاسم'),
            FeedColumn::string('kind', 'Kind (person or company)', 'النوع (شخص أو شركة)', 'c.kind', true),
            FeedColumn::boolean('is_customer', 'Customer', 'عميل', 'c.is_customer', true),
            FeedColumn::boolean('is_supplier', 'Supplier', 'مورد', 'c.is_supplier', true),
            FeedColumn::int('company_id', 'Company', 'الشركة', 'c.company_id', true),
            FeedColumn::string('company_name', 'Company name', 'اسم الشركة'),
            FeedColumn::string('job_title', 'Job title', 'المسمى الوظيفي'),
            FeedColumn::string('email', 'Email', 'البريد الإلكتروني'),
            FeedColumn::string('mobile', 'Mobile', 'الجوال'),
            FeedColumn::string('phone', 'Phone', 'الهاتف'),
            FeedColumn::string('tax_number', 'Tax number', 'الرقم الضريبي'),
            FeedColumn::string('website', 'Website', 'الموقع الإلكتروني'),
            FeedColumn::string('owner_name', 'Looked after by', 'المسؤول عنه'),
            FeedColumn::boolean('archived', 'Archived', 'مؤرشف'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء', 'c.created_at', true),
            FeedColumn::changed('c.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT c.id AS __key, c.updated_at AS __changed, c.id, c.name, c.kind, c.is_customer, c.is_supplier,
                       c.company_id, co.name AS company_name, c.job_title, c.email, c.mobile, c.phone, c.tax_number,
                       c.website, op.display_name AS owner_name, c.archived_at, c.created_at
                  FROM contacts c
                  LEFT JOIN contacts co ON co.id = c.company_id AND co.tenant_id = c.tenant_id
                  LEFT JOIN profiles op ON op.id = c.owner_profile_id
                 WHERE c.tenant_id = :tenant_id';
    }

    protected function present(array $row): array
    {
        $owner = self::text($row['owner_name']);

        return [
            'id' => (int) $row['id'],
            'name' => self::text($row['name']),
            'kind' => self::text($row['kind']),
            'is_customer' => self::bool($row['is_customer']),
            'is_supplier' => self::bool($row['is_supplier']),
            'company_id' => self::int($row['company_id']),
            'company_name' => self::text($row['company_name']),
            'job_title' => self::text($row['job_title']),
            'email' => self::text($row['email']),
            'mobile' => self::text($row['mobile']),
            'phone' => self::text($row['phone']),
            'tax_number' => self::text($row['tax_number']),
            'website' => self::text($row['website']),
            'owner_name' => $owner === '' ? null : $owner,
            'archived' => $row['archived_at'] !== null,
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
