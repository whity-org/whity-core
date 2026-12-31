<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\RBAC\CorePermissions;

/** Forms, by name (both languages) and key. `forms:read`, tenant-wide, as `GET /api/forms`. */
final class FormsSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'form';
    }

    public function label(): array
    {
        return ['en' => 'Forms', 'ar' => 'النماذج'];
    }

    public function permission(): string
    {
        return CorePermissions::FORMS_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        return new SearchableRecords(
            'form',
            'forms',
            'forms.id',
            [
                // The label in every language, as JSON.
                'name'     => ['forms.name', SearchableRecords::TITLE, true],
                'form_key' => ['forms.form_key', SearchableRecords::SUBTITLE],
            ],
            'forms.tenant_id = :tenant_id',
            [':tenant_id' => $context->tenantId],
            static fn (array $row): SearchHit => new SearchHit(
                'form',
                (string) $row['id'],
                LocalizedText::resolve(LocalizedText::decode(isset($row['name']) ? (string) $row['name'] : null, languages: LocalizedText::BILINGUAL)),
                (string) $row['form_key'],
                '/forms/' . (int) $row['id'],
            ),
            at: 'forms.created_at',
            states: "CASE WHEN forms.status = 'draft' THEN ' draft ' ELSE '' END",
        );
    }
}
