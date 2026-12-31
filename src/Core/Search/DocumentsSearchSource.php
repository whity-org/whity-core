<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\RBAC\CorePermissions;

/**
 * Issued documents. `documents:read` to search at all; without
 * `documents:read:all` only what the caller created, was routed or was granted,
 * exactly as `GET /api/documents` lists them.
 */
final class DocumentsSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'document';
    }

    public function label(): array
    {
        return ['en' => 'Documents', 'ar' => 'المستندات'];
    }

    public function permission(): string
    {
        return CorePermissions::DOCUMENTS_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        $where = 'documents.tenant_id = :tenant_id';
        $params = [':tenant_id' => $context->tenantId];
        if (!$context->can(CorePermissions::DOCUMENTS_READ_ALL)) {
            // The same documents as DocumentRepository::VISIBLE_TO_CALLER, from the caller's side: theirs are few.
            $where .= ' AND documents.id IN (
                SELECT mine.id FROM documents mine WHERE mine.tenant_id = :tenant_id AND mine.created_by = :profile_id
                UNION
                SELECT r.document_id FROM document_route_recipients r WHERE r.tenant_id = :tenant_id AND r.profile_id = :profile_id
                UNION
                SELECT rra.resource_id FROM resource_role_assignments rra
                 WHERE rra.tenant_id = :tenant_id AND rra.resource_type = \'document\' AND rra.profile_id = :profile_id)';
            $params[':profile_id'] = $context->profileId;
        }

        return new SearchableRecords(
            'document',
            'documents',
            'documents.id',
            [
                'title'         => ['documents.title', SearchableRecords::TITLE],
                'template_name' => ['documents.template_name', SearchableRecords::SUBTITLE],
                'number'        => ['documents.number', SearchableRecords::DETAIL],
                // What was filled in. A sheet of thousands of labels is not read through.
                'filled_in'     => ['CASE WHEN LENGTH(CAST(documents.variable_data AS TEXT)) <= 200000 THEN CAST(documents.variable_data AS TEXT) END', SearchableRecords::INSIDE, true],
            ],
            $where,
            $params,
            static fn (array $row): SearchHit => new SearchHit(
                'document',
                (string) $row['id'],
                (string) $row['title'],
                (string) $row['template_name'],
                '/admin/document-library/' . (int) $row['id'],
            ),
            at: 'documents.created_at',
            states: ['withdrawn' => 'documents.withdrawn_at IS NOT NULL'],
            table: ['documents', 'documents'],
        );
    }
}
