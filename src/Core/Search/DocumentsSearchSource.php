<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\Document\DocumentSourceVersionRepository;
use Whity\Core\Document\Print\WhityDocumentPrinter;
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
                // What was filled in, where it is printed: a document keeps every field of its record,
                // and some may not be for the reader. A sheet of thousands of labels is not read through.
                'filled_in'     => ['CASE WHEN LENGTH(CAST(documents.variable_data AS TEXT)) <= 200000 THEN CAST(documents.variable_data AS TEXT) END', SearchableRecords::INSIDE, $this->printed($context->tenantId)],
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
            also: ['source_id' => 'documents.document_source_id', 'source_version' => 'documents.document_source_version'],
            at: 'documents.created_at',
            states: ['withdrawn' => 'documents.withdrawn_at IS NOT NULL'],
            table: ['documents', 'documents'],
        );
    }

    /**
     * What everybody who may open the document reads on its page, by the same rule
     * as {@see \Whity\Core\Document\DocumentKeyFacts}: the fields that the version it was made from prints.
     *
     * @return \Closure(mixed, array<string, mixed>): string
     */
    private function printed(int $tenantId): \Closure
    {
        $paths = [];

        return function (mixed $kept, array $row) use ($tenantId, &$paths): string {
            $rows = is_string($kept) ? json_decode($kept, true) : null;
            if (!is_array($rows) || !isset($row['source_id'], $row['source_version'])) {
                return '';
            }
            $version = "{$row['source_id']} {$row['source_version']}";
            $paths[$version] ??= array_fill_keys(array_column(WhityDocumentPrinter::fieldRefs(
                (new DocumentSourceVersionRepository($this->db))->find((int) $row['source_id'], $tenantId, (int) $row['source_version'])['blocks'] ?? []
            ), 'path'), true);
            $texts = [];
            foreach ($rows as $values) {
                foreach (is_array($values) ? array_intersect_key($values, $paths[$version]) : [] as $text) {
                    // A picture kept as text says nothing.
                    $texts[] = is_scalar($text) && !str_starts_with((string) $text, 'data:') ? (string) $text : '';
                }
            }

            return implode(' ', $texts);
        };
    }
}
