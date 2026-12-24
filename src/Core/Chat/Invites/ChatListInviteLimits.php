<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Invites;

use PDO;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * How many invitations go out in any 24 hours (WHIT-1749, design section 51
 * §11), so that sign-in and security mail always finds room in the mailbox.
 */
final class ChatListInviteLimits
{
    public const PER_MANAGER = 600;
    public const PER_WORKSPACE = 1000;

    /** The two are parameters for the tests. The installation's own limit is a setting of the operator. */
    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
        private readonly int $perManager = self::PER_MANAGER,
        private readonly int $perWorkspace = self::PER_WORKSPACE,
    ) {
    }

    /**
     * When the next email may go, or null when one may go now: the moment every
     * limit has room again.
     */
    public function fullUntil(int $tenantId, ?int $managerId): ?string
    {
        $installation = max(0, (int) ($this->settings->getGlobal()[SettingsRegistry::PRIVATE_CHATS_INVITATIONS_PER_DAY] ?? '1000'));
        if ($installation === 0) {
            // The operator turned them off: look again tomorrow.
            return self::iso(time() + 86400);
        }
        // The installation's limit counts every workspace's emails; only a time comes out
        $until = max($this->when($this->db->prepare('SELECT sent_at FROM chat_list_invites WHERE sent_at > :since ORDER BY sent_at DESC LIMIT 1 OFFSET ' . ($installation - 1)), []), $this->when(
            $this->db->prepare('SELECT sent_at FROM chat_list_invites WHERE tenant_id = :tid AND sent_at > :since ORDER BY sent_at DESC LIMIT 1 OFFSET ' . ($this->perWorkspace - 1)),
            [':tid' => $tenantId],
        ));
        if ($managerId !== null) {
            $until = max($until, $this->when(
                $this->db->prepare('SELECT sent_at FROM chat_list_invites WHERE tenant_id = :tid AND invited_by_profile_id = :who AND sent_at > :since ORDER BY sent_at DESC LIMIT 1 OFFSET ' . ($this->perManager - 1)),
                [':tid' => $tenantId, ':who' => $managerId],
            ));
        }

        return $until === 0 ? null : self::iso($until);
    }

    /**
     * The email that has to be a day old before there is room is the last one
     * the limit allows, counted back from now.
     *
     * @param array<string, int> $values
     * @return int 0 when there is room
     */
    private function when(\PDOStatement $stmt, array $values): int
    {
        $stmt->execute([':since' => gmdate('Y-m-d H:i:s', time() - 86400)] + $values);
        $at = $stmt->fetchColumn();

        return $at === false ? 0 : (int) strtotime($at . ' UTC') + 86400;
    }

    private static function iso(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
