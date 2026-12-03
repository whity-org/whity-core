<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Keys\KeySecret;

/**
 * Incoming webhooks (design section 47 §6, WHIT-1501): an address another
 * program posts to, and its words appear in one channel under the webhook's
 * name with a Bot tag.
 *
 * - The people who look after a channel make and delete its webhooks. One
 *   belongs to its channel, so it goes on when the person who made it leaves.
 * - Whoever has the address can post, and can do nothing else with it: it
 *   reads nothing and notifies nobody by name. Only its hash is kept, so it is
 *   shown once.
 *
 * TENANT-OWNED. Every statement binds `tenant_id`, except {@see bySecret()},
 * which is how a post with no workspace finds the webhook that names one.
 */
final class ChatWebhooks
{
    public const PREFIX = 'wch_';
    public const MAX_NAME = 60;
    public const MAX_PER_CHANNEL = 20;

    public function __construct(
        private readonly PDO $db,
        private readonly ChatService $chat,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $tenantId, ChatViewer $viewer, int $chatId): array
    {
        $this->managed($tenantId, $viewer, $chatId);
        $stmt = $this->db->prepare(
            'SELECT w.id, w.name, w.prefix, w.last_used_at, w.created_at, w.created_by_profile_id, p.display_name AS made_by
               FROM chat_webhooks w LEFT JOIN profiles p ON p.id = w.created_by_profile_id
              WHERE w.tenant_id = :tid AND w.conversation_id = :cid ORDER BY w.id'
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId]);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'prefix' => (string) $r['prefix'],
            'made_by' => $r['created_by_profile_id'] !== null ? ['id' => (int) $r['created_by_profile_id'], 'name' => (string) $r['made_by']] : null,
            'last_used_at' => self::iso($r['last_used_at']),
            'created_at' => self::iso($r['created_at']),
        ], array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array{id: int, name: string, secret: string} the only time the secret exists */
    public function create(int $tenantId, ChatViewer $viewer, int $chatId, string $name): array
    {
        $chat = $this->managed($tenantId, $viewer, $chatId);
        if ($chat['archived_at'] !== null) {
            throw new ChatException('This channel is archived. Bring it back to change it.', 409);
        }
        $name = self::name($name);
        if (count($this->list($tenantId, $viewer, $chatId)) >= self::MAX_PER_CHANNEL) {
            throw new ChatException('A channel has ' . self::MAX_PER_CHANNEL . ' of these at most. Delete one you no longer use.');
        }
        $secret = KeySecret::make(self::PREFIX);
        $stmt = $this->db->prepare(
            'INSERT INTO chat_webhooks (tenant_id, conversation_id, name, secret_hash, prefix, created_by_profile_id, created_at)
             VALUES (:tid, :cid, :name, :hash, :prefix, :by, NOW()) RETURNING id'
        );
        $stmt->execute([
            ':tid' => $tenantId,
            ':cid' => $chatId,
            ':name' => $name,
            ':hash' => KeySecret::hash($secret),
            ':prefix' => KeySecret::shown($secret),
            ':by' => $viewer->profileId,
        ]);
        $id = (int) $stmt->fetchColumn();
        $this->record('chat.webhook.created', $tenantId, $viewer, $id, $name, $chat);
        $by = $this->chat->who($viewer->profileId);
        $this->chat->system($tenantId, $chatId, $viewer->profileId, ['event' => 'webhook_added', 'by' => $by, 'title' => $name, 'channel' => true], "{$by['name']} let {$name} post here.");

        return ['id' => $id, 'name' => $name, 'secret' => $secret];
    }

    /** Its address stops working at once; what it posted stays. */
    public function delete(int $tenantId, ChatViewer $viewer, int $chatId, int $id): void
    {
        $chat = $this->managed($tenantId, $viewer, $chatId);
        $stmt = $this->db->prepare('DELETE FROM chat_webhooks WHERE tenant_id = :tid AND conversation_id = :cid AND id = :id RETURNING name');
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId, ':id' => $id]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            throw new ChatException('It was already deleted.', 404);
        }
        $this->record('chat.webhook.deleted', $tenantId, $viewer, $id, (string) $name, $chat);
    }

    /**
     * The webhook an address names, in any workspace, or null.
     *
     * @return array{id: int, tenant_id: int, chat_id: int, name: string}|null
     */
    public function bySecret(string $secret): ?array
    {
        if (!KeySecret::matches(self::PREFIX, $secret)) {
            return null;
        }
        // @tenant-guard-ignore: a post carries the address and nothing else; the webhook's own row names the workspace, as an API key's does
        $stmt = $this->db->prepare('SELECT id, tenant_id, conversation_id, name FROM chat_webhooks WHERE secret_hash = :hash');
        $stmt->execute([':hash' => KeySecret::hash($secret)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row)
            ? ['id' => (int) $row['id'], 'tenant_id' => (int) $row['tenant_id'], 'chat_id' => (int) $row['conversation_id'], 'name' => (string) $row['name']]
            : null;
    }

    /**
     * Post what came to the address.
     *
     * @param array{id: int, tenant_id: int, chat_id: int, name: string} $webhook
     * @param array<array-key, mixed> $body
     */
    public function receive(array $webhook, array $body): int
    {
        $text = IncomingText::from($body);
        if ($text === '') {
            throw new ChatException('There was nothing to post. Send JSON such as {"text": "Hello"}.', 400);
        }
        $id = $this->chat->postFromWebhook($webhook['tenant_id'], $webhook['chat_id'], ['id' => $webhook['id'], 'name' => $webhook['name']], $text);
        $this->db->prepare('UPDATE chat_webhooks SET last_used_at = NOW() WHERE tenant_id = :tid AND id = :id')
            ->execute([':tid' => $webhook['tenant_id'], ':id' => $webhook['id']]);

        return $id;
    }

    /** @return array<string, mixed> the channel, when the viewer looks after it */
    private function managed(int $tenantId, ChatViewer $viewer, int $chatId): array
    {
        [$chat] = $this->chat->channel($tenantId, $viewer, $chatId);
        if (!$this->chat->managesChannel($tenantId, $viewer, $chat)) {
            throw new ChatException('Only the person who made this channel and the admins can do that.', 403);
        }

        return $chat;
    }

    /** @param array<string, mixed> $chat */
    private function record(string $action, int $tenantId, ChatViewer $viewer, int $id, string $name, array $chat): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId,
            'actor_user_id' => $viewer->profileId,
            'target_type' => 'chat_webhook',
            'target_id' => $id,
            'metadata' => ['name' => $name, 'channel_id' => (int) $chat['id']],
        ]);
    }

    private static function name(string $name): string
    {
        $name = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $name));
        if ($name === '') {
            throw new ChatException('Give it a name, such as the program that will post.');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new ChatException('The name is too long (' . self::MAX_NAME . ' characters at most).');
        }

        return $name;
    }

    private static function iso(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? str_replace(' ', 'T', substr($value, 0, 19)) . 'Z' : null;
    }
}
