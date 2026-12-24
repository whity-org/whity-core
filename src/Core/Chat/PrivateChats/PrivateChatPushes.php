<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Queue\QueueService;

/**
 * Tells people's devices of private chats (WHIT-1746, design section 51 §9).
 *
 * A message never waits for this: sending one only queues {@see PrivateChatNewsJob}.
 * That job runs a little later, so that whoever has the chat open has read it
 * by then, and a message taken back at once is never told of. It queues one
 * {@see PrivateChatPushJob} for each person with a device, so a class of 500
 * is told by all the workers at once.
 *
 * What a device shows comes from {@see PrivateChatWords}: never a word of the
 * message, nor the name of a private person. No notice is kept in the Inbox:
 * the chat itself counts what is new.
 *
 * @phpstan-import-type Two from PrivateChatWords
 * @phpstan-import-type Chat from PrivateChatNotices
 */
final class PrivateChatPushes
{
    /** The kinds of notification, for the workspace's and the person's own switches. */
    public const TYPE = 'chat.private';
    public const TYPE_SUMMARY = 'chat.private_summary';

    /** Seconds from a message to the notification: an open chat asks every 10. */
    public const WAIT = 12;

    /** @param \Closure(int, int): bool $hasDevice whether this person has a device a push can reach: (workspace, person) */
    public function __construct(
        private readonly PrivateChatNotices $notices,
        private readonly QueueService $queue,
        private readonly \Closure $hasDevice,
    ) {
    }

    /** Something changed in a chat. Queues the news when there is some; never stops what changed. */
    public function changed(int $tenantId, int $id): void
    {
        try {
            if ($this->notices->untold($tenantId, $id)) {
                $this->queue->dispatch(PrivateChatNewsJob::NAME, ['tenant_id' => $tenantId, 'chat_id' => $id], [
                    'tenant_id' => $tenantId,
                    'delay' => self::WAIT,
                ]);
            }
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[private chats] the notifications of a message could not be queued', $e);
        }
    }

    /** @return int how many people are told */
    public function tell(int $tenantId, int $id): int
    {
        $taken = $this->notices->take($tenantId, $id);
        if ($taken === null) {
            return 0;
        }
        $chat = $taken['chat'];
        $told = 0;
        foreach (array_keys($chat['people']) as $profileId) {
            $unread = PrivateChatNotices::atOnce($chat, $profileId);
            if ($unread === [] || $unread[0] <= $taken['since'] || !($this->hasDevice)($tenantId, $profileId)) {
                continue;
            }
            // One notification for each chat, which counts up.
            $this->send($tenantId, $profileId, self::TYPE, self::words($chat, $profileId, count($unread)), $this->notices->address($tenantId, $profileId, $id), 'private' . $id, "private-push-{$id}-{$unread[0]}-{$profileId}");
            $told++;
        }

        return $told;
    }

    /**
     * One notification for each person for all that waited since yesterday.
     *
     * @param string $day the workspace's own date, so that nobody gets two
     * @return int how many people are told
     */
    public function summarise(int $tenantId, int $now, string $day): int
    {
        if (!$this->notices->on($tenantId)) {
            return 0;
        }
        $waits = [];
        foreach ($this->notices->groupsWithNews($tenantId, $now - 86400) as $id) {
            $chat = $this->notices->chat($tenantId, $id, [$now - 86400, $now]);
            if ($chat === null || $chat['list'] === null) {
                continue;
            }
            foreach (array_keys($chat['people']) as $profileId) {
                $count = count(PrivateChatNotices::forSummary($chat, $profileId));
                if ($count > 0) {
                    $waits[$profileId]['count'] = ($waits[$profileId]['count'] ?? 0) + $count;
                    $waits[$profileId]['lists'][$id] = $chat['list'];
                }
            }
        }
        $told = 0;
        foreach ($waits as $profileId => ['count' => $count, 'lists' => $lists]) {
            if (($this->hasDevice)($tenantId, $profileId)) {
                $only = count($lists) === 1 ? array_key_first($lists) : null;
                $this->send($tenantId, $profileId, self::TYPE_SUMMARY, PrivateChatWords::summary($count, array_values($lists)), $this->notices->address($tenantId, $profileId, $only), 'private-summary', "private-summary-{$day}-{$profileId}");
                $told++;
            }
        }

        return $told;
    }

    /**
     * @param Chat $chat
     * @return Two
     */
    private static function words(array $chat, int $profileId, int $count): array
    {
        if ($chat['list'] !== null) {
            return PrivateChatWords::inGroup($count, $chat['list'], $chat['announcements'] && $chat['people'][$profileId]['role'] === PrivateChatRule::PERSON);
        }
        if ($chat['people'][$profileId]['role'] !== PrivateChatRule::PERSON) {
            return PrivateChatWords::toStaff($count);
        }
        $staff = array_filter($chat['people'], static fn (array $one): bool => $one['role'] === PrivateDirects::STAFF);

        return $staff === [] ? PrivateChatWords::many($count, false) : PrivateChatWords::fromStaff($count, reset($staff)['name']);
    }

    /** @param Two $words */
    private function send(int $tenantId, int $profileId, string $type, array $words, string $url, string $tag, string $once): void
    {
        $this->queue->dispatch(PrivateChatPushJob::NAME, [
            'tenant_id' => $tenantId, 'profile_id' => $profileId, 'type' => $type, 'en' => $words['en'], 'ar' => $words['ar'], 'url' => $url, 'tag' => $tag,
        ], ['tenant_id' => $tenantId, 'idempotency_key' => $once]);
    }
}
