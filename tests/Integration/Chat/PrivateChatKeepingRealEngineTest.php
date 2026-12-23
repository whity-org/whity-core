<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatAttachments;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Chat\PrivateChats\NotInTheAuditLog;
use Whity\Core\Chat\PrivateChats\PrivateChatKeeping;
use Whity\Core\Chat\PrivateChats\PrivateChatKeepingJob;
use Whity\Core\Chat\PrivateChats\PrivateChatLines;
use Whity\Core\Chat\PrivateChats\PrivateChatModerators;
use Whity\Core\Chat\PrivateChats\PrivateChatOwnWords;
use Whity\Core\Chat\PrivateChats\PrivateChatReports;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateChatStaff;
use Whity\Core\Chat\PrivateChats\PrivateChatSwitch;
use Whity\Core\Chat\PrivateChats\PrivateDirects;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListSource;
use Whity\Sdk\Chat\ChatListStaff;
use Whity\Storage\LocalStorageDriver;
use Whity\Storage\S3\ObjectHttpResponse;
use Whity\Storage\S3\ObjectHttpTransport;
use Whity\Storage\S3\S3Config;
use Whity\Storage\S3\S3StorageDriver;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;

/**
 * How long private chats are kept (WHIT-1747, design section 51 §10).
 *
 * Learnco (1): Carla (10) is the coach of classes 4B and 5A. Lina (20) learns
 * in both, Nour (22) in 4B. The nights in these tests are days from today.
 */
final class PrivateChatKeepingRealEngineTest extends TestCase
{
    private const LEARNCO = 1;
    private const BAKERY = 2;
    private const CARLA = 10;
    private const OMAR = 11;
    private const HALA = 12;
    private const LINA = 20;
    private const NOUR = 22;
    private const CLASS_TYPE = 'acme_classes:class';

    /** A picture of one pixel. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private PDO $pdo;
    private ChatListCopy $copy;
    private PrivateChatSettings $settings;
    private PrivateGroups $groups;
    private PrivateDirects $directs;
    private PrivateChatKeeping $keeping;
    private PrivateChatRule $rule;
    private PrivateChatSwitch $switch;
    private ChatAttachments $files;
    private ?\Closure $whileDeleting = null;
    private string $root = '';
    /** @var array<string, true> the addresses of the files in the bucket */
    private array $bucketHolds = [];
    /** @var \ArrayObject<string, string> what storage holds, by key */
    private \ArrayObject $stored;
    private bool $storageFails = false;
    /** @var array<int|string, ChatList> */
    private array $classes = [];
    private int $group = 0;
    private int $direct = 0;

    protected function setUp(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->stored = new \ArrayObject();
        $registry = new ChatListRegistry();
        $registry->register('Acme Classes', [$this->source()]);
        $rule = new PrivateChatRule($this->pdo, $registry);
        $repo = new ChatRepository($this->pdo);
        $files = new ChatAttachments($this->pdo, $this->storage());
        $this->copy = new ChatListCopy($this->pdo, $registry);
        $this->settings = new PrivateChatSettings($this->pdo, new PrivateChatModerators($rule, static fn (): bool => true));
        $this->groups = new PrivateGroups($this->pdo, $repo, $rule, $this->settings, $registry, $this->copy, attachments: $files);
        $this->directs = new PrivateDirects($this->pdo, $repo, $rule, $this->settings, new PrivateChatStaff($this->pdo, static fn (): \DateTimeZone => new \DateTimeZone('UTC')), $this->groups, attachments: $files);
        [$this->rule, $this->files, $this->switch] = [$rule, $files, new PrivateChatSwitch($this->pdo, $registry, $this->settings)];
        $this->keeping = $this->keeping();
        $this->settings->change(self::LEARNCO, self::CARLA, ['enabled' => true]);
        $this->class4b([self::LINA, self::NOUR]);
        $this->class5a([self::LINA]);
        $this->group = $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42')['id'];
        $file = $this->groups->upload(self::LEARNCO, self::CARLA, $this->group, (string) base64_decode(self::PNG, true), 'image/png', 'page.png');
        $this->groups->post(self::LEARNCO, self::CARLA, $this->group, 'SECRET page 12', null, [(int) $file['id']]);
        $this->direct = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'];
        $this->directs->post(self::LEARNCO, self::LINA, $this->direct, 'SECRET question');
    }

    protected function tearDown(): void
    {
        foreach ($this->onDisk() as $file) {
            unlink($file);
        }
        McpCallerScope::reset();
        TenantContext::reset();
    }

    public function testNothingHappensToAChatWhoseListGoesOn(): void
    {
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night(0));
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night(4000));
        self::assertSame([null, null], $this->marks($this->group));
        self::assertNull($this->groups->show(self::LEARNCO, self::LINA, $this->group)['readable_until']);
    }

    public function testAYearAfterItEndedItIsCountedAndAWeekLaterDeleted(): void
    {
        $this->class4b([self::LINA, self::NOUR], $this->day(-20));
        $this->night(0);
        self::assertSame([$this->day(0), null], $this->marks($this->group));
        $until = $this->day(0, '+12 months');
        self::assertSame($until, $this->groups->show(self::LEARNCO, self::NOUR, $this->group)['readable_until']);
        self::assertSame([null, null], $this->marks($this->direct), 'Lina and Carla still share 5A');

        $last = $this->nightOf($until);
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night($last - 8));
        self::assertSame(['planned' => 1, 'deleted' => 0, 'failed' => 0], $this->night($last - 7));
        self::assertSame([$this->day(0), $until], $this->marks($this->group));
        self::assertSame(['private_chat.deletion_planned' => ['chats' => 1, 'files' => 1, 'messages' => 1, 'on' => $until]], $this->audited());
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night($last - 1));
        self::assertCount(1, $this->stored);

        self::assertSame(['planned' => 0, 'deleted' => 1, 'failed' => 0], $this->night($last));
        self::assertCount(0, $this->stored);
        self::assertSame(['chats' => 1, 'failed' => 0, 'files' => 1, 'messages' => 1], $this->audited()['private_chat.kept_time_over'] ?? null);
        $gone = ['conversations WHERE id', 'chat_attachments WHERE conversation_id'];
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            // SQLite doesn't follow the foreign keys that take the rest along.
            array_push($gone, 'private_chats WHERE conversation_id', 'messages WHERE conversation_id', 'private_chat_people WHERE conversation_id');
        }
        foreach ($gone as $where) {
            self::assertSame('0', $this->one("SELECT COUNT(*) FROM {$where} = {$this->group}"), $where);
        }
        self::assertSame('0', $this->one('SELECT COUNT(*) FROM stored_files'));
        self::assertSame('SECRET question', $this->directs->messages(self::LEARNCO, self::LINA, $this->direct, null, null)[0]['body']);
        self::assertSame('0', $this->one("SELECT COUNT(*) FROM audit_log WHERE CAST(metadata AS TEXT) LIKE '%SECRET%'"));
    }

    public function testAOneToOneChatEndsWithTheLastListTheyShare(): void
    {
        $this->class4b([self::NOUR]);
        $this->night(0);
        self::assertSame([null, null], $this->marks($this->direct));
        $this->class5a([], null);
        $this->night(1);
        self::assertSame([$this->day(1), null], $this->marks($this->direct));

        $this->class5a([self::LINA]);
        $this->night(2);
        self::assertSame([null, null], $this->marks($this->direct), 'together again');
        unset($this->classes['43']);
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '43');
        $this->night(3);
        self::assertSame([$this->day(3), null], $this->marks($this->direct), 'the class is gone');
    }

    public function testALateDateStillGivesTheWholeYear(): void
    {
        $this->class4b([self::LINA], '2020-01-01');
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night(0));
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night(300));
        self::assertSame($this->day(0), $this->marks($this->group)[0]);
    }

    public function testNothingIsDeletedWhileItIsOffAndTurningItOnGivesANewWeek(): void
    {
        $last = $this->endAndPlan();
        $this->pdo->exec('UPDATE private_chat_settings SET enabled = FALSE');
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night($last));
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night($last + 50));
        self::assertCount(1, $this->stored);

        $this->pdo->exec('UPDATE private_chat_settings SET enabled = TRUE');
        self::assertSame(['planned' => 1, 'deleted' => 0, 'failed' => 0], $this->night($last + 51));
        self::assertSame($this->day($last + 58), $this->marks($this->group)[1]);
        self::assertSame(1, $this->night($last + 58)['deleted']);
    }

    public function testAnOpenReportKeepsTheChatUntilItIsDecided(): void
    {
        $last = $this->endAndPlan();
        $message = $this->one("SELECT id FROM messages WHERE conversation_id = {$this->group}");
        $this->pdo->exec("INSERT INTO private_chat_reports (tenant_id, conversation_id, message_id, reason, for_moderators) VALUES (1, {$this->group}, {$message}, 'other', TRUE)");
        foreach ([$last, $last + 2, $last + 4, $last + 30] as $night) {
            self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night($night));
        }
        self::assertSame('1', $this->one("SELECT COUNT(*) FROM messages WHERE conversation_id = {$this->group}"));

        $this->pdo->exec('UPDATE private_chat_reports SET decided_at = CURRENT_TIMESTAMP');
        self::assertSame(['planned' => 1, 'deleted' => 0, 'failed' => 0], $this->night($last + 31));
        self::assertSame(1, $this->night($last + 38)['deleted']);
    }

    public function testAReportAlwaysGivesANewWeek(): void
    {
        $last = $this->endAndPlan();
        $this->night($last - 1);
        // Reported on the sixth day and decided on the seventh, both between two nights.
        $this->report($this->pdo);
        self::assertNull($this->marks($this->group)[1], 'gone at once, not only at night');
        $this->pdo->exec('UPDATE private_chat_reports SET decided_at = CURRENT_TIMESTAMP');
        self::assertSame(['planned' => 1, 'deleted' => 0, 'failed' => 0], $this->night($last));
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night($last + 1));
        self::assertSame($this->day($last + 7), $this->marks($this->group)[1]);
        self::assertSame(1, $this->night($last + 7)['deleted']);
    }

    public function testAnOpenReportTakesTheDayAwayEveryNight(): void
    {
        $last = $this->endAndPlan();
        $this->report($this->pdo);
        // However the day came back.
        $this->pdo->exec("UPDATE private_chats SET delete_on = '" . $this->day($last) . "' WHERE conversation_id = {$this->group}");
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night($last - 1));
        self::assertNull($this->marks($this->group)[1]);
    }

    public function testWithoutTheNumbersInTheAuditLogNothingIsPlanned(): void
    {
        $this->class4b([self::LINA, self::NOUR], $this->day(-20));
        $this->night(0);
        $last = $this->nightOf($this->day(0, '+12 months'));
        $this->notWritten($last - 7, $this->keeping(audit: $this->brokenAudit()));
        self::assertSame([$this->day(0), null], $this->marks($this->group));
        self::assertSame(1, $this->night($last - 6)['planned'], 'the next night plans it, with its week');
        self::assertSame($this->day($last + 1), $this->marks($this->group)[1]);
    }

    public function testTheDeletionStopsWhenItsNumbersCannotBeWritten(): void
    {
        $last = $this->endAndPlanTwo();
        $this->notWritten($last, $this->keeping(audit: $this->brokenAudit(), perEntry: 1));
        self::assertSame('1', $this->one("SELECT COUNT(*) FROM conversations WHERE kind = 'private'"), 'one went before it was known, and no more');
    }

    public function testTheNumbersAreWrittenAlongTheWay(): void
    {
        $last = $this->endAndPlanTwo();
        self::assertSame(2, $this->keeping(perEntry: 1)->run(self::LEARNCO, $this->at($last))['deleted']);
        self::assertSame('2', $this->one("SELECT COUNT(*) FROM audit_log WHERE action = 'private_chat.kept_time_over'"));
    }

    public function testTheWholeNightEndsWhenTheAuditLogCannotBeWritten(): void
    {
        $this->endAndPlan();
        $this->pdo->exec("UPDATE private_chats SET ended_on = '2020-01-01', delete_on = NULL");
        $job = new PrivateChatKeepingJob($this->pdo, fn (): PrivateChatKeeping => $this->keeping(audit: $this->brokenAudit()));
        // Not counted as one workspace that failed, after which the others go on.
        $this->expectException(NotInTheAuditLog::class);
        $job->handle([]);
    }

    /** @return array<string, array{0: string}> */
    public static function stores(): array
    {
        return ['the disk' => ['disk'], 'a bucket' => ['bucket']];
    }

    #[DataProvider('stores')]
    public function testANightThatStoppedHalfwayThroughTheFilesIsFinishedTheNextNight(string $store): void
    {
        [$driver, $left] = $store === 'disk' ? $this->disk() : $this->bucket();
        // The second of the three files can't be deleted the first time.
        $tries = 0;
        $flaky = self::createStub(StorageDriverInterface::class);
        $flaky->method('delete')->willReturnCallback(static function (string $key) use ($driver, &$tries): void {
            if (++$tries === 2) {
                throw new StorageException('storage is down');
            }
            $driver->delete($key);
        });
        $real = new ChatAttachments($this->pdo, $driver);
        $files = [];
        foreach (['one.png', 'two.png', 'three.png'] as $name) {
            $files[] = (int) $real->upload(self::LEARNCO, $this->group, self::CARLA, (string) base64_decode(self::PNG, true), 'image/png', $name)['id'];
        }
        // The picture of setUp() is in another storage.
        $this->pdo->exec('DELETE FROM chat_attachments WHERE id < ' . min($files));
        self::assertSame(3, $left());
        $last = $this->endAndPlan();
        $keeping = $this->keeping(files: new ChatAttachments($this->pdo, $flaky));

        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 1], $keeping->run(self::LEARNCO, $this->at($last)));
        self::assertSame([2, '3'], [$left(), $this->one("SELECT COUNT(*) FROM chat_attachments WHERE conversation_id = {$this->group}")]);

        self::assertSame(['planned' => 0, 'deleted' => 1, 'failed' => 0], $keeping->run(self::LEARNCO, $this->at($last + 1)));
        self::assertSame([0, '0'], [$left(), $this->one("SELECT COUNT(*) FROM chat_attachments WHERE conversation_id = {$this->group}")]);
        self::assertSame(3, $this->audited()['private_chat.kept_time_over']['files'] ?? null);
    }

    public function testAReportWaitsForADeletionThatHasBegun(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs separate Postgres connections; SQLite serialises writers by itself.');
        }
        $last = $this->endAndPlan();
        $other = new PDO(
            (string) preg_replace('/dbname=[^;]+/', 'dbname=' . $this->one('SELECT current_database()'), (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN'))),
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? (getenv('PHPUNIT_PG_USER') ?: 'whity')),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? (getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev')),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $other->exec('SET search_path TO "' . $this->one('SELECT current_schema()') . '", public');
        $other->exec("SET lock_timeout = '300ms'");
        $message = $this->one("SELECT id FROM messages WHERE conversation_id = {$this->group}");
        $states = [];
        // While its files go, the chat is locked.
        $this->whileDeleting = function () use ($other, $message, &$states): void {
            foreach ([
                "UPDATE private_chats SET delete_on = NULL WHERE conversation_id = {$this->group}",
                "INSERT INTO private_chat_reports (tenant_id, conversation_id, message_id, reason, for_moderators) VALUES (1, {$this->group}, {$message}, 'other', TRUE)",
            ] as $sql) {
                try {
                    $other->exec($sql);
                    $states[] = 'went through';
                } catch (\PDOException $e) {
                    $states[] = (string) $e->getCode();
                }
            }
        };
        self::assertSame(1, $this->night($last)['deleted']);
        self::assertSame(['55P03', '55P03'], $states);
    }

    public function testWhatAShorterPeriodWouldDeleteIsCountedFirst(): void
    {
        $this->class4b([self::LINA, self::NOUR], $this->day(-20));
        $this->night(0);
        $now = $this->at($this->nightOf($this->day(0, '+6 months')));
        self::assertSame([1, 1, 0], array_map(fn (string $months): int => $this->settings->wouldPlan(self::LEARNCO, $months, $now), ['1', '6', '7']));
        self::assertNull($this->marks($this->group)[1], 'counting changes nothing');
        self::assertSame(0, $this->settings->wouldPlan(self::BAKERY, '1', $now));
        $this->pdo->exec('UPDATE private_chat_settings SET enabled = FALSE');
        self::assertSame(0, $this->settings->wouldPlan(self::LEARNCO, '1', $now), 'nothing is deleted while it is off');
        foreach (['0', '25', 'all', null] as $wrong) {
            try {
                $this->settings->wouldPlan(self::LEARNCO, $wrong, $now);
                self::fail('it was allowed');
            } catch (ChatException $e) {
                self::assertSame(422, $e->status());
            }
        }
    }

    public function testAListThatGoesOnAndALongerPeriodTakeThePlanBack(): void
    {
        $last = $this->endAndPlan();
        $this->settings->change(self::LEARNCO, self::CARLA, ['keep_months' => 24]);
        self::assertSame(0, $this->night($last)['deleted']);
        self::assertSame([$this->day(0), null], $this->marks($this->group));

        $this->settings->change(self::LEARNCO, self::CARLA, ['keep_months' => 1]);
        self::assertSame(['planned' => 1, 'deleted' => 0, 'failed' => 0], $this->night($last + 1), 'a shorter period still gives a week');
        $this->class4b([self::LINA, self::NOUR], $this->day($last + 100));
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 0], $this->night($last + 8));
        self::assertSame([null, null], $this->marks($this->group));
    }

    public function testAFileThatCannotGoKeepsEverythingForTheNextNight(): void
    {
        $last = $this->endAndPlan();
        $this->storageFails = true;
        self::assertSame(['planned' => 0, 'deleted' => 0, 'failed' => 1], $this->night($last));
        self::assertSame('1', $this->one("SELECT COUNT(*) FROM messages WHERE conversation_id = {$this->group}"));
        self::assertFalse($this->pdo->inTransaction());
        $this->storageFails = false;
        self::assertSame(1, $this->night($last + 1)['deleted']);
    }

    public function testTheWorkspaceChoosesHowLongPeopleStillWrite(): void
    {
        $this->class4b([self::LINA, self::NOUR], $this->day(-10));
        self::assertTrue($this->groups->show(self::LEARNCO, self::CARLA, $this->group)['can_write']);
        $this->settings->change(self::LEARNCO, self::CARLA, ['read_only_after_days' => 5]);
        self::assertSame('ended', $this->groups->show(self::LEARNCO, self::CARLA, $this->group)['why_not']);
        foreach ([['read_only_after_days' => 31], ['read_only_after_days' => -1], ['keep_months' => 0], ['keep_months' => 25], ['keep_months' => '12']] as $wrong) {
            try {
                $this->settings->change(self::LEARNCO, self::CARLA, $wrong);
                self::fail('it was allowed');
            } catch (ChatException $e) {
                self::assertSame(422, $e->status());
            }
        }
    }

    public function testAPersonsOwnFileHasTheirWordsAndNobodyElses(): void
    {
        $own = new PrivateChatOwnWords($this->pdo);
        self::assertSame([['group' => null, 'text' => 'SECRET question', 'files' => []]], array_map(static fn (array $w): array => array_diff_key($w, ['written_at' => 1]), $own->of(self::LEARNCO, self::LINA)));
        self::assertSame([['group' => 'Class 4B', 'text' => 'SECRET page 12', 'files' => ['page.png']]], array_map(static fn (array $w): array => array_diff_key($w, ['written_at' => 1]), $own->of(self::LEARNCO, self::CARLA)));
        self::assertSame([[], []], [$own->of(self::LEARNCO, self::NOUR), $own->of(self::BAKERY, self::LINA)]);
    }

    /** Class 4B ends today, and a week before the year is over its group is planned. */
    private function endAndPlan(): int
    {
        $this->class4b([self::LINA, self::NOUR], $this->day(-20));
        $this->night(0);
        $last = $this->nightOf($this->day(0, '+12 months'));
        self::assertSame(1, $this->night($last - 7)['planned']);

        return $last;
    }

    /** The same for class 5A, so that the one to one chat ends with it. */
    private function endAndPlanTwo(): int
    {
        $this->class5a([self::LINA], $this->day(-20));
        $this->class4b([self::LINA, self::NOUR], $this->day(-20));
        $this->night(0);
        $last = $this->nightOf($this->day(0, '+12 months'));
        self::assertSame(2, $this->night($last - 7)['planned']);

        return $last;
    }

    /** @return array{planned: int, deleted: int, failed: int} */
    private function night(int $daysFromNow): array
    {
        return $this->keeping->run(self::LEARNCO, $this->at($daysFromNow));
    }

    private function at(int $daysFromNow): int
    {
        return $this->today()->getTimestamp() + $daysFromNow * 86400;
    }

    private function notWritten(int $night, PrivateChatKeeping $keeping): void
    {
        try {
            $keeping->run(self::LEARNCO, $this->at($night));
            self::fail('it went on');
        } catch (NotInTheAuditLog) {
            self::assertFalse($this->pdo->inTransaction());
        }
    }

    private function keeping(?ChatAttachments $files = null, ?AuditLogger $audit = null, int $perEntry = PrivateChatKeeping::PER_ENTRY): PrivateChatKeeping
    {
        return new PrivateChatKeeping($this->pdo, $this->rule, $this->switch, $this->settings, $files ?? $this->files, $audit ?? new AuditLogger($this->pdo), null, $perEntry);
    }

    /** It writes to a database without an audit log, and like every audit logger it says nothing. */
    private function brokenAudit(): AuditLogger
    {
        return new AuditLogger(new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]), new NullLogger());
    }

    /** Lina reports the message of the group, as the app does. */
    private function report(PDO $pdo): void
    {
        $repo = new ChatRepository($pdo);
        $moderators = new PrivateChatModerators($this->rule, static fn (): bool => true);
        $reports = new PrivateChatReports($pdo, $this->rule, $this->groups, $this->directs, new PrivateChatLines($pdo, $repo, $this->files), $moderators, new WorkspaceOwners($pdo), $this->settings);
        $reports->report(self::LEARNCO, self::LINA, $this->group, (int) $this->one("SELECT id FROM messages WHERE conversation_id = {$this->group}"), 'other', null);
    }

    /** @return array{0: StorageDriverInterface, 1: \Closure(): int} the store, and how many files it holds */
    private function disk(): array
    {
        $this->root = sys_get_temp_dir() . '/whity-keeping-' . bin2hex(random_bytes(6));

        return [new LocalStorageDriver($this->root), fn (): int => count($this->onDisk())];
    }

    /** @return list<string> */
    private function onDisk(): array
    {
        if ($this->root === '' || !is_dir($this->root)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = (string) $file;
        }

        return $files;
    }

    /**
     * A bucket that answers 404 for a file that is gone already.
     *
     * @return array{0: StorageDriverInterface, 1: \Closure(): int}
     */
    private function bucket(): array
    {
        $this->bucketHolds = [];
        $transport = self::createStub(ObjectHttpTransport::class);
        $transport->method('send')->willReturnCallback(function (string $method, string $url): ObjectHttpResponse {
            if ($method === 'PUT') {
                $this->bucketHolds[$url] = true;

                return new ObjectHttpResponse(200, [], '');
            }
            $there = isset($this->bucketHolds[$url]);
            unset($this->bucketHolds[$url]);

            return new ObjectHttpResponse($there ? 204 : 404, [], '');
        });
        $config = new S3Config(endpoint: 'https://bucket.example.test', region: 'eu-1', bucket: 'learnco', accessKey: 'example', secretKey: 'example', pathStyle: true);

        return [new S3StorageDriver($config, $transport), fn (): int => count($this->bucketHolds)];
    }

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
    }

    private function day(int $daysFromNow, string $and = '+0 days'): string
    {
        return $this->today()->modify("{$daysFromNow} days")->modify($and)->format('Y-m-d');
    }

    private function nightOf(string $day): int
    {
        return (int) $this->today()->diff(new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->days;
    }

    /** @return array{0: string|null, 1: string|null} ended_on and delete_on */
    private function marks(int $id): array
    {
        $stmt = $this->pdo->query("SELECT ended_on, delete_on FROM private_chats WHERE conversation_id = {$id}");
        self::assertNotFalse($stmt);
        $row = $stmt->fetch(PDO::FETCH_NUM);
        self::assertIsArray($row);

        return [$row[0] === null ? null : (string) $row[0], $row[1] === null ? null : (string) $row[1]];
    }

    /** @return array<string, array<string, mixed>> the numbers of the last entry of each kind */
    private function audited(): array
    {
        $stmt = $this->pdo->query("SELECT action, metadata FROM audit_log WHERE action IN ('private_chat.deletion_planned', 'private_chat.kept_time_over') ORDER BY id");
        self::assertNotFalse($stmt);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $numbers = (array) json_decode((string) $row['metadata'], true);
            // PostgreSQL keeps the keys in an order of its own.
            ksort($numbers);
            $out[(string) $row['action']] = array_filter($numbers, static fn (string $key): bool => $key[0] !== '_', ARRAY_FILTER_USE_KEY);
        }

        return $out;
    }

    private function one(string $sql): string
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (string) $stmt->fetchColumn();
    }

    /** A storage that keeps what it is given, and refuses to delete when told to. */
    private function storage(): StorageDriverInterface
    {
        $storage = self::createStub(StorageDriverInterface::class);
        $storage->method('put')->willReturnCallback(function (string $key, string $contents): void {
            $this->stored[$key] = $contents;
        });
        $storage->method('delete')->willReturnCallback(function (string $key): void {
            if ($this->storageFails) {
                throw new StorageException('storage is down');
            }
            if ($this->whileDeleting !== null) {
                ($this->whileDeleting)();
            }
            unset($this->stored[$key]);
        });

        return $storage;
    }

    /** @param list<int> $people */
    private function class4b(array $people, ?string $endsOn = null): void
    {
        $this->classes['42'] = new ChatList(
            ['en' => 'Class 4B', 'ar' => 'الصف 4ب'],
            [new ChatListStaff(self::CARLA), new ChatListStaff(self::HALA), new ChatListStaff(self::OMAR, takesPrivateMessages: false)],
            $people,
            endsOn: $endsOn,
        );
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');
    }

    /** @param list<int> $people */
    private function class5a(array $people, ?string $endsOn = null): void
    {
        $this->classes['43'] = new ChatList(['en' => 'Class 5A'], [new ChatListStaff(self::CARLA)], $people, endsOn: $endsOn);
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '43');
    }

    private function source(): ChatListSource
    {
        return new class (fn (string $id): ?ChatList => $this->classes[$id] ?? null) implements ChatListSource {
            /** @param \Closure(string): ?ChatList $answer */
            public function __construct(private readonly \Closure $answer)
            {
            }

            public function type(): string
            {
                return 'acme_classes:class';
            }

            public function list(string $id): ?ChatList
            {
                return ($this->answer)($id);
            }

            public function openIds(): iterable
            {
                return ['42', '43'];
            }
        };
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco'), (2, 'Example Bakery', 'example-bakery')");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES
            (100, 'coach', '', 1, NULL, CURRENT_TIMESTAMP), (101, 'learner', '', 1, 'plugin', CURRENT_TIMESTAMP)");
        $people = [
            self::CARLA => ['Carla Coach', 100, 'member'], self::OMAR => ['Omar Coach', 100, 'member'],
            self::HALA => ['Hala Helper', 101, 'member'], self::LINA => ['Lina Learner', 101, 'customer'],
            self::NOUR => ['Nour Learner', 101, 'member'],
        ];
        foreach ($people as $id => [$name, $role, $kind]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $address = strtolower(explode(' ', $name)[0]) . '@example.test';
            $pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES ({$id}, '{$address}', true, true)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
    }
}
