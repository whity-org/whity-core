<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenant;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Tenant\IndirectlyScopedTables;
use Whity\Core\Tenant\SanctionedGlobalTables;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Core\Tenant\WorkspaceExportColumns;

/**
 * No place that holds a workspace's data is forgotten (WHIT-1367): every table
 * is exported or left out with a reason, every column of an exported table is
 * allowed or withheld with a reason, and every column that names a workspace
 * from somewhere else says what a deletion does with it.
 */
final class WorkspaceDataTest extends TestCase
{
    private static PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        self::$pdo = SchemaFromMigrations::make();
    }

    public function testEveryTableIsExportedOrLeftOutWithAReason(): void
    {
        $exported = WorkspaceExportColumns::tables();
        $left = array_keys(WorkspaceData::notExported());

        self::assertSame([], array_values(array_intersect($exported, $left)), 'A table is both exported and left out.');
        $decided = [...$exported, ...$left];
        $tables = WorkspaceData::tables();
        sort($decided);
        sort($tables);
        self::assertSame(
            $tables,
            $decided,
            'A table with a workspace\'s rows must be exported (WorkspaceExportColumns::COLUMNS) or left out with a reason '
            . '(WorkspaceData::NOT_EXPORTED). Export what the workspace made; leave out secrets, working data and what one person keeps to themselves.'
        );
    }

    public function testEveryColumnOfAnExportedTableIsDecidedOn(): void
    {
        $problems = [];
        foreach (WorkspaceExportColumns::tables() as $table) {
            $real = array_values(array_diff($this->columns($table), ['tenant_id']));
            $allowed = WorkspaceExportColumns::of($table);
            $withheld = array_keys(WorkspaceExportColumns::withheld($table));
            if (count($allowed) !== count(array_unique($allowed))) {
                $problems[] = "{$table}: a column is named twice";
            }
            foreach (array_intersect($allowed, $withheld) as $column) {
                $problems[] = "{$table}.{$column} is both allowed and withheld";
            }
            foreach (array_diff($real, $allowed, $withheld) as $column) {
                $problems[] = "{$table}.{$column} is not decided on";
            }
            foreach (array_diff([...$allowed, ...$withheld], $real) as $column) {
                $problems[] = "{$table}.{$column} does not exist";
            }
        }

        self::assertSame([], $problems, 'Name each column in WorkspaceExportColumns: in COLUMNS when an owner may take it away, '
            . 'in WITHHELD with the reason when not. A password, key, token or its hash is always withheld.');
        self::assertSame([], array_values(array_diff(WorkspaceExportColumns::tablesWithWithheldColumns(), WorkspaceExportColumns::tables())));
    }

    public function testNoColumnThatLooksLikeASecretIsAllowed(): void
    {
        $found = [];
        foreach (WorkspaceExportColumns::tables() as $table) {
            foreach (WorkspaceExportColumns::of($table) as $column) {
                if (preg_match('/secret|password|encrypted|verifier|token_hash|^token$|key_hash|payload$/', $column) === 1) {
                    $found[] = "{$table}.{$column}";
                }
            }
        }
        self::assertSame([], $found);
    }

    public function testEveryColumnThatNamesAWorkspaceFromElsewhereSaysWhatADeletionDoes(): void
    {
        $found = [];
        foreach ($this->tables() as $table) {
            foreach ($this->columns($table) as $column) {
                if ($column !== 'tenant_id' && str_ends_with($column, '_tenant_id')) {
                    $found[] = "{$table}.{$column}";
                }
            }
        }
        $decided = [];
        foreach (WorkspaceData::namedElsewhere() as $table => $columns) {
            foreach ($columns as $column => $what) {
                self::assertNotSame('', $what);
                $decided[] = "{$table}.{$column}";
            }
        }
        sort($found);
        sort($decided);
        self::assertSame($found, $decided, 'A column holds a workspace\'s id under another name: say in WorkspaceData::NAMED_ELSEWHERE what a deletion does with it.');
    }

    public function testWhatStaysAfterADeletionIsAWorkspacesTable(): void
    {
        foreach (WorkspaceData::kept() as $table => $why) {
            self::assertContains($table, WorkspaceData::tables());
            self::assertNotSame('', $why);
        }
    }

    public function testThePrivateRowsAndTheOwnerOfEveryTableAreSqlTheSchemaKnows(): void
    {
        foreach (WorkspaceData::withPrivateRows() as $table) {
            self::assertContains($table, WorkspaceExportColumns::tables(), "{$table} has private rows but isn't exported.");
            $sql = (string) WorkspaceData::privateRowSql($table);
            self::assertStringNotContainsString('{', $sql);
            self::$pdo->query("SELECT 1 FROM \"{$table}\" t WHERE {$sql}");
        }
        foreach (WorkspaceData::tables() as $table) {
            self::$pdo->query("SELECT 1 FROM \"{$table}\" t WHERE " . WorkspaceData::ownerSql($table) . ' = 1');
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        $known = [...WorkspaceData::tables(), ...SanctionedGlobalTables::all(), ...IndirectlyScopedTables::all()];

        return array_values(array_unique(array_diff($known, ['core_schema_migrations'])));
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        $stmt = self::$pdo->query("SELECT * FROM \"{$table}\" WHERE 1 = 0");
        self::assertNotFalse($stmt);
        $columns = [];
        for ($i = 0; $i < $stmt->columnCount(); $i++) {
            $columns[] = (string) ($stmt->getColumnMeta($i)['name'] ?? '');
        }

        return $columns;
    }
}
