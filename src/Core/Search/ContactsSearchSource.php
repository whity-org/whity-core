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
        $fields = [];
        $notes = [];
        if ($context->can(CorePermissions::DEALS_READ)) {
            // As on the contact's own page. What was written on a deal or a lead is found there, by who may open it.
            $notes['written'] = new SearchNotes('crm_activities', 'contact_id', 'n.deleted_at IS NULL AND n.deal_id IS NULL AND n.lead_id IS NULL');
            $fields['written'] = [$notes['written']->all('c.id', 'c.tenant_id', $this->isPostgres()), SearchableRecords::INSIDE];
        }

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
                'notes'          => ['c.notes', SearchableRecords::INSIDE],
            ] + $fields,
            'c.tenant_id = :tenant_id AND c.archived_at IS NULL',
            [':tenant_id' => $context->tenantId],
            static function (array $row): SearchHit {
                $under = array_filter([(string) $row['contact_person'], (string) ($row['mobile'] ?: $row['phone'] ?: $row['email'])]);

                return new SearchHit('contact', (string) $row['id'], (string) $row['name'], $under === [] ? null : implode(' · ', $under), '/contacts/' . $row['id']);
            },
            at: 'c.updated_at',
            states: ['supplier' => 'c.is_supplier = TRUE'],
            table: ['contacts', 'c'],
            notes: $notes,
        );
    }
}
