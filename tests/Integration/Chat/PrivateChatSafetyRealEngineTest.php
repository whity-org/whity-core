<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CustomerPrivateChats;
use Whity\Api\OusApiHandler;
use Whity\Api\PrivateChatSafetyApiHandler;
use Whity\Api\PrivateChatsApiHandler;
use Whity\Api\RolesApiHandler;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatAttachments;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Chat\PrivateChats\LastReportHandler;
use Whity\Core\Chat\PrivateChats\PrivateChatHome;
use Whity\Core\Chat\PrivateChats\PrivateChatKeptWordsJob;
use Whity\Core\Chat\PrivateChats\PrivateChatLines;
use Whity\Core\Chat\PrivateChats\PrivateChatModerators;
use Whity\Core\Chat\PrivateChats\PrivateChatReports;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateChatStaff;
use Whity\Core\Chat\PrivateChats\PrivateDirects;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Chat\PrivateChats\PrivateReportsInboxSource;
use Whity\Core\Delegation\DelegationRepository;
use Whity\Core\Delegation\DelegationService;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Database\Database;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\OpenAPI\CoreApiSchemas;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListFileQuestion;
use Whity\Sdk\Chat\ChatListSource;
use Whity\Sdk\Chat\ChatListStaff;
use Whity\Storage\LocalStorageDriver;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;

/**
 * What makes private chats safe to open (WHIT-1744, design section 51 §8).
 *
 * Learnco (1): Carla (10) and Omar (11) manage class 4B. Hala (12) helps there
 * and is a learner herself. Lina (20) and Nour (22) learn in it. Adam (30) and
 * Mona (31) are on no list and hold `chat:moderate`. Everyone may write.
 */
final class PrivateChatSafetyRealEngineTest extends TestCase
{
    private const LEARNCO = 1;
    private const BAKERY = 2;
    private const CARLA = 10;
    private const OMAR = 11;
    private const HALA = 12;
    private const LINA = 20;
    private const NOUR = 22;
    private const ADAM = 30;
    private const MONA = 31;
    private const CLASS_TYPE = 'acme_classes:class';
    private const PNG = "\x89PNG\r\n\x1a\n";

    private PDO $pdo;
    private string $root;
    private PrivateChatSettings $settings;
    private PrivateGroups $groups;
    private PrivateDirects $directs;
    private PrivateChatReports $reports;
    private int $group;
    /** @var \ArrayObject<int, mixed> what the plugin was asked about files */
    private \ArrayObject $asked;
    /** @var list<int> */
    private array $moderators = [self::ADAM, self::MONA];

    protected function setUp(): void
    {
        $this->asked = new \ArrayObject();
        McpCallerScope::reset();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->root = sys_get_temp_dir() . '/private-chats-' . bin2hex(random_bytes(6));
        $registry = new ChatListRegistry();
        $registry->register('Acme Classes', [$this->source()]);
        $rule = new PrivateChatRule($this->pdo, $registry);
        $repo = new ChatRepository($this->pdo);
        $files = new ChatAttachments($this->pdo, new LocalStorageDriver($this->root));
        $audit = new AuditLogger($this->pdo);
        $moderators = new PrivateChatModerators($rule, fn (int $tenantId, int $who): bool => $tenantId === self::LEARNCO && in_array($who, $this->moderators, true));
        $this->settings = new PrivateChatSettings($this->pdo, $moderators, new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)));
        $this->groups = new PrivateGroups($this->pdo, $repo, $rule, $this->settings, $registry, new ChatListCopy($this->pdo, $registry), $audit, $files);
        $staff = new PrivateChatStaff($this->pdo, static fn (): \DateTimeZone => new \DateTimeZone('UTC'));
        $this->directs = new PrivateDirects($this->pdo, $repo, $rule, $this->settings, $staff, $this->groups, $audit, $files);
        $this->reports = new PrivateChatReports(
            $this->pdo,
            $rule,
            $this->groups,
            $this->directs,
            new PrivateChatLines($this->pdo, $repo, $files),
            $moderators,
            new WorkspaceOwners($this->pdo),
            $this->settings,
            $audit
        );
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => true]);
        $this->group = $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42')['id'];
        $this->groups->change(self::LEARNCO, self::CARLA, $this->group, ['everyone_writes' => true]);
    }

    protected function tearDown(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        if (is_dir($this->root)) {
            $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            /** @var \SplFileInfo $one */
            foreach ($all as $one) {
                $one->isDir() ? rmdir($one->getPathname()) : unlink($one->getPathname());
            }
            rmdir($this->root);
        }
    }

    /** WHIT-1794: the plugin asks the staff about a file, and never stops one. */
    public function testAPluginCanHaveTheStaffAskedAboutAFile(): void
    {
        $chat = $this->directs->open(self::LEARNCO, self::CARLA, self::LINA)['id'];
        $up = fn (string $bytes, int $who = self::CARLA): array => $this->groups->upload(self::LEARNCO, $who, $this->group, $bytes, 'text/csv', 'a.csv');
        $question = ['en' => 'This is the test of Class 4B.', 'ar' => 'هذا اختبار الصف 4ب.'];

        $file = $up('the test,1');
        self::assertSame($question, $file['ask']);
        self::assertSame($question, $this->directs->upload(self::LEARNCO, self::CARLA, $chat, 'the test,1', 'text/csv', 'a.csv')['ask']);
        self::assertSame([['42', hash('sha256', 'the test,1')], ['42', hash('sha256', 'the test,1')]], $this->asked->getArrayCopy());

        // It is stored, and goes when they say so.
        $sent = $this->groups->post(self::LEARNCO, self::CARLA, $this->group, '', null, [$file['id']]);
        self::assertSame([$file['id']], array_column($sent['files'], 'id'));
        self::assertArrayNotHasKey('ask', $sent['files'][0]);

        self::assertNull($up('names,1')['ask'], 'nothing to ask');
        $log = (string) tempnam(sys_get_temp_dir(), 'ask');
        $before = (string) ini_set('error_log', $log);
        try {
            self::assertNull($up('broken,1')['ask'], 'a plugin that fails stops nothing');
            self::assertNull($up('english,1')['ask'], 'nor does half an answer');
            self::assertSame(2, substr_count((string) file_get_contents($log), 'could not be asked about a file'));
        } finally {
            ini_set('error_log', $before);
            unlink($log);
        }

        // A private person isn't asked, and the plugin doesn't hear of their file.
        $this->asked->exchangeArray([]);
        self::assertNull($this->groups->upload(self::LEARNCO, self::LINA, $this->group, self::PNG, 'image/png', 'a.png')['ask']);
        self::assertNull($this->directs->upload(self::LEARNCO, self::LINA, $chat, self::PNG, 'image/png', 'a.png')['ask']);
        self::assertCount(0, $this->asked);
    }

    // ── Editing, taking back, files ──────────────────────────────────────────

    public function testAMessageIsEditedByItsAuthorWhileTheyMayWrite(): void
    {
        $id = $this->say(self::LINA, 'Helo');
        $edited = $this->groups->edit(self::LEARNCO, self::LINA, $this->group, $id, 'Hello');
        self::assertSame(['Hello', 'person'], [$edited['body'], $edited['author']['role'] ?? null]);
        self::assertNotNull($edited['edited_at']);
        foreach ([self::CARLA, self::NOUR] as $who) {
            $this->refused(403, fn () => $this->groups->edit(self::LEARNCO, $who, $this->group, $id, 'Changed'));
        }
        $this->refused(422, fn () => $this->groups->edit(self::LEARNCO, self::LINA, $this->group, $id, ' '));

        $this->pdo->exec("UPDATE messages SET created_at = '2026-01-01 00:00:00' WHERE id = {$id}");
        $this->refused(403, fn () => $this->groups->edit(self::LEARNCO, self::LINA, $this->group, $id, 'Changed'), 'after two days');
        $line = array_column($this->groups->messages(self::LEARNCO, self::LINA, $this->group, null, null), null, 'id')[$id];
        self::assertSame([false, false], [$line['can_edit'], $line['can_delete']]);

        $new = $this->say(self::LINA, 'New');
        self::assertTrue(array_column($this->groups->messages(self::LEARNCO, self::LINA, $this->group, null, null), 'can_edit', 'id')[$new]);
        $this->groups->stop(self::LEARNCO, self::CARLA, $this->group, self::LINA, 'day');
        $this->refused(403, fn () => $this->groups->edit(self::LEARNCO, self::LINA, $this->group, $new, 'Changed'));
    }

    public function testAMessageIsChangedOnlySoOften(): void
    {
        $id = $this->say(self::LINA, 'Words 0');
        for ($i = 1; $i <= PrivateChatLines::CHANGES; $i++) {
            $this->groups->edit(self::LEARNCO, self::LINA, $this->group, $id, "Words {$i}");
        }
        $this->refused(429, fn () => $this->groups->edit(self::LEARNCO, self::LINA, $this->group, $id, 'Once more'));
        $this->groups->edit(self::LEARNCO, self::LINA, $this->group, $id, 'Words ' . PrivateChatLines::CHANGES);
        self::assertSame(PrivateChatLines::CHANGES, $this->rows('SELECT COUNT(*) FROM private_chat_kept_words'), 'the same words again are no change');
        $this->groups->remove(self::LEARNCO, self::LINA, $this->group, $id);
    }

    public function testTakingAMessageBackLeavesATraceThatSaysWho(): void
    {
        $mine = $this->say(self::LINA, 'Oops');
        $theirs = $this->say(self::NOUR, 'Rude words');
        $this->refused(403, fn () => $this->groups->remove(self::LEARNCO, self::LINA, $this->group, $theirs));
        $this->refused(403, fn () => $this->groups->remove(self::LEARNCO, self::HALA, $this->group, $theirs));

        $this->groups->remove(self::LEARNCO, self::LINA, $this->group, $mine);
        $this->groups->remove(self::LEARNCO, self::CARLA, $this->group, $theirs);

        $seen = array_column($this->groups->messages(self::LEARNCO, self::LINA, $this->group, null, null), null, 'id');
        self::assertSame(['', 'author'], [$seen[$mine]['body'], $seen[$mine]['removed']]);
        self::assertSame(['', 'managers', false], [$seen[$theirs]['body'], $seen[$theirs]['removed'], $seen[$theirs]['can_delete']]);
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM audit_log WHERE action = 'private_chat.message_removed'"), 'only what a manager removed');
        $this->refused(404, fn () => $this->groups->remove(self::LEARNCO, self::CARLA, $this->group, $mine));

        $old = $this->say(self::LINA, 'Long ago');
        $this->pdo->exec("UPDATE messages SET created_at = '2026-01-01 00:00:00' WHERE id = {$old}");
        $this->refused(403, fn () => $this->groups->remove(self::LEARNCO, self::LINA, $this->group, $old));
        $this->groups->remove(self::LEARNCO, self::CARLA, $this->group, $old);

        $chat = $this->direct();
        $first = $this->directs->messages(self::LEARNCO, self::LINA, $chat, null, null)[0]['id'];
        $this->refused(403, fn () => $this->directs->remove(self::LEARNCO, self::CARLA, $chat, $first));
        $this->refused(404, fn () => $this->groups->remove(self::LEARNCO, self::CARLA, $this->group, $first), 'a message of another chat');
        $this->directs->remove(self::LEARNCO, self::LINA, $chat, $first);
        self::assertSame('author', $this->directs->messages(self::LEARNCO, self::CARLA, $chat, null, null)[0]['removed']);
    }

    public function testFilesFollowWhoMayReadAndSend(): void
    {
        $file = $this->groups->upload(self::LEARNCO, self::LINA, $this->group, self::PNG . 'x', 'image/png', 'page.png');
        $this->refused(404, fn () => $this->groups->file(self::LEARNCO, self::CARLA, $this->group, $file['id']));
        $this->refused(422, fn () => $this->groups->post(self::LEARNCO, self::NOUR, $this->group, '', null, [$file['id']]));
        $sent = $this->groups->post(self::LEARNCO, self::LINA, $this->group, '', null, [$file['id']]);
        self::assertSame(['page.png'], array_column($sent['files'], 'filename'));
        self::assertSame(self::PNG . 'x', $this->groups->file(self::LEARNCO, self::NOUR, $this->group, $file['id'])['bytes']);
        $this->refused(404, fn () => $this->groups->file(self::LEARNCO, self::ADAM, $this->group, $file['id']));
        $chat = $this->direct();
        $this->refused(404, fn () => $this->directs->file(self::LEARNCO, self::LINA, $chat, $file['id']), 'a file of another chat');

        $this->refused(422, fn () => $this->groups->upload(self::LEARNCO, self::LINA, $this->group, 'a,b', 'text/csv', 'names.csv'));
        self::assertSame('file', $this->groups->upload(self::LEARNCO, self::CARLA, $this->group, 'a,b', 'text/csv', 'names.csv')['kind'], 'staff send what team chat takes');
        $this->settings->change(self::LEARNCO, self::ADAM, ['file_max_mb' => 1]);
        $big = self::PNG . str_repeat('x', 1024 * 1024);
        $this->refused(422, fn () => $this->groups->upload(self::LEARNCO, self::LINA, $this->group, $big, 'image/png', 'big.png'));
        foreach ([0, 11, '5'] as $wrong) {
            $this->refused(422, fn () => $this->settings->change(self::LEARNCO, self::ADAM, ['file_max_mb' => $wrong]));
        }

        $this->groups->change(self::LEARNCO, self::CARLA, $this->group, ['files' => false]);
        $this->refused(403, fn () => $this->groups->upload(self::LEARNCO, self::LINA, $this->group, self::PNG, 'image/png', 'a.png'));
        $this->directs->upload(self::LEARNCO, self::LINA, $chat, self::PNG, 'image/png', 'a.png');
        $this->settings->change(self::LEARNCO, self::ADAM, ['may_send_files' => false]);
        $this->refused(403, fn () => $this->directs->upload(self::LEARNCO, self::LINA, $chat, self::PNG, 'image/png', 'a.png'));

        $this->groups->remove(self::LEARNCO, self::LINA, $this->group, $sent['id']);
        $this->refused(404, fn () => $this->groups->file(self::LEARNCO, self::LINA, $this->group, $file['id']));
        $this->monthLater();
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM chat_attachments WHERE id = {$file['id']}"));
    }

    public function testPrivatePeopleAreSlowedDownAndStaffAreNot(): void
    {
        for ($i = 0; $i < PrivateChatLines::LINES_IN_TEN_MINUTES; $i++) {
            $this->groups->post(self::LEARNCO, self::LINA, $this->group, "Line {$i}", "line-{$i}-client");
            $this->groups->post(self::LEARNCO, self::CARLA, $this->group, "Line {$i}");
        }
        $this->refused(429, fn () => $this->groups->post(self::LEARNCO, self::LINA, $this->group, 'One more'));
        self::assertSame('Line 0', $this->groups->post(self::LEARNCO, self::LINA, $this->group, 'Line 0', 'line-0-client')['body'], 'the same line again is not a new one');
        $this->groups->post(self::LEARNCO, self::CARLA, $this->group, 'One more');
        $this->groups->post(self::LEARNCO, self::NOUR, $this->group, 'Mine');

        for ($i = 0; $i < PrivateChatLines::FILES_IN_AN_HOUR; $i++) {
            $this->groups->upload(self::LEARNCO, self::NOUR, $this->group, self::PNG, 'image/png', 'a.png');
        }
        $this->refused(429, fn () => $this->groups->upload(self::LEARNCO, self::NOUR, $this->group, self::PNG, 'image/png', 'a.png'));
    }

    // ── Stopping and closing ─────────────────────────────────────────────────

    public function testManagersStopSomebodyWritingAndLetThemAgain(): void
    {
        foreach ([self::LINA, self::HALA] as $who) {
            $this->refused(403, fn () => $this->groups->stop(self::LEARNCO, $who, $this->group, self::NOUR, 'day'));
        }
        $this->refused(409, fn () => $this->groups->stop(self::LEARNCO, self::CARLA, $this->group, self::OMAR, 'day'));
        $this->refused(404, fn () => $this->groups->stop(self::LEARNCO, self::CARLA, $this->group, self::ADAM, 'day'));
        $this->refused(422, fn () => $this->groups->stop(self::LEARNCO, self::CARLA, $this->group, self::LINA, 'year'));

        $shown = $this->groups->stop(self::LEARNCO, self::CARLA, $this->group, self::LINA, 'undone');
        self::assertSame([['profile_id' => self::LINA, 'name' => 'Lina Learner', 'until' => null]], $shown['stopped']);
        self::assertSame('stopped', $this->groups->show(self::LEARNCO, self::LINA, $this->group)['why_not']);
        self::assertArrayNotHasKey('stopped', $this->groups->show(self::LEARNCO, self::NOUR, $this->group));
        $this->refused(403, fn () => $this->say(self::LINA, 'Hello'));
        $this->refused(403, fn () => $this->groups->upload(self::LEARNCO, self::LINA, $this->group, self::PNG, 'image/png', 'a.png'));
        $this->groups->stop(self::LEARNCO, self::CARLA, $this->group, self::HALA, 'day');
        $this->refused(403, fn () => $this->say(self::HALA, 'Hello'));

        self::assertCount(1, $this->groups->letWrite(self::LEARNCO, self::OMAR, $this->group, self::LINA)['stopped']);
        $this->say(self::LINA, 'Thank you');
        $this->groups->stop(self::LEARNCO, self::CARLA, $this->group, self::LINA, 'week');
        self::assertNotNull($this->groups->show(self::LEARNCO, self::LINA, $this->group)['stopped_until']);
        $this->pdo->exec("UPDATE private_chat_stopped SET until = '2026-01-01 00:00:00'");
        $this->say(self::LINA, 'The week is over');
    }

    public function testACoachClosesOneChatAndOpensItAgain(): void
    {
        $chat = $this->direct();
        $this->refused(403, fn () => $this->directs->setClosed(self::LEARNCO, self::LINA, $chat, true));
        $this->directs->setClosed(self::LEARNCO, self::CARLA, $chat, true);

        foreach ([self::LINA, self::CARLA] as $who) {
            self::assertSame('closed', $this->directs->show(self::LEARNCO, $who, $chat)['why_not']);
            self::assertCount(1, $this->directs->messages(self::LEARNCO, $who, $chat, null, null));
            $this->refused(403, fn () => $this->directs->post(self::LEARNCO, $who, $chat, 'Hello'));
        }
        self::assertSame($chat, $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'], 'opening it leads to the same closed chat');
        $this->refused(403, fn () => $this->directs->post(self::LEARNCO, self::LINA, $chat, 'Hello'));

        $this->refused(403, fn () => $this->directs->setClosed(self::LEARNCO, self::LINA, $chat, false));
        $this->directs->setClosed(self::LEARNCO, self::CARLA, $chat, false);
        $this->directs->post(self::LEARNCO, self::LINA, $chat, 'Hello again');
    }

    // ── Reports ──────────────────────────────────────────────────────────────

    public function testAReportKeepsTheMessageAndTheFiveBeforeIt(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->say(self::CARLA, "Before {$i}");
        }
        $bad = $this->say(self::NOUR, 'Kumquat');
        $after = $this->say(self::LINA, 'Afterwards');
        $id = $this->report(self::LINA, $bad, 'unkind', ' It hurt. ');
        self::assertSame($id, $this->report(self::LINA, $bad), 'again is the same report');
        $this->groups->remove(self::LEARNCO, self::NOUR, $this->group, $bad);

        foreach ([self::CARLA, self::OMAR, self::ADAM] as $who) {
            $shown = $this->reports->show(self::LEARNCO, $who, $id);
            self::assertSame(['Before 3', 'Before 4', 'Before 5', 'Before 6', 'Before 7', 'Kumquat'], array_column($shown['messages'], 'body'));
            self::assertSame(['Nour Learner', 'Lina Learner', 'It hurt.', 'Class 4B'], [$shown['about']['name'], $shown['reported_by']['name'], $shown['note'], $shown['group']['en']]);
        }
        self::assertGreaterThan($bad, $after);

        $this->refused(422, fn () => $this->report(self::NOUR, $after, 'because'));
        $this->refused(422, fn () => $this->report(self::LINA, $after));
        $this->refused(404, fn () => $this->report(self::ADAM, $after), 'not in the group');
    }

    // ── What a line said before ──────────────────────────────────────────────

    public function testAThreatTakenBackCanStillBeReported(): void
    {
        $chat = $this->direct();
        $file = $this->directs->upload(self::LEARNCO, self::CARLA, $chat, self::PNG . 'threat', 'image/png', 'threat.png')['id'];
        $bad = $this->directs->post(self::LEARNCO, self::CARLA, $chat, 'Kumquat', files: [$file])['id'];
        $this->directs->remove(self::LEARNCO, self::CARLA, $chat, $bad);
        $trace = fn (int $who): array => array_column($this->directs->messages(self::LEARNCO, $who, $chat, null, null), null, 'id')[$bad];
        self::assertSame(['', true, false], [$trace(self::LINA)['body'], $trace(self::LINA)['can_report'], $trace(self::CARLA)['can_report']]);
        $id = $this->reports->report(self::LEARNCO, self::LINA, $chat, $bad, 'threat', null)['id'];

        $shown = $this->reports->show(self::LEARNCO, self::ADAM, $id);
        self::assertSame([['Good morning', null], ['Kumquat', 'taken_back']], array_map(static fn (array $m): array => [$m['body'], $m['was']], $shown['messages']));
        self::assertNotNull($shown['messages'][1]['until']);
        self::assertSame('Carla Coach', $shown['about']['name']);
        self::assertSame(self::PNG . 'threat', $this->reports->file(self::LEARNCO, self::ADAM, $id, $file)['bytes']);
        foreach ([self::LINA, self::CARLA] as $who) {
            $this->refused(404, fn () => $this->directs->file(self::LEARNCO, $who, $chat, $file));
        }

        // Taken away by the managers, it is the same.
        $rude = $this->say(self::NOUR, 'Rude words');
        $this->groups->remove(self::LEARNCO, self::CARLA, $this->group, $rude);
        $last = $this->reports->show(self::LEARNCO, self::ADAM, $this->report(self::LINA, $rude))['messages'];
        self::assertSame(['Rude words', 'removed'], [end($last)['body'], end($last)['was']]);
    }

    public function testAReportShowsEveryWordingOfTheMessageItIsAbout(): void
    {
        $before = $this->say(self::HALA, 'Helo');
        $this->groups->edit(self::LEARNCO, self::HALA, $this->group, $before, 'Hello');
        $bad = $this->say(self::NOUR, 'Kumquat');
        $this->groups->edit(self::LEARNCO, self::NOUR, $this->group, $bad, 'Persimmon');
        $this->groups->edit(self::LEARNCO, self::NOUR, $this->group, $bad, 'Have a nice day');
        $id = $this->report(self::LINA, $bad);
        $wordings = static fn (array $report): array => array_map(static fn (array $m): array => [$m['body'], $m['was']], $report['messages']);

        self::assertSame(
            [['Hello', null], ['Kumquat', 'changed'], ['Persimmon', 'changed'], ['Have a nice day', null]],
            $wordings($this->reports->show(self::LEARNCO, self::ADAM, $id)),
            'and of the lines before it, only what they say now'
        );
        // Dismissed, then changed for the worse: that is a new report. Unchanged, it is the one they made.
        $this->reports->decide(self::LEARNCO, self::ADAM, $id, [], null);
        self::assertSame($id, $this->report(self::LINA, $bad));
        $this->pdo->exec("UPDATE private_chat_reports SET decided_at = '2026-01-01 00:00:00'");
        self::assertGreaterThan($id, $this->report(self::LINA, $bad));
    }

    public function testAfterThirtyDaysTheEarlierWordsAreGoneUnlessAnOpenReportHoldsThem(): void
    {
        $file = $this->groups->upload(self::LEARNCO, self::NOUR, $this->group, self::PNG, 'image/png', 'a.png')['id'];
        $held = $this->groups->post(self::LEARNCO, self::NOUR, $this->group, 'Held', null, [$file])['id'];
        for ($i = 0; $i < 5; $i++) {
            $this->say(self::OMAR, 'Between');
        }
        $taken = $this->say(self::NOUR, 'Kumquat');
        $edited = $this->say(self::NOUR, 'Persimmon');
        $this->groups->remove(self::LEARNCO, self::NOUR, $this->group, $held);
        $this->groups->remove(self::LEARNCO, self::NOUR, $this->group, $taken);
        $this->groups->edit(self::LEARNCO, self::NOUR, $this->group, $edited, 'Good morning');
        $id = $this->report(self::LINA, $held);

        self::assertSame(['deleted' => 0], (new PrivateChatKeptWordsJob($this->lines(...)))->handle([]), 'not yet');
        $this->monthLater();
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM private_chat_kept_words'));
        $this->refused(404, fn () => $this->report(self::LINA, $taken));
        self::assertNotContains('Persimmon', array_column($this->reports->show(self::LEARNCO, self::ADAM, $this->report(self::LINA, $edited))['messages'], 'body'));
        $this->refused(404, fn () => $this->report(self::HALA, $held), 'held for the open report alone');
        self::assertSame(['Held'], array_column($this->reports->show(self::LEARNCO, self::ADAM, $id)['messages'], 'body'));
        self::assertSame(self::PNG, $this->reports->file(self::LEARNCO, self::ADAM, $id, $file)['bytes']);

        $this->reports->decide(self::LEARNCO, self::ADAM, $id, [], null);
        $this->monthLater();
        self::assertSame([0, 0], [$this->rows('SELECT COUNT(*) FROM private_chat_kept_words'), $this->rows("SELECT COUNT(*) FROM chat_attachments WHERE id = {$file}")]);
    }

    public function testAFileThatCannotBeDeletedHoldsUpNothingElse(): void
    {
        $gone = [];
        foreach (['stuck', 'fine'] as $name) {
            $file = $this->groups->upload(self::LEARNCO, self::NOUR, $this->group, self::PNG . $name, 'image/png', "{$name}.png")['id'];
            $gone[$name] = $this->groups->post(self::LEARNCO, self::NOUR, $this->group, 'Kumquat', null, [$file])['id'];
        }
        $gone['words'] = $this->say(self::NOUR, 'Persimmon');
        foreach ($gone as $id) {
            $this->groups->remove(self::LEARNCO, self::NOUR, $this->group, $id);
        }
        $this->pdo->exec("UPDATE private_chat_kept_words SET gone_at = '" . gmdate('Y-m-d H:i:s', time() - 31 * 86400) . "'");
        $key = $this->pdo->query("SELECT f.storage_key FROM stored_files f WHERE f.filename = 'stuck.png'");
        $key = $key === false ? '' : (string) $key->fetchColumn();
        $disk = new LocalStorageDriver($this->root);
        $broken = self::createStub(StorageDriverInterface::class);
        $broken->method('delete')->willReturnCallback(static fn (string $one) => $one === $key ? throw new StorageException("Cannot delete key: {$one}") : $disk->delete($one));
        $log = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $message . json_encode($context);
            }
        };

        try {
            (new PrivateChatKeptWordsJob(fn (): PrivateChatLines => new PrivateChatLines($this->pdo, new ChatRepository($this->pdo), new ChatAttachments($this->pdo, $broken)), $log))->handle([]);
            self::fail('the job hid the failure');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('1 earlier wordings of private chats could not be deleted (2 were)', $e->getMessage());
        }
        self::assertSame([1, $gone['stuck']], [$this->rows('SELECT COUNT(*) FROM private_chat_kept_words'), $this->rows('SELECT message_id FROM private_chat_kept_words')]);
        self::assertCount(1, $log->lines);
        self::assertStringContainsString((string) $gone['stuck'], $log->lines[0]);
        foreach (['Kumquat', 'stuck', $key] as $never) {
            self::assertStringNotContainsString($never, $log->lines[0]);
        }
        self::assertTrue($disk->exists($key));

        self::assertSame(['deleted' => 1], (new PrivateChatKeptWordsJob($this->lines(...), $log))->handle([]), 'the next run');
        self::assertFalse($disk->exists($key));

        // Where files aren't set up, words still go.
        $id = $this->say(self::NOUR, 'Quince');
        $this->groups->remove(self::LEARNCO, self::NOUR, $this->group, $id);
        $this->pdo->exec("UPDATE private_chat_kept_words SET gone_at = '2026-01-01 00:00:00'");
        self::assertSame(['deleted' => 1, 'failed' => 0], (new PrivateChatLines($this->pdo, new ChatRepository($this->pdo)))->forgetOld());
    }

    /** Only a report's copy reads the kept words: no other PHP names their table. */
    public function testNobodyElseReachesTheKeptWords(): void
    {
        $bad = $this->say(self::NOUR, 'Kumquat');
        $this->groups->edit(self::LEARNCO, self::NOUR, $this->group, $bad, 'Persimmon');
        $this->groups->remove(self::LEARNCO, self::NOUR, $this->group, $bad);
        $id = $this->report(self::LINA, $bad);
        $seen = [];
        foreach ([self::CARLA, self::HALA, self::LINA, self::NOUR] as $who) {
            $seen[] = $this->groups->messages(self::LEARNCO, $who, $this->group, null, null);
            $seen[] = $this->groups->show(self::LEARNCO, $who, $this->group);
            $seen[] = $this->groups->mine(self::LEARNCO, $who);
        }
        $seen[] = [$this->reports->toDecide(self::LEARNCO, self::ADAM), $this->reports->mine(self::LEARNCO, self::LINA)];
        $seen[] = (new PrivateReportsInboxSource(fn (): PrivateChatReports => $this->reports))->list(self::LEARNCO, self::ADAM, true, 10, 0);
        $log = $this->pdo->query('SELECT * FROM audit_log');
        $seen[] = $log === false ? [] : $log->fetchAll(PDO::FETCH_ASSOC);
        $words = json_encode($seen, JSON_THROW_ON_ERROR);
        foreach (['Kumquat', 'Persimmon'] as $never) {
            self::assertStringNotContainsString($never, $words);
        }
        foreach ([self::NOUR, self::LINA, self::HALA] as $who) {
            $this->refused(404, fn () => $this->reports->show(self::LEARNCO, $who, $id));
        }

        $root = dirname(__DIR__, 3);
        $named = [];
        foreach (['src', 'plugins', 'public'] as $dir) {
            if (!is_dir("{$root}/{$dir}")) {
                continue;
            }
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$dir}", \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'private_chat_kept_words')) {
                    $named[] = $file->getFilename();
                }
            }
        }
        sort($named);
        self::assertSame(['CoreTables.php', 'PrivateChatLines.php', 'TenantOwnedTables.php', 'WorkspaceData.php'], $named, 'WorkspaceData only says that no export has them.');
    }

    public function testTheOneItIsAboutNeverLearnsOfItAndTheOneWhoReportedLearnsItWasHandled(): void
    {
        $id = $this->report(self::LINA, $this->say(self::NOUR, 'Kumquat'));
        self::assertSame([false], array_column($this->reports->mine(self::LEARNCO, self::LINA), 'handled'));
        self::assertSame([], $this->reports->mine(self::LEARNCO, self::NOUR));
        foreach ([self::LINA, self::NOUR, self::HALA] as $who) {
            $this->refused(404, fn () => $this->reports->show(self::LEARNCO, $who, $id));
            $this->refused(404, fn () => $this->reports->decide(self::LEARNCO, $who, $id, [], null));
            self::assertSame([], $this->reports->toDecide(self::LEARNCO, $who));
            self::assertFalse($this->reports->decides(self::LEARNCO, $who), 'the page of reports is not for them');
        }
        self::assertTrue($this->reports->decides(self::LEARNCO, self::CARLA));
        $this->refused(404, fn () => $this->reports->show(self::BAKERY, self::ADAM, $id));

        $this->reports->decide(self::LEARNCO, self::CARLA, $id, [], null);
        $mine = $this->reports->mine(self::LEARNCO, self::LINA)[0];
        self::assertTrue($mine['handled']);
        self::assertArrayNotHasKey('outcome', $mine);
    }

    public function testAManagerDecidesAndTheCopyGoes(): void
    {
        $bad = $this->say(self::NOUR, 'Kumquat');
        $id = $this->report(self::LINA, $bad);
        $this->refused(422, fn () => $this->reports->decide(self::LEARNCO, self::CARLA, $id, ['shout'], null));
        $this->refused(422, fn () => $this->reports->decide(self::LEARNCO, self::CARLA, $id, ['close'], null));
        $this->refused(422, fn () => $this->reports->decide(self::LEARNCO, self::CARLA, $id, ['stop'], null));

        $done = $this->reports->decide(self::LEARNCO, self::CARLA, $id, ['stop', 'remove'], 'week');
        self::assertSame([['remove', 'stop'], 'Carla Coach', []], [$done['outcome'], $done['decided_by'], $done['messages']]);
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM private_chat_report_lines'));
        self::assertSame('managers', array_column($this->groups->messages(self::LEARNCO, self::LINA, $this->group, null, null), 'removed', 'id')[$bad]);
        $this->refused(403, fn () => $this->say(self::NOUR, 'Again'));
        $this->refused(409, fn () => $this->reports->decide(self::LEARNCO, self::OMAR, $id, [], null));
        self::assertSame([], $this->reports->toDecide(self::LEARNCO, self::OMAR));
        self::assertCount(1, $this->reports->toDecide(self::LEARNCO, self::OMAR, false));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM audit_log WHERE CAST(metadata AS TEXT) LIKE '%Kumquat%'"), 'never the words');
    }

    public function testAReportAboutAManagerOrOneToOneIsOnlyForTheModerators(): void
    {
        $group = $this->report(self::LINA, $this->say(self::CARLA, 'Unfair words'));
        $chat = $this->direct();
        $said = $this->directs->post(self::LEARNCO, self::CARLA, $chat, 'More words')['id'];
        $direct = $this->reports->report(self::LEARNCO, self::LINA, $chat, $said, 'threat', null)['id'];

        foreach ([$group, $direct] as $id) {
            foreach ([self::CARLA, self::OMAR] as $manager) {
                $this->refused(404, fn () => $this->reports->show(self::LEARNCO, $manager, $id));
                $this->refused(404, fn () => $this->reports->decide(self::LEARNCO, $manager, $id, [], null));
            }
            self::assertSame($id, $this->reports->show(self::LEARNCO, self::ADAM, $id)['id']);
        }
        $this->refused(409, fn () => $this->reports->decide(self::LEARNCO, self::ADAM, $group, ['stop'], 'day'));
        $this->refused(422, fn () => $this->reports->decide(self::LEARNCO, self::ADAM, $direct, ['stop'], 'day'));

        $this->reports->decide(self::LEARNCO, self::ADAM, $direct, ['close', 'remove'], null);
        self::assertSame(['closed', 'moderators'], [$this->directs->show(self::LEARNCO, self::LINA, $chat)['why_not'], $this->directs->show(self::LEARNCO, self::LINA, $chat)['closed_as']]);
        self::assertSame('moderators', array_column($this->directs->messages(self::LEARNCO, self::LINA, $chat, null, null), 'removed', 'id')[$said]);
        $this->refused(403, fn () => $this->directs->setClosed(self::LEARNCO, self::CARLA, $chat, false), 'closed after a report');
    }

    /** Somebody named in a report can't handle it: the one it is about, or the one who made it. */
    public function testNobodyNamedInAReportHandlesIt(): void
    {
        $this->moderators = [self::ADAM, self::CARLA, self::OMAR];
        $about = $this->report(self::LINA, $this->say(self::CARLA, 'Unfair words'));
        $by = $this->report(self::OMAR, $this->say(self::NOUR, 'Rude words'));

        foreach ([[self::CARLA, $about], [self::OMAR, $by]] as [$named, $id]) {
            $this->refused(404, fn () => $this->reports->show(self::LEARNCO, $named, $id));
            $this->refused(404, fn () => $this->reports->decide(self::LEARNCO, $named, $id, [], null));
            self::assertNotContains($id, array_column($this->reports->toDecide(self::LEARNCO, $named), 'id'));
        }
        self::assertSame([$by], array_column($this->reports->toDecide(self::LEARNCO, self::CARLA), 'id'));
        self::assertSame([$about], array_column($this->reports->toDecide(self::LEARNCO, self::OMAR), 'id'));
        self::assertSame([$about, $by], array_column($this->reports->toDecide(self::LEARNCO, self::ADAM), 'id'), 'the longest waiting first');
    }

    /** Whoever may handle the report undoes the closing, sees nothing of the chat, and it is in the record. */
    public function testAClosingAfterAReportIsUndoneByWhoeverMayHandleThatReport(): void
    {
        $this->moderators = [self::ADAM, self::MONA, self::CARLA];
        $chat = $this->direct();
        $said = $this->directs->post(self::LEARNCO, self::CARLA, $chat, 'Unfair words')['id'];
        $id = $this->reports->report(self::LEARNCO, self::LINA, $chat, $said, 'unkind', null)['id'];
        $this->refused(409, fn () => $this->reports->openAgain(self::LEARNCO, self::ADAM, $id), 'nothing is closed');
        self::assertTrue($this->reports->decide(self::LEARNCO, self::ADAM, $id, ['close'], null)['can_open_again']);

        foreach ([self::CARLA, self::LINA, self::OMAR, self::NOUR] as $who) {
            $this->refused(404, fn () => $this->reports->openAgain(self::LEARNCO, $who, $id));
        }
        self::assertSame('closed', $this->directs->show(self::LEARNCO, self::LINA, $chat)['why_not']);
        $answer = $this->reports->openAgain(self::LEARNCO, self::MONA, $id);
        self::assertSame([[], false, ['close']], [$answer['messages'], $answer['can_open_again'], $answer['outcome']]);
        self::assertNull($this->directs->show(self::LEARNCO, self::LINA, $chat)['why_not']);
        $this->refused(404, fn () => $this->directs->show(self::LEARNCO, self::MONA, $chat));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM audit_log WHERE action = 'private_chat.opened_again' AND target_id = {$chat}"));

        // Closed since by its member of staff, that is theirs alone to undo.
        $this->directs->setClosed(self::LEARNCO, self::CARLA, $chat, true);
        self::assertFalse($this->reports->show(self::LEARNCO, self::ADAM, $id)['can_open_again']);
        $this->refused(409, fn () => $this->reports->openAgain(self::LEARNCO, self::ADAM, $id));
    }

    public function testTheOwnersHearOfAReportNobodyCanHandleAndNothingOfIt(): void
    {
        foreach ([self::MONA, self::OMAR] as $owner) {
            $this->pdo->exec("INSERT INTO workspace_owners (tenant_id, profile_id, created_at) VALUES (1, {$owner}, CURRENT_TIMESTAMP)");
        }
        $this->moderators = [self::ADAM, self::CARLA];
        $chat = $this->direct();
        $said = $this->directs->post(self::LEARNCO, self::CARLA, $chat, 'Kumquat')['id'];
        $id = $this->reports->report(self::LEARNCO, self::LINA, $chat, $said, 'threat', 'It hurt.')['id'];
        $inGroup = $this->report(self::LINA, $this->say(self::NOUR, 'Rude'));
        self::assertSame([], $this->reports->needsSomebodyElse(self::LEARNCO, self::MONA), 'Adam can');

        $this->moderators = [self::CARLA];
        self::assertSame([$id], array_column($this->reports->needsSomebodyElse(self::LEARNCO, self::MONA), 'id'), 'the managers handle the one in the group');
        foreach ([self::ADAM, self::CARLA, self::LINA] as $who) {
            self::assertSame([], $this->reports->needsSomebodyElse(self::LEARNCO, $who), 'not an owner');
        }
        $inbox = new PrivateReportsInboxSource(fn (): PrivateChatReports => $this->reports);
        $item = $inbox->list(self::LEARNCO, self::MONA, true, 10, 0)[0];
        self::assertSame(['A report needs someone else to handle it', 'waiting', 'private_chat_report_for_nobody', null, null, ['text' => 'private_chat_report_for_nobody']], [$item->title, $item->status, $item->resourceType, $item->resourceId, $item->sender, $item->meta]);
        $words = json_encode($item, JSON_THROW_ON_ERROR);
        foreach (['Kumquat', 'It hurt', 'threat', 'Carla', 'Lina'] as $never) {
            self::assertStringNotContainsString($never, $words);
        }
        $this->refused(404, fn () => $this->reports->show(self::LEARNCO, self::MONA, $id), 'told of it, not let into it');
        self::assertSame([$inGroup], array_column($this->reports->toDecide(self::LEARNCO, self::OMAR), 'id'));
        self::assertSame(3, $inbox->count(self::LEARNCO, self::OMAR, true), 'one to handle, one that needs somebody, and too few who handle them');

        $this->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id, created_at) VALUES (1, ' . self::CARLA . ', CURRENT_TIMESTAMP)');
        self::assertSame([], $this->reports->needsSomebodyElse(self::LEARNCO, self::CARLA), 'the one it is about is not told, owner or not');
        $this->moderators = [self::CARLA, self::ADAM];
        self::assertSame([], $this->reports->needsSomebodyElse(self::LEARNCO, self::MONA), 'somebody was found');
    }

    /** Told before they send it, and it waits for whoever is given the task later. */
    public function testWhoeverReportsIsToldWhenNobodyHereCanReadIt(): void
    {
        $chat = $this->direct();
        $bad = $this->directs->post(self::LEARNCO, self::CARLA, $chat, 'Kumquat')['id'];
        self::assertSame(['somebody' => true, 'outside_contact' => null], $this->reports->whoHandles(self::LEARNCO, self::LINA, $chat, $bad));

        $this->moderators = [self::CARLA];
        self::assertSame(['somebody' => false, 'outside_contact' => null], $this->reports->whoHandles(self::LEARNCO, self::LINA, $chat, $bad));
        $this->settings->setOutsideContact(self::LEARNCO, ' help@example.com ');
        self::assertSame(['somebody' => false, 'outside_contact' => 'help@example.com'], $this->reports->whoHandles(self::LEARNCO, self::LINA, $chat, $bad));
        $this->refused(422, fn () => $this->settings->setOutsideContact(self::LEARNCO, str_repeat('x', 201)));
        // In the group its other managers can, but not when it is about a manager.
        $rude = $this->say(self::NOUR, 'Rude');
        self::assertTrue($this->reports->whoHandles(self::LEARNCO, self::LINA, $this->group, $rude)['somebody']);
        self::assertFalse($this->reports->whoHandles(self::LEARNCO, self::LINA, $this->group, $this->say(self::CARLA, 'Unfair'))['somebody']);
        foreach ([self::ADAM, self::NOUR] as $who) {
            $this->refused(404, fn () => $this->reports->whoHandles(self::LEARNCO, $who, $chat, $bad), 'not in the chat');
        }

        $id = $this->reports->report(self::LEARNCO, self::LINA, $chat, $bad, 'threat', null)['id'];
        $this->refused(404, fn () => $this->reports->show(self::LEARNCO, self::CARLA, $id));
        $inbox = new PrivateReportsInboxSource(fn (): PrivateChatReports => $this->reports);
        self::assertNotContains((string) $id, array_map(static fn ($item): ?string => $item->resourceId, $inbox->list(self::LEARNCO, self::CARLA, true, 10, 0)), 'never the one it is about');
        $this->moderators = [self::CARLA, self::MONA];
        self::assertSame([(string) $id], array_map(static fn ($item): ?string => $item->resourceId, $inbox->list(self::LEARNCO, self::MONA, true, 10, 0)), 'it waits for her');
        self::assertSame('Kumquat', array_column($this->reports->show(self::LEARNCO, self::MONA, $id)['messages'], 'body')[1]);
    }

    public function testFewerThanTwoHandlersIsAWarningForThemAndTheOwners(): void
    {
        $this->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id, created_at) VALUES (1, ' . self::MONA . ', CURRENT_TIMESTAMP)');
        $inbox = new PrivateReportsInboxSource(fn (): PrivateChatReports => $this->reports);
        $rows = fn (int $who): array => array_map(static fn ($item): array => [$item->resourceType, $item->resourceId, $item->meta['handlers'] ?? null], $inbox->list(self::LEARNCO, $who, true, 10, 0));
        self::assertSame([], $rows(self::MONA));

        $this->moderators = [self::ADAM];
        self::assertSame([['private_chat_few_handlers', 'roles', 1]], $rows(self::MONA));
        self::assertSame([['private_chat_few_handlers', null, 1]], $rows(self::ADAM));
        foreach ([self::CARLA, self::LINA] as $who) {
            self::assertSame([], $rows($who));
        }
        $this->moderators = [];
        self::assertSame([['private_chat_few_handlers', 'roles', 0]], $rows(self::MONA));
        self::assertTrue($this->groups->on(self::LEARNCO), 'the chats stay on');
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => false]);
        self::assertSame([], $rows(self::MONA));
    }

    /** From two to one goes; from one to none, while the chats are on, is taken back whole. */
    public function testTheLastHandlerKeepsThePermissionWhileChatsAreOn(): void
    {
        $moderators = new PrivateChatModerators(
            new PrivateChatRule($this->pdo, new ChatListRegistry()),
            fn (int $tenantId, int $who): bool => $tenantId === self::LEARNCO && $this->rows("SELECT COUNT(*) FROM role_permissions rp JOIN memberships m ON m.role_id = rp.role_id JOIN permissions p ON p.id = rp.permission_id AND p.name = 'chat:moderate' WHERE m.tenant_id = 1 AND m.profile_id = {$who}") > 0
        );
        $guard = new LastReportHandler($this->pdo, $moderators, $this->groups->on(...));
        $permission = $this->rows("SELECT id FROM permissions WHERE name = 'chat:moderate'");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (102, 'one', '', 1, CURRENT_TIMESTAMP), (103, 'two', '', 1, CURRENT_TIMESTAMP)");
        $this->pdo->exec("DELETE FROM role_permissions WHERE permission_id = {$permission}");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (102, {$permission}, CURRENT_TIMESTAMP), (103, {$permission}, CURRENT_TIMESTAMP)");
        $this->pdo->exec('UPDATE memberships SET role_id = 102 WHERE profile_id = ' . self::ADAM);
        $this->pdo->exec('UPDATE memberships SET role_id = 103 WHERE profile_id = ' . self::MONA);
        $take = fn (int $role, int $tenant = self::LEARNCO): Response => $guard->around($tenant, function () use ($role): Response {
            $this->pdo->exec("DELETE FROM role_permissions WHERE role_id = {$role}");

            return Response::json(['data' => []]);
        });

        self::assertSame(200, $take(102)->getStatusCode());
        foreach ([self::LEARNCO, 0] as $tenant) {
            $answer = $take(103, $tenant);
            self::assertSame([409, 1], [$answer->getStatusCode(), $this->rows("SELECT COUNT(*) FROM role_permissions WHERE role_id = 103 AND permission_id = {$permission}")]);
            self::assertStringContainsString('last_report_handler', $answer->getBody());
        }
        // What was taken back is told to nobody, and what is kept only afterwards.
        $told = [];
        $hooks = new HookManager();
        $hooks->listen('role.updated', function (array $data) use (&$told): array {
            $told[] = [$data['id'], $this->pdo->inTransaction()];

            return $data;
        });
        $loud = new LastReportHandler($this->pdo, $moderators, $this->groups->on(...), $hooks);
        $say = fn (int $role, bool $take): int => $loud->around(self::LEARNCO, function () use ($hooks, $role, $take): Response {
            if ($take) {
                $this->pdo->exec("DELETE FROM role_permissions WHERE role_id = {$role}");
            }
            $hooks->dispatch('role.updated', ['id' => $role]);

            return Response::json(['data' => []]);
        })->getStatusCode();
        self::assertSame([409, []], [$say(103, true), $told]);
        self::assertSame([200, [[102, false]]], [$say(102, false), $told]);

        // A connected app that changes roles is counted for too.
        self::assertSame(409, McpCallerScope::runAs((object) ['profile_id' => self::ADAM, 'type' => 'mcp', 'scope' => ['roles:manage']], fn (): Response => $take(103))->getStatusCode());
        self::assertFalse($this->pdo->inTransaction());

        // The ways it is taken away in the app.
        TenantContext::setTenantId(self::LEARNCO);
        $roles = new RolesApiHandler($this->pdo, new HookManager());
        $users = new UsersApiHandler($this->pdo, new HookManager());
        $roles->keepAReportHandler($guard);
        $users->keepAReportHandler($guard);
        $ask = static fn (string $method, string $path, array $body): Request => new Request($method, $path, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        self::assertSame(409, $roles->revokePermissions($ask('DELETE', '/api/roles/103/permissions', ['permissions' => ['chat:moderate']]), ['id' => '103'])->getStatusCode());
        self::assertSame(409, $roles->update($ask('PATCH', '/api/roles/103', ['permissions' => []]), ['id' => '103'])->getStatusCode());
        self::assertSame(409, $users->update($ask('PATCH', '/api/users/' . self::MONA, ['role_id' => 102]), ['id' => (string) self::MONA])->getStatusCode());
        self::assertSame(200, $roles->update($ask('PATCH', '/api/roles/103', ['description' => 'Two']), ['id' => '103'])->getStatusCode());
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM role_permissions WHERE role_id = 103 AND permission_id = {$permission}"));

        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => false]);
        self::assertSame(200, $take(103)->getStatusCode());
    }

    /** The audit log is written by a listener, so what is held back must reach it whole. */
    public function testTheAuditLogHasTheChangeThatWasKeptAndNotTheOneTakenBack(): void
    {
        $permission = $this->rows("SELECT id FROM permissions WHERE name = 'chat:moderate'");
        $this->pdo->exec("DELETE FROM role_permissions WHERE permission_id = {$permission}");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (102, 'one', '', 1, CURRENT_TIMESTAMP), (103, 'two', '', 1, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (102, {$permission}, CURRENT_TIMESTAMP), (103, {$permission}, CURRENT_TIMESTAMP)");
        $this->pdo->exec('UPDATE memberships SET role_id = 102 WHERE profile_id = ' . self::ADAM);
        $this->pdo->exec('UPDATE memberships SET role_id = 103 WHERE profile_id = ' . self::MONA);
        $checker = new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), new PermissionRegistry());
        $moderators = new PrivateChatModerators(new PrivateChatRule($this->pdo, new ChatListRegistry()), static fn (int $tenantId, int $who): bool => $checker->hasPermissionForProfile($who, 'chat:moderate', $tenantId));
        $hooks = new HookManager();
        (new AuditLogger($this->pdo))->subscribe($hooks);
        $roles = new RolesApiHandler($this->pdo, $hooks);
        $roles->keepAReportHandler(new LastReportHandler($this->pdo, $moderators, $this->groups->on(...), $hooks));
        TenantContext::setTenantId(self::LEARNCO);
        AuditContext::set(self::OMAR, '192.0.2.7');
        $take = static fn (int $role): int => $roles->revokePermissions(new Request('DELETE', "/api/roles/{$role}/permissions", ['Content-Type' => 'application/json'], '{"permissions":["chat:moderate"]}'), ['id' => (string) $role])->getStatusCode();
        $log = function (): array {
            $stmt = $this->pdo->query("SELECT tenant_id, actor_user_id, ip_address, target_id, created_at FROM audit_log WHERE action = 'role.updated' ORDER BY id");
            self::assertNotFalse($stmt);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };
        try {
            $from = time();
            self::assertSame(200, $take(102));
            $kept = $log();
            self::assertCount(1, $kept);
            self::assertEquals([self::LEARNCO, self::OMAR, '192.0.2.7', 102], [$kept[0]['tenant_id'], $kept[0]['actor_user_id'], $kept[0]['ip_address'], $kept[0]['target_id']]);
            $at = (int) strtotime($kept[0]['created_at'] . ' UTC');
            self::assertTrue($at >= $from - 1 && $at <= time() + 1, 'when it was done');

            self::assertSame(409, $take(103));
            self::assertSame($kept, $log());
        } finally {
            AuditContext::reset();
        }
    }

    /**
     * With the real permission check: through a unit, a unit above it, a role
     * that is deleted, a place that somebody leaves. Access lent to somebody
     * needs no asking: whoever lends it still has it.
     */
    public function testEveryWayToHoldItCounts(): void
    {
        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $permissions = new PermissionRegistry();
        $lent = new DelegationService(new DelegationRepository($this->pdo), new RoleChecker($database, $permissions), $permissions);
        $checker = new RoleChecker($database, $permissions, null, $lent);
        $rule = new PrivateChatRule($this->pdo, new ChatListRegistry());
        $moderators = new PrivateChatModerators($rule, static fn (int $tenantId, int $who): bool => $checker->hasPermissionForProfile($who, 'chat:moderate', $tenantId));
        $guard = new LastReportHandler($this->pdo, $moderators, $this->groups->on(...));
        $may = function (int $who) use ($moderators): bool {
            RoleChecker::clearCache();

            return $moderators->has(self::LEARNCO, $who);
        };

        $permission = $this->rows("SELECT id FROM permissions WHERE name = 'chat:moderate'");
        $this->pdo->exec("DELETE FROM role_permissions WHERE permission_id = {$permission}");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (102, 'reports', '', 1, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (102, {$permission}, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, created_at) VALUES (1, 1, NULL, 'Office', 'office', CURRENT_TIMESTAMP), (2, 1, 1, 'Front desk', 'front-desk', CURRENT_TIMESTAMP)");
        $this->pdo->exec('INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id, created_at) VALUES (1, 1, 102, CURRENT_TIMESTAMP)');
        $this->pdo->exec('UPDATE memberships SET ou_id = 2 WHERE profile_id = ' . self::ADAM);
        self::assertTrue($may(self::ADAM));

        TenantContext::setTenantId(self::LEARNCO);
        $units = new OusApiHandler($this->pdo, new HookManager());
        $roles = new RolesApiHandler($this->pdo, new HookManager());
        $users = new UsersApiHandler($this->pdo, new HookManager());
        foreach ([$units, $roles, $users] as $handler) {
            $handler->keepAReportHandler($guard);
        }
        $ask = static fn (string $method, string $path, array $body = []): Request => new Request($method, $path, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $adam = (string) self::ADAM;
        $refused = [
            'the role is taken from the unit' => fn (): Response => $units->removeRole($ask('DELETE', '/api/ous/1/roles/102'), ['ouId' => '1', 'roleId' => '102']),
            'the unit moves away' => fn (): Response => $units->update($ask('PATCH', '/api/ous/2', ['parent_id' => null]), ['id' => '2']),
            'the role is deleted' => fn (): Response => $roles->delete($ask('DELETE', '/api/roles/102'), ['id' => '102']),
            'the person moves away' => fn (): Response => $users->update($ask('PATCH', "/api/users/{$adam}", ['ou_id' => null]), ['id' => $adam]),
        ];
        foreach ($refused as $how => $try) {
            $answer = $try();
            self::assertSame(409, $answer->getStatusCode(), $how . ': ' . $answer->getBody());
            self::assertStringContainsString('last_report_handler', $answer->getBody(), $how);
            self::assertTrue($may(self::ADAM), $how);
        }
        self::assertSame(200, $units->update($ask('PATCH', '/api/ous/2', ['description' => 'By the door']), ['id' => '2'])->getStatusCode());

        // What happens by itself never waits, and the owners are told.
        $this->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id, created_at) VALUES (1, ' . self::OMAR . ', CURRENT_TIMESTAMP)');
        $reports = new PrivateChatReports($this->pdo, $rule, $this->groups, $this->directs, new PrivateChatLines($this->pdo, new ChatRepository($this->pdo), new ChatAttachments($this->pdo, new LocalStorageDriver($this->root))), $moderators, new WorkspaceOwners($this->pdo), $this->settings, new AuditLogger($this->pdo));
        self::assertSame(1, $reports->tooFew(self::LEARNCO, self::OMAR));
        $this->pdo->exec("UPDATE memberships SET role_id = 102, ou_id = NULL WHERE profile_id = {$adam}");
        $this->pdo->exec("INSERT INTO permission_delegations (tenant_id, grantor_profile_id, grantee_type, grantee_id, permission, granted_at) VALUES (1, {$adam}, 'profile', " . self::MONA . ", 'chat:moderate', CURRENT_TIMESTAMP)");
        self::assertTrue($may(self::MONA), 'lent to her');
        self::assertNull($reports->tooFew(self::LEARNCO, self::OMAR));
        $this->pdo->exec("UPDATE permission_delegations SET expires_at = '2020-01-01 00:00:00'");
        RoleChecker::clearCache();
        self::assertSame(1, $reports->tooFew(self::LEARNCO, self::OMAR), 'it ran out');
        $this->pdo->exec('DELETE FROM role_permissions WHERE role_id = 102');
        RoleChecker::clearCache();
        self::assertSame(0, $reports->tooFew(self::LEARNCO, self::OMAR), 'a plugin that gave it was turned off');
        self::assertTrue($this->groups->on(self::LEARNCO), 'the chats stay on');
        $inbox = new PrivateReportsInboxSource(static fn (): PrivateChatReports => $reports);
        self::assertSame(['private_chat_few_handlers'], array_map(static fn ($item): ?string => $item->resourceType, $inbox->list(self::LEARNCO, self::OMAR, true, 10, 0)));
    }

    /** A contact that is refused leaves the switches as they were, and the other way round. */
    public function testTheSettingsAreSavedWholeOrNotAtAll(): void
    {
        $now = fn (): array => [$this->settings->get(self::LEARNCO)['may_send_files'], $this->settings->outsideContact(self::LEARNCO)];
        $before = $now();
        $this->refused(422, fn () => $this->settings->changeAll(self::LEARNCO, self::ADAM, ['may_send_files' => !$before[0]], [str_repeat('x', 201)]));
        self::assertSame($before, $now());
        $this->refused(422, fn () => $this->settings->changeAll(self::LEARNCO, self::ADAM, ['file_max_mb' => 0], ['help@example.com']));
        self::assertSame($before, $now());
        self::assertFalse($this->pdo->inTransaction());

        $this->settings->changeAll(self::LEARNCO, self::ADAM, ['may_send_files' => !$before[0]], ['help@example.com']);
        self::assertSame([!$before[0], 'help@example.com'], $now());
    }

    /** `chat:moderate` reads reported messages with the few around them, and nothing else. */
    public function testTheModeratorsReadNothingThatWasNotReported(): void
    {
        $chat = $this->direct();
        $closed = $this->directs->open(self::LEARNCO, self::NOUR, self::CARLA)['id'];
        $this->directs->post(self::LEARNCO, self::NOUR, $closed, 'Private words');
        $this->directs->setClosed(self::LEARNCO, self::CARLA, $closed, true);
        $other = $this->groups->upload(self::LEARNCO, self::LINA, $this->group, self::PNG . 'other', 'image/png', 'other.png')['id'];
        $this->groups->post(self::LEARNCO, self::LINA, $this->group, 'With a file', null, [$other]);
        for ($i = 0; $i < 5; $i++) {
            $this->say(self::CARLA, 'Between');
        }
        $shown = $this->groups->upload(self::LEARNCO, self::NOUR, $this->group, self::PNG . 'shown', 'image/png', 'shown.png')['id'];
        $bad = $this->groups->post(self::LEARNCO, self::NOUR, $this->group, 'Rude', null, [$shown])['id'];
        $id = $this->report(self::LINA, $bad);

        foreach ([$this->group, $chat, $closed] as $any) {
            $this->refused(404, fn () => $this->groups->show(self::LEARNCO, self::ADAM, $any));
            $this->refused(404, fn () => $this->groups->messages(self::LEARNCO, self::ADAM, $any, null, null));
            $this->refused(404, fn () => $this->directs->show(self::LEARNCO, self::ADAM, $any));
            $this->refused(404, fn () => $this->directs->messages(self::LEARNCO, self::ADAM, $any, null, null));
            $this->refused(404, fn () => $this->directs->setClosed(self::LEARNCO, self::ADAM, $any, false));
            $this->refused(404, fn () => $this->groups->remove(self::LEARNCO, self::ADAM, $any, $bad));
        }
        self::assertSame([], $this->groups->mine(self::LEARNCO, self::ADAM));
        self::assertSame([], $this->directs->mine(self::LEARNCO, self::ADAM));
        self::assertCount(6, $this->reports->show(self::LEARNCO, self::ADAM, $id)['messages']);

        self::assertSame(self::PNG . 'shown', $this->reports->file(self::LEARNCO, self::ADAM, $id, $shown)['bytes']);
        $this->refused(404, fn () => $this->reports->file(self::LEARNCO, self::ADAM, $id, $other), 'a file on a message the report does not keep');
        // Taken back, the file stays for the report alone, and goes with it.
        $this->groups->remove(self::LEARNCO, self::NOUR, $this->group, $bad);
        $this->refused(404, fn () => $this->groups->file(self::LEARNCO, self::LINA, $this->group, $shown));
        self::assertSame(self::PNG . 'shown', $this->reports->file(self::LEARNCO, self::ADAM, $id, $shown)['bytes']);
        $this->reports->decide(self::LEARNCO, self::ADAM, $id, [], null);
        $this->refused(404, fn () => $this->reports->file(self::LEARNCO, self::ADAM, $id, $shown));
        $this->monthLater();
        self::assertSame([0, 1], [$this->rows("SELECT COUNT(*) FROM chat_attachments WHERE id = {$shown}"), $this->rows("SELECT COUNT(*) FROM chat_attachments WHERE id = {$other}")]);

        foreach (CoreApiSchemas::routes() as $route) {
            if (str_contains((string) $route['path'], 'private-chats')) {
                self::assertNull($route['requiredPermission'], 'chat:moderate opens no route: ' . $route['path']);
                self::assertDoesNotMatchRegularExpression('/reason|closed$/', str_replace('/direct/{id:\d+}/closed', '', (string) $route['path']), 'reading with a reason, or a list of closed chats, is not built');
            }
        }
    }

    public function testThePermissionGoesToWhoeverSetsUpTheWorkspaceAndNeverToAPrivateRole(): void
    {
        $holders = "SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id AND p.name = '" . CorePermissions::CHAT_MODERATE . "' WHERE rp.role_id = ";
        $settings = $this->rows("SELECT id FROM permissions WHERE name = 'settings:write'");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (100, {$settings}, CURRENT_TIMESTAMP), (101, {$settings}, CURRENT_TIMESTAMP)");
        $this->pdo->exec("DELETE FROM role_permissions WHERE role_id IN (100, 101) AND permission_id IN (SELECT id FROM permissions WHERE name = 'chat:moderate')");
        require_once dirname(__DIR__, 3) . '/database/migrations/472_add_private_chat_safety.php';
        \Database\Migrations\AddPrivateChatSafety::up(Database::withFactory(fn (): PDO => $this->pdo));

        self::assertSame([1, 0], [$this->rows($holders . '100'), $this->rows($holders . '101')]);
        // Given to a private role by hand it does nothing either: its people are not staff.
        $this->moderators = [self::NOUR];
        $id = $this->report(self::LINA, $this->say(self::OMAR, 'Unfair words'));
        self::assertSame([], $this->reports->toDecide(self::LEARNCO, self::NOUR));
        $this->refused(404, fn () => $this->reports->show(self::LEARNCO, self::NOUR, $id));
    }

    public function testTheInboxSaysThatAReportWaitsAndNothingElse(): void
    {
        $inbox = new PrivateReportsInboxSource(fn (): PrivateChatReports => $this->reports);
        self::assertFalse($inbox->isShownTo(self::LEARNCO, self::ADAM));
        $id = $this->report(self::LINA, $this->say(self::NOUR, 'Kumquat'));

        self::assertSame([true, true, false, false], array_map(fn (int $who): bool => $inbox->isShownTo(self::LEARNCO, $who), [self::ADAM, self::CARLA, self::LINA, self::NOUR]));
        $item = $inbox->list(self::LEARNCO, self::ADAM, true, 10, 0)[0];
        self::assertSame(['A message was reported', 'In a group', (string) $id], [$item->title, $item->subtitle, $item->resourceId]);
        self::assertSame(1, $inbox->count(self::LEARNCO, self::CARLA, true));

        $app = McpCallerScope::runAs((object) ['profile_id' => self::ADAM, 'type' => 'mcp', 'scope' => ['chat:moderate']], fn (): array => $inbox->list(self::LEARNCO, self::ADAM, true, 10, 0));
        self::assertSame([], $app, 'a connected app gets no row');
    }

    /** In a one to one chat, the chat alone would tell its member of staff who reported them. */
    public function testTheAuditLogTellsNobodyWhoReportedThem(): void
    {
        $chat = $this->direct();
        // Numbers that no other id in the rows can be.
        $this->pdo->exec("INSERT INTO private_chat_reports (id, tenant_id, conversation_id, message_id, reason, for_moderators, decided_at) SELECT 7000, 1, {$chat}, MIN(id), 'spam', true, CURRENT_TIMESTAMP FROM messages");
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $this->pdo->exec("SELECT setval(pg_get_serial_sequence('private_chat_reports', 'id'), 7000)");
        }
        $said = $this->directs->post(self::LEARNCO, self::CARLA, $chat, 'Kumquat')['id'];
        AuditContext::set(self::LINA, '192.0.2.7');
        try {
            $id = $this->reports->report(self::LEARNCO, self::LINA, $chat, $said, 'threat', 'It hurt.')['id'];
            AuditContext::set(self::ADAM, '192.0.2.8');
            $this->reports->decide(self::LEARNCO, self::ADAM, $id, [], null);
        } finally {
            AuditContext::reset();
        }
        $stmt = $this->pdo->query("SELECT action, actor_user_id, actor_kind, on_behalf_of_profile_id, target_type, target_id, metadata, ip_address FROM audit_log WHERE action LIKE 'private_chat.report%' ORDER BY id");
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        self::assertSame(['private_chat.reported', 'private_chat.report_decided'], array_column($rows, 'action'));
        self::assertSame([[null, null], [self::ADAM, '192.0.2.8']], array_map(static fn (array $r): array => [$r['actor_user_id'] === null ? null : (int) $r['actor_user_id'], $r['ip_address']], $rows), 'who decided is named, who reported is not');
        foreach ($rows as $row) {
            self::assertSame(['private_chat_report', (string) $id], [$row['target_type'], (string) $row['target_id']]);
            self::assertSame([], array_intersect(array_keys((array) json_decode((string) $row['metadata'], true)), ['chat', 'conversation', 'message', 'report', 'author']));
            $all = json_encode($row, JSON_THROW_ON_ERROR);
            self::assertDoesNotMatchRegularExpression("/\\b(?:{$chat}|{$said}|" . self::LINA . '|' . self::CARLA . ')\\b|Lina|Carla|Kumquat|hurt/', str_replace('192.0.2.8', '', $all));
        }
    }

    public function testTheOldestOpenReportsAreNeverCutOff(): void
    {
        $id = $this->report(self::LINA, $this->say(self::NOUR, 'Kumquat'));
        $insert = $this->pdo->prepare("INSERT INTO private_chat_reports (tenant_id, conversation_id, message_id, reason, for_moderators) SELECT tenant_id, conversation_id, message_id, 'spam', true FROM private_chat_reports WHERE id = {$id}");
        for ($i = 0; $i < 501; $i++) {
            $insert->execute();
        }

        self::assertSame([502, $id], [count($this->reports->toDecide(self::LEARNCO, self::ADAM)), $this->reports->toDecide(self::LEARNCO, self::ADAM)[0]['id']]);
    }

    public function testOnePersonCannotBuryTheOthersInReports(): void
    {
        $lines = [];
        for ($i = 0; $i <= 10; $i++) {
            $lines[] = $this->say(self::CARLA, "Line {$i}");
        }
        $first = $this->report(self::LINA, $lines[0]);
        foreach (array_slice($lines, 1, 9) as $line) {
            $this->report(self::LINA, $line);
        }
        $this->refused(429, fn () => $this->report(self::LINA, $lines[10]));
        $this->reports->decide(self::LEARNCO, self::ADAM, $first, [], null);
        $this->report(self::LINA, $lines[10]);
    }

    public function testTheRoutesReachTheRightKindOfChatAndRefuseApps(): void
    {
        $handler = new PrivateChatSafetyApiHandler($this->groups, $this->directs, $this->reports);
        TenantContext::setTenantId(self::LEARNCO);
        $chat = $this->direct();
        $inChat = $this->directs->post(self::LEARNCO, self::LINA, $chat, 'One')['id'];
        $inGroup = $this->say(self::LINA, 'Two');
        $edit = function (string $path, int $id, int $message, string $type = 'access') use ($handler): int {
            $request = new Request('PATCH', "/api/me/private-chats/{$path}{$id}/messages/{$message}", ['Content-Type' => 'application/json'], '{"body":"Changed"}');
            $request->user = (object) ['profile_id' => self::LINA, 'type' => $type];

            return $handler->edit($request, ['id' => (string) $id, 'message' => (string) $message])->getStatusCode();
        };

        self::assertSame([200, 200], [$edit('direct/', $chat, $inChat), $edit('', $this->group, $inGroup)]);
        self::assertSame([404, 404], [$edit('', $chat, $inChat), $edit('direct/', $this->group, $inGroup)]);
        self::assertSame(403, $edit('', $this->group, $inGroup, 'mcp'));
    }

    // ── Files from the customer area (WHIT-1831) ─────────────────────────────

    public function testACustomerSendsAFileWhereTheyMayWriteAndNowhereElse(): void
    {
        $chat = $this->direct();
        foreach (["{$this->group}", "direct/{$chat}"] as $where) {
            [$status, $file] = $this->send(self::LINA, $where, self::PNG . 'x', 'image/png', 'page.png');
            self::assertSame([201, 'page.png'], [$status, $file['filename'] ?? null], $where);
        }
        self::assertSame(404, $this->send(self::NOUR, "direct/{$chat}")[0], 'somebody else\'s chat');

        $this->directs->setClosed(self::LEARNCO, self::CARLA, $chat, true);
        self::assertSame(403, $this->send(self::LINA, "direct/{$chat}")[0], 'a closed chat is read-only');
        $this->groups->stop(self::LEARNCO, self::CARLA, $this->group, self::NOUR, 'day');
        self::assertSame(403, $this->send(self::NOUR, "{$this->group}")[0], 'stopped by a manager');
        $this->groups->change(self::LEARNCO, self::CARLA, $this->group, ['everyone_writes' => false]);
        self::assertSame(403, $this->send(self::LINA, "{$this->group}")[0], 'only the managers write');
        $this->groups->change(self::LEARNCO, self::CARLA, $this->group, ['everyone_writes' => true, 'files' => false]);
        self::assertSame(403, $this->send(self::LINA, "{$this->group}")[0], 'the managers take no files');
    }

    public function testACustomersFilePassesTheChecksOfTheStaffsAndTheOnesForPrivatePeople(): void
    {
        foreach ([['', 'image/png', 'a.png'], ["MZ\x90\x00", 'image/png', 'a.png'], ['<script>1</script>', 'text/html', 'a.html']] as [$bytes, $type, $name]) {
            $staff = $this->send(self::CARLA, "{$this->group}", $bytes, $type, $name)[0];
            self::assertSame([422, 422], [$staff, $this->send(self::LINA, "{$this->group}", $bytes, $type, $name)[0]], $name . ' ' . $type);
        }
        self::assertSame(201, $this->send(self::CARLA, "{$this->group}", 'a,b', 'text/csv', 'a.csv')[0]);
        self::assertSame(422, $this->send(self::LINA, "{$this->group}", 'a,b', 'text/csv', 'a.csv')[0], 'private people send fewer kinds');
        $this->settings->change(self::LEARNCO, self::ADAM, ['file_max_mb' => 1]);
        self::assertSame(422, $this->send(self::LINA, "{$this->group}", self::PNG . str_repeat('x', 1024 * 1024))[0], 'too large');
    }

    public function testACustomersFileOpensForThoseInTheChatOnly(): void
    {
        $file = $this->send(self::LINA, "{$this->group}")[1]['id'];
        $at = "{$this->group}/files/{$file}";
        self::assertSame(404, $this->ask(self::NOUR, $at)->getStatusCode(), 'not sent yet');
        $this->groups->post(self::LEARNCO, self::LINA, $this->group, '', null, [$file]);

        foreach ([self::LINA, self::NOUR, self::CARLA] as $who) {
            self::assertSame([200, self::PNG], [$this->ask($who, $at)->getStatusCode(), $this->ask($who, $at)->getBody()]);
        }
        self::assertSame(404, $this->ask(self::ADAM, $at)->getStatusCode(), 'an administrator who is not in it');
        self::assertSame(404, $this->ask(self::NOUR, 'direct/' . $this->direct() . "/files/{$file}")->getStatusCode(), 'by way of another chat');

        $this->pdo->exec("UPDATE memberships SET status = 'removed' WHERE profile_id = " . self::NOUR);
        self::assertSame([404, 404], [$this->ask(self::NOUR, $at)->getStatusCode(), $this->ask(self::NOUR, "{$this->group}/messages")->getStatusCode()], 'whoever left has neither the messages nor the file');
    }

    public function testACustomerOfAnotherWorkspaceSendsAndOpensNothing(): void
    {
        $file = $this->send(self::LINA, "{$this->group}")[1]['id'];
        $this->groups->post(self::LEARNCO, self::LINA, $this->group, '', null, [$file]);
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (40, 'Badr Baker', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (40, 2, 101, 'active', 'customer', CURRENT_TIMESTAMP)");

        // At the other workspace's address and at their own; and Lina at an address where she is nobody.
        foreach ([[40, self::LEARNCO], [40, self::BAKERY], [self::LINA, self::BAKERY]] as [$who, $where]) {
            self::assertSame(404, $this->send($who, "{$this->group}", workspace: $where)[0]);
            self::assertSame(404, $this->ask($who, "{$this->group}/files/{$file}", $where)->getStatusCode());
        }
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM chat_attachments'), 'nothing of theirs was kept');
    }

    // ── Learnco ──────────────────────────────────────────────────────────────

    /** A call to the customer area's door, which has let them in. */
    private function ask(int $who, string $rest, int $workspace = self::LEARNCO, ?Request $request = null): Response
    {
        $handler = new PrivateChatSafetyApiHandler($this->groups, $this->directs, $this->reports);
        $chats = new PrivateChatsApiHandler($this->groups, $this->settings, static fn (): bool => false);
        $router = new Router();
        $router->register('GET', '/api/me/private-chats/{id:\d+}/messages', [$chats, 'messages'], null);
        foreach (['', 'direct/'] as $kind) {
            $router->register('POST', "/api/me/private-chats/{$kind}{id:\\d+}/files", [$handler, 'upload'], null);
            $router->register('GET', "/api/me/private-chats/{$kind}{id:\\d+}/files/{file:\\d+}", [$handler, 'file'], null);
        }
        $home = (new \ReflectionClass(PrivateChatHome::class))->newInstanceWithoutConstructor();
        TenantContext::reset();
        TenantContext::setTenantId($workspace);

        return (new CustomerPrivateChats($router, $home))->answer($request ?? new Request('GET', '/x'), ['profile_id' => $who, 'type' => 'access'], $rest);
    }

    /**
     * A file as a browser sends it: PHP has taken it out of the body before anyone reads that.
     *
     * @return array{int, array<string, mixed>}
     */
    private function send(int $who, string $where, string $bytes = self::PNG, string $type = 'image/png', string $name = 'a.png', int $workspace = self::LEARNCO): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sent');
        file_put_contents($path, $bytes);
        [$server, $files] = [$_SERVER, $_FILES];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = "/api/v1/customer-area/learnco/private-chats/{$where}/files";
        $_SERVER['HTTP_CONTENT_TYPE'] = 'multipart/form-data; boundary=x';
        $_FILES = ['file' => ['name' => $name, 'type' => $type, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)]];
        try {
            $answer = $this->ask($who, "{$where}/files", $workspace, Request::fromGlobals());
        } finally {
            [$_SERVER, $_FILES] = [$server, $files];
            unlink($path);
        }
        $data = json_decode($answer->getBody(), true)['data'] ?? [];

        return [$answer->getStatusCode(), is_array($data) ? $data : []];
    }

    private function say(int $who, string $words): int
    {
        return $this->groups->post(self::LEARNCO, $who, $this->group, $words)['id'];
    }

    private function lines(): PrivateChatLines
    {
        return new PrivateChatLines($this->pdo, new ChatRepository($this->pdo), new ChatAttachments($this->pdo, new LocalStorageDriver($this->root)));
    }

    /** What was changed or taken away so far is 31 days old, and the daily job runs. */
    private function monthLater(): void
    {
        $this->pdo->exec("UPDATE private_chat_kept_words SET gone_at = '" . gmdate('Y-m-d H:i:s', time() - 31 * 86400) . "'");
        (new PrivateChatKeptWordsJob($this->lines(...)))->handle([]);
    }

    private function report(int $who, int $message, string $reason = 'unkind', ?string $note = null): int
    {
        return $this->reports->report(self::LEARNCO, $who, $this->group, $message, $reason, $note)['id'];
    }

    /** Lina's chat with Carla, with one message in it. */
    private function direct(): int
    {
        $id = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'];
        $this->directs->post(self::LEARNCO, self::LINA, $id, 'Good morning');

        return $id;
    }

    private function source(): ChatListSource
    {
        return new class ($this->asked, new ChatList(['en' => 'Class 4B'], [new ChatListStaff(self::CARLA), new ChatListStaff(self::OMAR), new ChatListStaff(self::HALA)], [self::LINA, self::NOUR])) implements ChatListFileQuestion {
            /** @param \ArrayObject<int, mixed> $asked */
            public function __construct(private readonly \ArrayObject $asked, private readonly ChatList $class)
            {
            }

            public function type(): string
            {
                return 'acme_classes:class';
            }

            public function list(string $id): ?ChatList
            {
                return $id === '42' ? $this->class : null;
            }

            public function openIds(): iterable
            {
                return ['42'];
            }

            public function askBeforeAttaching(string $id, string $sha256): ?array
            {
                $this->asked[] = [$id, $sha256];

                return match ($sha256) {
                    hash('sha256', 'the test,1') => ['en' => ' This is the test of Class 4B. ', 'ar' => 'هذا اختبار الصف 4ب.'],
                    hash('sha256', 'english,1') => ['en' => 'Only English', 'ar' => ''],
                    hash('sha256', 'broken,1') => throw new \RuntimeException('no table'),
                    default => null,
                };
            }
        };
    }

    /** @param \Closure(): mixed $call */
    private function refused(int $status, \Closure $call, string $why = ''): void
    {
        try {
            $call();
        } catch (ChatException $e) {
            self::assertSame($status, $e->status(), $e->plain() . ' ' . $why);

            return;
        }
        self::fail('it was allowed. ' . $why);
    }

    private function rows(string $sql): int
    {
        $stmt = $this->pdo->query($sql);

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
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
            self::NOUR => ['Nour Learner', 101, 'member'], self::ADAM => ['Adam Admin', 100, 'member'],
            self::MONA => ['Mona Admin', 100, 'member'],
        ];
        foreach ($people as $id => [$name, $role, $kind]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
    }
}
