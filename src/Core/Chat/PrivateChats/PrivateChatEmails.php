<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Mail\ReaderLanguage;
use Whity\Core\Queue\QueueService;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;

/**
 * The email about announcements somebody hasn't read a day later (WHIT-1746,
 * design section 51 §9): one a day at most, only to a private person with no
 * device that gets notifications, and only for groups they didn't turn off.
 *
 * It says how many wait in which group. It never has a word of an announcement
 * or the name of a private person, their own included.
 *
 * Sign-in and security emails share the same mailbox, so all the workspaces
 * together send only so many of these a day, which is a setting of the operator.
 * Whoever is left out is told the next day.
 *
 * @phpstan-import-type Chat from PrivateChatNotices
 */
final class PrivateChatEmails
{
    public const TYPE = 'chat.private_email';

    /** An announcement is told of from one day old until this many. */
    private const DAYS = 7;

    /** Behind every other job. */
    private const PRIORITY = 60;

    /**
     * @param \Closure(int, int): bool $hasDevice {@see PrivateChatPushes}
     * @param string                   $appUrl    the app's address, e.g. https://app.whity.dev
     */
    public function __construct(
        private readonly PDO $db,
        private readonly PrivateChatNotices $notices,
        private readonly QueueService $queue,
        private readonly \Closure $hasDevice,
        private readonly BrandedEmailSender $sender,
        private readonly ProfileEmailRepository $emails,
        private readonly SharedStoreInterface $store,
        private readonly SettingsService $settings,
        private readonly string $appUrl,
    ) {
    }

    /**
     * Queue an email for everybody who is due one.
     *
     * @param string $day the workspace's own date, so that nobody gets two
     */
    public function queue(int $tenantId, int $now, string $day): int
    {
        if (!$this->notices->on($tenantId) || $this->appUrl === '' || !$this->sender->canDeliver() || $this->aDay() === 0) {
            return 0;
        }
        $due = [];
        foreach ($this->chats($tenantId, $now) as $chat) {
            foreach (array_keys($chat['people']) as $profileId) {
                if (!isset($due[$profileId]) && PrivateChatNotices::forEmail($chat, $profileId) !== [] && !($this->hasDevice)($tenantId, $profileId)) {
                    $due[$profileId] = true;
                }
            }
        }
        foreach (array_keys($due) as $profileId) {
            $this->queue->dispatch(PrivateChatEmailJob::NAME, ['tenant_id' => $tenantId, 'profile_id' => $profileId], [
                'tenant_id' => $tenantId,
                'priority' => self::PRIORITY,
                'idempotency_key' => "private-email-{$day}-{$profileId}",
            ]);
        }

        return count($due);
    }

    /**
     * Send one person's email. Asks everything again: they may have read it
     * since, or left the list.
     *
     * @return string what came of it
     */
    public function send(int $tenantId, int $profileId, int $now): string
    {
        if (!$this->notices->on($tenantId) || ($this->hasDevice)($tenantId, $profileId) || !$this->sender->gate()->allows($tenantId, $profileId, self::TYPE)) {
            return 'skipped';
        }
        $address = $this->emails->findPrimaryForProfile($profileId);
        $to = $address !== null && $address['verified'] === true ? trim((string) $address['email']) : '';
        $rows = [];
        $upTo = [];
        $total = 0;
        $ar = (ReaderLanguage::of($this->db, $profileId) ?? $this->sender->language($tenantId)) === 'ar';
        foreach ($to === '' ? [] : $this->chats($tenantId, $now) as $chat) {
            $unread = PrivateChatNotices::forEmail($chat, $profileId);
            if ($unread !== [] && $chat['list'] !== null) {
                $rows[] = [$chat['list'][$ar ? 'ar' : 'en'], (string) count($unread)];
                $upTo[$chat['id']] = $unread[0];
                $total += count($unread);
            }
        }
        if ($rows === []) {
            return 'nothing';
        }
        if ($this->store->increment('private-chat-emails:' . gmdate('Ymd', $now), 2 * 86400) > $this->aDay()) {
            return 'full';
        }

        $branding = $this->sender->branding($tenantId, $ar ? 'ar' : 'en');
        $workspace = $branding->siteName;
        $many = PrivateChatWords::many($total, true);
        $only = count($upTo) === 1 ? array_key_first($upTo) : null;
        // A failure comes out: the queue tries again, and nothing is marked as told.
        $this->sender->deliver($tenantId, $to, $ar ? $many['ar'] . ' لدى ' . $workspace : $many['en'] . ' at ' . $workspace, new EmailContent(
            heading: $ar ? 'إعلانات لم تقرأها بعد' : 'Announcements you haven\'t read',
            paragraphs: [$ar ? 'وصل ما يلي قبل أكثر من يوم لدى ' . $workspace . '.' : 'This came more than a day ago at ' . $workspace . '.'],
            ctaLabel: $ar ? 'افتح الرسائل' : 'Open the messages',
            ctaUrl: rtrim($this->appUrl, '/') . $this->notices->address($tenantId, $profileId, $only),
            preheader: $ar ? 'افتح الرسائل لتقرأها.' : 'Open the messages to read them.',
            rows: $rows,
            notice: $ar
                ? 'رسالة واحدة في اليوم على الأكثر، لأن الإشعارات غير مفعّلة على أي جهاز لك. لإيقافها لمجموعة، افتحها واختر الإشعارات ثم لا شيء.'
                : 'One email a day at most, because none of your devices gets notifications. To stop them for a group, open it and choose Notifications, then Nothing.',
            language: $ar ? 'ar' : 'en',
        ), new EmailOptions(branding: $branding));

        $stmt = $this->db->prepare(
            'INSERT INTO private_chat_people (conversation_id, profile_id, tenant_id, emailed_message_id) VALUES (:id, :pid, :tid, :mid)
             ON CONFLICT (conversation_id, profile_id) DO UPDATE SET emailed_message_id = excluded.emailed_message_id'
        );
        foreach ($upTo as $id => $messageId) {
            $stmt->execute([':id' => $id, ':pid' => $profileId, ':tid' => $tenantId, ':mid' => $messageId]);
        }

        return 'sent';
    }

    /** How many the whole installation sends in a day. */
    private function aDay(): int
    {
        return max(0, (int) ($this->settings->getGlobal()[SettingsRegistry::PRIVATE_CHATS_EMAILS_PER_DAY] ?? '500'));
    }

    /** @return iterable<Chat> the groups with something from one day to a week old */
    private function chats(int $tenantId, int $now): iterable
    {
        foreach ($this->notices->groupsWithNews($tenantId, $now - self::DAYS * 86400) as $id) {
            $chat = $this->notices->chat($tenantId, $id, [$now - self::DAYS * 86400, $now - 86400]);
            if ($chat !== null) {
                yield $chat;
            }
        }
    }
}
