<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\RBAC\CorePermissions;

/** Organisational units, by name and slug. `ous:read`, as `GET /api/ous`. */
final class OusSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'ou';
    }

    public function label(): array
    {
        return ['en' => 'Organisational units', 'ar' => 'الوحدات التنظيمية'];
    }

    public function permission(): string
    {
        return CorePermissions::OUS_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        return new SearchableRecords(
            'ou',
            'organizational_units o',
            'o.id',
            ['name' => ['o.name', SearchableRecords::TITLE], 'slug' => ['o.slug', SearchableRecords::SUBTITLE]],
            'o.tenant_id = :tenant_id',
            [':tenant_id' => $context->tenantId],
            static fn (array $row): SearchHit => new SearchHit(
                'ou',
                (string) $row['id'],
                (string) $row['name'],
                isset($row['slug']) ? (string) $row['slug'] : null,
                '/admin/ous',
            ),
        );
    }
}
