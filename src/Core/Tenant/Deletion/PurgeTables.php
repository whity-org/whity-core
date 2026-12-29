<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use PDO;
use Whity\Core\Tenant\CoreTables;
use Whity\Core\Tenant\IndirectlyScopedTables;
use Whity\Core\Tenant\TableOwnershipRegistry;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Tenant\PluginTablesInterface;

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
     * The columns of tables with a `tenant_id` that hold the id of a row of
     * another table: by a foreign key, or by the name (`contact_id`) it has
     * where the number is kept without one.
     *
     * @return list<array{0: string, 1: string}> table and column
     */
    public function pointingTo(string $parent, ?string $named = null): array
    {
        $out = [];
        foreach ($this->foreignKeys() as [$child, $of, , , $pairs]) {
            $column = $of === $parent ? array_search('id', $pairs, true) : false;
            if (is_string($column)) {
                $out[$child . '.' . $column] = [$child, $column];
            }
        }
        foreach ($named === null ? [] : $this->columnsLike('%' . str_replace('_', '\\_', $named), true, true) as $pair) {
            [$table, $column] = explode('.', $pair, 2);
            $out[$pair] = [$table, $column];
        }
        ksort($out);

        return array_values(array_filter($out, fn (array $c): bool => in_array($c[0], $this->withTenantId(), true)));
    }

    /**
     * Every table the plugins have described, in lower case.
     *
     * @param iterable<PluginInterface> $plugins
     * @return list<string>
     */
    public static function describedBy(iterable $plugins): array
    {
        $tables = [];
        foreach ($plugins as $plugin) {
            if ($plugin instanceof PluginTablesInterface) {
                $tables = [...$tables, ...array_map('strtolower', array_keys($plugin->getOwnedTables()))];
            }
        }

        return $tables;
    }

    /**
     * The tables a deletion waits for until a plugin describes them.
     *
     * @param list<string> $described
     * @return list<DeletionWait>
     */
    public function nobodyDescribed(int $tenantId, array $described): array
    {
        return [
            ...array_map(
                static fn (string $table): DeletionWait => new DeletionWait(DeletionWait::PLUGIN_TABLE, "The table {$table} has data of this workspace, and no installed plugin has described it.", [$table]),
                $this->undescribed($tenantId, $described),
            ),
            ...array_map(
                static fn (string $table): DeletionWait => new DeletionWait(DeletionWait::PLUGIN_TABLE, "The table {$table} doesn't say which workspace its rows belong to, and no installed plugin has described it.", [$table]),
                $this->unknown($described),
            ),
        ];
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

    /**
     * Tables of no known owner that hold rows and no `tenant_id`: they may
     * well have data of this workspace, and nobody has said so or not.
     *
     * @param list<string> $described Tables a plugin has described, in lower case.
     * @return list<string>
     */
    public function unknown(array $described): array
    {
        $out = [];
        foreach (array_diff($this->all(), $this->withTenantId()) as $table) {
            if (CoreTables::isCoreTable($table) || in_array(strtolower($table), $described, true)) {
                continue;
            }
            $stmt = $this->db->query('SELECT 1 FROM ' . self::name($table) . ' LIMIT 1');
            if ($stmt === false || $stmt->fetchColumn() !== false) {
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
     * Rows of another workspace that name this one under a name nobody has said
     * what to do with. A row that is this workspace's own goes with its table.
     */
    public function countOfOthers(string $table, string $column, int $tenantId): int
    {
        $others = in_array($table, $this->withTenantId(), true) ? ' AND (tenant_id IS NULL OR tenant_id <> :own)' : '';
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM ' . self::name($table) . ' WHERE ' . self::name($column) . " = :t{$others}");
        $stmt->execute([':t' => $tenantId] + ($others === '' ? [] : [':own' => $tenantId]));

        return (int) $stmt->fetchColumn();
    }

    /**
     * The foreign keys by which a row of one workspace could point at a row of
     * another: both have a workspace, and the key doesn't make it the same one.
     * Deleting the parent then deletes or changes a row the delete never named.
     *
     * @return array<string, array{child: string, parent: string, pairs: array<string, string>, rule: string}> `child.column`, with a + between several
     */
    public function linksBetweenWorkspaces(): array
    {
        $out = [];
        foreach ($this->foreignKeys() as [$child, $parent, , $rule, $pairs]) {
            // What is kept takes nothing with it.
            if (isset(WorkspaceData::kept()[$parent]) || $this->ownerSql($child, 'c') === null || $this->ownerSql($parent, 'p') === null) {
                continue;
            }
            $column = in_array($child, $this->withTenantId(), true) ? 'tenant_id' : IndirectlyScopedTables::through()[$child]['column'];
            // The workspace is part of the key, or the child belongs to its parent's.
            if (!isset($pairs[$column])) {
                $out[$child . '.' . implode('+', array_keys($pairs))] = ['child' => $child, 'parent' => $parent, 'pairs' => $pairs, 'rule' => $rule];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Rows of other workspaces that point at a row of this one.
     *
     * @return array<string, int> the key as in {@see self::linksBetweenWorkspaces()} => how many
     */
    public function pointingAt(int $tenantId): array
    {
        $out = [];
        foreach ($this->linksBetweenWorkspaces() as $key => $link) {
            $on = [];
            foreach ($link['pairs'] as $from => $to) {
                $on[] = 'c.' . self::name($from) . ' = p.' . self::name($to);
            }
            $whose = $this->ownerSql($link['child'], 'c');
            $stmt = $this->db->prepare('SELECT COUNT(*) FROM ' . self::name($link['child']) . ' c JOIN ' . self::name($link['parent']) . ' p ON ' . implode(' AND ', $on)
                . ' WHERE ' . $this->ownerSql($link['parent'], 'p') . " = :t AND ({$whose} IS NULL OR {$whose} <> :own)");
            $stmt->execute([':t' => $tenantId, ':own' => $tenantId]);
            if (($count = (int) $stmt->fetchColumn()) > 0) {
                $out[$key] = $count;
            }
        }

        return $out;
    }

    /**
     * Keys from a table that no workspace owns to one that a workspace does.
     *
     * @return array<string, string> `child.column` => rule
     */
    public function linksFromNobodys(): array
    {
        $out = [];
        foreach ($this->foreignKeys() as [$child, $parent, , $rule, $pairs]) {
            if ($this->ownerSql($child, 'c') === null && $this->ownerSql($parent, 'p') !== null && !isset(WorkspaceData::kept()[$parent])) {
                $out[$child . '.' . implode('+', array_keys($pairs))] = $rule;
            }
        }
        ksort($out);

        return $out;
    }

    private function ownerSql(string $table, string $alias): ?string
    {
        return in_array($table, $this->withTenantId(), true) ? "{$alias}.tenant_id" : IndirectlyScopedTables::ownerSql($table, $alias);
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

    /** @var list<array{0: string, 1: string, 2: bool, 3: string, 4: array<string, string>}>|null */
    private ?array $keys = null;

    /** @return list<array{0: string, 1: string, 2: bool, 3: string, 4: array<string, string>}> child, parent, whether it refuses the parent's delete, the rule, and column => the parent's column */
    private function foreignKeys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }
        $stmt = $this->db->query($this->isPostgres()
            ? "SELECT c.relname AS child, p.relname AS parent, k.confdeltype AS rule,
                      (SELECT string_agg(a.attname::text || '=' || b.attname::text, ',' ORDER BY u.n)
                         FROM unnest(k.conkey, k.confkey) WITH ORDINALITY AS u(f, t, n)
                         JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = u.f
                         JOIN pg_attribute b ON b.attrelid = k.confrelid AND b.attnum = u.t) AS pairs
                 FROM pg_constraint k
                 JOIN pg_class c ON c.oid = k.conrelid
                 JOIN pg_class p ON p.oid = k.confrelid
                WHERE k.contype = 'f' AND k.connamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema())"
            : "SELECT m.name AS child, k.\"table\" AS parent, k.on_delete AS rule,
                      group_concat(k.\"from\" || '=' || COALESCE(k.\"to\", 'id'), ',') AS pairs
                 FROM sqlite_master m JOIN pragma_foreign_key_list(m.name) k WHERE m.type = 'table' GROUP BY m.name, k.id, k.\"table\", k.on_delete");
        $this->keys = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rule = strtoupper((string) $row['rule']);
            $rule = ['A' => 'NO ACTION', 'R' => 'RESTRICT', 'C' => 'CASCADE', 'N' => 'SET NULL', 'D' => 'SET DEFAULT'][$rule] ?? $rule;
            $pairs = [];
            foreach (explode(',', (string) $row['pairs']) as $pair) {
                [$from, $to] = explode('=', $pair, 2);
                $pairs[$from] = $to;
            }
            ksort($pairs);
            $this->keys[] = [(string) $row['child'], (string) $row['parent'], in_array($rule, ['NO ACTION', 'RESTRICT'], true), $rule, $pairs];
        }

        return $this->keys;
    }

    /** @return list<string> */
    private function all(): array
    {
        $stmt = $this->db->query($this->isPostgres()
            ? "SELECT table_name::text FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY 1"
            : "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY 1");

        return array_values(array_map('strval', $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<string> table names, or `table.column`; `$numbers`: only columns that hold a whole number */
    private function columnsLike(string $pattern, bool $withColumn, bool $numbers = false): array
    {
        $what = static fn (string $table, string $column): string => $withColumn ? "{$table} || '.' || {$column}" : $table;
        $stmt = $this->db->prepare($this->isPostgres()
            ? 'SELECT ' . $what('c.table_name::text', 'c.column_name::text') . "
                 FROM information_schema.columns c
                 JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE'
                WHERE c.table_schema = current_schema() AND c.column_name LIKE :pattern ESCAPE '\\'" . ($numbers ? " AND c.data_type IN ('integer', 'bigint')" : '') . ' ORDER BY 1'
            : 'SELECT ' . $what('m.name', 'c.name') . "
                 FROM sqlite_master m JOIN pragma_table_info(m.name) c
                WHERE m.type = 'table' AND c.name LIKE :pattern ESCAPE '\\'" . ($numbers ? " AND UPPER(c.type) LIKE '%INT%'" : '') . ' ORDER BY 1');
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
