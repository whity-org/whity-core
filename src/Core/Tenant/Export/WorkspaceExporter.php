<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use PDO;
use Whity\Core\Audit\SecretFields;
use Whity\Core\CoreVersion;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Report\Feed\FeedFilter;
use Whity\Core\Report\Feed\FeedQuery;
use Whity\Core\Report\FeedDataset;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Storage\StoredFiles;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Core\Tenant\WorkspaceExportColumns;
use Whity\Http\CsvCell;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;
use Whity\Storage\StorageKey;
use Whity\Storage\StreamingStorage;
use Whity\Storage\TenantRoutingStorageDriver;

/**
 * Writes one workspace into an {@see ExportPackage}: "Download everything"
 * (WHIT-1367, design section 36, MW.5).
 *
 * What goes in is {@see WorkspaceExportColumns} and what stays out is
 * {@see WorkspaceData}; this class only reads. Each kind of record is read in
 * one transaction of its own, in pages, always with this workspace's id. A
 * file that can't be read, or a plugin that fails, doesn't stop the export:
 * the README, the manifest and the {@see ExportResult} name it.
 */
final class WorkspaceExporter
{
    private const PAGE = 500;
    private const CHUNK = 8 * 1024 * 1024;

    /** Kept free on top of what the export needs. */
    private const SPARE_BYTES = 200 * 1024 * 1024;

    /**
     * Columns that hold a person's id under another name than `…profile_id`.
     * Each is a foreign key to `profiles`; a column that isn't must never be
     * here, or another person's name could get into the export.
     */
    private const PEOPLE_COLUMNS = [
        'document_artifacts' => ['rendered_by'],
        'document_qr_tokens' => ['issued_by', 'revoked_by'],
        'document_route_templates' => ['created_by'],
        'document_routes' => ['created_by'],
        'documents' => ['created_by', 'withdrawn_by'],
        'invitations' => ['invited_by'],
        'route_certificates' => ['told_by', 'paper_by'],
        'route_opinions' => ['requested_by', 'closed_by'],
        'route_step_values' => ['entered_by'],
        'route_subject_versions' => ['created_by'],
        'two_factor_policies' => ['created_by'],
        'user_groups' => ['created_by'],
    ];

    /** The rows left out that the README counts, and what it calls them. */
    private const LEFT_OUT_WORDS = [
        'messages' => ['Messages in private chats', 'رسائل في محادثات خاصة'],
        'document_sources' => ['Documents only their author sees', 'مستندات لا يراها إلا من كتبها'],
        'saved_blocks' => ['Saved blocks only their author sees', 'مقاطع محفوظة لا يراها إلا من حفظها'],
        'calendar_events' => ["Events from people's own calendars", 'مواعيد من التقاويم الشخصية'],
        'route_opinion_notes' => ["Reviewers' private notes", 'ملاحظات خاصة كتبها المراجعون'],
        'route_question_messages' => ['Messages between applicants and whoever handles their application', 'رسائل بين مقدمي الطلبات ومن يتولاها'],
        'tenant_settings' => ['Settings that hold a secret or belong to a plugin', 'إعدادات سرية أو خاصة بإضافة'],
    ];

    /** @var array<int, true> every person a record names */
    private array $people = [];

    /** @var array<string, int> file in the ZIP => records in it */
    private array $counts = [];

    /** @var array<string, int> table => rows left out */
    private array $leftOut = [];

    /** @param (\Closure(): void)|null $stillWorking called often, so a long export is seen to be alive */
    public function __construct(
        private readonly PDO $db,
        private readonly StorageDriverInterface $storage,
        private readonly ?\Closure $stillWorking = null,
    ) {
    }

    /**
     * Bytes of free disk an export of this workspace needs: its files once as
     * they are and once in the ZIP, and room for its records.
     */
    public function spaceNeeded(int $tenantId): int
    {
        $stmt = $this->db->prepare('SELECT COALESCE(SUM(byte_size), 0) FROM stored_files WHERE tenant_id = :t');
        $stmt->execute([':t' => $tenantId]);

        return 2 * (int) $stmt->fetchColumn() + self::SPARE_BYTES;
    }

    /**
     * @param iterable<ExportPlugin> $plugins those that hold data of this workspace's
     * @param string                 $language the workspace's, for the headings of the tables
     */
    public function write(int $tenantId, ExportPackage $package, iterable $plugins, string $language): ExportResult
    {
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('Only a workspace can be exported');
        }
        $this->people = $this->counts = $this->leftOut = [];
        $workspace = $this->workspace($tenantId);
        $this->records($package, 'data/workspace.jsonl', [$workspace]);
        foreach (WorkspaceExportColumns::tables() as $table) {
            $this->table($tenantId, $table, $package);
        }
        $this->leftOut['route_opinion_notes'] = $this->count('SELECT COUNT(*) FROM route_opinion_notes WHERE tenant_id = :t', $tenantId);
        $this->leftOut['route_question_messages'] = $this->count('SELECT COUNT(*) FROM route_question_messages WHERE tenant_id = :t', $tenantId);
        $this->people($tenantId, $package);
        foreach (FeedDatasetRegistry::core($this->db)->all() as $dataset) {
            $this->sheet($tenantId, $dataset, $package, $language);
        }
        [$files, $missing] = $this->files($tenantId, $package);
        [$missingPlugins, $pluginNotes] = $this->plugins($tenantId, $package, $plugins);

        $result = new ExportResult((int) array_sum($this->counts), $files, $missing, $missingPlugins);
        $words = [];
        foreach (self::LEFT_OUT_WORDS as $table => [$english, $arabic]) {
            if (($this->leftOut[$table] ?? 0) > 0) {
                $words[] = ['count' => $this->leftOut[$table], 'en' => $english, 'ar' => $arabic];
            }
        }
        $package->text('README.txt', ExportReadme::text(
            (string) $workspace['name'],
            gmdate('Y-m-d H:i') . ' UTC',
            $words,
            $result,
            $pluginNotes,
        ));
        $package->text('manifest.json', $this->manifest($workspace, $package, $result));

        return $result;
    }

    /**
     * One record as one line.
     *
     * @param array<string, mixed> $row
     */
    public static function line(array $row): string
    {
        return json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string, mixed> */
    private function workspace(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT id, name, slug, name_language, branding_host, created_at FROM tenants WHERE id = :t');
        $stmt->execute([':t' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \RuntimeException('The workspace is gone');
        }

        return $row;
    }

    private function table(int $tenantId, string $table, ExportPackage $package): void
    {
        $columns = WorkspaceExportColumns::of($table);
        $mine = WorkspaceData::ownerSql($table) . ' = :t';
        $private = WorkspaceData::privateRowSql($table);
        $from = " FROM \"{$table}\" t WHERE {$mine}";

        $this->inSnapshot(function () use ($tenantId, $table, $package, $columns, $private, $from): void {
            if ($private !== null) {
                $this->leftOut[$table] = $this->count("SELECT COUNT(*){$from} AND {$private}", $tenantId);
            }
            $where = $from . ($private === null ? '' : " AND NOT ({$private})");
            $rows = in_array('id', $columns, true)
                ? $this->byId($tenantId, $columns, $where)
                : $this->byPosition($tenantId, $columns, $where);
            $this->records($package, "data/{$table}.jsonl", match ($table) {
                'tenant_settings' => $this->plainSettings($rows),
                'audit_log'       => self::coveredEntries($rows),
                default           => $rows,
            }, $table);
        });
    }

    /**
     * @param list<string> $columns
     * @return \Generator<array<string, mixed>>
     */
    private function byId(int $tenantId, array $columns, string $where): \Generator
    {
        $select = 'SELECT ' . self::quoted($columns) . $where;
        $stmt = $this->db->prepare("{$select} AND t.id > :after ORDER BY t.id LIMIT " . self::PAGE);
        $first = $this->db->prepare("{$select} ORDER BY t.id LIMIT " . self::PAGE);
        $after = null;
        do {
            $page = $after === null ? $first : $stmt;
            $page->execute([':t' => $tenantId] + ($after === null ? [] : [':after' => $after]));
            $rows = $page->fetchAll(PDO::FETCH_ASSOC);
            yield from $rows;
            $after = $rows === [] ? null : $rows[count($rows) - 1]['id'];
        } while (count($rows) === self::PAGE);
    }

    /**
     * For the few tables without an `id`. The transaction keeps the order still.
     *
     * @param list<string> $columns
     * @return \Generator<array<string, mixed>>
     */
    private function byPosition(int $tenantId, array $columns, string $where): \Generator
    {
        $list = self::quoted($columns);
        for ($offset = 0; ; $offset += self::PAGE) {
            $stmt = $this->db->prepare("SELECT {$list}{$where} ORDER BY 1, 2 LIMIT " . self::PAGE . ' OFFSET ' . $offset);
            $stmt->execute([':t' => $tenantId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            yield from $rows;
            if (count($rows) < self::PAGE) {
                return;
            }
        }
    }

    /**
     * An older entry may hold a secret an AI app sent (WHIT-2052). The log is
     * sealed, so it is covered here.
     *
     * @param iterable<array<string, mixed>> $rows
     * @return \Generator<array<string, mixed>>
     */
    private static function coveredEntries(iterable $rows): \Generator
    {
        foreach ($rows as $row) {
            $metadata = is_string($row['metadata'] ?? null) ? json_decode($row['metadata'], true) : null;
            if (is_array($metadata) && ($shown = SecretFields::cover($metadata)) !== $metadata) {
                $row['metadata'] = (string) json_encode($shown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            yield $row;
        }
    }

    /** @param list<string> $columns */
    private static function quoted(array $columns): string
    {
        return implode(', ', array_map(static fn (string $c): string => "t.\"{$c}\"", $columns));
    }

    /**
     * Only core's own settings, which never hold a secret. The table also has
     * encrypted keys and plugins' settings, and nothing tells those apart.
     *
     * @param iterable<array<string, mixed>> $rows
     * @return \Generator<array<string, mixed>>
     */
    private function plainSettings(iterable $rows): \Generator
    {
        $this->leftOut['tenant_settings'] = 0;
        foreach ($rows as $row) {
            if (SettingsRegistry::isKnown((string) $row['setting_key'])) {
                yield $row;
            } else {
                $this->leftOut['tenant_settings']++;
            }
        }
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    private function records(ExportPackage $package, string $path, iterable $rows, ?string $table = null): void
    {
        $count = 0;
        $package->add($path, function ($stream) use ($rows, $table, &$count): void {
            foreach ($rows as $row) {
                if ($table !== null) {
                    $this->remember($table, $row);
                }
                ExportPackage::put($stream, self::line($row));
                if (++$count % self::PAGE === 0) {
                    $this->alive();
                }
            }
        });
        $this->counts[$path] = $count;
        if ($count === 0) {
            $package->drop($path);
        }
        $this->alive();
    }

    /** @param array<string, mixed> $row */
    private function remember(string $table, array $row): void
    {
        foreach ($row as $column => $value) {
            if (is_numeric($value) && (str_ends_with($column, 'profile_id') || in_array($column, self::PEOPLE_COLUMNS[$table] ?? [], true))) {
                $this->people[(int) $value] = true;
            }
        }
    }

    /**
     * The people the records name: the name of everybody, and the address of
     * those who are in the workspace.
     */
    private function people(int $tenantId, ExportPackage $package): void
    {
        $rows = function () use ($tenantId): \Generator {
            $ids = array_keys($this->people);
            sort($ids);
            foreach (array_chunk($ids, self::PAGE) as $chunk) {
                // People have no workspace; only those this workspace's own records name are asked for.
                $stmt = $this->db->prepare(
                    'SELECT p.id, p.display_name AS name,
                            (SELECT e.email FROM profile_emails e
                              WHERE e.profile_id = p.id AND e.is_primary = TRUE
                                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = ?)) AS email
                       FROM profiles p WHERE p.id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') ORDER BY p.id'
                );
                $stmt->execute([$tenantId, ...$chunk]);
                yield from $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        };
        $this->records($package, 'data/people.jsonl', $rows());
    }

    /** What people open in a spreadsheet, the same tables the data feed has. */
    private function sheet(int $tenantId, FeedDataset $dataset, ExportPackage $package, string $language): void
    {
        $path = 'tables/' . $dataset->entitySet() . '.csv';
        $columns = array_values(array_filter($dataset->feedColumns(), static fn (FeedColumn $c): bool => $c->name !== 'deleted'));
        $count = 0;
        $package->add($path, function ($stream) use ($tenantId, $dataset, $columns, $language, &$count): void {
            // Without the mark, Excel reads Arabic as another alphabet.
            ExportPackage::put($stream, "\xEF\xBB\xBF");
            CsvCell::writeRow($stream, array_map(static fn (FeedColumn $c): string => $c->label($language), $columns));
            $yes = static fn (): bool => true;
            $query = new FeedQuery([new FeedFilter('deleted', 'eq', false)], false, self::PAGE);
            do {
                $page = $dataset->page($tenantId, 0, $yes, $yes, $query);
                foreach ($page->rows as $row) {
                    fputcsv($stream, array_map(static fn (FeedColumn $c): string => self::cell($c, $row[$c->name] ?? null), $columns), ',', '"', '', "\r\n");
                    $count++;
                }
                $this->alive();
                $query = $query->withAfter($page->next);
            } while ($page->next !== null);
        });
        if ($count === 0) {
            $package->drop($path);
        }
    }

    private static function cell(FeedColumn $column, mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        $text = is_scalar($value) ? (string) $value : '';

        // Only text can become a formula; a negative amount has to stay a number.
        return $column->type === FeedColumn::STRING ? CsvCell::safe($text) : $text;
    }

    /** @return array{0: int, 1: list<string>} how many are in it, and those that could not be read */
    private function files(int $tenantId, ExportPackage $package): array
    {
        $private = (string) WorkspaceData::privateRowSql('stored_files');
        $found = 0;
        $missing = [];
        $after = 0;
        $list = [];
        $stmt = $this->db->prepare(
            "SELECT t.id, t.kind, t.storage_key, t.content_type, t.byte_size, t.checksum_sha256, t.filename,
                    (SELECT COALESCE(NULLIF(d.number, ''), d.title) FROM document_artifacts a
                       JOIN documents d ON d.id = a.document_id AND d.tenant_id = a.tenant_id
                      WHERE a.stored_file_id = t.id AND a.tenant_id = t.tenant_id ORDER BY a.id LIMIT 1) AS document
               FROM stored_files t
              WHERE t.tenant_id = :t AND t.id > :after AND NOT ({$private})
              ORDER BY t.id LIMIT " . self::PAGE
        );
        do {
            $stmt->execute([':t' => $tenantId, ':after' => $after]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                $path = self::filePath($row);
                $written = $this->copy($tenantId, (string) $row['storage_key'], $path, $package, $row['checksum_sha256'] === null ? null : (string) $row['checksum_sha256']);
                $written ? $found++ : $missing[] = $path;
                $list[] = [$path, (string) $row['id'], (string) $row['kind'], (string) $row['filename'], (string) $row['content_type'], $written ? 'ok' : 'missing', $written ? $package->files()[$path]['sha256'] : ''];
            }
        } while (count($rows) === self::PAGE);

        // Logos and form banners are files without a record.
        $prefix = StorageKey::pluginPrefix($tenantId, 'branding');
        // The picture of a deleted form waits there to be deleted, and is counted with the rows left out.
        $leaving = $this->db->prepare('SELECT storage_key FROM stored_files WHERE tenant_id = :t AND kind = :kind AND unused_since IS NOT NULL');
        $leaving->execute([':t' => $tenantId, ':kind' => StoredFiles::FORM_BANNER]);
        foreach (array_diff($this->brandingKeys($prefix), $leaving->fetchAll(PDO::FETCH_COLUMN)) as $key) {
            $path = 'files/branding/' . ExportPackage::safeName(basename($key));
            $written = $this->copy($tenantId, $key, $path, $package, null);
            $written ? $found++ : $missing[] = $path;
            $list[] = [$path, '', 'branding', basename($key), '', $written ? 'ok' : 'missing', $written ? $package->files()[$path]['sha256'] : ''];
        }

        if ($list !== []) {
            $package->add('files/list.csv', static function ($stream) use ($list): void {
                ExportPackage::put($stream, "\xEF\xBB\xBF");
                CsvCell::writeRow($stream, ['path', 'stored_file_id', 'kind', 'name', 'type', 'state', 'sha256']);
                foreach ($list as $row) {
                    CsvCell::writeRow($stream, $row);
                }
            });
        }

        return [$found, $missing];
    }

    /** @return list<string> */
    private function brandingKeys(string $prefix): array
    {
        try {
            return $this->storage->list($prefix);
        } catch (StorageException $e) {
            ScrubbedErrorLog::write('[workspace-export] branding files could not be listed: ' . $e->getMessage());

            return [];
        }
    }

    /** @param array<string, mixed> $row */
    private static function filePath(array $row): string
    {
        $ending = strrchr((string) $row['storage_key'], '.') ?: '';
        if ($row['document'] !== null) {
            return 'documents/' . ExportPackage::safeName($row['id'] . ' ' . $row['document'] . $ending);
        }
        $name = ExportPackage::safeName((string) $row['filename']);

        return 'files/' . ExportPackage::safeName($row['id'] . ' ' . ($name !== '' ? $name : $row['kind'] . $ending));
    }

    private function copy(int $tenantId, string $key, string $path, ExportPackage $package, ?string $checksum): bool
    {
        try {
            if (StorageKey::tenantId($key) !== $tenantId) {
                throw new StorageException('The file is not under this workspace');
            }
            $written = $package->add($path, function ($stream) use ($key): void {
                $storage = $this->storage instanceof TenantRoutingStorageDriver ? $this->storage->placeOf($key) : $this->storage;
                if (!$storage->exists($key)) {
                    throw new StorageException('Key not found: ' . $key);
                }
                if (!$storage instanceof StreamingStorage) {
                    ExportPackage::put($stream, $storage->get($key));

                    return;
                }
                for ($offset = 0; ; $offset += self::CHUNK) {
                    $bytes = $storage->readRange($key, $offset, self::CHUNK);
                    ExportPackage::put($stream, $bytes);
                    $this->alive();
                    if (strlen($bytes) < self::CHUNK) {
                        return;
                    }
                }
            }, true);
        } catch (StorageException $e) {
            ScrubbedErrorLog::write('[workspace-export] ' . $e->getMessage());

            return false;
        }
        if ($checksum !== null && !hash_equals($checksum, $written['sha256'])) {
            $package->drop($path);
            ScrubbedErrorLog::write('[workspace-export] a stored file is not what was stored: ' . $key);

            return false;
        }

        return true;
    }

    /**
     * @param iterable<ExportPlugin> $plugins
     * @return array{0: list<string>, 1: list<array{en: string, ar: string}>} the plugins whose data is missing, and what the others leave out
     */
    private function plugins(int $tenantId, ExportPackage $package, iterable $plugins): array
    {
        $missing = [];
        $notes = [];
        foreach ($plugins as $plugin) {
            $this->alive();
            if ($plugin->part === null) {
                $missing[] = $plugin->name;
                continue;
            }
            $writer = new PluginExportWriter($package, $plugin->slug);
            try {
                $plugin->part->exportWorkspace($tenantId, $writer);
            } catch (\Throwable $e) {
                $writer->undo();
                $missing[] = $plugin->name;
                ScrubbedErrorLog::write('[workspace-export] ' . $plugin->name . ' failed: ' . $e->getMessage());
                continue;
            }
            $this->counts += $writer->counts();
            foreach ($writer->leftOuts() as $note) {
                $notes[] = ['en' => $plugin->name . ': ' . $note['en'], 'ar' => $plugin->name . ': ' . $note['ar']];
            }
        }

        return [$missing, $notes];
    }

    /** @param array<string, mixed> $workspace */
    private function manifest(array $workspace, ExportPackage $package, ExportResult $result): string
    {
        return json_encode([
            'format' => 1,
            'workspace' => ['id' => (int) $workspace['id'], 'name' => $workspace['name'], 'handle' => $workspace['slug']],
            'made_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'core_version' => CoreVersion::VERSION,
            'complete' => $result->isComplete(),
            'missing' => ['files' => $result->missingFiles, 'plugins' => $result->missingPlugins],
            'left_out' => array_filter($this->leftOut),
            'records' => array_filter($this->counts),
            'files' => $package->files(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    private function count(string $sql, int $tenantId): int
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':t' => $tenantId]);

        return (int) $stmt->fetchColumn();
    }

    /** One view of the table from its first page to its last. */
    private function inSnapshot(\Closure $read): void
    {
        $this->db->beginTransaction();
        try {
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }
            $read();
        } finally {
            // Nothing was written.
            $this->db->rollBack();
        }
    }

    private function alive(): void
    {
        // Not while a table is read: that transaction only reads.
        if ($this->stillWorking !== null && !$this->db->inTransaction()) {
            ($this->stillWorking)();
        }
    }
}
