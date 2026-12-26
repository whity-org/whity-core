<?php

declare(strict_types=1);

namespace Whity\Core\Document;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;

/**
 * Who let which plugin read the documents they may see (SDK 1.284). `$plugin`
 * is always the slug the loader gave the plugin.
 */
final class DocumentReaders
{
    public function __construct(private readonly PDO $db, private readonly ?AuditLoggerInterface $audit = null)
    {
    }

    public function on(int $tenantId, int $profileId, string $plugin): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM plugin_document_readers WHERE tenant_id = ? AND profile_id = ? AND plugin = ?');
        $stmt->execute([$tenantId, $profileId, $plugin]);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /** The caller has made sure that the person themself asks. */
    public function switchOn(int $tenantId, int $profileId, string $plugin): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO plugin_document_readers (tenant_id, profile_id, plugin) VALUES (?, ?, ?)
             ON CONFLICT (tenant_id, profile_id, plugin) DO NOTHING'
        );
        $stmt->execute([$tenantId, $profileId, $plugin]);
        $this->note($stmt->rowCount(), 'documents.plugin_reading.on', $tenantId, $profileId, $plugin, $profileId);
    }

    public function switchOff(int $tenantId, int $profileId, string $plugin): void
    {
        $stmt = $this->db->prepare('DELETE FROM plugin_document_readers WHERE tenant_id = ? AND profile_id = ? AND plugin = ?');
        $stmt->execute([$tenantId, $profileId, $plugin]);
        $this->note($stmt->rowCount(), 'documents.plugin_reading.off', $tenantId, $profileId, $plugin, null);
    }

    private function note(int $changed, string $action, int $tenantId, int $profileId, string $plugin, ?int $actor): void
    {
        if ($changed === 0) {
            return;
        }
        $this->audit?->record($action, [
            'tenant_id' => $tenantId,
            'actor_user_id' => $actor,
            'target_type' => 'profile',
            'target_id' => $profileId,
            'metadata' => ['plugin' => $plugin],
        ]);
    }
}
