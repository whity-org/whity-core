<?php

declare(strict_types=1);

namespace Whity\Core\Storage;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Tenant\CoreTables;
use Whity\Core\Usage\StorageUsage;
use Whity\Storage\StorageDriverInterface;

/**
 * The files of deleted documents and forms (WHIT-2041).
 *
 * {@see StoredFiles::deleteWith()} sets a file aside when the last record that
 * used it is deleted. This deletes it {@see self::DAYS} days later, after
 * looking again that nothing uses it: a deletion taken back within that time
 * finds its files where they were. Only files set aside are looked at, never
 * one that merely seems to be nobody's.
 *
 * A file is in use when a record points at it, when content of its workspace
 * still names it, or when a plugin may: core can't know what a plugin keeps, so
 * a plugin's table that holds the file's name, address or number is enough.
 */
final class UnusedFiles
{
    public const DAYS = 30;

    /** Content that names files by address or name. */
    private const CONTENT = [
        ['document_sources', 'page'],
        ['document_sources', 'blocks'],
        ['document_source_versions', 'page'],
        ['document_source_versions', 'blocks'],
        ['saved_blocks', 'blocks'],
        ['saved_block_versions', 'blocks'],
        ['document_suggestions', 'patch'],
    ];

    /** @var array{text: list<array{0: string, 1: string}>, number: list<array{0: string, 1: string}>, list: list<array{0: string, 1: string}>}|null */
    private ?array $pluginColumns = null;

    public function __construct(
        private readonly PDO $db,
        private readonly StorageDriverInterface $storage,
    ) {
    }

    /** @return array{used_again: int, deleted: int, kept: int} */
    public function clean(\DateTimeImmutable $now): array
    {
        // @tenant-guard-ignore: the nightly job looks at every workspace's files; each row is matched only within its own workspace.
        $again = $this->db->prepare('UPDATE stored_files SET unused_since = NULL WHERE unused_since IS NOT NULL AND (' . StoredFiles::inUseSql('stored_files') . ')');
        $again->execute();
        $result = ['used_again' => $again->rowCount() + $this->forgetBannersInUse(), 'deleted' => 0, 'kept' => 0];

        // @tenant-guard-ignore: the nightly job lists the due files of every workspace, then works on each one within its own.
        $due = $this->db->prepare('SELECT id, tenant_id, kind, storage_key FROM stored_files WHERE unused_since IS NOT NULL AND unused_since <= :before ORDER BY id');
        $due->execute([':before' => $now->setTimezone(new \DateTimeZone('UTC'))->modify('-' . self::DAYS . ' days')->format('Y-m-d H:i:s')]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $file) {
            try {
                $deleted = !$this->isNamed((int) $file['tenant_id'], (int) $file['id'], (string) $file['storage_key'])
                    && $this->delete((int) $file['tenant_id'], (int) $file['id']);
                $result[$deleted ? 'deleted' : 'kept']++;
            } catch (\Throwable $e) {
                // The next night tries again.
                $result['kept']++;
                ScrubbedErrorLog::failure('[UnusedFiles] a file could not be deleted', $e);
            }
        }

        return $result;
    }

    /** A form that came back names its picture itself again, so the picture's row goes and the picture stays. */
    private function forgetBannersInUse(): int
    {
        // @tenant-guard-ignore: the nightly job lists every workspace's; each is matched and forgotten within its own.
        $banners = $this->db->prepare('SELECT tenant_id, storage_key FROM stored_files WHERE kind = :kind ORDER BY id');
        $banners->execute([':kind' => StoredFiles::FORM_BANNER]);
        $count = 0;
        foreach ($banners->fetchAll(PDO::FETCH_ASSOC) as $file) {
            $params = [':tenant_id' => (int) $file['tenant_id'], ':name' => basename((string) $file['storage_key'])];
            if ($this->finds('SELECT 1 FROM forms t WHERE t.tenant_id = :tenant_id AND ' . $this->contains('banner') . ' LIMIT 1', $params)) {
                StoredFiles::forget($this->db, (int) $file['tenant_id'], (string) $file['storage_key']);
                $count++;
            }
        }

        return $count;
    }

    /** The row and the bytes go together: when the bytes can't, the row stays and says where they are. */
    private function delete(int $tenantId, int $id): bool
    {
        $this->db->beginTransaction();
        try {
            $delete = $this->db->prepare(
                'DELETE FROM stored_files WHERE tenant_id = :tenant_id AND id = :id AND unused_since IS NOT NULL
                    AND NOT (' . StoredFiles::inUseSql('stored_files') . ') RETURNING storage_key, byte_size'
            );
            $delete->execute([':tenant_id' => $tenantId, ':id' => $id]);
            $file = $delete->fetch(PDO::FETCH_ASSOC);
            $delete->closeCursor();
            if (is_array($file)) {
                $this->storage->delete((string) $file['storage_key']);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        if (!is_array($file)) {
            return false;
        }
        StorageUsage::removed($this->db, $tenantId, (int) $file['byte_size']);

        return true;
    }

    private function isNamed(int $tenantId, int $id, string $storageKey): bool
    {
        // The stored name is random (or a hash of the picture), so finding it is no accident.
        $names = [pathinfo($storageKey, PATHINFO_FILENAME)];
        if (preg_match('#/document-sources/(\d+)/#', $storageKey, $m) === 1) {
            $names[] = "/document-sources/{$m[1]}/files/";
            $names[] = "\\/document-sources\\/{$m[1]}\\/files\\/";
        }
        foreach (self::CONTENT as [$table, $column]) {
            foreach ($names as $name) {
                if ($this->finds("SELECT 1 FROM {$table} t WHERE t.tenant_id = :tenant_id AND " . $this->contains($column) . ' LIMIT 1', [':tenant_id' => $tenantId, ':name' => $name])) {
                    return true;
                }
            }
        }
        $plugins = $this->pluginColumns ??= $this->pluginColumns();
        foreach ($plugins['text'] as [$table, $column]) {
            foreach ($names as $name) {
                // Not by workspace: a plugin's table may not say whose a row is; a match in any only keeps the file.
                if ($this->finds("SELECT 1 FROM \"{$table}\" t WHERE " . $this->contains($column) . ' LIMIT 1', [':name' => $name])) {
                    return true;
                }
            }
        }
        foreach ($plugins['list'] as [$table, $column]) {
            // A list of numbers: one that only looks like this file's keeps it as well.
            // Not by workspace, as above.
            if ($this->finds("SELECT 1 FROM \"{$table}\" t WHERE " . $this->contains($column) . ' LIMIT 1', [':name' => (string) $id])) {
                return true;
            }
        }
        foreach ($plugins['number'] as [$table, $column]) {
            // Not by workspace, as above. A plugin may write a list of numbers into plain text too.
            $value = "CAST(t.\"{$column}\" AS TEXT)";
            if ($this->finds("SELECT 1 FROM \"{$table}\" t WHERE {$value} = :id OR ({$value} LIKE '[%' AND " . $this->contains($column) . ') LIMIT 1', [':id' => (string) $id, ':name' => (string) $id])) {
                return true;
            }
        }

        return false;
    }

    private function contains(string $column): string
    {
        return ($this->isPostgres() ? 'strpos' : 'instr') . "(CAST(t.\"{$column}\" AS TEXT), :name) > 0";
    }

    /** @param array<string, int|string> $params */
    private function finds(string $sql, array $params): bool
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    /**
     * The columns plugins keep things in: their own tables, and core's for
     * them. Text ones are searched; one named after a file, an attachment or an
     * upload may hold the file's number, or a list of them.
     *
     * @return array{text: list<array{0: string, 1: string}>, number: list<array{0: string, 1: string}>, list: list<array{0: string, 1: string}>}
     */
    private function pluginColumns(): array
    {
        $stmt = $this->db->query($this->isPostgres()
            ? "SELECT c.table_name::text AS table_name, c.column_name::text AS column_name, c.data_type::text AS type
                 FROM information_schema.columns c
                 JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE'
                WHERE c.table_schema = current_schema()"
            : "SELECT m.name AS table_name, c.name AS column_name, c.type AS type
                 FROM sqlite_master m JOIN pragma_table_info(m.name) c WHERE m.type = 'table' AND m.name NOT LIKE 'sqlite\\_%' ESCAPE '\\'");
        $out = ['text' => [], 'number' => [], 'list' => []];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            [$table, $column] = [(string) $row['table_name'], (string) $row['column_name']];
            if ((CoreTables::isCoreTable($table) && !str_contains($table, 'plugin')) || str_contains($table . $column, '"')) {
                continue;
            }
            if (preg_match('/char|text|json|array/i', (string) $row['type']) === 1) {
                $out['text'][] = [$table, $column];
            }
            if (preg_match('/file|attachment|upload/', (string) preg_replace('/profile/', '', strtolower($column))) === 1) {
                $out[preg_match('/json|array/i', (string) $row['type']) === 1 ? 'list' : 'number'][] = [$table, $column];
            }
        }

        return $out;
    }

    private function isPostgres(): bool
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
