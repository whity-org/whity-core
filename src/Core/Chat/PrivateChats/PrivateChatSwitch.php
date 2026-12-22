<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\Lists\ChatListRegistry;

/** Whether a workspace has private chats at all (design section 51 §6, PV.10). */
final class PrivateChatSwitch
{
    public function __construct(private readonly PDO $db, private readonly ChatListRegistry $registry, private readonly PrivateChatSettings $settings)
    {
    }

    /**
     * Whether private chats are something this workspace could have: a plugin
     * supplies a list here, or it has chats from when one did. Where this is
     * false nothing about them shows, not even the switch.
     */
    public function possible(int $tenantId): bool
    {
        if ($this->registry->types($tenantId) !== []) {
            return true;
        }
        $stmt = $this->db->prepare('SELECT 1 FROM private_chats WHERE tenant_id = :tid LIMIT 1');
        $stmt->execute([':tid' => $tenantId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Possible here, and switched on by an administrator. */
    public function on(int $tenantId): bool
    {
        return $this->settings->get($tenantId)['enabled'] && $this->possible($tenantId);
    }

    public function mustBeOn(int $tenantId): void
    {
        if (!$this->on($tenantId)) {
            throw ChatException::notFound();
        }
    }
}
