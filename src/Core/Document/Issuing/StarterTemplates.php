<?php

declare(strict_types=1);

namespace Whity\Core\Document\Issuing;

use PDO;
use Whity\Core\Document\DocumentAccessPolicy;
use Whity\Core\Document\DocumentSourceRepository;
use Whity\Core\Document\DocumentSourceVersionRepository;

/**
 * The template a core record prints from, in a workspace: seeded and
 * published from its starter the first time it is needed (a quote, a
 * proposal), and from then on the workspace's to change in the editor.
 */
final class StarterTemplates
{
    public function __construct(
        private readonly PDO $db,
        private readonly DocumentSourceRepository $sources,
        private readonly DocumentSourceVersionRepository $versions,
    ) {
    }

    /**
     * @param \Closure(): array{kind: string, title: string, lang: string, record_type: string, page: array<string, mixed>,
     *               own_fields: list<array<string, string>>, blocks: list<array<string, mixed>>} $starter built only when it is seeded
     */
    public function ensure(int $tenantId, string $key, \Closure $starter): int
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM document_sources WHERE tenant_id = :tenant_id AND starter_key = :starter_key ORDER BY id LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':starter_key' => $key]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $made = $starter();
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            $sourceId = $this->sources->create($tenantId, [
                'kind' => $made['kind'],
                'title' => $made['title'],
                'lang' => $made['lang'],
                'default_view' => 'page',
                'page' => $made['page'],
                'record_type' => $made['record_type'],
                'blocks' => $made['blocks'],
                'own_fields' => $made['own_fields'],
                'scope' => DocumentAccessPolicy::SCOPE_SYSTEM,
                'created_by' => null,
                'starter_key' => $key,
            ]);
            if ($this->versions->publish($sourceId, $tenantId, 1, null) === null) {
                throw new \RuntimeException('The template ' . $key . ' could not be published');
            }
            if ($own) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $sourceId;
    }

    /** The published version of a template: part of what a printed copy is. */
    public function publishedVersion(int $tenantId, int $sourceId): int
    {
        $stmt = $this->db->prepare('SELECT published_version FROM document_sources WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $sourceId]);

        return (int) $stmt->fetchColumn();
    }
}
