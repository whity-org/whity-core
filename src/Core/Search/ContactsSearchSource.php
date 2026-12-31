<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\RBAC\CorePermissions;

/**
 * Customers, suppliers and the people at them (WHIT-2300): the name, who to
 * ask for, the email and the phone numbers. Archived ones are left out, as in
 * the list.
 */
final class ContactsSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'contact';
    }

    public function label(): array
    {
        return ['en' => 'Contacts', 'ar' => 'جهات الاتصال'];
    }

    public function permission(): string
    {
        return CorePermissions::CONTACTS_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        return new SearchableRecords(
            'contact',
            'contacts c',
            'c.id',
            [
                'name'           => ['c.name', SearchableRecords::TITLE],
                'contact_person' => ['c.contact_person', SearchableRecords::SUBTITLE],
                'email'          => ['c.email', SearchableRecords::DETAIL],
                'phone'          => ['c.phone', SearchableRecords::DETAIL],
                'mobile'         => ['c.mobile', SearchableRecords::DETAIL],
            ],
            'c.tenant_id = :tenant_id AND c.archived_at IS NULL',
            [':tenant_id' => $context->tenantId],
            static function (array $row): SearchHit {
                $under = array_filter([(string) $row['contact_person'], (string) ($row['mobile'] ?: $row['phone'] ?: $row['email'])]);

                return new SearchHit('contact', (string) $row['id'], (string) $row['name'], $under === [] ? null : implode(' · ', $under), '/contacts/' . $row['id']);
            },
            at: 'c.updated_at',
            states: ['supplier' => 'c.is_supplier = TRUE'],
            table: ['contacts', 'c'],
        );
    }
}
