<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Response;

/**
 * Refuses a change of role or permission that would leave nobody to handle
 * reported messages while private chats are on (WHIT-1744, design section 51
 * §8). From two to one is allowed, with a warning in Settings and the Inbox.
 *
 * It is for `chat:moderate` being taken away. Somebody who leaves, is removed
 * or is deactivated goes all the same: that must never wait for this.
 *
 * It lets the change happen in a transaction, counts again, and takes it back
 * when nobody is left, so that every way to hold a permission counts. What the
 * change says to others waits until it is kept: queued events are rows of the
 * same transaction, and listeners hear of it afterwards.
 */
final class LastReportHandler
{
    private bool $inside = false;

    /** @param \Closure(int): bool $on whether private chats are on in this workspace */
    public function __construct(private readonly PDO $db, private readonly PrivateChatModerators $moderators, private readonly \Closure $on, private readonly ?HookManager $hooks = null)
    {
    }

    /**
     * @param int                   $tenantId the workspace of the caller; 0, the operator, changes roles of all of them
     * @param \Closure(): Response $change
     */
    public function around(int $tenantId, \Closure $change): Response
    {
        // Another worker may have changed something since this one last looked.
        RoleChecker::clearCache();
        $watched = $this->inside || $this->db->inTransaction() ? [] : array_values(array_filter(
            $tenantId > 0 ? [$tenantId] : $this->everywhere(),
            fn (int $id): bool => ($this->on)($id) && $this->moderators->atLeast($id, 1)
        ));
        if ($watched === []) {
            return $change();
        }

        $kept = false;
        $this->inside = true;
        $this->db->beginTransaction();
        $this->hooks?->hold();
        try {
            // Two such changes at once wait for each other here, so each counts what the other left.
            $hold = $this->db->prepare('UPDATE private_chat_settings SET enabled = enabled WHERE tenant_id = :tid');
            foreach ($watched as $id) {
                $hold->execute([':tid' => $id]);
            }
            $answer = $change();
            RoleChecker::clearCache();
            if ($answer->getStatusCode() < 400) {
                foreach ($watched as $id) {
                    if (!$this->moderators->atLeast($id, 1)) {
                        $answer = Response::error(
                            'This would leave nobody to handle reported messages, and private chats are on. First let somebody else handle them.',
                            409,
                            ['reason' => 'last_report_handler']
                        );
                        break;
                    }
                }
            }
            if ($answer->getStatusCode() < 400) {
                $this->db->commit();
                $kept = true;
            }

            return $answer;
        } finally {
            $this->inside = false;
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            RoleChecker::clearCache();
            $this->hooks?->release($kept);
        }
    }

    /** @return list<int> */
    private function everywhere(): array
    {
        // @tenant-guard-ignore: the operator changes roles that every workspace uses, so each one with private chats on is counted
        $stmt = $this->db->prepare('SELECT tenant_id FROM private_chat_settings WHERE enabled ORDER BY tenant_id');
        $stmt->execute();

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
