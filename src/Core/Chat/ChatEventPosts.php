<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Events\PublicEvents;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Store\SharedStoreInterface;

/**
 * Whity events in a channel (design section 47 §6, WHIT-1504): "Deal won" in
 * #sales, chosen from {@see PublicEvents} by the people who look after it.
 *
 * - A post says only what happened. The card under it is read for the person
 *   reading ({@see ChatRecordLinks}), so a channel never shows anybody more of a
 *   record than its own screen would.
 * - Somebody chooses only events about records they may see themselves. What is
 *   chosen belongs to the channel, and goes on when they leave.
 * - Posts come from the outbox, after the change is saved. An event delivered
 *   twice is posted once.
 *
 * TENANT-OWNED. Every statement binds `tenant_id`.
 */
final class ChatEventPosts
{
    private const NAME = 'Whity';
    /** How long a delivered event can still come again. */
    private const REPEAT_DAYS = 3;

    public function __construct(
        private readonly PDO $db,
        private readonly ChatService $chat,
        private readonly ChatRecordAccess $access,
        private readonly ?SharedStoreInterface $store = null,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /**
     * What can be posted here: the events the viewer may choose, and any others
     * that are on already, which they may only turn off.
     *
     * @return list<array{name: string, group: string, on: bool}>
     */
    public function list(int $tenantId, ChatViewer $viewer, int $chatId): array
    {
        $this->chat->lookedAfter($tenantId, $viewer, $chatId);
        $on = $this->chosen($tenantId, $chatId);
        $out = [];
        foreach (PublicEvents::ALL as $name => $event) {
            $chosen = in_array($name, $on, true);
            if ($chosen || $this->access->can($tenantId, $viewer->profileId, $event['permission'])) {
                $out[] = ['name' => $name, 'group' => $event['group'], 'on' => $chosen];
            }
        }

        return $out;
    }

    /**
     * Post these and no others.
     *
     * @param array<array-key, mixed> $names
     * @return list<array{name: string, group: string, on: bool}>
     */
    public function choose(int $tenantId, ChatViewer $viewer, int $chatId, array $names): array
    {
        $chat = $this->chat->lookedAfter($tenantId, $viewer, $chatId);
        if ($chat['archived_at'] !== null) {
            throw new ChatException('This channel is archived. Bring it back to change it.', 409);
        }
        $wanted = [];
        foreach ($names as $name) {
            if (!is_string($name) || !isset(PublicEvents::ALL[$name])) {
                throw new ChatException('Choose from the list.');
            }
            $wanted[$name] = $name;
        }
        $before = $this->chosen($tenantId, $chatId);
        $added = array_values(array_diff($wanted, $before));
        $removed = array_values(array_diff($before, $wanted));
        foreach ($added as $name) {
            if (!$this->access->can($tenantId, $viewer->profileId, PublicEvents::ALL[$name]['permission'])) {
                throw new ChatException('You can only choose news about things you can see yourself.', 403);
            }
        }
        foreach ($added as $name) {
            $this->db->prepare(
                'INSERT INTO chat_channel_events (tenant_id, conversation_id, event, created_by_profile_id, created_at)
                 VALUES (:tid, :cid, :event, :by, NOW()) ON CONFLICT (conversation_id, event) DO NOTHING'
            )->execute([':tid' => $tenantId, ':cid' => $chatId, ':event' => $name, ':by' => $viewer->profileId]);
        }
        foreach ($removed as $name) {
            $this->db->prepare('DELETE FROM chat_channel_events WHERE tenant_id = :tid AND conversation_id = :cid AND event = :event')
                ->execute([':tid' => $tenantId, ':cid' => $chatId, ':event' => $name]);
        }
        if ($added !== [] || $removed !== []) {
            $this->audit?->record('chat.events.changed', [
                'tenant_id' => $tenantId,
                'actor_user_id' => $viewer->profileId,
                'target_type' => 'conversation',
                'target_id' => $chatId,
                'metadata' => ['added' => $added, 'removed' => $removed],
            ]);
            $by = $this->chat->who($viewer->profileId);
            $this->chat->system($tenantId, $chatId, $viewer->profileId, ['event' => 'news_changed', 'by' => $by, 'channel' => true], "{$by['name']} changed what Whity posts here.");
        }

        return $this->list($tenantId, $viewer, $chatId);
    }

    /**
     * One of them happened: post it in every channel that asked. A channel that
     * can't take it never stops the others, or whoever else is listening.
     *
     * @param array<string, mixed> $payload what the hook carried
     * @param string $eventId the same each time one event is delivered
     */
    public function happened(string $name, array $payload, string $eventId): void
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $id = PublicEvents::about($name, $payload);
        if ($tenantId <= 0 || $id === null) {
            return;
        }
        try {
            $chats = $this->channels($tenantId, $name);
            $record = $chats === [] ? null : $this->record($tenantId, $name, $id);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[ChatEventPosts] ' . $name . ' was not posted', $e);

            return;
        }
        if ($record === null) {
            return;
        }
        foreach ($chats as $chatId) {
            try {
                if ($this->postedAlready($tenantId, $chatId, $eventId)
                    || ($this->store !== null && RateLimits::chatWebhook()->hit($this->store, 'chat:events:' . $chatId) !== null)) {
                    continue;
                }
                $this->chat->postFromWebhook(
                    $tenantId,
                    $chatId,
                    ['id' => 0, 'name' => self::NAME],
                    PublicEvents::ALL[$name]['words'],
                    ['event' => $name, 'record' => PublicEvents::ALL[$name]['record'], 'id' => $record, 'key' => $eventId],
                );
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[ChatEventPosts] ' . $name . ' was not posted', $e);
            }
        }
    }

    /** The record to show, or null when another event says it better. */
    private function record(int $tenantId, string $name, int $id): ?int
    {
        if ($name === 'item.low') {
            $stmt = $this->db->prepare('SELECT item_id FROM inv_variants WHERE tenant_id = :tid AND id = :id');
            $stmt->execute([':tid' => $tenantId, ':id' => $id]);
            $item = $stmt->fetchColumn();

            return $item === false ? null : (int) $item;
        }
        if (PublicEvents::ALL[$name]['record'] === 'quote') {
            // Each phase of a proposal is a quote underneath; the proposal's own events are about those.
            $stmt = $this->db->prepare('SELECT 1 FROM prop_phase_quotes WHERE tenant_id = :tid AND quote_id = :id');
            $stmt->execute([':tid' => $tenantId, ':id' => $id]);

            return $stmt->fetchColumn() === false ? $id : null;
        }

        return $id;
    }

    private function postedAlready(int $tenantId, int $chatId, string $eventId): bool
    {
        if ($eventId === '') {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT 1 FROM messages
              WHERE tenant_id = :tid AND conversation_id = :cid AND source = 'chat.webhook' AND created_at > :since
                AND chat_meta->'posted'->>'key' = :key LIMIT 1"
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId, ':since' => gmdate('Y-m-d H:i:s', time() - self::REPEAT_DAYS * 86400), ':key' => $eventId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return list<int> */
    private function channels(int $tenantId, string $name): array
    {
        $stmt = $this->db->prepare(
            'SELECT e.conversation_id FROM chat_channel_events e JOIN chats h ON h.tenant_id = e.tenant_id AND h.conversation_id = e.conversation_id
              WHERE e.tenant_id = :tid AND e.event = :event AND h.archived_at IS NULL ORDER BY e.conversation_id'
        );
        $stmt->execute([':tid' => $tenantId, ':event' => $name]);

        return array_map('intval', array_values($stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<string> */
    private function chosen(int $tenantId, int $chatId): array
    {
        $stmt = $this->db->prepare('SELECT event FROM chat_channel_events WHERE tenant_id = :tid AND conversation_id = :cid');
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId]);

        return array_map('strval', array_values($stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
