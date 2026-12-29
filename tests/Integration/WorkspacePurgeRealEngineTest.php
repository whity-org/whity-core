<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\CutPdo;
use Tests\Support\FullWorkspaces;
use Psr\Log\NullLogger;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Queue\StoppedJobWords;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\CoreTables;
use Whity\Core\Tenant\Deletion\DeletedWorkspaces;
use Whity\Core\Tenant\Deletion\DeletionProgress;
use Whity\Core\Tenant\Deletion\PurgeRefused;
use Whity\Core\Tenant\Deletion\PurgeResult;
use Whity\Core\Tenant\Deletion\PurgeTables;
use Whity\Core\Tenant\Deletion\WorkspaceDeletion;
use Whity\Core\Tenant\Deletion\WorkspacePurge;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Tenant\PluginTablesInterface;
use Whity\Storage\LocalStorageDriver;
use Whity\Storage\StorageDriverInterface;

/**
 * Deleting a workspace (WHIT-1368): one with a row in EVERY table beside
 * another with the same, with foreign keys and triggers on. Afterwards nothing
 * is left of the first, and not one byte of the other has changed.
 *
 * The numbers start with the same digits on purpose: 4 must never mean 42.
 */
final class WorkspacePurgeRealEngineTest extends TestCase
{
    private const GONE = 9_000_001;
    private const STAYS = 90_000_011;

    /** Written to while a workspace is deleted; what is in them for others is not touched. */
    private const LOGS = ['audit_log', 'audit_log_seals', 'audit_log_chain', 'domain_events', 'event_outbox', 'revoked_tokens'];

    private PDO $pdo;
    private string $root;
    private LocalStorageDriver $files;
    private HookManager $hooks;

    /** @var list<string> */
    private array $described = [];

    /** @var list<array{0: int, 1: PurgeResult}> */
    private array $alerts = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = FullWorkspaces::database();
        $this->root = sys_get_temp_dir() . '/purge-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->files = new LocalStorageDriver($this->root);
        $this->hooks = new HookManager();
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testEverythingOfOneWorkspaceGoesAndNothingOfTheOther(): void
    {
        $this->fillBoth();
        $before = $this->others();
        $tables = $this->tables();
        foreach ($tables as $table) {
            self::assertGreaterThan(0, $this->rowsOf($table, self::GONE), "{$table} had a row to begin with, or this proves nothing about it.");
        }

        self::assertSame(PurgeResult::DELETED, $this->purge()->run(self::GONE)->state, $this->reasons());

        $this->assertNothingLeft($tables);
        self::assertSame($before, $this->others());
        self::assertSame('THEIRS', $this->files->get('tenants/' . self::STAYS . '/documents/a.pdf'));

        $row = $this->row('SELECT name, slug, branding_host, lifecycle, deletion_progress FROM tenants WHERE id = ' . self::GONE);
        self::assertSame(['name' => 'Deleted workspace ' . self::GONE, 'slug' => null, 'branding_host' => null, 'lifecycle' => 'deleted', 'deletion_progress' => null], $row);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM profiles WHERE id = ' . self::GONE), "A person's account is theirs.");
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM tenant_handle_history WHERE handle = 'northwind' AND held_until > '" . gmdate('Y-m-d H:i:s') . "'"));
    }

    /** What was reported, and the words and files of messages taken back, stay 30 days in a private chat (WHIT-1744). Not in a workspace that is gone. */
    public function testPrivateChatsGoWithTheirReportsAndWhatWasTakenBack(): void
    {
        $private = ['conversations' => ['kind' => 'private'], 'messages' => ['deleted_at' => '2026-12-20 10:00:00']];
        $this->fillBoth($private, $private);
        foreach ([self::GONE, self::STAYS] as $id) {
            $this->files->put("tenants/{$id}/chat/taken-back.jpg", 'PICTURE');
        }
        self::assertSame(PurgeResult::DELETED, $this->purge()->run(self::GONE)->state, $this->reasons());

        $tables = array_values(preg_grep('/^private_chat/', $this->tables()) ?: []);
        self::assertGreaterThanOrEqual(8, count($tables));
        foreach ([...$tables, 'conversations', 'messages', 'chat_attachments'] as $table) {
            self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM {$table} WHERE tenant_id = " . self::GONE), $table);
            self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM {$table} WHERE tenant_id = " . self::STAYS), $table);
        }
        self::assertSame([], $this->files->list('tenants/' . self::GONE . '/'));
        self::assertTrue($this->files->exists('tenants/' . self::STAYS . '/chat/taken-back.jpg'));
    }

    public function testItCanStopAfterEveryStepAndCarryOn(): void
    {
        $this->fillBoth();
        $before = $this->others();
        $tables = $this->tables();
        $runs = 0;
        do {
            // A new process each time, with no time left as soon as something went.
            $state = $this->purge()->run(self::GONE, 0)->state;
            self::assertLessThan(1000, ++$runs, 'It gets no further.');
        } while ($state === PurgeResult::WORKING);

        self::assertSame(PurgeResult::DELETED, $state, $this->reasons());
        self::assertGreaterThan(100, $runs, 'It did stop in between.');
        $this->assertNothingLeft($tables);
        self::assertSame($before, $this->others());
    }

    /**
     * WHIT-2033: the worker is killed in the middle. The operator reads what is
     * gone and what is left, and running it again finishes it: nothing of the
     * other workspace changes, and it is written down once.
     */
    #[DataProvider('cutOffPlaces')]
    public function testCutOffInTheMiddleItSaysWhatIsLeftAndFinishes(string $place, bool $begun, bool $rowsGone, bool $filesGone, bool $over = false): void
    {
        $this->fillBoth(['tenants' => ['name' => 'Example Bakery']]);
        for ($i = 0; $i < 60; $i++) {
            $this->files->put('tenants/' . self::GONE . "/documents/more/{$i}.pdf", 'OURS');
        }
        $before = $this->others();
        $tables = $this->tables();
        $purge = fn (PDO $pdo, StorageDriverInterface $files): WorkspacePurge => new WorkspacePurge($pdo, $files, fn (): array => $this->described, $this->hooks, new AuditLogger($pdo, new NullLogger()), null, 0);
        $noted = fn (string $action): int => $this->scalar("SELECT COUNT(*) FROM audit_log WHERE action = '{$action}'");

        $pdo = new CutPdo($this->pdo);
        $files = $this->files;
        $deletes = $commits = 0;
        $cut = static function (): void {
            \Fiber::suspend();
        };
        if ($place === 'files') {
            $files = $this->createStub(StorageDriverInterface::class);
            $files->method('list')->willReturnCallback($this->files->list(...));
            $files->method('exists')->willReturnCallback($this->files->exists(...));
            $files->method('get')->willReturnCallback($this->files->get(...));
            $files->method('put')->willReturnCallback($this->files->put(...));
            $files->method('delete')->willReturnCallback(function (string $key) use (&$deletes, $cut): void {
                $this->files->delete($key);
                if (++$deletes === 45) {
                    $cut();
                }
            });
        } elseif ($place === 'rows, before they are kept') {
            $pdo->after = static function (string $sql) use (&$deletes, $cut): void {
                if (str_starts_with($sql, 'DELETE') && str_contains($sql, 'LIMIT') && ++$deletes === 150) {
                    $cut();
                }
            };
        } elseif ($place === 'between two tables') {
            $pdo->after = static function (string $sql) use (&$commits, $cut): void {
                if ($sql === 'COMMIT' && ++$commits === 200) {
                    $cut();
                }
            };
        } else {
            $when = str_starts_with($place, 'before') ? 'before' : 'after';
            $state = str_contains($place, 'last') ? 'deleted' : 'purging';
            $pdo->{$when} = function (string $sql) use ($cut, $state): void {
                // Read on the same connection: the state it is about to keep, or has kept.
                if ($sql === 'COMMIT' && $this->row('SELECT lifecycle FROM tenants WHERE id = ' . self::GONE)['lifecycle'] === $state) {
                    $cut();
                }
            };
        }

        $worker = new \Fiber(static fn (): PurgeResult => $purge($pdo, $files)->run(self::GONE));
        $worker->start();
        self::assertTrue($worker->isSuspended(), 'cut off: ' . $place);
        unset($worker);
        gc_collect_cycles();
        $pdo->killed();
        $files = $this->files;

        $again = $purge($this->pdo, $files);
        $line = $again->soFar();
        if ($over) {
            self::assertSame([], $line);
            self::assertSame('It has been finished since. Nothing is left to delete.', StoppedJobWords::deletions($line)['en']);
        } else {
            self::assertSame(['Example Bakery'], array_column($line, 'name'));
            self::assertSame([$begun, $rowsGone, $filesGone], [$line[0]['begun'], $line[0]['rows'] > 0, $line[0]['files'] > 0]);
            $listed = in_array($place, ['before it begins', 'just begun'], true) ? null : count($files->list('tenants/' . self::GONE . '/'));
            $listed === null ? self::assertNull($line[0]['files_left']) : self::assertGreaterThanOrEqual($listed, $line[0]['files_left']);
            self::assertSame($begun ? array_sum($again->preview(self::GONE)['rows']) : null, $line[0]['rows_left']);
            foreach (StoppedJobWords::deletions($line) as $says) {
                self::assertStringContainsString('Example Bakery', $says);
                self::assertSame($begun, str_contains($says, (string) ($line[0]['rows_left'] ?? 'nobody counted')));
            }
            self::assertSame($begun ? 1 : 0, $noted('workspace.purge_started'));
            if ($place === 'files') {
                self::assertSame([40, $listed + 5], [$line[0]['files'], $line[0]['files_left']], 'both noted every 20 files');
            }
            $gone = DeletionProgress::of($this->pdo, self::GONE)->rows;
            self::assertSame(PurgeResult::DELETED, $again->run(self::GONE)->state);
            $total = json_decode((string) $this->row("SELECT metadata FROM audit_log WHERE action = 'workspace.deleted'")['metadata'], true)['rows'];
            // The log leaves out tables whose name sounds like a secret.
            foreach (array_intersect_key($gone, $total) as $table => $rows) {
                self::assertGreaterThanOrEqual($rows, $total[$table], "{$table}: what went before the cut is counted too");
            }
        }

        $this->assertNothingLeft($tables);
        self::assertSame($before, $this->others());
        self::assertSame('THEIRS', $files->get('tenants/' . self::STAYS . '/documents/a.pdf'));
        self::assertSame([1, 1], [$noted('workspace.purge_started'), $noted('workspace.deleted')], 'written down once, whatever was cut off');
        self::assertSame([], $again->due());
    }

    /** A log line that can't be written undoes the step, so nothing goes on as if the step had been kept. */
    #[DataProvider('stepsWithALine')]
    public function testAStepWhoseLogLineFailsIsNotTakenAsDone(string $line, string $stays, string $state): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Only PostgreSQL gives up the whole transaction.');
        }
        $this->fillBoth();
        $audit = new AuditLogger($this->pdo, new NullLogger());
        $purge = fn (): WorkspacePurge => new WorkspacePurge($this->pdo, $this->files, static fn (): array => [], $this->hooks, $audit, lookAgain: 0);
        $lines = fn (): int => $this->scalar("SELECT COUNT(*) FROM audit_log WHERE action = '{$line}'");
        $this->pdo->exec("ALTER TABLE audit_log ADD CONSTRAINT no_such_line CHECK (action <> '{$line}') NOT VALID");

        $result = $purge()->run(self::GONE);

        self::assertSame($state, $result->state, implode(' ', $result->reasons));
        self::assertSame($stays, $this->row('SELECT lifecycle FROM tenants WHERE id = ' . self::GONE)['lifecycle']);
        self::assertSame(0, $lines());
        if ($stays === 'closing') {
            self::assertSame('OURS', $this->files->get('tenants/' . self::GONE . '/documents/a.pdf'), 'not one file goes');
            self::assertGreaterThan(0, $this->rowsOf('memberships', self::GONE));
        }

        $this->pdo->exec('ALTER TABLE audit_log DROP CONSTRAINT no_such_line');
        self::assertSame(PurgeResult::DELETED, $purge()->run(self::GONE)->state);
        self::assertSame(1, $lines(), 'once it can be written, the step is done and noted once');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function stepsWithALine(): iterable
    {
        yield 'as it begins' => ['workspace.purge_started', 'closing', PurgeResult::HELD];
        yield 'as it ends' => ['workspace.deleted', 'purging', PurgeResult::STUCK];
    }

    /** WHIT-2033: the page with the stopped jobs stays quick, however large the workspace is and however slow its storage. */
    public function testHowFarItIsTakesAFewSecondsAtMost(): void
    {
        $this->fillBoth(['tenants' => ['name' => 'Example Bakery']]);
        $asked = 0;
        $slow = $this->createStub(StorageDriverInterface::class);
        $slow->method('list')->willReturnCallback(static function () use (&$asked): array {
            $asked++;

            return [];
        });
        $progress = new DeletionProgress();
        $progress->rows = ['kpis' => 7];
        $progress->files = 1_000_000;
        $progress->filesLeft = 3_000_000;
        $this->pdo->exec("UPDATE tenants SET lifecycle = 'purging', deletion_purge_at = '2026-12-01 08:00:00' WHERE id = " . self::GONE);
        $progress->save($this->pdo, self::GONE);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            // Counting it never ends: another connection holds the table.
            $here = $this->row('SELECT current_schema() AS place, current_database() AS base');
            $schema = (string) $here['place'];
            $other = new PDO(
                // Each test has a database of its own.
                (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $here['base'], (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN'))),
                (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity'),
                (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: ''),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $other->beginTransaction();
            $other->exec("LOCK TABLE \"{$schema}\".kpis IN ACCESS EXCLUSIVE MODE");
        }
        $purge = new WorkspacePurge($this->pdo, $slow, fn (): array => $this->described, $this->hooks);

        $from = microtime(true);
        $line = $purge->soFar($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? 2000 : 0);
        self::assertLessThan(5, microtime(true) - $from);
        self::assertSame(0, $asked, 'the storage is not asked');
        self::assertSame(['Example Bakery', true, 7, 1_000_000, null, 3_000_000], array_values($line[0]));
        self::assertFalse($this->pdo->inTransaction());
        $other = null;
        $says = StoppedJobWords::deletions($line);
        self::assertStringContainsString('records deleted: 7, files deleted: at least 1000000. Still there: records: too many to count here, files: at most 3000000.', $says['en']);
        self::assertStringContainsString('أكثر من أن تُعد هنا', $says['ar']);
    }

    /** @return iterable<string, array{0: string, 1: bool, 2: bool, 3: bool, 4?: bool}> place, begun, rows gone, files gone, all over */
    public static function cutOffPlaces(): iterable
    {
        yield 'before it begins' => ['before it begins', false, false, false];
        yield 'just begun' => ['just begun', true, false, false];
        yield 'in the middle of the files' => ['files', true, false, true];
        yield 'in the middle of the rows' => ['rows, before they are kept', true, true, true];
        yield 'between two tables' => ['between two tables', true, true, true];
        yield 'before the last step is kept' => ['before the last step is kept', true, true, true];
        yield 'after the last step' => ['after the last step', true, true, true, true];
    }

    public function testItLooksAgainAnHourLater(): void
    {
        $this->fillBoth();
        self::assertSame(PurgeResult::CHECKING, $this->purge(3600)->run(self::GONE)->state, $this->reasons());
        self::assertSame(PurgeResult::CHECKING, $this->purge(3600)->run(self::GONE)->state);

        // A worker that was still writing.
        FullWorkspaces::loose($this->pdo);
        FullWorkspaces::insert($this->pdo, 'kpis', self::GONE, []);
        FullWorkspaces::strict($this->pdo);
        $progress = json_decode((string) $this->row('SELECT deletion_progress FROM tenants WHERE id = ' . self::GONE)['deletion_progress'], true);
        $progress['cleanAt'] -= 3601;
        $this->pdo->prepare('UPDATE tenants SET deletion_progress = ? WHERE id = ?')->execute([json_encode($progress), self::GONE]);

        self::assertSame(PurgeResult::CHECKING, $this->purge(3600)->run(self::GONE)->state, 'The hour starts again.');
        self::assertSame(0, $this->rowsOf('kpis', self::GONE));
    }

    public function testRowsElsewhereThatNameItLoseTheLinkOrSayDeleted(): void
    {
        $gone = self::GONE;
        $stays = self::STAYS;
        $this->fillBoth([], [
            'chat_participants' => ['from_tenant_id' => $gone],
            'loy_entries' => ['funded_by_tenant_id' => $gone],
            'referral_attributions' => ['funded_by_tenant_id' => $gone],
        ]);

        self::assertSame(PurgeResult::DELETED, $this->purge()->run($gone)->state, $this->reasons());

        self::assertSame($gone, $this->scalar("SELECT from_tenant_id FROM chat_participants WHERE tenant_id = {$stays}"), 'It reads as "Deleted workspace".');
        self::assertSame(['funded_by_tenant_id' => null], $this->row("SELECT funded_by_tenant_id FROM loy_entries WHERE tenant_id = {$stays}"));
        self::assertSame(['funded_by_tenant_id' => null], $this->row("SELECT funded_by_tenant_id FROM referral_attributions WHERE tenant_id = {$stays}"));
    }

    /**
     * A foreign key can delete a row the purge never names. Those of another
     * workspace that point at this one, and are meant to go with it, go; and
     * nothing else of theirs does.
     */
    public function testRowsOfOthersThatHangOnItGoWithItAndNothingElseDoes(): void
    {
        $gone = self::GONE;
        $onItsPlatform = ['platform_id' => $gone, 'plan_id' => $gone];
        $this->fillBoth(['platform_applications' => ['form_submission_id' => null]], [
            'platform_vendors' => [...$onItsPlatform, 'commission_rule_id' => $gone, 'status' => 'left'],
            'platform_applications' => ['platform_id' => $gone, 'form_submission_id' => $gone],
            'platform_subscriptions' => $onItsPlatform,
            'push_subscriptions' => ['session_id' => $gone],
            'remote_pairings' => ['session_id' => $gone],
        ]);
        self::assertEqualsCanonicalizing(
            array_keys(WorkspacePurge::linksFromOthers()),
            array_keys((new PurgeTables($this->pdo))->pointingAt($gone)),
            'Every link that is meant to be is here, or this proves nothing about it.'
        );
        $goes = ['platform_vendors', 'platform_applications', 'platform_subscriptions', 'push_subscriptions', 'remote_pairings'];
        $before = array_diff_key($this->others(), array_flip($goes));

        self::assertSame(PurgeResult::DELETED, $this->purge()->run($gone)->state, $this->reasons());

        self::assertSame($before, array_diff_key($this->others(), array_flip($goes)));
        foreach ($goes as $table) {
            self::assertSame(0, $this->rowsOf($table, self::STAYS), $table);
        }
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM platforms WHERE owner_tenant_id = ' . self::STAYS), 'Its own platform is its own.');
    }

    /** By every other key: the row of another workspace is safe, because nothing begins. */
    public function testARowOfAnotherWorkspaceThatPointsAtItByAnyOtherKeyStopsIt(): void
    {
        $values = [self::GONE => [], self::STAYS => []];
        $links = array_filter(
            (new PurgeTables($this->pdo))->linksBetweenWorkspaces(),
            static fn (array $link, string $key): bool => !isset(WorkspacePurge::linksFromOthers()[$key]) && CoreTables::isCoreTable($link['parent']) && CoreTables::isCoreTable($link['child']),
            ARRAY_FILTER_USE_BOTH
        );
        $keys = array_keys($links);
        // Swapped, so a unique column stays unique. Twice: what a private chat is known by is a key to another table itself.
        foreach ([...array_values($links), ...array_values($links)] as $link) {
            foreach ([[self::GONE, self::STAYS], [self::STAYS, self::GONE]] as [$one, $other]) {
                $parent = array_replace(FullWorkspaces::rowFor($this->pdo, $link['parent'], $other), $values[$other][$link['parent']] ?? []);
                foreach ($link['pairs'] as $from => $to) {
                    $values[$one][$link['child']][$from] = $parent[$to];
                }
            }
        }
        self::assertGreaterThan(300, count($keys));
        $this->fillBoth($values[self::GONE], $values[self::STAYS]);

        self::assertSame([], array_diff($keys, array_keys((new PurgeTables($this->pdo))->pointingAt(self::GONE))));
        $this->assertHeld('(contacts.company_id)');
    }

    public function testAColumnNobodyHasAnsweredForStopsItBeforeAnythingIsGone(): void
    {
        $this->pdo->exec('CREATE TABLE acme_transfers (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, to_tenant_id INTEGER)');
        $this->pdo->exec('INSERT INTO acme_transfers (id, tenant_id, to_tenant_id) VALUES (1, ' . self::STAYS . ', ' . self::GONE . '), (2, ' . self::GONE . ', ' . self::GONE . ')');
        $this->described = ['acme_transfers'];
        $this->fillBoth();
        $this->assertHeld('1 rows in acme_transfers name this workspace in to_tenant_id');
        $what = $this->purge()->preview(self::GONE);
        self::assertArrayHasKey('acme_transfers.to_tenant_id', $what['kept']);
        self::assertArrayNotHasKey('acme_transfers.to_tenant_id', $what['rows']);

        // Its own row goes with its table.
        $this->pdo->exec('UPDATE acme_transfers SET to_tenant_id = NULL WHERE id = 1');
        self::assertSame(PurgeResult::DELETED, $this->purge()->run(self::GONE)->state, $this->reasons());
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM acme_transfers'));
    }

    public function testEveryColumnThatNamesAWorkspaceHasAnAnswer(): void
    {
        $named = (new \ReflectionClass(WorkspacePurge::class))->getConstant('NAMED_ELSEWHERE');
        $known = [];
        foreach (WorkspaceData::namedElsewhere() as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $known[] = "{$table}.{$column}";
            }
        }
        self::assertEqualsCanonicalizing($known, array_keys($named));
        $real = array_map(static fn (array $c): string => implode('.', $c), (new PurgeTables($this->pdo))->namedElsewhere());
        self::assertEqualsCanonicalizing($known, $real);
    }

    /** @return iterable<string, array{0: array<string, int|string|null>, 1?: int}> */
    public static function notToBePurged(): iterable
    {
        yield 'open' => [['lifecycle' => 'active']];
        yield 'before its date' => [['lifecycle' => 'closing', 'deletion_purge_at' => '2099-01-01 00:00:00']];
        yield 'with no date' => [['lifecycle' => 'closing', 'deletion_purge_at' => null]];
        yield 'deleted already' => [['lifecycle' => 'deleted']];
        yield 'the System workspace' => [[], 0];
        yield 'one that is not there' => [[], 77];
    }

    /** @param array<string, int|string|null> $tenant */
    #[DataProvider('notToBePurged')]
    public function testItRefusesAnyOtherWorkspace(array $tenant, int $id = self::GONE): void
    {
        $this->fillBoth(['tenants' => $tenant]);
        $before = $this->everything();
        try {
            $this->purge()->run($id);
            self::fail('It should have refused.');
        } catch (PurgeRefused) {
        }
        self::assertNotContains($id, $this->purge()->due());
        self::assertSame($before, $this->everything());
    }

    /** @return iterable<string, array{0: array<string, array<string, int|string|null>>, 1: string}> */
    public static function inTheWay(): iterable
    {
        yield 'a payment' => [['pay_intents' => ['state' => 'authorised', 'gateway' => 'acme']], 'payment is still in progress'];
        yield 'a refund' => [['pay_refunds' => ['state' => 'pending']], 'refund'];
        yield 'an invoice on its way' => [['acc_invoices' => ['einvoice_status' => 'pending']], 'tax authority'];
    }

    /** @param array<string, array<string, int|string|null>> $values */
    #[DataProvider('inTheWay')]
    public function testItWaitsForWhatIsStillGoingOn(array $values, string $says): void
    {
        $this->fillBoth($values);
        $this->assertHeld($says);
    }

    public function testItWaitsWhileOthersSellOnItsPlatform(): void
    {
        $this->fillBoth();
        FullWorkspaces::loose($this->pdo);
        $this->pdo->exec("UPDATE platform_vendors SET platform_id = " . self::GONE . ", status = 'approved' WHERE tenant_id = " . self::STAYS);
        FullWorkspaces::strict($this->pdo);
        $this->assertHeld('platform');
    }

    public function testItWaitsForAPluginThatRefuses(): void
    {
        $this->fillBoth();
        $this->hooks->listen('tenant.deleting', static function (array $payload): array {
            throw new HookVetoException('tenant.deleting', 'The subscription could not be ended.');
        });
        $this->assertHeld('The subscription could not be ended.');
    }

    public function testAPluginThatFailsToCleanUpStopsItBeforeAnythingIsGone(): void
    {
        $this->fillBoth();
        $this->hooks->listen('tenant.deleted', static function (array $payload): array {
            throw new \RuntimeException('no');
        });
        $this->assertHeld('Nothing was deleted');
    }

    public function testATableNobodyHasDescribedStopsItAndADescribedOneGoes(): void
    {
        $this->pdo->exec('CREATE TABLE acme_orders (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL)');
        $this->pdo->exec('INSERT INTO acme_orders (id, tenant_id) VALUES (1, ' . self::GONE . '), (2, ' . self::STAYS . ')');
        $this->fillBoth();
        $this->assertHeld('acme_orders');

        $this->described = ['acme_orders'];
        self::assertSame(PurgeResult::DELETED, $this->purge()->run(self::GONE)->state, $this->reasons());
        self::assertSame(['id' => 2], array_map('intval', $this->row('SELECT id FROM acme_orders')));
    }

    /** With plugins as the worker has them, not a list handed to it. */
    public function testAPluginsTablesGoForOneWorkspaceOnlyAndAPluginThatDoesNotSayWaits(): void
    {
        $this->pdo->exec('CREATE TABLE acme_orders (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE acme_order_lines (id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES acme_orders(id) ON DELETE CASCADE, words TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE acme_notes (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, words TEXT NOT NULL)');
        foreach ([self::GONE => 1, self::STAYS => 3] as $workspace => $first) {
            foreach ([$first, $first + 1] as $id) {
                $this->pdo->exec("INSERT INTO acme_orders (id, tenant_id) VALUES ({$id}, {$workspace})");
                $this->pdo->exec("INSERT INTO acme_order_lines (id, order_id, words) VALUES ({$id}, {$id}, 'line {$id}')");
                $this->pdo->exec("INSERT INTO acme_notes (id, tenant_id, words) VALUES ({$id}, {$workspace}, 'note {$id}')");
            }
        }
        // Its subscription is over: nothing here could stop one that is not (WHIT-2130).
        $this->fillBoth(['tenant_plan' => ['status' => 'canceled']]);
        $silent = $this->createStub(PluginInterface::class);
        $silent->method('getName')->willReturn('Acme');
        $purge = function (object $plugin): PurgeResult {
            self::assertInstanceOf(PluginInterface::class, $plugin);
            putenv('STORAGE_ROOT=' . $this->root);
            try {
                return WorkspacePurge::forInstallation($this->pdo, $this->hooks, static fn (): array => [$plugin], lookAgain: 0)->run(self::GONE);
            } finally {
                putenv('STORAGE_ROOT');
            }
        };

        $waits = $purge($silent);
        self::assertSame(PurgeResult::HELD, $waits->state);
        foreach (['acme_orders has data of this workspace', 'acme_notes has data of this workspace', "acme_order_lines doesn't say which workspace"] as $why) {
            self::assertStringContainsString($why, implode(' ', $waits->reasons));
        }
        foreach (['acme_orders', 'acme_order_lines', 'acme_notes', 'contacts'] as $table) {
            self::assertSame($table === 'contacts' ? 2 : 4, $this->scalar("SELECT COUNT(*) FROM {$table}"), $table);
        }

        $says = $this->createStubForIntersectionOfInterfaces([PluginInterface::class, PluginTablesInterface::class]);
        $says->method('getName')->willReturn('Acme');
        $says->method('getOwnedTables')->willReturn(['acme_orders' => 'tenant', 'acme_order_lines' => 'global', 'acme_notes' => 'tenant']);
        $done = $purge($says);
        self::assertSame(PurgeResult::DELETED, $done->state, implode(' ', $done->reasons));
        $rows = function (string $sql): array {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_NUM);
        };
        self::assertEquals([[3, self::STAYS], [4, self::STAYS]], $rows('SELECT id, tenant_id FROM acme_orders ORDER BY id'));
        self::assertEquals([[3, 3, 'line 3'], [4, 4, 'line 4']], $rows('SELECT id, order_id, words FROM acme_order_lines ORDER BY id'));
        self::assertEquals([[3, self::STAYS, 'note 3'], [4, self::STAYS, 'note 4']], $rows('SELECT id, tenant_id, words FROM acme_notes ORDER BY id'));
    }

    /** An entry of the error list is the installation's; that this workspace met it is not kept (WHIT-1761). */
    public function testAnErrorStaysAndWhichWorkspaceMetItDoesNot(): void
    {
        $this->pdo->exec("INSERT INTO error_groups (id, fingerprint, level, type, message, stack, context) VALUES (7, 'f7', 'error', 'RuntimeException', 'It broke.', '#0', '{}')");
        $this->fillBoth(['error_references' => ['error_group_id' => 7]], ['error_references' => ['error_group_id' => 7]]);
        self::assertSame(PurgeResult::DELETED, $this->purge()->run(self::GONE)->state, $this->reasons());
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM error_groups WHERE id = 7 AND message = 'It broke.'"));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM error_references WHERE tenant_id = ' . self::GONE));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM error_references WHERE tenant_id = ' . self::STAYS));
    }

    /** For the Tenants page: why, about which table, and since when. */
    public function testItRemembersWhyItWaitsAndSinceWhen(): void
    {
        $this->pdo->exec('CREATE TABLE acme_orders (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL)');
        $this->pdo->exec('INSERT INTO acme_orders (id, tenant_id) VALUES (1, ' . self::GONE . ')');
        $this->fillBoth(['pay_refunds' => ['state' => 'pending']]);
        self::assertSame([], DeletionProgress::waiting($this->pdo));

        $this->purge()->run(self::GONE);
        $waiting = DeletionProgress::waiting($this->pdo);
        self::assertSame([self::GONE], array_column($waiting, 'id'));
        self::assertFalse($waiting[0]['waits']['ahead']);
        self::assertSame([
            ['code' => 'plugin_table', 'details' => ['acme_orders'], 'more' => 0],
            ['code' => 'refund', 'details' => [], 'more' => 0],
        ], $waiting[0]['waits']['reasons']);

        // The refund ends; it has waited for the table since yesterday all the same.
        $progress = DeletionProgress::of($this->pdo, self::GONE);
        self::assertNotNull($progress->waits);
        $yesterday = $progress->waits['since'] - 86400;
        $progress->waits['since'] = $yesterday;
        $progress->save($this->pdo, self::GONE);
        $this->pdo->exec("UPDATE pay_refunds SET state = 'succeeded' WHERE tenant_id = " . self::GONE);
        $this->purge()->run(self::GONE);
        $waits = DeletionProgress::waiting($this->pdo)[0]['waits'];
        self::assertSame([$yesterday, ['plugin_table']], [$waits['since'], array_column($waits['reasons'], 'code')]);

        $this->described = ['acme_orders'];
        self::assertSame(PurgeResult::CHECKING, $this->purge(3600)->run(self::GONE)->state);
        self::assertSame([], DeletionProgress::waiting($this->pdo), 'It goes on, so it waits for nothing.');
    }

    /** In the 14 days: the operator hears of a table while there is time. */
    public function testItLooksAheadForTablesNobodyHasDescribed(): void
    {
        $this->pdo->exec('CREATE TABLE acme_orders (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL)');
        $this->pdo->exec('INSERT INTO acme_orders (id, tenant_id) VALUES (1, ' . self::GONE . ')');
        $this->fillBoth(['tenants' => ['deletion_purge_at' => gmdate('Y-m-d H:i:s', time() + 5 * 86400)]]);

        $this->purge()->lookAhead();
        $waiting = DeletionProgress::waiting($this->pdo);
        self::assertSame([self::GONE], array_column($waiting, 'id'), 'The other one is open.');
        self::assertTrue($waiting[0]['waits']['ahead']);
        self::assertSame([['code' => 'plugin_table', 'details' => ['acme_orders'], 'more' => 0]], $waiting[0]['waits']['reasons']);

        $this->described = ['acme_orders'];
        $this->purge()->lookAhead();
        self::assertSame([], DeletionProgress::waiting($this->pdo));
    }

    public function testTheOperatorIsToldOnceAndNotEveryHour(): void
    {
        $this->fillBoth(['pay_refunds' => ['state' => 'pending']]);
        $this->purge()->run(self::GONE);
        $this->purge()->run(self::GONE);
        self::assertCount(1, $this->alerts);
        self::assertSame(self::GONE, $this->alerts[0][0]);
    }

    public function testATokenSomebodyStillHoldsStopsWorking(): void
    {
        $this->fillBoth(['sessions' => ['access_jti' => 'held-access', 'refresh_jti' => 'held-refresh', 'revoked_at' => null]]);
        self::assertSame(PurgeResult::DELETED, $this->purge()->run(self::GONE)->state, $this->reasons());
        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM revoked_tokens WHERE jti IN ('held-access', 'held-refresh')"));
    }

    public function testCountingFirstChangesNothing(): void
    {
        $this->fillBoth();
        $before = $this->everything();
        $what = $this->purge()->preview(self::GONE);
        self::assertSame(1, $what['rows']['contacts']);
        self::assertSame(1, $what['kept']['invoices']);
        self::assertArrayNotHasKey('invoices', $what['rows']);
        self::assertSame(2, $what['files']);
        self::assertSame($before, $this->everything());
    }

    /** Keep the workspace: 14 days later every row of every table is what it was. */
    public function testKeepingItPutsEverythingBack(): void
    {
        $open = ['lifecycle' => 'active', 'deletion_requested_at' => null, 'deletion_requested_by_profile_id' => null, 'deletion_purge_at' => null, 'deletion_progress' => null];
        FullWorkspaces::fill($this->pdo, self::GONE, ['tenants' => $open]);
        FullWorkspaces::fill($this->pdo, self::STAYS, ['tenants' => $open]);
        $this->files->put('tenants/' . self::GONE . '/documents/a.pdf', 'OURS');
        FullWorkspaces::strict($this->pdo);
        $before = $this->everything();

        $deletion = new WorkspaceDeletion(
            $this->pdo,
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
            new QueueService(new JobRepository($this->pdo)),
            $this->hooks,
            list: new DeletedWorkspaces($this->files),
        );
        $deletion->start(self::GONE, self::GONE);
        self::assertSame([], $this->purge()->due());
        self::assertNotSame($before['tenants'], $this->everything()['tenants']);
        $deletion->keep(self::GONE, self::GONE);

        $after = $this->everything();
        // The two notices to its people are the one trace.
        self::assertCount(count($before['jobs']) + 2, $after['jobs']);
        unset($before['jobs'], $after['jobs']);
        self::assertSame($before, $after);
        self::assertSame('OURS', $this->files->get('tenants/' . self::GONE . '/documents/a.pdf'));
    }

    public function testAfterARestoreTheSameWorkspaceIsDeletedAgainButNeverANewOneWithItsNumber(): void
    {
        $this->fillBoth(['tenants' => ['created_at' => '2026-03-04 05:06:07']]);
        $purge = $this->purge();
        self::assertSame(PurgeResult::DELETED, $purge->run(self::GONE)->state, $this->reasons());
        self::assertSame([], $purge->cameBack());

        // The backup from the day before: the workspace is there, and open.
        FullWorkspaces::loose($this->pdo);
        $this->pdo->exec('DELETE FROM tenants WHERE id = ' . self::GONE);
        $back = "INSERT INTO tenants (id, name, slug, created_at) VALUES (" . self::GONE . ", 'Northwind', 'northwind-back', '%s')";
        $this->pdo->exec(sprintf($back, '2026-03-04 05:06:07'));
        FullWorkspaces::strict($this->pdo);
        self::assertSame([self::GONE], $purge->cameBack());
        $purge->closeAgain(self::GONE);
        self::assertSame(PurgeResult::DELETED, $purge->run(self::GONE)->state, $this->reasons());

        // Another workspace that was made after the restore and got the number.
        FullWorkspaces::loose($this->pdo);
        $this->pdo->exec('DELETE FROM tenants WHERE id = ' . self::GONE);
        $this->pdo->exec(sprintf($back, '2026-12-01 00:00:00'));
        self::assertSame([], $purge->cameBack());
        $this->expectException(PurgeRefused::class);
        $purge->closeAgain(self::GONE);
    }

    /**
     * A backup from the days it was closing, restored after an owner had kept
     * it and after its date: the request is back, the owner's answer is not.
     */
    public function testAWorkspaceThatWasKeptIsNotDeletedAfterARestore(): void
    {
        $this->fillBoth(['tenants' => ['lifecycle' => 'active', 'deletion_requested_at' => null, 'deletion_purge_at' => null]]);
        $deletion = $this->deletion();
        $deletion->start(self::GONE, self::GONE);
        $backup = $this->row('SELECT lifecycle, deletion_requested_at, deletion_purge_at, deletion_progress FROM tenants WHERE id = ' . self::GONE);
        self::assertSame([], $this->purge()->keptBefore());
        $deletion->keep(self::GONE, self::GONE);

        // An hour after its date, so nothing but the owner's answer speaks for it.
        $backup = [...$backup, 'deletion_purge_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'deletion_progress' => null];
        $this->restore($backup);
        self::assertSame([self::GONE], $this->purge()->due());
        self::assertSame([self::GONE], $this->purge()->keptBefore());
        $this->assertHeld('An owner kept this workspace');

        // The owner keeps it again; or asks again, which is another request.
        $deletion->keep(self::GONE, self::GONE);
        self::assertSame([], $this->purge()->keptBefore());
        $backup['deletion_requested_at'] = gmdate('Y-m-d H:i:s', time() - 7200);
        $this->restore($backup);
        self::assertSame(PurgeResult::DELETED, $this->purge()->run(self::GONE)->state, $this->reasons());
    }

    public function testKeepingItWorksWhenTheStorageDoesNotAndTheOperatorIsTold(): void
    {
        $this->fillBoth(['tenants' => ['lifecycle' => 'active', 'deletion_purge_at' => null]]);
        $files = $this->createStub(StorageDriverInterface::class);
        $files->method('put')->willThrowException(new \RuntimeException('no'));
        $deletion = $this->deletion(new DeletedWorkspaces($files));
        $deletion->start(self::GONE, self::GONE);
        $deletion->keep(self::GONE, self::GONE);

        self::assertSame('active', $this->row('SELECT lifecycle FROM tenants WHERE id = ' . self::GONE)['lifecycle']);
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM audit_log WHERE tenant_id = 0 AND action = 'workspace.kept_not_noted' AND target_id = '" . self::GONE . "'"));
    }

    /** Whatever brought it back: a date long past is not carried out without a word from the operator. */
    public function testARequestWhoseDateIsLongPastWaitsForTheOperator(): void
    {
        $this->fillBoth(['tenants' => ['deletion_purge_at' => gmdate('Y-m-d H:i:s', time() - 5 * 86400)]]);
        $this->assertHeld('Its date had passed 5 days before anybody looked');

        $this->purge()->run(self::GONE);
        $this->deletion()->now(self::GONE, null);
        self::assertSame(PurgeResult::DELETED, $this->purge()->run(self::GONE)->state, $this->reasons());
    }

    /** One that waited for something else, and was looked at in time, goes when that ends. */
    public function testWaitingLongForSomethingElseIsNotLate(): void
    {
        $this->fillBoth(['pay_refunds' => ['state' => 'pending'], 'tenants' => ['deletion_purge_at' => gmdate('Y-m-d H:i:s', time() - 5 * 86400), 'deletion_progress' => (string) json_encode(['lookedAt' => time() - 5 * 86400 + 600])]]);
        self::assertSame('A refund is still in progress.', implode(' ', $this->purge()->heldBy(self::GONE)));
    }

    private function deletion(?DeletedWorkspaces $list = null): WorkspaceDeletion
    {
        return new WorkspaceDeletion(
            $this->pdo,
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
            new QueueService(new JobRepository($this->pdo)),
            $this->hooks,
            new AuditLogger($this->pdo, new NullLogger()),
            list: $list ?? new DeletedWorkspaces($this->files),
        );
    }

    /** @param array<string, mixed> $row its row, as the backup has it */
    private function restore(array $row): void
    {
        $this->pdo->prepare('UPDATE tenants SET ' . implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($row))) . ' WHERE id = ?')
            ->execute([...array_values($row), self::GONE]);
    }

    private function assertHeld(string $says): void
    {
        $before = $this->everything();
        $result = $this->purge()->run(self::GONE);
        self::assertSame(PurgeResult::HELD, $result->state);
        self::assertStringContainsString($says, implode(' ', $result->reasons));
        // The one thing it writes is why it waits.
        $this->pdo->exec('UPDATE tenants SET deletion_progress = NULL WHERE id = ' . self::GONE);
        self::assertSame($before, $this->everything());
        self::assertSame('closing', $this->row('SELECT lifecycle FROM tenants WHERE id = ' . self::GONE)['lifecycle']);
    }

    /** @param list<string> $tables */
    private function assertNothingLeft(array $tables): void
    {
        foreach ($tables as $table) {
            if (isset(WorkspaceData::kept()[$table])) {
                self::assertGreaterThan(0, $this->rowsOf($table, self::GONE), "{$table} is kept.");
            } else {
                self::assertSame(0, $this->rowsOf($table, self::GONE), "{$table} still has rows.");
            }
        }
        self::assertSame([], $this->files->list('tenants/' . self::GONE . '/'));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM licensed_devices WHERE label IS NOT NULL AND tenant_id = ' . self::GONE));
    }

    /**
     * @param array<string, array<string, int|string|null>> $values for the one to be deleted
     * @param array<string, array<string, int|string|null>> $others for the other
     */
    private function fillBoth(array $values = [], array $others = []): void
    {
        FullWorkspaces::fill($this->pdo, self::GONE, [...$values, 'tenants' => [
            'slug' => 'northwind', 'lifecycle' => 'closing', 'deletion_purge_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'deletion_progress' => null,
            ...$values['tenants'] ?? [],
        ]]);
        FullWorkspaces::fill($this->pdo, self::STAYS, [...$others, 'tenants' => ['deletion_progress' => null]]);
        $this->files->put('tenants/' . self::GONE . '/documents/a.pdf', 'OURS');
        $this->files->put('tenants/' . self::GONE . '/branding/logo.png', 'OURS');
        $this->files->put('tenants/' . self::STAYS . '/documents/a.pdf', 'THEIRS');
        FullWorkspaces::strict($this->pdo);
    }

    private function purge(int $lookAgain = 0): WorkspacePurge
    {
        return new WorkspacePurge($this->pdo, $this->files, fn (): array => $this->described, $this->hooks, null, function (int $id, PurgeResult $result): void {
            $this->alerts[] = [$id, $result];
        }, $lookAgain);
    }

    /** @return list<string> SQLite still has two tables that migration 165 drops on PostgreSQL */
    private function tables(): array
    {
        return array_values(array_filter((new PurgeTables($this->pdo))->withTenantId(), CoreTables::isCoreTable(...)));
    }

    private function reasons(): string
    {
        return implode(' ', array_map(static fn (array $a): string => implode(' ', $a[1]->reasons), $this->alerts));
    }

    /** @return array<string, list<string>> table => every row that is not of the workspace being deleted */
    private function others(): array
    {
        $out = [];
        foreach ($this->everything() as $table => $rows) {
            if (!in_array($table, self::LOGS, true)) {
                $out[$table] = array_values(preg_grep('/(?<!\d)' . self::GONE . '(?!\d)|"northwind"/', $rows, PREG_GREP_INVERT) ?: []);
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    private function everything(): array
    {
        $sqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $tables = $this->pdo->query($sqlite
            ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
            : "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY table_name");
        $out = [];
        foreach ($tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $rows = $this->pdo->query("SELECT * FROM \"{$table}\"");
            $out[$table] = array_values(array_map(static fn (array $row): string => (string) json_encode($row, JSON_PARTIAL_OUTPUT_ON_ERROR), $rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC)));
            sort($out[$table]);
        }

        return $out;
    }

    private function rowsOf(string $table, int $tenantId): int
    {
        return $this->scalar("SELECT COUNT(*) FROM \"{$table}\" WHERE tenant_id = {$tenantId}");
    }

    private function scalar(string $sql): int
    {
        $stmt = $this->pdo->query($sql);

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function row(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        $row = $stmt === false ? false : $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }
}
