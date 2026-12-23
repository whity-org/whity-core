<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Invites;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Tenant\WorkspaceLifecycle;

/**
 * Sends the invitations that wait, a few at a time (WHIT-1749). Run by
 * {@see ChatListInvitesJob}, which stands behind every other job.
 *
 * Every rule is checked again just before each email. An email is counted
 * before it goes: two runs at once can't pass a limit, and one that stops half
 * way never sends the same twice.
 *
 * @phpstan-import-type Person from ChatListInvitePeople
 */
final class ChatListInviteSending
{
    public const LINK_DAYS = 14;

    /** One run. The rest go in the next minute's. */
    private const RUN = 10;
    private const RUN_SECONDS = 20;
    /** After an email that failed, the workspace's others wait this long. */
    private const PAUSE_SECONDS = 600;
    private const TRIES = 5;
    /** The advisory lock around counting and taking one. */
    private const LOCK = 1749;

    public function __construct(
        private readonly PDO $db,
        private readonly ChatListInvites $invites,
        private readonly ChatListInviteLimits $limits,
        private readonly PrivateChatSettings $settings,
        private readonly InvitationService $invitations,
        private readonly ChatListInviteMailer $mailer,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /** Whether an email waits anywhere, for the scheduler. */
    public static function anyWaiting(PDO $db): bool
    {
        return self::workspaces($db) !== [];
    }

    /** @return list<int> the open workspaces with an email waiting; one that is closing invites nobody */
    public static function workspaces(PDO $db): array
    {
        // @tenant-guard-ignore: only the ids of the workspaces to queue the job for; each one's rows are read inside it
        $stmt = $db->query("SELECT DISTINCT tenant_id FROM chat_list_invites WHERE state = 'waiting' AND " . WorkspaceLifecycle::open('chat_list_invites.tenant_id') . ' ORDER BY tenant_id');

        return $stmt === false ? [] : array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return array{sent: int, skipped: int, failed: int} */
    public function run(int $tenantId): array
    {
        $done = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
        if (!$this->mailer->canSend() || $this->failedLately($tenantId)) {
            return $done;
        }
        $until = time() + self::RUN_SECONDS;
        /** @var array<int, true> $full managers who reached a limit */
        $full = [];
        /** @var array<int, array<string, Person>> $lists what the plugin said in this run, by list and hash */
        $lists = [];
        foreach ($this->waiting($tenantId) as $row) {
            if ($done['sent'] >= self::RUN || time() >= $until) {
                break;
            }
            ['id' => $id, 'list' => $listId, 'by' => $by] = $row;
            if ($by !== null && isset($full[$by])) {
                continue;
            }
            $person = null;
            if ($by !== null && $this->invites->mayInvite($tenantId, $by, $listId)) {
                try {
                    $person = ($lists[$listId] ??= $this->byHash($tenantId, $listId))[$row['hash']] ?? null;
                } catch (\Throwable $e) {
                    // The plugin didn't answer. It is asked again in the next run.
                    ScrubbedErrorLog::failure('[chat invites] the plugin could not say who is on a list', $e);
                    break;
                }
            }
            if ($by === null || $person === null || $person['can'] === null) {
                $this->mark($tenantId, $id, 'skipped');
                $done['skipped']++;
                continue;
            }
            $taken = $this->take($tenantId, $id, $listId, $by, $person);
            if ($taken === 'full') {
                $full[$by] = true;
                continue;
            }
            if ($taken === null) {
                $done['skipped']++;
                continue;
            }
            $list = $this->invites->list($tenantId, $listId);
            if ($this->mailer->send($tenantId, $person['email'], $person['name'], $taken['token'], self::LINK_DAYS, $list['name'] ?? ['en' => '', 'ar' => null], $this->nameOf($tenantId, $by))) {
                $done['sent']++;
                $this->audit?->record('private_chat.invited', [
                    'tenant_id' => $tenantId, 'actor_user_id' => $by, 'target_type' => 'chat_list', 'target_id' => $listId,
                    'metadata' => ['invitation' => $taken['id']],
                ]);
                continue;
            }
            $this->invitations->neverSent($taken['id'], $tenantId);
            $this->failed($tenantId, $id, $row['tries'] + 1);
            $done['failed']++;
            break;
        }

        return $done;
    }

    /** @return array<string, Person> */
    private function byHash(int $tenantId, int $listId): array
    {
        $out = [];
        foreach ($this->invites->people($tenantId, $listId, true) ?? [] as $person) {
            $out[ChatListInvitePeople::hash($person['email'])] = $person;
        }

        return $out;
    }

    /**
     * Count one email and make its invitation, in one step.
     *
     * @param Person $person
     * @return array{id: int, token: string}|'full'|null null when it isn't to be sent after all
     */
    private function take(int $tenantId, int $rowId, int $listId, int $by, array $person): array|string|null
    {
        $list = $this->invites->list($tenantId, $listId);
        $this->db->beginTransaction();
        try {
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $this->db->prepare('SELECT pg_advisory_xact_lock(:ns, 0)')->execute([':ns' => self::LOCK]);
            }
            if ($this->limits->fullUntil($tenantId, $by) !== null) {
                $this->db->rollBack();

                return 'full';
            }
            $stmt = $this->db->prepare("UPDATE chat_list_invites SET state = 'sent', sent_at = :now WHERE tenant_id = :tid AND id = :id AND state = 'waiting'");
            $stmt->execute([':now' => gmdate('Y-m-d H:i:s'), ':tid' => $tenantId, ':id' => $rowId]);
            $roleId = $this->settings->get($tenantId)['invite_role_id'];
            if ($stmt->rowCount() === 0 || $roleId === null || $list === null) {
                // An administrator stopped it, or another run took it.
                $this->db->rollBack();

                return null;
            }
            // What the plugin hears when the person joins, so it knows whose account it is.
            $about = ['chat_list' => ['type' => $list['type'], 'id' => $list['id'], 'person' => $person['key'], 'name' => $person['name']]];
            $made = $this->invitations->inviteFromList($tenantId, $listId, $person['email'], $roleId, $by, $about, self::LINK_DAYS);
            if ($made['result'] !== InvitationService::INVITE_CREATED) {
                $this->mark($tenantId, $rowId, 'skipped');
            }
            $this->db->commit();

            return $made['result'] === InvitationService::INVITE_CREATED ? ['id' => $made['id'], 'token' => $made['token']] : null;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<array{id: int, list: int, hash: string, by: int|null, tries: int}> those that failed least first, so one bad address holds up nobody */
    private function waiting(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            "SELECT id, chat_list_id, email_hash, invited_by_profile_id, tries FROM chat_list_invites
              WHERE tenant_id = :tid AND state = 'waiting' ORDER BY tries, id"
        );
        $stmt->execute([':tid' => $tenantId]);

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'list' => (int) $row['chat_list_id'],
            'hash' => (string) $row['email_hash'],
            'by' => $row['invited_by_profile_id'] === null ? null : (int) $row['invited_by_profile_id'],
            'tries' => (int) $row['tries'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    private function failedLately(int $tenantId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM chat_list_invites WHERE tenant_id = :tid AND tried_at > :since LIMIT 1');
        $stmt->execute([':tid' => $tenantId, ':since' => gmdate('Y-m-d H:i:s', time() - self::PAUSE_SECONDS)]);

        return $stmt->fetchColumn() !== false;
    }

    private function mark(int $tenantId, int $id, string $state): void
    {
        $this->db->prepare("UPDATE chat_list_invites SET state = :state, sent_at = NULL WHERE tenant_id = :tid AND id = :id AND state IN ('waiting', 'sent')")
            ->execute([':state' => $state, ':tid' => $tenantId, ':id' => $id]);
    }

    /** The email didn't go: it waits again, or is given up after some tries. */
    private function failed(int $tenantId, int $id, int $tries): void
    {
        $this->db->prepare('UPDATE chat_list_invites SET state = :state, tries = :tries, tried_at = :now, sent_at = NULL WHERE tenant_id = :tid AND id = :id')
            ->execute([':state' => $tries >= self::TRIES ? 'failed' : 'waiting', ':tries' => $tries, ':now' => gmdate('Y-m-d H:i:s'), ':tid' => $tenantId, ':id' => $id]);
    }

    private function nameOf(int $tenantId, int $profileId): ?string
    {
        $stmt = $this->db->prepare('SELECT p.display_name FROM profiles p JOIN memberships m ON m.profile_id = p.id AND m.tenant_id = :tid WHERE p.id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $profileId]);
        $name = trim((string) $stmt->fetchColumn());

        return $name === '' ? null : $name;
    }
}
