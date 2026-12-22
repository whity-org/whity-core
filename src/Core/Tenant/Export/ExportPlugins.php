<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use PDO;
use Whity\Core\Tenant\CoreTables;
use Whity\Core\Tenant\TableOwnershipRegistry;
use Whity\Sdk\Contribute\WorkspaceExportPart;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginNamespace;
use Whity\Sdk\Tenant\PluginTablesInterface;

/**
 * Which plugins hold data of a workspace (WHIT-1367): those with an export
 * part, and those without one whose tables have its rows. A table with its
 * rows that no loaded plugin owns, of one that is disabled or gone, is named
 * by itself, so the copy never looks complete when it isn't.
 */
final class ExportPlugins
{
    /** @var list<string>|null */
    private ?array $withWorkspace = null;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param iterable<PluginInterface> $plugins
     * @return list<ExportPlugin>
     */
    public function of(int $tenantId, iterable $plugins): array
    {
        $out = [];
        $rest = array_filter($this->withWorkspace(), static fn (string $t): bool => !CoreTables::isCoreTable($t));
        foreach ($plugins as $plugin) {
            $tables = $plugin instanceof PluginTablesInterface
                ? array_map('strtolower', array_keys($plugin->getOwnedTables()))
                : [];
            $slug = PluginNamespace::slug($plugin->getName()) ?? 'plugin-' . (count($out) + 1);
            if ($plugin instanceof WorkspaceExportPart) {
                $out[] = new ExportPlugin($plugin->getName(), $slug, $plugin);
            } elseif ($this->withRows($tables, $tenantId) !== []) {
                $out[] = new ExportPlugin($plugin->getName(), $slug, null);
            }
            $rest = array_diff($rest, $tables);
        }
        foreach ($this->withRows(array_values($rest), $tenantId) as $table) {
            $out[] = new ExportPlugin($table, $table, null);
        }

        return $out;
    }

    /**
     * @param list<string> $tables
     * @return list<string> those with a row of this workspace
     */
    private function withRows(array $tables, int $tenantId): array
    {
        $out = [];
        foreach (array_intersect($tables, $this->withWorkspace()) as $table) {
            if (!TableOwnershipRegistry::isValidTableName($table)) {
                continue;
            }
            $stmt = $this->db->prepare("SELECT 1 FROM \"{$table}\" WHERE tenant_id = :t LIMIT 1");
            $stmt->execute([':t' => $tenantId]);
            if ($stmt->fetchColumn() !== false) {
                $out[] = $table;
            }
        }

        return $out;
    }

    /** @return list<string> every table with a `tenant_id` */
    private function withWorkspace(): array
    {
        if ($this->withWorkspace !== null) {
            return $this->withWorkspace;
        }
        $stmt = $this->db->query(
            $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? "SELECT c.table_name FROM information_schema.columns c
                     JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE'
                    WHERE c.table_schema = current_schema() AND c.column_name = 'tenant_id' ORDER BY 1"
                : "SELECT m.name FROM sqlite_master m JOIN pragma_table_info(m.name) c ON c.name = 'tenant_id' WHERE m.type = 'table' ORDER BY 1"
        );

        return $this->withWorkspace = $stmt === false ? [] : array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
