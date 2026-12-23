<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Core\Tenant\WorkspaceExportColumns;

/**
 * Workspaces with a row in EVERY table (WHIT-1367), so a test can say what an
 * export or a deletion does to each of them, and to a table added tomorrow.
 *
 * Every row of a workspace has the same id, so all of them belong together:
 * the message is in the chat, the chat in the workspace. Every text column
 * says whose it is, `W9000001-contacts-note`, and a withheld one says SECRET.
 * The rows are not real ones, so the checks are off.
 */
final class FullWorkspaces
{
    /** Ids from here up are free of what the migrations add. */
    public const FIRST_ID = 9_000_001;

    /** Null on PostgreSQL. */
    public static function emptyDatabase(): ?PDO
    {
        $pdo = self::database();

        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? $pdo : null;
    }

    /** On either engine. {@see self::strict()} puts the foreign keys and triggers back for what is tested. */
    public static function database(): PDO
    {
        $pdo = SchemaFromMigrations::make();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->exec('PRAGMA ignore_check_constraints = ON');

            return $pdo;
        }
        // Every test has its own copy of the database, so its checks can go.
        $checks = $pdo->query("SELECT c.relname, k.conname FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid
            WHERE k.contype = 'c' AND k.connamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema())");
        foreach ($checks === false ? [] : $checks->fetchAll(PDO::FETCH_ASSOC) as $check) {
            $pdo->exec("ALTER TABLE \"{$check['relname']}\" DROP CONSTRAINT \"{$check['conname']}\"");
        }
        self::loose($pdo);

        return $pdo;
    }

    /** Foreign keys and triggers off, to write rows a real workspace could not. */
    public static function loose(PDO $pdo): void
    {
        $pdo->exec($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'PRAGMA foreign_keys = OFF' : 'SET session_replication_role = replica');
    }

    public static function strict(PDO $pdo): void
    {
        $pdo->exec($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'PRAGMA foreign_keys = ON' : 'SET session_replication_role = origin');
    }

    /** @param array<string, array<string, int|string|null>> $values table => column => instead of the filler */
    public static function fill(PDO $pdo, int $id, array $values = []): void
    {
        self::insert($pdo, 'tenants', $id, ['lifecycle' => 'active', ...$values['tenants'] ?? []]);
        self::insert($pdo, 'profiles', $id, $values['profiles'] ?? []);
        self::insert($pdo, 'profile_emails', $id, ['is_primary' => 1, ...$values['profile_emails'] ?? []]);
        $refused = [];
        foreach (WorkspaceData::tables() as $table) {
            try {
                self::insert($pdo, $table, $id, $values[$table] ?? []);
            } catch (\PDOException $e) {
                $refused[] = "{$table}: {$e->getMessage()}";
            }
        }
        if ($refused !== []) {
            throw new \RuntimeException("The database refused the row for:\n" . implode("\n", $refused));
        }
    }

    /** What the filler writes in a text column. */
    public static function mark(int $id, string $table, string $column): string
    {
        return "W{$id}-{$table}-{$column}";
    }

    /** @param array<string, int|string|null> $values */
    public static function insert(PDO $pdo, string $table, int $id, array $values): void
    {
        $row = self::rowFor($pdo, $table, $id, $values);
        $columns = implode(', ', array_map(static fn (string $c): string => "\"{$c}\"", array_keys($row)));
        $stmt = $pdo->prepare("INSERT INTO \"{$table}\" ({$columns}) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')');
        $stmt->execute(array_values($row));
    }

    /**
     * What {@see self::insert()} writes.
     *
     * @param array<string, int|string|null> $values
     * @return array<string, int|string|null>
     */
    public static function rowFor(PDO $pdo, string $table, int $id, array $values = []): array
    {
        $withheld = WorkspaceExportColumns::withheld($table);
        $row = [];
        foreach (self::columns($pdo, $table) as [$name, $type, $length]) {
            $value = match (true) {
                array_key_exists($name, $values) => $values[$name],
                isset($withheld[$name]) && preg_match('/CHAR|TEXT|BYTEA/', $type) === 1 => "SECRET{$id}-{$table}-{$name}",
                str_contains($type, 'SMALLINT') => 1,
                str_contains($type, 'INT') || str_contains($type, 'SERIAL') => $id,
                str_contains($type, 'BOOL') => 0,
                self::isTime($name, $type) => '2026-01-02 03:04:05',
                str_contains($type, 'NUMERIC') || str_contains($type, 'DECIMAL') || str_contains($type, 'REAL') || str_contains($type, 'DOUBLE') => 1,
                str_contains($name, 'currency') => 'JOD',
                str_contains($type, 'JSON') => (string) json_encode([self::mark($id, $table, $name)]),
                str_contains($type, 'UUID') => sprintf('00000000-0000-4000-8000-%012d', $id),
                $type === 'BYTEA' => self::mark($id, $table, $name),
                in_array($type, ['ARRAY', 'USER-DEFINED', 'INET', 'TSVECTOR'], true) => null,
                default => self::mark($id, $table, $name),
            };
            // Cut short, 9000001 and 90000011 would read the same; their last digits don't.
            $row[$name] = match (true) {
                !is_string($value) || $length === null || strlen($value) <= $length => $value,
                $length <= strlen("W{$id}-") && !array_key_exists($name, $values) => substr((string) $id, -$length),
                default => substr($value, 0, $length),
            };
        }

        return $row;
    }

    /** @return list<array{0: string, 1: string, 2: ?int}> name, type, longest text */
    private static function columns(PDO $pdo, string $table): array
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $columns = $pdo->query("PRAGMA table_info(\"{$table}\")");

            return array_values(array_map(
                static fn (array $c): array => [(string) $c['name'], strtoupper((string) $c['type']), null],
                $columns === false ? [] : $columns->fetchAll(PDO::FETCH_ASSOC),
            ));
        }
        $columns = $pdo->prepare("SELECT column_name, data_type, character_maximum_length FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = ? AND is_generated = 'NEVER' ORDER BY ordinal_position");
        $columns->execute([$table]);

        return array_values(array_map(
            static fn (array $c): array => [(string) $c['column_name'], strtoupper((string) $c['data_type']), $c['character_maximum_length'] === null ? null : (int) $c['character_maximum_length']],
            $columns->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    private static function isTime(string $name, string $type): bool
    {
        return str_contains($type, 'TIME') || str_contains($type, 'DATE')
            || (!str_contains($type, 'JSON') && preg_match('/(_at|_on|_until|_since|^date|_date|^day)$/', $name) === 1);
    }
}
