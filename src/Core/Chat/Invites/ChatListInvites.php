<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Invites;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateChatSwitch;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Sdk\Chat\ChatListInviteSource;

/**
 * Inviting the people on a plugin's list who have no account (WHIT-1749,
 * design section 51 §11).
 *
 * A manager of the list asks, with `chat:invite-list` and where the workspace
 * allows it. Nobody types an address: the plugin says who is on the list, when
 * the manager looks and again before each email. {@see ChatListInviteSending}
 * sends them from a job.
 *
 * @phpstan-import-type Person from ChatListInvitePeople
 * @phpstan-type Shown array{on: bool, people: list<array{name: string, state: string}>, new: int, again: int, not_allowed: int, waiting: int, next_at: string|null}
 */
final class ChatListInvites
{
    private const NOTHING = ['on' => false, 'people' => [], 'new' => 0, 'again' => 0, 'not_allowed' => 0, 'waiting' => 0, 'next_at' => null];

    /** @param \Closure(int, int): bool $may (workspace, person) => whether they hold `chat:invite-list` */
    public function __construct(
        private readonly PDO $db,
        private readonly ChatListRegistry $registry,
        private readonly PrivateChatRule $rule,
        private readonly PrivateChatSwitch $switch,
        private readonly PrivateChatSettings $settings,
        private readonly SettingsService $all,
        private readonly ChatListInviteLimits $limits,
        private readonly \Closure $may,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Whether a link from a list still lets somebody in: private chats and
     * inviting are on, the plugin still has the list, and the role is still
     * private and safe for customers.
     */
    public static function linkWorks(PDO $db, int $tenantId, int $listId, int $roleId): bool
    {
        $stmt = $db->prepare(
            'SELECT r.id FROM private_chat_settings s
               JOIN chat_lists l ON l.tenant_id = s.tenant_id AND l.id = :list AND l.gone_at IS NULL
               JOIN roles r ON r.id = :role AND (r.tenant_id IS NULL OR r.tenant_id = s.tenant_id) AND r.private_set_by IS NOT NULL
              WHERE s.tenant_id = :tid AND s.enabled AND s.may_invite'
        );
        $stmt->execute([':tid' => $tenantId, ':list' => $listId, ':role' => $roleId]);

        return $stmt->fetchColumn() !== false && CustomerSafeRole::make($db)->isCustomerSafe($roleId, $tenantId);
    }

    /**
     * What a manager sees of their list. `on` is false, and nothing else is
     * said, for anybody who may not invite its people.
     *
     * @return Shown
     */
    public function show(int $tenantId, int $me, int $listId): array
    {
        $people = $this->mayInvite($tenantId, $me, $listId) ? $this->people($tenantId, $listId) : null;
        if ($people === null) {
            return self::NOTHING;
        }
        $waiting = $this->waitingOn($tenantId, $listId);

        return [
            'on' => true,
            'people' => array_values(array_map(static fn (array $one): array => ['name' => $one['name'], 'state' => $one['state']], $people)),
            'new' => count(self::who($people, 'new')),
            'again' => count(self::who($people, 'again')),
            'not_allowed' => count(array_filter($people, static fn (array $one): bool => !$one['allowed'] && $one['state'] === 'not_invited')),
            'waiting' => $waiting,
            'next_at' => $waiting === 0 ? null : $this->limits->fullUntil($tenantId, $me),
        ];
    }

    /**
     * Put the emails in line. `$count` is the number the manager confirmed: if
     * it is another one by now, nothing is sent and they look again.
     *
     * @return Shown
     */
    public function ask(int $tenantId, int $me, int $listId, mixed $who, mixed $count): array
    {
        if ($who !== 'new' && $who !== 'again') {
            throw new ChatException('Say who: "new" or "again".');
        }
        if (!is_int($count) || $count < 1) {
            throw new ChatException('Say how many people you mean to invite.');
        }
        $people = $this->mayInvite($tenantId, $me, $listId) ? $this->people($tenantId, $listId) : null;
        if ($people === null) {
            throw new ChatException('You can\'t invite the people on this list.', 403, 'cannot_invite');
        }
        $chosen = self::who($people, $who);
        if (count($chosen) !== $count) {
            throw new ChatException('The list changed: it is ' . count($chosen) . ' now. Look again before you send.', 409, 'invite_list_changed');
        }

        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            foreach (array_chunk($chosen, 200) as $some) {
                $values = [];
                foreach ($some as $one) {
                    array_push($values, $tenantId, $listId, $one['key'], ChatListInvitePeople::hash($one['email']), $me);
                }
                // Somebody else may have pressed the button at the same moment: once is enough.
                $this->db->prepare(
                    'INSERT INTO chat_list_invites (tenant_id, chat_list_id, person_key, email_hash, invited_by_profile_id)
                     VALUES ' . implode(', ', array_fill(0, count($some), '(?, ?, ?, ?, ?)')) . ' ON CONFLICT DO NOTHING'
                )->execute($values);
            }
            if ($own) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        $this->audit?->record('private_chat.invites_asked', [
            'tenant_id' => $tenantId, 'actor_user_id' => $me, 'target_type' => 'chat_list', 'target_id' => $listId,
            'metadata' => ['count' => $count, 'again' => $who === 'again'],
        ]);

        return $this->show($tenantId, $me, $listId);
    }

    /**
     * What waits in the workspace, for its administrators.
     *
     * @return array{waiting: int, lists: list<array{name: array{en: string, ar: string|null}, waiting: int}>, next_at: string|null}
     */
    public function waiting(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            "SELECT l.name_en, l.name_ar, COUNT(*) AS n FROM chat_list_invites i
               JOIN chat_lists l ON l.id = i.chat_list_id AND l.tenant_id = i.tenant_id
              WHERE i.tenant_id = :tid AND i.state = 'waiting'
              GROUP BY l.id, l.name_en, l.name_ar ORDER BY l.id"
        );
        $stmt->execute([':tid' => $tenantId]);
        $lists = array_values(array_map(static fn (array $row): array => [
            'name' => ['en' => (string) $row['name_en'], 'ar' => $row['name_ar'] === null ? null : (string) $row['name_ar']],
            'waiting' => (int) $row['n'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
        $waiting = (int) array_sum(array_column($lists, 'waiting'));

        return ['waiting' => $waiting, 'lists' => $lists, 'next_at' => $waiting === 0 ? null : $this->limits->fullUntil($tenantId, null)];
    }

    /** An administrator stops everything that still waits. What went out stays. */
    public function stop(int $tenantId, int $by): int
    {
        $stmt = $this->db->prepare("UPDATE chat_list_invites SET state = 'stopped' WHERE tenant_id = :tid AND state = 'waiting'");
        $stmt->execute([':tid' => $tenantId]);
        $n = $stmt->rowCount();
        if ($n > 0) {
            $this->audit?->record('private_chat.invites_stopped', ['tenant_id' => $tenantId, 'actor_user_id' => $by, 'metadata' => ['count' => $n]]);
        }

        return $n;
    }

    /** Whether a plugin that is on here says how to reach the people on its lists. Without one there is nothing to set. */
    public function possible(int $tenantId): bool
    {
        foreach ($this->registry->types($tenantId) as $type) {
            if ($this->registry->source($type, $tenantId) instanceof ChatListInviteSource) {
                return true;
            }
        }

        return false;
    }

    /** Everything that lets this person invite the people on this list. */
    public function mayInvite(int $tenantId, int $profileId, int $listId): bool
    {
        $settings = $this->settings->get($tenantId);

        return $settings['may_invite'] && $settings['invite_role_id'] !== null
            && $this->switch->on($tenantId)
            && ($this->all->effective($tenantId)[SettingsRegistry::CUSTOMER_AREA_ENABLED] ?? 'true') === 'true'
            && $this->settings->mayInviteAs($tenantId, $settings['invite_role_id'])
            && $this->rule->counts($tenantId, $listId)
            && $this->rule->roleOn($tenantId, $listId, $profileId) === PrivateChatRule::MANAGER
            && ($this->may)($tenantId, $profileId);
    }

    /**
     * @param bool $sending just before an email, when what waits doesn't count
     * @return array<string, Person>|null null when the plugin doesn't say how to reach them
     */
    public function people(int $tenantId, int $listId, bool $sending = false): ?array
    {
        $list = $this->list($tenantId, $listId);
        $source = $list === null || $list['gone'] ? null : $this->registry->source($list['type'], $tenantId);
        if ($list === null || !$source instanceof ChatListInviteSource) {
            return null;
        }
        $settings = $this->settings->get($tenantId);
        $domains = $settings['invite_any_address'] ? null : array_values(array_filter(explode(' ', $settings['invite_domains'])));

        return (new ChatListInvitePeople($this->db))->on($tenantId, $listId, $source->invitees($list['id']), $domains, $sending);
    }

    /** @return array{type: string, id: string, name: array{en: string, ar: string|null}, gone: bool}|null */
    public function list(int $tenantId, int $listId): ?array
    {
        $stmt = $this->db->prepare('SELECT list_type, list_key, name_en, name_ar, gone_at FROM chat_lists WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $listId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'type' => (string) $row['list_type'],
            'id' => (string) $row['list_key'],
            'name' => ['en' => (string) $row['name_en'], 'ar' => $row['name_ar'] === null ? null : (string) $row['name_ar']],
            'gone' => $row['gone_at'] !== null,
        ];
    }

    private function waitingOn(int $tenantId, int $listId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM chat_list_invites WHERE tenant_id = :tid AND chat_list_id = :list AND state = 'waiting'");
        $stmt->execute([':tid' => $tenantId, ':list' => $listId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, Person> $people
     * @param 'new'|'again'         $who
     * @return list<Person>
     */
    private static function who(array $people, string $who): array
    {
        return array_values(array_filter($people, static fn (array $one): bool => $one['can'] === $who));
    }
}
