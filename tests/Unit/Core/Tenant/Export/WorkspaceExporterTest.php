<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenant\Export;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\FullWorkspaces;
use Whity\Core\Tenant\Export\ExportPackage;
use Whity\Core\Tenant\Export\ExportPlugin;
use Whity\Core\Tenant\Export\ExportResult;
use Whity\Core\Tenant\Export\WorkspaceExporter;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Core\Tenant\WorkspaceExportColumns;
use Whity\Sdk\Contribute\WorkspaceExportPart;
use Whity\Sdk\Workspace\ExportWriter;
use Whity\Storage\LocalStorageDriver;
use ZipArchive;

/**
 * "Download everything" (WHIT-1367): two workspaces with a row in every table,
 * and the copy of one holds all of it and nothing of the other's.
 */
final class WorkspaceExporterTest extends TestCase
{
    private const OURS = 9000001;
    private const THEIRS = 9000002;

    /** Values that let the owner read what the filler would make private. */
    private const READABLE = [
        'conversations' => ['kind' => 'team'],
        'chats' => ['type' => 'channel', 'visibility' => 'public'],
        'document_sources' => ['scope' => 'tenant'],
        'saved_blocks' => ['sharing' => 'workspace'],
        'tenant_settings' => ['setting_key' => 'crm.own_deals_only'],
    ];

    private PDO $pdo;
    private string $root;
    private string|false $errorLogBefore = false;
    private LocalStorageDriver $storage;
    private ?ExportPackage $package = null;

    /** @var array<string, string> path in the ZIP => contents */
    private array $zip = [];

    protected function setUp(): void
    {
        $this->pdo = FullWorkspaces::emptyDatabase() ?? self::markTestSkipped('The filler rows are for SQLite');
        $this->root = sys_get_temp_dir() . '/export-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        // The exporter logs each file or plugin it leaves out. On the command
        // line that goes to STDERR, and Infection stops the whole run at the
        // first byte there (WHIT-1850).
        $this->errorLogBefore = ini_set('error_log', $this->root . '/error.log');
        $this->storage = new LocalStorageDriver($this->root . '/storage');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLogBefore === false ? '' : $this->errorLogBefore);
        $this->package?->discard();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testACopyHoldsEverythingOfOneWorkspaceAndNothingOfTheOther(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $this->fill(self::THEIRS, self::READABLE);
        $this->storage->put('tenants/' . self::OURS . '/branding/logo.png', 'OUR-LOGO');
        $this->storage->put('tenants/' . self::THEIRS . '/branding/logo.png', 'W9000002-LOGO');

        $result = $this->export();

        self::assertTrue($result->isComplete());
        $all = implode("\n", [...array_keys($this->zip), ...$this->zip]);
        self::assertStringNotContainsString('W' . self::THEIRS, $all, 'Something of the other workspace is in the copy.');
        self::assertStringNotContainsString('SECRET', $all, 'A withheld column is in the copy.');

        foreach (WorkspaceExportColumns::tables() as $table) {
            $lines = $this->lines("data/{$table}.jsonl");
            self::assertCount(1, $lines, "{$table} has one row in this workspace.");
            self::assertSame(WorkspaceExportColumns::of($table), array_keys($lines[0]), $table);
        }
        foreach (array_keys(WorkspaceData::notExported()) as $table) {
            self::assertStringNotContainsString('W' . self::OURS . "-{$table}-", $all, "{$table} is left out.");
        }
        self::assertSame('OUR-LOGO', $this->zip['files/branding/logo.png']);
    }

    public function testTheManifestCountsWhatIsThere(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $result = $this->export();

        $manifest = json_decode($this->zip['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['id' => self::OURS, 'name' => 'W9000001-tenants-name', 'handle' => 'W9000001-tenants-slug'], $manifest['workspace']);
        self::assertTrue($manifest['complete']);
        self::assertSame($result->records, array_sum($manifest['records']));
        foreach ($manifest['records'] as $path => $count) {
            self::assertCount($count, $this->lines($path), $path);
        }
        $named = array_diff(array_keys($this->zip), ['manifest.json']);
        self::assertEqualsCanonicalizing($named, array_keys($manifest['files']));
        foreach ($manifest['files'] as $path => $file) {
            self::assertSame(['bytes' => strlen($this->zip[$path]), 'sha256' => hash('sha256', $this->zip[$path])], $file, $path);
        }
    }

    public function testWhatTheOwnerCannotReadIsLeftOutAndCounted(): void
    {
        $this->fill(self::OURS, [
            'conversations' => ['kind' => 'team'],
            'chats' => ['type' => 'direct'],
            'document_sources' => ['scope' => 'personal'],
            'saved_blocks' => ['sharing' => 'me'],
            'calendar_events' => ['kind' => 'external'],
            'form_uploads' => ['submission_id' => null],
            'tenant_settings' => ['setting_key' => 'taskaat.refresh_token'],
        ]);
        $this->export();

        foreach (WorkspaceData::withPrivateRows() as $table) {
            self::assertArrayNotHasKey("data/{$table}.jsonl", $this->zip);
        }
        self::assertArrayNotHasKey('data/tenant_settings.jsonl', $this->zip);
        $left = json_decode($this->zip['manifest.json'], true)['left_out'];
        self::assertSame(1, $left['messages']);
        self::assertSame(1, $left['route_opinion_notes']);
        self::assertSame(1, $left['route_question_messages']);
        self::assertStringContainsString('- Messages in private chats: 1.', $this->zip['README.txt']);
        self::assertStringContainsString("- Reviewers' private notes: 1.", $this->zip['README.txt']);
        self::assertStringContainsString('- رسائل في محادثات خاصة: 1.', $this->zip['README.txt']);
        $files = array_filter(array_keys($this->zip), static fn (string $p): bool => str_starts_with($p, 'files/') || str_starts_with($p, 'documents/'));
        self::assertSame([], $files);
    }

    /** What is left of a deleted document or form is not in the copy, and counted; a file in use is. */
    public function testAFileOfADeletedDocumentOrFormIsLeftOutAndCounted(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $insert = $this->pdo->prepare("INSERT INTO stored_files (id, tenant_id, kind, storage_key, content_type, byte_size, filename) VALUES (?, ?, ?, ?, 'application/pdf', 5, ?)");
        foreach (['document_source', 'form_upload', 'document_source'] as $i => $kind) {
            $key = 'tenants/' . self::OURS . "/files/more-{$i}.pdf";
            $this->storage->put($key, "MORE-{$i}");
            $insert->execute([101 + $i, self::OURS, $kind, $key, "more-{$i}.pdf"]);
        }
        $this->pdo->exec('UPDATE acc_invoices SET receipt_stored_file_id = 103');
        $this->export();

        $all = implode("\n", [...array_keys($this->zip), ...$this->zip]);
        self::assertStringNotContainsString('MORE-0', $all);
        self::assertStringNotContainsString('more-0', $all);
        self::assertStringNotContainsString('MORE-1', $all);
        self::assertStringNotContainsString('more-1', $all);
        self::assertSame('MORE-2', $this->zip['files/103 more-2.pdf'], 'a receipt still points at it');
        self::assertCount(2, $this->lines('data/stored_files.jsonl'));
        self::assertSame(2, json_decode($this->zip['manifest.json'], true)['left_out']['stored_files']);
    }

    /** Only how many messages there are. Not what was reported, and not the words or files of a message taken back, which stay 30 days (WHIT-1744). */
    public function testNothingOfAPrivateChatIsInACopy(): void
    {
        $this->fill(self::OURS, [
            'conversations' => ['kind' => 'private'],
            'messages' => ['body_text' => 'WHAT WAS SAID', 'deleted_at' => '2026-12-20 10:00:00'],
            'form_uploads' => ['submission_id' => null],
            'document_sources' => ['scope' => 'personal'],
        ] + self::READABLE);
        $this->export();

        foreach (array_keys($this->zip) as $path) {
            self::assertStringNotContainsString('private_chat', $path);
        }
        $everything = implode("\n", $this->zip);
        foreach (['WHAT WAS SAID', 'W9000001-private_chat', 'FILE of W9000001'] as $words) {
            self::assertStringNotContainsString($words, $everything);
        }
        self::assertStringContainsString('- Messages in private chats: 1.', $this->zip['README.txt']);
        foreach (['private_chat_kept_words', 'private_chat_reports', 'private_chat_report_lines'] as $table) {
            $rows = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE tenant_id = ?");
            $rows->execute([self::OURS]);
            self::assertSame(1, (int) $rows->fetchColumn(), $table);
        }
    }

    public function testPeopleAreNamedAndOnlyOursHaveAnAddress(): void
    {
        $this->fill(self::OURS, self::READABLE);
        // Somebody who made something here and isn't in the workspace any more, and a stranger.
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash) VALUES (7, 'Lina Left', 'HASH'), (8, 'Sam Stranger', 'HASH')");
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, is_primary) VALUES (7, 'lina@example.com', 1), (8, 'sam@example.com', 1)");
        $this->pdo->exec('UPDATE contacts SET created_by_profile_id = 7');
        $this->export();

        self::assertSame([
            ['id' => 7, 'name' => 'Lina Left', 'email' => null],
            ['id' => self::OURS, 'name' => 'W9000001-profiles-display_name', 'email' => 'W9000001-profile_emails-email'],
        ], $this->lines('data/people.jsonl'));
    }

    public function testAFileThatIsGoneOrChangedIsNamedAsMissing(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $this->storage->put('tenants/' . self::OURS . '/files/a.pdf', 'NOT WHAT WAS STORED');
        $this->assertFileIsMissing();
        self::assertStringContainsString('[workspace-export] a stored file is not what was stored', $this->logged());
        $this->storage->delete('tenants/' . self::OURS . '/files/a.pdf');
        $this->assertFileIsMissing();
        // A row that points into another workspace gets nothing from there.
        $this->storage->put('tenants/' . self::THEIRS . '/files/a.pdf', 'FILE');
        $this->pdo->exec("UPDATE stored_files SET storage_key = 'tenants/" . self::THEIRS . "/files/a.pdf'");
        $this->assertFileIsMissing();
    }

    /** The checksum fits, so the workspace in the key is all that keeps it out. */
    public function testAFileOfAnotherWorkspaceIsNeverCopiedEvenWhenTheChecksumMatches(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $theirs = 'tenants/' . self::THEIRS . '/files/a.pdf';
        $this->storage->put($theirs, 'FILE of THEIRS');
        $this->pdo->prepare('UPDATE stored_files SET storage_key = ?, checksum_sha256 = ?')->execute([$theirs, hash('sha256', 'FILE of THEIRS')]);
        $result = $this->export();

        self::assertCount(1, $result->missingFiles);
        self::assertStringNotContainsString('FILE of THEIRS', implode($this->zip));
        self::assertStringContainsString('[workspace-export] The file is not under this workspace', $this->logged());
    }

    public function testTheListOfFilesSaysWhatEachOneIs(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $this->storage->put('tenants/' . self::OURS . '/branding/logo.png', 'OUR-LOGO');
        $id = self::OURS;
        $issued = "documents/{$id} W{$id}-documents-number.pdf";

        self::assertSame(2, $this->export()->files);
        self::assertSame("FILE of W{$id}", $this->zip[$issued]);
        self::assertSame([
            ['path', 'stored_file_id', 'kind', 'name', 'type', 'state', 'sha256'],
            [$issued, (string) $id, "W{$id}-stored_files-kind", "W{$id}-stored_files-filename", "W{$id}-stored_files-content_type", 'ok', hash('sha256', "FILE of W{$id}")],
            ['files/branding/logo.png', '', 'branding', 'logo.png', '', 'ok', hash('sha256', 'OUR-LOGO')],
        ], $this->sheet('files/list.csv'));

        // A file no document was made into keeps its own name.
        $this->pdo->exec('DELETE FROM document_artifacts');
        $this->pdo->exec("UPDATE stored_files SET filename = 'price:list.pdf'");
        $this->export();
        self::assertArrayHasKey("files/{$id} price list.pdf", $this->zip);
    }

    public function testATableOpensInASpreadsheet(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $this->fill(self::THEIRS, self::READABLE);
        $this->pdo->exec("UPDATE contacts SET name = '=1+1', is_customer = 1, archived_at = NULL");
        $insert = $this->pdo->prepare("INSERT INTO contacts (id, tenant_id, name, kind) VALUES (?, ?, ?, 'person')");
        for ($i = 1; $i <= 600; $i++) {
            $insert->execute([$i, self::OURS, 'contact ' . $i]);
        }
        $this->export();

        $rows = $this->sheet('tables/Contacts.csv');
        self::assertSame(['Contact', 'Name', 'Kind (person or company)', 'Customer'], array_slice($rows[0], 0, 4));
        self::assertNotContains('Deleted', $rows[0]);
        $rows = array_column(array_slice($rows, 1), null, 0);
        self::assertCount(601, $rows, 'Every contact of ours once, over more than one page.');
        self::assertSame(["'=1+1", 'true', 'false'], [$rows[self::OURS][1], $rows[self::OURS][3], $rows[self::OURS][14]]);
        self::assertSame('contact 600', $rows[600][1]);

        // Nothing to show is no sheet at all.
        $this->pdo->exec('DELETE FROM contacts');
        $this->export();
        self::assertArrayNotHasKey('tables/Contacts.csv', $this->zip);
    }

    public function testALongExportIsSeenToBeAlive(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $calls = 0;
        $this->export([new ExportPlugin('Silent', 'silent', null)], function () use (&$calls): void {
            self::assertFalse($this->pdo->inTransaction(), 'That transaction only reads.');
            $calls++;
        });

        self::assertGreaterThan(5, $calls);
    }

    public function testEachPluginHasItsOwnFolderAndAFailureIsNamed(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $good = self::part(static function (int $tenantId, ExportWriter $export): void {
            $export->records('orders', [['id' => 1, 'for' => $tenantId], ['id' => 2, 'for' => $tenantId]]);
            $export->leftOut('Card numbers', 'أرقام البطاقات');
        });
        $bad = self::part(static function (int $tenantId, ExportWriter $export): void {
            $export->file('half.txt', 'half');
            throw new \RuntimeException('no');
        });
        $climbs = self::part(static fn (int $tenantId, ExportWriter $export) => $export->file('../../README.txt', 'mine'));

        $result = $this->export([
            new ExportPlugin('Orders', 'orders', $good),
            new ExportPlugin('Broken', 'broken', $bad),
            new ExportPlugin('Climber', 'climber', $climbs),
            new ExportPlugin('Silent', 'silent', null),
            new ExportPlugin('Last', 'last', self::part(static fn (int $tenantId, ExportWriter $export) => $export->file('note.txt', 'still here'))),
        ]);

        self::assertSame('still here', $this->zip['plugins/last/note.txt']);
        $manifest = json_decode($this->zip['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $manifest['format']);
        self::assertFalse($manifest['complete']);
        self::assertSame(['files' => [], 'plugins' => ['Broken', 'Climber', 'Silent']], $manifest['missing']);
        self::assertSame(2, $manifest['records']['plugins/orders/orders.jsonl']);
        self::assertSame(1, $manifest['records']['data/workspace.jsonl']);
        self::assertStringContainsString('- Orders: أرقام البطاقات', $this->zip['README.txt']);
        self::assertFalse($result->isComplete());
        self::assertSame(['Broken', 'Climber', 'Silent'], $result->missingPlugins);
        self::assertStringContainsString('[workspace-export] Broken failed: no', $this->logged());
        self::assertSame("{\"id\":1,\"for\":9000001}\n{\"id\":2,\"for\":9000001}\n", $this->zip['plugins/orders/orders.jsonl']);
        self::assertArrayNotHasKey('plugins/broken/half.txt', $this->zip);
        self::assertStringContainsString('THIS COPY IS NOT COMPLETE', $this->zip['README.txt']);
        self::assertStringContainsString('- Orders: Card numbers', $this->zip['README.txt']);
        self::assertStringContainsString('- Silent: its data is not included.', $this->zip['README.txt']);
    }

    public function testALongTableIsReadInPages(): void
    {
        $this->fill(self::OURS, self::READABLE);
        $insert = $this->pdo->prepare('INSERT INTO tags (id, tenant_id, group_id, name) VALUES (?, ?, 9000001, ?)');
        for ($i = 1; $i <= 1100; $i++) {
            $insert->execute([$i, self::OURS, 'tag ' . $i]);
        }
        $this->export();

        self::assertCount(1101, array_unique(array_column($this->lines('data/tags.jsonl'), 'name')));
    }

    private function logged(): string
    {
        return (string) file_get_contents($this->root . '/error.log');
    }

    private function assertFileIsMissing(): void
    {
        $result = $this->export();
        self::assertCount(1, $result->missingFiles);
        self::assertStringNotContainsString('NOT WHAT WAS STORED', implode($this->zip));
        self::assertStringContainsString('missing', $this->zip['files/list.csv']);
        self::assertStringContainsString('1 files could not be read', $this->zip['README.txt']);
    }

    /** @param array<string, array<string, int|string|null>> $values */
    private function fill(int $tenantId, array $values): void
    {
        $key = "tenants/{$tenantId}/files/a.pdf";
        $this->storage->put($key, 'FILE of W' . $tenantId);
        FullWorkspaces::fill($this->pdo, $tenantId, array_replace([
            'stored_files' => ['storage_key' => $key, 'checksum_sha256' => hash('sha256', 'FILE of W' . $tenantId)],
        ], $values));
    }

    /** @return list<list<string>> */
    private function sheet(string $path): array
    {
        self::assertArrayHasKey($path, $this->zip);
        self::assertStringStartsWith("\xEF\xBB\xBF", $this->zip[$path], 'Without the mark, Excel reads Arabic as another alphabet.');

        return array_map(
            static fn (string $line): array => array_map(strval(...), str_getcsv($line, ',', '"', '')),
            explode("\r\n", rtrim(substr($this->zip[$path], 3), "\r\n")),
        );
    }

    /** @param list<ExportPlugin> $plugins */
    private function export(array $plugins = [], ?\Closure $stillWorking = null): ExportResult
    {
        $this->package?->discard();
        $this->package = new ExportPackage($this->root);
        $result = (new WorkspaceExporter($this->pdo, $this->storage, $stillWorking))->write(self::OURS, $this->package, $plugins, 'en');
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->package->pack()));
        $this->zip = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->zip[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function lines(string $path): array
    {
        self::assertArrayHasKey($path, $this->zip);

        return array_map(static fn (string $l): array => json_decode($l, true, 512, JSON_THROW_ON_ERROR), array_values(array_filter(explode("\n", $this->zip[$path]))));
    }

    /** @param \Closure(int, ExportWriter): mixed $write */
    private static function part(\Closure $write): WorkspaceExportPart
    {
        return new class ($write) implements WorkspaceExportPart {
            public function __construct(private readonly \Closure $write)
            {
            }

            public function exportWorkspace(int $tenantId, ExportWriter $export): void
            {
                ($this->write)($tenantId, $export);
            }
        };
    }
}
