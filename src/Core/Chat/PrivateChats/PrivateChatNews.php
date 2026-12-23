<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Realtime\RealtimeHub;

/**
 * Tells everybody in a private chat that it changed, so an open screen asks
 * again (WHIT-1745, design section 51 §12). It carries the chat's id and
 * nothing else, on each person's own topic. Without a hub, screens poll.
 */
final class PrivateChatNews
{
    public function __construct(private readonly PDO $db, private readonly PrivateChatRule $rule, private readonly RealtimeHub $hub)
    {
    }

    public function changed(int $tenantId, int $id): void
    {
        if (!$this->hub->available()) {
            return;
        }
        $stmt = $this->db->prepare('SELECT chat_list_id, low_profile_id, high_profile_id FROM private_chats WHERE tenant_id = :tid AND conversation_id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }
        $people = $row['chat_list_id'] === null
            ? [(int) $row['low_profile_id'], (int) $row['high_profile_id']]
            : array_column($this->rule->everybodyOn($tenantId, (int) $row['chat_list_id']), 'profile_id');
        $this->hub->toPeople($tenantId, $people, ['chat' => $id, 'kind' => 'message']);
    }
}
