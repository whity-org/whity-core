<?php

declare(strict_types=1);

namespace Whity\Core\Workspace\Templates;

use PDO;
use Whity\Sdk\Templates\TemplateLedger;

/**
 * Which templates a workspace applied and what each one made (migration 305,
 * WHIT-1194), and the version of each part a run applied (migration 358,
 * WHIT-1409). The SDK's template engine reads and writes it as its
 * {@see TemplateLedger}. Every query binds the tenant.
 */
final class TemplateRuns implements TemplateLedger
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The workspace's runs, oldest first.
     *
     * @return list<array{id: int, template_key: string, plugin_name: ?string, version: int, applied_at: string, setup_closed_at: ?string, offer_closed_at: ?string}>
     */
    public function forTenant(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, template_key, plugin_name, version, applied_at, setup_closed_at, offer_closed_at
               FROM workspace_template_runs WHERE tenant_id = ? ORDER BY id'
        );
        $stmt->execute([$tenantId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'template_key' => (string) $row['template_key'],
                'plugin_name' => $row['plugin_name'] === null ? null : (string) $row['plugin_name'],
                'version' => (int) $row['version'],
                'applied_at' => (string) $row['applied_at'],
                'setup_closed_at' => $row['setup_closed_at'] === null ? null : (string) $row['setup_closed_at'],
                'offer_closed_at' => $row['offer_closed_at'] === null ? null : (string) $row['offer_closed_at'],
            ];
        }

        return $out;
    }

    /**
     * Has the workspace any invoice, price or booking, its examples included?
     * Until then its clock and its currency can still be set without changing
     * what something already says (WHIT-2360).
     */
    public function hasWork(int $tenantId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT CASE WHEN EXISTS (SELECT 1 FROM calendar_bookings WHERE tenant_id = :t1)
                      OR EXISTS (SELECT 1 FROM acc_invoices WHERE tenant_id = :t2)
                      OR EXISTS (SELECT 1 FROM calendar_services WHERE tenant_id = :t3 AND price_minor IS NOT NULL)
                      OR EXISTS (SELECT 1 FROM inv_items WHERE tenant_id = :t4 AND (sale_price_minor IS NOT NULL OR purchase_price_minor IS NOT NULL))
                      OR EXISTS (SELECT 1 FROM inv_variants WHERE tenant_id = :t5 AND (sale_price_minor IS NOT NULL OR purchase_price_minor IS NOT NULL))
                    THEN 1 ELSE 0 END'
        );
        $stmt->execute([':t1' => $tenantId, ':t2' => $tenantId, ':t3' => $tenantId, ':t4' => $tenantId, ':t5' => $tenantId]);

        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * Is the workspace new enough to be offered the picker: created within
     * the last `$days` days. A workspace that has been running for longer is
     * never sent there on sign-in; its owner can still open it.
     */
    public function isNew(int $tenantId, int $days, ?\DateTimeImmutable $now = null): bool
    {
        $stmt = $this->db->prepare('SELECT created_at FROM tenants WHERE id = ?');
        $stmt->execute([$tenantId]);
        $created = $stmt->fetchColumn();
        if (!is_string($created) || $created === '') {
            return false;
        }
        try {
            $at = new \DateTimeImmutable($created, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return false;
        }

        return $at > ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify("-{$days} days");
    }

    /** @return array{id: int, template_key: string, plugin_name: ?string, version: int, applied_at: string, setup_closed_at: ?string, offer_closed_at: ?string}|null */
    public function find(int $tenantId, string $templateKey): ?array
    {
        foreach ($this->forTenant($tenantId) as $run) {
            if ($run['template_key'] === $templateKey) {
                return $run;
            }
        }

        return null;
    }

    /** The run for this template, made now or brought up to this version. */
    public function start(int $tenantId, string $templateKey, ?string $pluginName, int $version, int $profileId): int
    {
        // #2585: atomic upsert avoids concurrent apply() unique-constraint 500s.
        $stmt = $this->db->prepare(
            'INSERT INTO workspace_template_runs (tenant_id, template_key, plugin_name, version, applied_by_profile_id)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (tenant_id, template_key) DO UPDATE SET
                 version = EXCLUDED.version,
                 plugin_name = EXCLUDED.plugin_name,
                 applied_at = CURRENT_TIMESTAMP,
                 applied_by_profile_id = EXCLUDED.applied_by_profile_id'
        );
        $stmt->execute([$tenantId, $templateKey, $pluginName, $version, $profileId]);

        $row = $this->find($tenantId, $templateKey);
        if ($row === null) {
            throw new \RuntimeException('Failed to resolve workspace template run after upsert.');
        }

        return $row['id'];
    }

    /** Close the guided setup or the offer (`setup` or `offer`). */
    public function close(int $tenantId, string $templateKey, string $what): bool
    {
        $column = match ($what) {
            'setup' => 'setup_closed_at',
            'offer' => 'offer_closed_at',
            default => throw new \InvalidArgumentException('setup or offer'),
        };
        $stmt = $this->db->prepare("UPDATE workspace_template_runs SET {$column} = CURRENT_TIMESTAMP WHERE tenant_id = ? AND template_key = ? AND {$column} IS NULL");
        $stmt->execute([$tenantId, $templateKey]);

        return $stmt->rowCount() > 0;
    }

    /**
     * What a run made, by kind and the template's key for it.
     *
     * @return array<string, array{ref_id: string, removed: bool, fingerprint: ?string}>
     */
    public function items(int $tenantId, int $runId): array
    {
        $stmt = $this->db->prepare('SELECT kind, item_key, ref_id, removed_at, fingerprint FROM workspace_template_items WHERE tenant_id = ? AND run_id = ?');
        $stmt->execute([$tenantId, $runId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['kind'] . ':' . $row['item_key']] = [
                'ref_id' => (string) $row['ref_id'],
                'removed' => $row['removed_at'] !== null,
                'fingerprint' => $row['fingerprint'] === null ? null : (string) $row['fingerprint'],
            ];
        }

        return $out;
    }

    public function record(int $tenantId, int $runId, string $kind, string $itemKey, string $refId, bool $isExample): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO workspace_template_items (tenant_id, run_id, kind, item_key, ref_id, is_example)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (run_id, kind, item_key) DO UPDATE SET ref_id = EXCLUDED.ref_id, removed_at = NULL'
        );
        $stmt->bindValue(1, $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(2, $runId, PDO::PARAM_INT);
        $stmt->bindValue(3, $kind);
        $stmt->bindValue(4, $itemKey);
        $stmt->bindValue(5, $refId);
        $stmt->bindValue(6, $isExample, PDO::PARAM_BOOL);
        $stmt->execute();
    }

    /**
     * The examples still in the workspace, newest first.
     *
     * @return list<array{id: int, kind: string, ref_id: string}>
     */
    public function liveExamples(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, kind, ref_id FROM workspace_template_items
              WHERE tenant_id = ? AND is_example = TRUE AND removed_at IS NULL ORDER BY id DESC'
        );
        $stmt->execute([$tenantId]);

        return array_values(array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'kind' => (string) $row['kind'], 'ref_id' => (string) $row['ref_id']],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    public function markRemoved(int $tenantId, int $itemId): void
    {
        $stmt = $this->db->prepare('UPDATE workspace_template_items SET removed_at = CURRENT_TIMESTAMP WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$itemId, $tenantId]);
    }

    /** SDK 1.170 (migration 359): which version of its manifest entry the item now matches. */
    public function setFingerprint(int $tenantId, int $runId, string $kind, string $itemKey, string $fingerprint): void
    {
        $stmt = $this->db->prepare('UPDATE workspace_template_items SET fingerprint = ? WHERE tenant_id = ? AND run_id = ? AND kind = ? AND item_key = ?');
        $stmt->execute([$fingerprint, $tenantId, $runId, $kind, $itemKey]);
    }

    public function recordPart(int $tenantId, int $runId, string $partKey, ?string $pluginName, int $version): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO workspace_template_parts (tenant_id, run_id, part_key, plugin_name, version)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (run_id, part_key) DO UPDATE SET version = EXCLUDED.version, plugin_name = EXCLUDED.plugin_name, applied_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([$tenantId, $runId, $partKey, $pluginName, $version]);
    }

    public function parts(int $tenantId, int $runId): array
    {
        $stmt = $this->db->prepare('SELECT part_key, version FROM workspace_template_parts WHERE tenant_id = ? AND run_id = ? ORDER BY id');
        $stmt->execute([$tenantId, $runId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['part_key']] = (int) $row['version'];
        }

        return $out;
    }
}
