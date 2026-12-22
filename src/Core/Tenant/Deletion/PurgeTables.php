<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use PDO;
use Whity\Core\Tenant\CoreTables;
use Whity\Core\Tenant\TableOwnershipRegistry;
use Whity\Core\Tenant\WorkspaceData;

/**
 * The tables a purge empties, read from the database itself (WHIT-1368).
 *
 * A list in the code can be wrong, a plugin can describe its table wrongly, and
 * a plugin that was removed can leave a table behind. So the question "where is
 * this workspace" is answered by the columns that exist: every table with a
 * `tenant_id`, and every column ending in `_tenant_id`.
 */
final class PurgeTables
{
    /** @var list<string>|null */
    private ?array $named = null;

    /** @var list<string>|null */
    private ?array $order = null;

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<string> Every table with a `tenant_id`, kept ones included. */
    public function withTenantId(): array
    {
        return $this->named ??= $this->columnsLike('tenant_id', false);
    }

    /**
     * The tables to empty, children before parents.
     *
     * @return list<string>
     */
    public function toEmpty(): array
    {
        $tables = array_values(array_diff($this->withTenantId(), array_keys(WorkspaceData::kept())));

        return $this->order ??= $this->childrenFirst($tables);
    }

    /**
     * Columns that name a workspace under another name, as the database has them.
     *
     * @return list<array{0: string, 1: string}> table and column
     */
    public function namedElsewhere(): array
    {
        $out = [];
        foreach ($this->columnsLike('%\\_tenant\\_id', true) as $pair) {
            [$table, $column] = explode('.', $pair, 2);
            $out[] = [$table, $column];
        }

        return $out;
    }

    /**
     * Tables of no known owner that hold rows of this workspace. Nobody has said
     * what they are, so nothing is deleted until somebody does.
     *
     * @param list<string> $described Tables a plugin has described, in lower case.
     * @return list<string>
     */
    public function undescribed(int $tenantId, array $described): array
    {
        $out = [];
        foreach ($this->withTenantId() as $table) {
            if (!CoreTables::isCoreTable($table) && !in_array(strtolower($table), $described, true) && $this->count($table, 'tenant_id', $tenantId) > 0) {
                $out[] = $table;
            }
        }

        return $out;
    }

    public function count(string $table, string $column, int $tenantId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM ' . self::name($table) . ' WHERE ' . self::name($column) . ' = :t');
        $stmt->execute([':t' => $tenantId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Whether a row in the table points at another row in it in a way that
     * refuses a delete: then its rows have to go in one statement.
     */
    public function pointsAtItself(string $table): bool
    {
        foreach ($this->foreignKeys() as [$child, $parent, $holds]) {
            if ($child === $table && $parent === $table && $holds) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     */
    private function childrenFirst(array $tables): array
    {
        $in = array_fill_keys($tables, true);
        /** @var array<string, array<string, bool>> $children parent => child => whether it refuses the parent's delete */
        $children = [];
        foreach ($this->foreignKeys() as [$child, $parent, $holds]) {
            if ($child !== $parent && isset($in[$child], $in[$parent])) {
                $children[$parent][$child] = $holds || ($children[$parent][$child] ?? false);
            }
        }
        $order = [];
        while ($in !== []) {
            $next = null;
            // First a table nothing points at any more; then, in a circle, one
            // whose children only cascade or clear; the database refuses the rest.
            foreach ([static fn (bool $holds): bool => true, static fn (bool $holds): bool => $holds] as $counts) {
                foreach (array_keys($in) as $table) {
                    $waits = array_filter(array_intersect_key($children[$table] ?? [], $in), $counts);
                    if ($waits === []) {
                        $next = $table;
                        break 2;
                    }
                }
            }
            $next ??= array_key_first($in);
            $order[] = $next;
            unset($in[$next]);
        }

        return $order;
    }

    /** @var list<array{0: string, 1: string, 2: bool}>|null */
    private ?array $keys = null;

    /** @return list<array{0: string, 1: string, 2: bool}> child, parent, and whether it refuses the parent's delete */
    private function foreignKeys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }
        $stmt = $this->db->query($this->isPostgres()
            ? "SELECT c.relname AS child, p.relname AS parent, k.confdeltype AS rule
                 FROM pg_constraint k
                 JOIN pg_class c ON c.oid = k.conrelid
                 JOIN pg_class p ON p.oid = k.confrelid
                WHERE k.contype = 'f' AND k.connamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema())"
            : "SELECT m.name AS child, k.\"table\" AS parent, k.on_delete AS rule
                 FROM sqlite_master m JOIN pragma_foreign_key_list(m.name) k WHERE m.type = 'table'");
        $this->keys = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $this->keys[] = [(string) $row['child'], (string) $row['parent'], in_array(strtoupper((string) $row['rule']), ['A', 'R', 'NO ACTION', 'RESTRICT'], true)];
        }

        return $this->keys;
    }

    /** @return list<string> table names, or `table.column` */
    private function columnsLike(string $pattern, bool $withColumn): array
    {
        $what = static fn (string $table, string $column): string => $withColumn ? "{$table} || '.' || {$column}" : $table;
        $stmt = $this->db->prepare($this->isPostgres()
            ? 'SELECT ' . $what('c.table_name::text', 'c.column_name::text') . "
                 FROM information_schema.columns c
                 JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE'
                WHERE c.table_schema = current_schema() AND c.column_name LIKE :pattern ESCAPE '\\' ORDER BY 1"
            : 'SELECT ' . $what('m.name', 'c.name') . "
                 FROM sqlite_master m JOIN pragma_table_info(m.name) c
                WHERE m.type = 'table' AND c.name LIKE :pattern ESCAPE '\\' ORDER BY 1");
        $stmt->execute([':pattern' => $withColumn ? $pattern : str_replace('_', '\\_', $pattern)]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** A name from the database's own catalogue, quoted. */
    public static function name(string $identifier): string
    {
        if (!TableOwnershipRegistry::isValidTableName($identifier)) {
            throw new \UnexpectedValueException('A table or column name this purge does not handle: ' . $identifier);
        }

        return '"' . $identifier . '"';
    }

    public function isPostgres(): bool
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
