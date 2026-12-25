<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenant;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Storage\StoredFiles;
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

    /** A file no listed column points at is deleted with its document or form, and left out of an export. */
    public function testEveryColumnThatPointsAtAStoredFileIsListed(): void
    {
        $found = [];
        foreach (WorkspaceData::tables() as $table) {
            foreach ($this->columns($table) as $column) {
                if (preg_match('/(^|_)file_id$/', $column) === 1) {
                    $found[] = "{$table}.{$column}";
                }
            }
        }
        sort($found);
        $listed = array_map(static fn (string $table, string $column): string => "{$table}.{$column}", array_keys(StoredFiles::POINTERS), StoredFiles::POINTERS);
        sort($listed);
        self::assertSame($found, $listed, 'A column points at a stored file: add it to StoredFiles::POINTERS, or the file can be deleted while it is used.');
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

    /**
     * An export takes along what is said with customers and in public channels.
     * Every other conversation stays, one of a kind nobody has decided on too,
     * and is counted.
     */
    public function testAnExportTakesOnlyCustomersConversationsAndPublicChannels(): void
    {
        $pdo = self::$pdo;
        $pdo->beginTransaction();
        try {
            $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (901, 'Learnco', 'learnco')");
            $kinds = ['customer' => 'customer', 'channel' => 'team', 'closed channel' => 'team', 'team group' => 'team', 'team without chat' => 'team', 'private group' => 'private', 'one to one' => 'private', 'new kind' => 'later'];
            $ids = [];
            foreach (array_keys($kinds) as $i => $name) {
                $id = $ids[$name] = 9001 + $i;
                $pdo->exec("INSERT INTO conversations (id, tenant_id, channel, subject, status, contact_address, kind) VALUES ({$id}, 901, 'x', '{$name}', 'open', 'x', '{$kinds[$name]}')");
                $pdo->exec("INSERT INTO messages (id, tenant_id, conversation_id, kind, body_text, status) VALUES ({$id}, 901, {$id}, 'note', '{$name}', 'noted')");
                $pdo->exec("INSERT INTO stored_files (id, tenant_id, kind, storage_key, content_type, byte_size, filename) VALUES ({$id}, 901, 'image', 'k{$id}', 'image/png', 1, '{$name}')");
                $pdo->exec("INSERT INTO chat_attachments (id, tenant_id, conversation_id, message_id, kind, stored_file_id) VALUES ({$id}, 901, {$id}, {$id}, 'image', {$id})");
                $pdo->exec("INSERT INTO chat_message_reactions (tenant_id, message_id, profile_id, emoji) VALUES (901, {$id}, 1, 'x')");
            }
            foreach (['channel' => ['channel', 'public'], 'closed channel' => ['channel', 'private'], 'team group' => ['group', 'private']] as $name => [$type, $visibility]) {
                $pdo->exec("INSERT INTO chats (conversation_id, tenant_id, type, visibility) VALUES ({$ids[$name]}, 901, '{$type}', '{$visibility}')");
            }
            $leaves = [$ids['customer'], $ids['channel']];
            foreach (['conversations' => 'id', 'messages' => 'id', 'chat_attachments' => 'id', 'stored_files' => 'id', 'chat_message_reactions' => 'message_id'] as $table => $id) {
                $private = WorkspaceData::privateRowSql($table);
                $rows = $pdo->query("SELECT t.{$id} FROM {$table} t WHERE t.tenant_id = 901 AND NOT ({$private}) ORDER BY 1");
                self::assertNotFalse($rows);
                self::assertSame($leaves, array_map(intval(...), $rows->fetchAll(PDO::FETCH_COLUMN)), $table);
                $left = $pdo->query("SELECT COUNT(*) FROM {$table} t WHERE t.tenant_id = 901 AND {$private}");
                self::assertNotFalse($left);
                self::assertSame(count($ids) - count($leaves), (int) $left->fetchColumn(), "{$table}: what stays is counted");
            }
        } finally {
            $pdo->rollBack();
        }
        self::assertSame([], array_values(array_filter(WorkspaceExportColumns::tables(), static fn (string $table): bool => str_starts_with($table, 'private_chat'))));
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
