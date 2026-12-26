<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ChatApiHandler;
use Whity\Core\Chat\ChannelRepository;
use Whity\Core\Chat\ChatAttachments;
use Whity\Core\Chat\ChatChannels;
use Whity\Core\Chat\ChatInbox;
use Whity\Core\Chat\ChatLater;
use Whity\Core\Chat\ChatLaterJob;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;
use Whity\Storage\LocalStorageDriver;

/**
 * For later on the real schema (design section 47 §6, WHIT-1500; migration
 * 398): saved messages and their reminders, messages that go out at their
 * time, and drafts. All of it is one person's, and follows what they can read.
 */
final class ChatLaterRealEngineTest extends TestCase
{
    private const A = 1;
    private const B = 2;
    private const AWSS = 11;
    private const EMAD = 12;
    /** Works in the other workspace. */
    private const AHMAD = 20;

    private PDO $pdo;
    private ChatLater $later;
    private ChatApiHandler $handler;
    private int $now;
    private string $files;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->now = time();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->files = sys_get_temp_dir() . '/chat-later-' . bin2hex(random_bytes(6));
        $repo = new ChatRepository($this->pdo);
        $chat = new ChatService($repo, attachments: new ChatAttachments($this->pdo, new LocalStorageDriver($this->files)));
        $this->later = new ChatLater(
            $this->pdo,
            $chat,
            new NotificationDispatcher(new NotificationRepository($this->pdo), new TransportRegistry(), new QueueService(new JobRepository($this->pdo))),
            null,
            fn (): int => $this->now,
        );
        $this->handler = new ChatApiHandler(
            $chat,
            new ChatInbox($this->pdo, $chat),
            channels: new ChatChannels($chat, new ChannelRepository($this->pdo, $repo), new TenantSettingsRepository($this->pdo), static fn (): string => 'en'),
            later: $this->later,
        );
        $this->in(self::A);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        exec('rm -rf ' . escapeshellarg($this->files));
    }

    // ── Reminders in one's own words (WHIT-1503) ─────────────────────────────

    public function testAReminderInTheirOwnWordsComesOnceToThemAlone(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $later = $this->remind(self::AWSS, $chat, 'Order flour', 7200);
        $soon = $this->remind(self::AWSS, $chat, '  Call Sara  ', 600);

        $all = $this->all(self::AWSS)['reminders'];
        self::assertSame([
            ['id' => $soon, 'body' => 'Call Sara', 'chat' => ['id' => $chat, 'type' => 'group', 'title' => 'Ovens'], 'remind_at' => $this->at(600), 'reminded_at' => null],
            ['id' => $later, 'body' => 'Order flour', 'chat' => ['id' => $chat, 'type' => 'group', 'title' => 'Ovens'], 'remind_at' => $this->at(7200), 'reminded_at' => null],
        ], $all);
        self::assertSame([], $this->all(self::EMAD)['reminders']);
        self::assertFalse(ChatLater::anythingDue($this->pdo, $this->now));

        $this->now += 601;
        self::assertTrue(ChatLater::anythingDue($this->pdo, $this->now));
        self::assertSame(1, $this->later->run()['reminded']);
        self::assertSame(0, $this->later->run()['reminded']);
        $notices = $this->notices(self::AWSS);
        self::assertCount(1, $notices);
        self::assertSame(['Reminder', 'Call Sara', '/chat?view=later'], [$notices[0]['subject'], $notices[0]['body'], $notices[0]['data']['url']]);
        self::assertSame([], $this->notices(self::EMAD));
        self::assertSame(1, $this->summary(self::AWSS)['due']);

        // Moved, it comes again; done, it never does.
        $this->ok($this->handler->reminders($this->as(self::AWSS, ['at' => $this->at(60)], 'PATCH'), ['id' => (string) $soon]));
        self::assertSame(0, $this->summary(self::AWSS)['due']);
        $this->now += 61;
        self::assertSame(1, $this->later->run()['reminded']);
        $this->ok($this->handler->reminders($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $soon]));
        $this->ok($this->handler->reminders($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $later]));
        $this->now += 9000;
        self::assertSame(0, $this->later->run()['reminded']);
        self::assertSame([], $this->all(self::AWSS)['reminders']);
    }

    public function testNobodyElseTouchesAReminder(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $id = $this->remind(self::AWSS, $chat, 'Order flour', 600);
        self::assertSame(404, $this->handler->reminders($this->as(self::EMAD, ['at' => $this->at(60)], 'PATCH'), ['id' => (string) $id])->getStatusCode());
        $this->ok($this->handler->reminders($this->as(self::EMAD, [], 'DELETE'), ['id' => (string) $id]));
        self::assertCount(1, $this->all(self::AWSS)['reminders']);

        $mine = $this->group(self::AWSS, 'Two', []);
        self::assertSame(404, $this->handler->reminders($this->as(self::EMAD, ['chat_id' => $mine, 'body' => 'x', 'at' => $this->at(60)]))->getStatusCode());
        foreach ([['body' => ' ', 'at' => $this->at(60)], ['body' => str_repeat('a', 501), 'at' => $this->at(60)], ['body' => 'x', 'at' => $this->at(-60)]] as $bad) {
            self::assertSame(422, $this->handler->reminders($this->as(self::AWSS, $bad + ['chat_id' => $chat]))->getStatusCode());
        }

        // Out of the chat, the reminder is still theirs; where it was written is not said.
        $theirs = $this->remind(self::EMAD, $chat, 'Ring the oven man', 600);
        $this->pdo->exec("UPDATE chat_members SET removed_at = CURRENT_TIMESTAMP WHERE conversation_id = {$chat} AND profile_id = " . self::EMAD);
        $left = $this->all(self::EMAD)['reminders'];
        self::assertSame([$theirs, null], [$left[0]['id'], $left[0]['chat']]);
        $this->now += 601;
        self::assertSame(2, $this->later->run()['reminded']);
        self::assertCount(1, $this->notices(self::EMAD));
    }

    private function remind(int $who, int $chat, string $body, int $in): int
    {
        return (int) $this->ok($this->handler->reminders($this->as($who, ['chat_id' => $chat, 'body' => $body, 'at' => $this->at($in)])), 201)['id'];
    }

    // ── Saved messages ───────────────────────────────────────────────────────

    public function testASavedMessageIsTheirsAloneUntilDone(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $one = $this->say(self::EMAD, $chat, 'The oven man comes Sunday');
        $two = $this->say(self::EMAD, $chat, 'Bring the invoice');
        $this->save(self::AWSS, $one);
        $this->now += 60;
        $this->save(self::AWSS, $two);

        $saved = $this->all(self::AWSS)['saved'];
        self::assertSame(['Bring the invoice', 'The oven man comes Sunday'], array_map(static fn (array $s): string => $s['message']['body'], $saved));
        self::assertSame(['id' => $chat, 'type' => 'group', 'title' => 'Ovens'], $saved[0]['chat']);
        self::assertNull($saved[0]['remind_at']);
        self::assertSame([], $this->all(self::EMAD)['saved']);
        self::assertSame([$two, $one], array_column($this->summary(self::AWSS)['saved'], 'message_id'));

        $this->ok($this->handler->saveMessage($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $one]));
        self::assertSame([$two], array_column($this->summary(self::AWSS)['saved'], 'message_id'));
    }

    public function testOnlyWhatThePersonCanReadIsKept(): void
    {
        $closed = $this->channel(self::AWSS, 'salaries', 'private', [self::EMAD]);
        $m = $this->say(self::AWSS, $closed, 'Pay day is Thursday');
        $this->save(self::EMAD, $m, 600);
        $other = $this->group(self::AWSS, 'Two', []);
        $hidden = $this->say(self::AWSS, $other, 'not for Emad');
        self::assertSame(404, $this->handler->saveMessage($this->as(self::EMAD, ['remind_at' => null], 'PUT'), ['id' => (string) $hidden])->getStatusCode());
        $this->in(self::B);
        self::assertSame(404, $this->handler->saveMessage($this->as(self::AHMAD, ['remind_at' => null], 'PUT'), ['id' => (string) $m])->getStatusCode());
        $this->in(self::A);

        // Taken out of the channel: it leaves the list, and the reminder never says what it was.
        $this->pdo->exec("UPDATE chat_members SET removed_at = CURRENT_TIMESTAMP WHERE conversation_id = {$closed} AND profile_id = " . self::EMAD);
        self::assertSame([], $this->all(self::EMAD)['saved']);
        $this->now += 700;
        self::assertSame(0, $this->later->run()['reminded']);
        self::assertSame([], $this->notices(self::EMAD));
    }

    public function testAReminderComesOnceAndWaitsUntilDone(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $root = $this->say(self::EMAD, $chat, 'Who calls the oven man?');
        $reply = (int) $this->ok($this->handler->post($this->as(self::EMAD, ['body' => 'I need the number', 'thread_root' => $root]), ['id' => (string) $chat]), 201)['id'];
        $this->save(self::AWSS, $reply, 3600);
        self::assertFalse(ChatLater::anythingDue($this->pdo, $this->now + 3599));
        self::assertTrue(ChatLater::anythingDue($this->pdo, $this->now + 3600));
        self::assertSame(0, $this->later->run()['reminded'], 'not yet');

        $this->now += 3600;
        self::assertSame(1, $this->later->run()['reminded']);
        self::assertSame(0, $this->later->run()['reminded'], 'once');
        $notices = $this->notices(self::AWSS);
        self::assertCount(1, $notices);
        self::assertSame('chat.reminder', $notices[0]['type']);
        self::assertSame('Reminder: a message from Emad Nasser', $notices[0]['subject']);
        self::assertSame('I need the number', $notices[0]['body']);
        self::assertSame("/chat?c={$chat}&m={$reply}&t={$root}", $notices[0]['data']['url']);
        self::assertSame('تذكير: رسالة من Emad Nasser', $notices[0]['data']['subjectAr']);

        self::assertSame(1, $this->summary(self::AWSS)['due']);
        self::assertNotNull($this->all(self::AWSS)['saved'][0]['reminded_at']);
        // Again, tomorrow.
        $this->save(self::AWSS, $reply, 86400);
        self::assertSame(0, $this->summary(self::AWSS)['due']);
        $this->now += 86400;
        self::assertSame(1, $this->later->run()['reminded']);
    }

    public function testADeletedMessageIsNotARemindersBusiness(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $m = $this->say(self::EMAD, $chat, 'wrong chat, sorry');
        $this->save(self::AWSS, $m, 60);
        $this->ok($this->handler->deleteMessage($this->as(self::EMAD, [], 'DELETE'), ['id' => (string) $m]));
        $this->now += 60;
        $this->later->run();
        self::assertSame([], $this->notices(self::AWSS));
        self::assertSame([], $this->all(self::AWSS)['saved']);
        self::assertSame(422, $this->handler->saveMessage($this->as(self::AWSS, ['remind_at' => null], 'PUT'), ['id' => (string) $m])->getStatusCode());
    }

    public function testTheTimeIsLaterAndWithinAYear(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $m = $this->say(self::EMAD, $chat, 'hello');
        foreach (['tomorrow', $this->at(-60), $this->at(400 * 86400)] as $at) {
            self::assertSame(422, $this->handler->saveMessage($this->as(self::AWSS, ['remind_at' => $at], 'PUT'), ['id' => (string) $m])->getStatusCode(), $at);
            self::assertSame(422, $this->handler->schedule($this->as(self::AWSS, ['body' => 'x', 'at' => $at]), ['id' => (string) $chat])->getStatusCode(), $at);
        }
        self::assertSame([], $this->all(self::AWSS)['saved']);
    }

    // ── Send later ───────────────────────────────────────────────────────────

    public function testAScheduledMessageGoesOutAtItsTimeAsIfSentThen(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $this->schedule(self::AWSS, $chat, '@Emad Nasser good morning', 3600, ['mentions' => [['type' => 'person', 'id' => self::EMAD, 'name' => 'Emad Nasser']]]);
        $unread = $this->say(self::EMAD, $chat, 'read me first');
        self::assertSame(['@Emad Nasser good morning'], array_column($this->all(self::AWSS)['scheduled'], 'body'));
        self::assertSame([], $this->all(self::EMAD)['scheduled']);
        self::assertSame(['read me first'], $this->lines(self::EMAD, $chat));

        $this->now += 3599;
        self::assertSame(0, $this->later->run()['sent']);
        $this->now += 1;
        self::assertSame(1, $this->later->run()['sent']);
        self::assertSame(0, $this->later->run()['sent']);

        self::assertSame(['read me first', '@Emad Nasser good morning'], $this->lines(self::EMAD, $chat));
        $sent = $this->ok($this->handler->messages($this->as(self::EMAD), ['id' => (string) $chat]));
        self::assertSame([['type' => 'person', 'id' => self::EMAD, 'name' => 'Emad Nasser']], end($sent)['mentions']);
        self::assertSame([], $this->all(self::AWSS)['scheduled']);

        // Its author was not there: what they had not read is still unread.
        $mark = $this->pdo->query("SELECT last_read_message_id FROM chat_members WHERE conversation_id = {$chat} AND profile_id = " . self::AWSS);
        self::assertNotFalse($mark);
        self::assertLessThan($unread, (int) $mark->fetchColumn());
    }

    public function testItGoesToItsThreadWithItsFiles(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $root = $this->say(self::EMAD, $chat, 'Photos of the oven?');
        $chatWithFiles = new ChatAttachments($this->pdo, new LocalStorageDriver($this->files));
        $file = (int) $chatWithFiles->upload(self::A, $chat, self::AWSS, "name,price\nflour,12\n", 'text/csv', 'prices.csv')['id'];
        $this->schedule(self::AWSS, $chat, '', 60, ['thread_root' => $root, 'attachments' => [$file]]);
        self::assertSame(1, $this->all(self::AWSS)['scheduled'][0]['files']);

        $this->now += 60;
        self::assertSame(1, $this->later->run()['sent']);
        $replies = $this->ok($this->handler->thread($this->as(self::EMAD), ['id' => (string) $root]))['replies'];
        self::assertSame(['prices.csv'], array_column($replies[0]['attachments'], 'filename'));
    }

    public function testItCanBeChangedSentNowOrDeletedByItsAuthorOnly(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $id = $this->schedule(self::AWSS, $chat, 'first words', 600);
        $of = ['id' => (string) $id];
        foreach ([
            $this->handler->scheduled($this->as(self::EMAD, ['body' => 'mine now'], 'PATCH'), $of),
            $this->handler->scheduled($this->as(self::EMAD, [], 'DELETE'), $of),
            $this->handler->sendScheduled($this->as(self::EMAD, [], 'POST'), $of),
        ] as $refused) {
            self::assertSame(404, $refused->getStatusCode());
        }
        self::assertSame(422, $this->handler->scheduled($this->as(self::AWSS, ['body' => '  '], 'PATCH'), $of)->getStatusCode());
        $this->ok($this->handler->scheduled($this->as(self::AWSS, ['body' => 'better words', 'at' => $this->at(1200)], 'PATCH'), $of));
        $this->now += 600;
        self::assertSame(0, $this->later->run()['sent'], 'moved');
        self::assertSame('better words', $this->ok($this->handler->sendScheduled($this->as(self::AWSS, [], 'POST'), $of), 201)['body']);
        self::assertSame(['better words'], $this->lines(self::EMAD, $chat));
        self::assertSame(404, $this->handler->sendScheduled($this->as(self::AWSS, [], 'POST'), $of)->getStatusCode());

        $id = $this->schedule(self::AWSS, $chat, 'never mind', 600);
        $this->ok($this->handler->scheduled($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $id]));
        $this->now += 600;
        self::assertSame(0, $this->later->run()['sent']);
        self::assertSame(['better words'], $this->lines(self::EMAD, $chat));
    }

    public function testSomeoneNoLongerInTheChatIsToldSo(): void
    {
        $channel = $this->channel(self::AWSS, 'delivery', 'private', [self::EMAD]);
        $this->schedule(self::EMAD, $channel, 'The van is here', 60);
        $this->pdo->exec("UPDATE chat_members SET removed_at = CURRENT_TIMESTAMP WHERE conversation_id = {$channel} AND profile_id = " . self::EMAD);
        $this->now += 60;
        self::assertSame(1, $this->later->run()['not_sent']);
        self::assertSame('You are no longer in this chat.', $this->all(self::EMAD)['scheduled'][0]['not_sent']);
    }

    public function testOneThatCannotBeSentStaysWithTheReason(): void
    {
        $channel = $this->channel(self::AWSS, 'delivery', 'public', [self::EMAD]);
        $id = $this->schedule(self::EMAD, $channel, 'The van is here', 60);
        $this->ok($this->handler->update($this->as(self::AWSS, ['archived' => true], 'PATCH'), ['id' => (string) $channel]));
        $this->now += 60;
        self::assertSame(['reminded' => 0, 'sent' => 0, 'not_sent' => 1], $this->later->run());
        self::assertSame(['reminded' => 0, 'sent' => 0, 'not_sent' => 0], $this->later->run(), 'not tried again by itself');

        self::assertStringContainsString('archived', (string) $this->all(self::EMAD)['scheduled'][0]['not_sent']);
        self::assertSame(1, $this->summary(self::EMAD)['not_sent']);
        $notice = $this->notices(self::EMAD);
        self::assertSame(['chat.not_sent', 'The van is here'], [$notice[0]['type'], $notice[0]['body']]);

        // Back, and a new time: it goes.
        $this->ok($this->handler->update($this->as(self::AWSS, ['archived' => false], 'PATCH'), ['id' => (string) $channel]));
        $this->ok($this->handler->scheduled($this->as(self::EMAD, ['at' => $this->at(60)], 'PATCH'), ['id' => (string) $id]));
        $this->now += 60;
        self::assertSame(1, $this->later->run()['sent']);
    }

    public function testNothingIsAskedForThatCouldNotBeSentNow(): void
    {
        $chat = $this->group(self::AWSS, 'Two', []);
        self::assertSame(404, $this->handler->schedule($this->as(self::EMAD, ['body' => 'x', 'at' => $this->at(60)]), ['id' => (string) $chat])->getStatusCode());
        self::assertSame(422, $this->handler->schedule($this->as(self::AWSS, ['body' => ' ', 'at' => $this->at(60)]), ['id' => (string) $chat])->getStatusCode());
        $news = $this->channel(self::AWSS, 'news', 'public', [self::EMAD]);
        $this->ok($this->handler->update($this->as(self::AWSS, ['posting' => 'managers'], 'PATCH'), ['id' => (string) $news]));
        self::assertSame(403, $this->handler->schedule($this->as(self::EMAD, ['body' => 'x', 'at' => $this->at(60)]), ['id' => (string) $news])->getStatusCode());
    }

    public function testNothingGoesOutForSomeoneWhoLeft(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $m = $this->say(self::AWSS, $chat, 'hello');
        $this->schedule(self::EMAD, $chat, 'from the beach', 60);
        $this->save(self::EMAD, $m, 60);
        $this->pdo->exec('DELETE FROM memberships WHERE profile_id = ' . self::EMAD);
        $this->now += 60;
        self::assertSame(['reminded' => 0, 'sent' => 0, 'not_sent' => 0], $this->later->run());
        self::assertSame(['hello'], $this->lines(self::AWSS, $chat));
        self::assertFalse(ChatLater::anythingDue($this->pdo, $this->now));
    }

    /** WHIT-2113: a suspension pauses. What they put off waits for them, and does not go out by itself later. */
    public function testWhatSomebodySuspendedPutOffWaitsForThem(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $id = $this->schedule(self::EMAD, $chat, 'from the beach', 60);
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::EMAD);
        $this->now += 60;
        self::assertSame(['reminded' => 0, 'sent' => 0, 'not_sent' => 1], $this->later->run());
        self::assertFalse(ChatLater::anythingDue($this->pdo, $this->now));

        $this->pdo->exec("UPDATE memberships SET status = 'active' WHERE profile_id = " . self::EMAD);
        self::assertSame(['reminded' => 0, 'sent' => 0, 'not_sent' => 0], $this->later->run());
        self::assertSame([], $this->lines(self::AWSS, $chat));
        $theirs = $this->all(self::EMAD)['scheduled'];
        self::assertSame([[$id, 'from the beach', 'Your access was paused when this was due.']], array_map(static fn (array $s): array => [$s['id'], $s['body'], $s['not_sent']], $theirs));
    }

    public function testTheQueueWorkerSendsThem(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $this->schedule(self::AWSS, $chat, 'from the worker', 60);
        $this->pdo->exec("UPDATE chat_scheduled SET send_at = '2026-01-01 08:00:00'");
        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->pdo, new TransportRegistry());
        $job = $registry->get(ChatLaterJob::NAME);
        self::assertNotNull($job);
        self::assertSame(1, $job->handle([])['sent'] ?? null);
        self::assertSame(['from the worker'], $this->lines(self::EMAD, $chat));
    }

    // ── Drafts ───────────────────────────────────────────────────────────────

    public function testADraftFollowsThePersonUntilItIsEmptied(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $root = $this->say(self::EMAD, $chat, 'Who calls?');
        $named = [['type' => 'person', 'id' => self::EMAD, 'name' => 'Emad Nasser']];
        $this->draft(self::AWSS, $chat, '@Emad Nasser could you', null, $named);
        $this->now += 5;
        $this->draft(self::AWSS, $chat, 'I will ', $root);

        $drafts = $this->summary(self::AWSS)['drafts'];
        self::assertSame([['I will ', $root], ['@Emad Nasser could you', null]], array_map(static fn (array $d): array => [$d['body'], $d['thread_root']], $drafts));
        self::assertSame($named, $drafts[1]['mentions']);
        self::assertSame('Ovens', $this->all(self::AWSS)['drafts'][0]['chat']['title']);
        self::assertSame([], $this->summary(self::EMAD)['drafts']);

        $this->draft(self::AWSS, $chat, '', null);
        self::assertSame(['I will '], array_column($this->summary(self::AWSS)['drafts'], 'body'));
    }

    public function testADraftIsKeptOnlyInAChatThePersonIsIn(): void
    {
        $chat = $this->group(self::AWSS, 'Two', []);
        self::assertSame(404, $this->handler->draft($this->as(self::EMAD, ['body' => 'x'], 'PUT'), ['id' => (string) $chat])->getStatusCode());
        $other = $this->group(self::AWSS, 'Three', []);
        $elsewhere = $this->say(self::AWSS, $other, 'elsewhere');
        self::assertSame(404, $this->handler->draft($this->as(self::AWSS, ['body' => 'x', 'thread_root' => $elsewhere], 'PUT'), ['id' => (string) $chat])->getStatusCode());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function at(int $in): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $this->now + $in);
    }

    private function save(int $who, int $message, ?int $remindIn = null): void
    {
        $this->ok($this->handler->saveMessage($this->as($who, ['remind_at' => $remindIn !== null ? $this->at($remindIn) : null], 'PUT'), ['id' => (string) $message]));
    }

    /** @param array<string, mixed> $more */
    private function schedule(int $who, int $chat, string $body, int $in, array $more = []): int
    {
        return (int) $this->ok($this->handler->schedule($this->as($who, ['body' => $body, 'at' => $this->at($in)] + $more), ['id' => (string) $chat]), 201)['id'];
    }

    /** @param list<array{type: string, id: int, name: string}> $mentions */
    private function draft(int $who, int $chat, string $body, ?int $root, array $mentions = []): void
    {
        $this->ok($this->handler->draft($this->as($who, ['body' => $body, 'mentions' => $mentions] + ($root !== null ? ['thread_root' => $root] : []), 'PUT'), ['id' => (string) $chat]));
    }

    /** @return array{reminders: list<array<string, mixed>>, saved: list<array<string, mixed>>, scheduled: list<array<string, mixed>>, drafts: list<array<string, mixed>>} */
    private function all(int $who): array
    {
        return $this->ok($this->handler->later($this->as($who)));
    }

    /** @return array{due: int, not_sent: int, saved: list<array<string, mixed>>, drafts: list<array<string, mixed>>} */
    private function summary(int $who): array
    {
        return json_decode((string) $this->handler->inbox($this->as($who))->getBody(), true)['later'];
    }

    /** @return list<string> what was written in a chat, in order */
    private function lines(int $who, int $chat): array
    {
        $messages = array_filter($this->ok($this->handler->messages($this->as($who), ['id' => (string) $chat])), static fn (array $m): bool => $m['kind'] === 'message');

        return array_column($messages, 'body');
    }

    /** @return list<array<string, mixed>> */
    private function notices(int $who): array
    {
        $stmt = $this->pdo->prepare('SELECT type, subject, body, data FROM notifications WHERE tenant_id = ? AND recipient_profile_id = ? ORDER BY id');
        $stmt->execute([self::A, $who]);

        return array_map(static fn (array $n): array => ['data' => (array) json_decode((string) $n['data'], true)] + $n, array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @param list<int> $people */
    private function channel(int $who, string $name, string $visibility, array $people = []): int
    {
        return (int) $this->ok($this->handler->create($this->as($who, ['type' => 'channel', 'title' => $name, 'visibility' => $visibility, 'people' => $people])), 201)['id'];
    }

    /** @param list<int> $people */
    private function group(int $who, string $name, array $people): int
    {
        return (int) $this->ok($this->handler->create($this->as($who, ['type' => 'group', 'title' => $name, 'people' => $people])), 201)['id'];
    }

    private function say(int $who, int $chat, string $body): int
    {
        return (int) $this->ok($this->handler->post($this->as($who, ['body' => $body]), ['id' => (string) $chat]), 201)['id'];
    }

    private function in(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
    }

    /** @param array<string, mixed> $body */
    private function as(int $profileId, array $body = [], ?string $method = null): Request
    {
        $method ??= $body === [] ? 'GET' : 'POST';
        $request = new Request($method, '/x', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private function ok(Response $response, int $status = 200): mixed
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['data'];
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec('INSERT INTO tenants (id, name, slug) VALUES (' . self::A . ", 'Example Bakery', 'bakery'), (" . self::B . ", 'Example Clinic', 'clinic')");
        $stmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        $stmt->execute();
        $role = (int) $stmt->fetchColumn();
        foreach ([self::AWSS => 'Awss Haddad', self::EMAD => 'Emad Nasser', self::AHMAD => 'Ahmad Khalil'] as $id => $name) {
            $tenant = $id === self::AHMAD ? self::B : self::A;
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
    }
}
