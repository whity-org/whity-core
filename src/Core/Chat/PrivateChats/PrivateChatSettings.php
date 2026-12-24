<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Identity\PublicMailDomains;
use Whity\Core\Db\DbBool;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * The workspace's switch for private chats and its limits (WHIT-1742, design
 * section 51 §6). Off until an administrator turns it on. A limit wins over
 * what a group chose, and loosening it brings that choice back.
 */
final class PrivateChatSettings
{
    /** The setting of a group => the limit that takes it away. */
    public const LIMITS = [
        'everyone_writes' => 'everyone_may_write',
        'reply_privately' => 'may_reply_privately',
        'show_names' => 'may_show_names',
        'files' => 'may_send_files',
    ];

    /** A workspace can make it smaller, not larger. */
    public const FILE_MAX_MB = 10;

    private const DEFAULTS = [
        'enabled' => false,
        'groups_by' => 'managers',
        'everyone_may_write' => true,
        'may_reply_privately' => true,
        'may_show_names' => false,
        'may_send_files' => true,
        // Whether staff may be written to one to one. Each of them can still say no.
        'private_messages' => true,
        // The largest file a private person sends.
        'file_max_mb' => self::FILE_MAX_MB,
        // How long people still write after a list ends, and then read (WHIT-1747).
        'read_only_after_days' => PrivateChatRule::DAYS_AFTER_END,
        'keep_months' => 12,
        // Inviting the people on a list (WHIT-1749): the switch, the private
        // role they get, and the only domains to invite at, with a space between
        // them. Any address is a choice of its own, never an empty box.
        'may_invite' => false,
        'invite_role_id' => null,
        'invite_domains' => '',
        'invite_any_address' => false,
    ];

    /** The two periods: the least, the most, and what the period is called. The nightly check asks a plugin about a list for 30 days after it ends. */
    private const PERIODS = [
        'read_only_after_days' => [0, 30, 'The number of days'],
        'keep_months' => [1, 24, 'The number of months'],
    ];

    /** The settings that aren't on or off. */
    private const OTHERS = ['groups_by', 'file_max_mb', 'read_only_after_days', 'keep_months', 'invite_role_id', 'invite_domains'];
    private const DOMAINS_MAX = 20;
    private const DOMAIN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/D';

    /** @param SettingsService|null $workspace where the outside contact is kept; without it there is none */
    public function __construct(private readonly PDO $db, private readonly PrivateChatModerators $moderators, private readonly ?SettingsService $workspace = null)
    {
    }

    /**
     * Who outside the workspace somebody can turn to when nobody inside can
     * handle their report: an address, a phone number or a sentence.
     */
    public function outsideContact(int $tenantId): ?string
    {
        $contact = trim((string) ($this->workspace?->effective($tenantId)[SettingsRegistry::PRIVATE_CHATS_OUTSIDE_CONTACT] ?? ''));

        return $contact === '' ? null : $contact;
    }

    public function setOutsideContact(int $tenantId, mixed $contact): void
    {
        $contact = is_string($contact) || $contact === null ? trim((string) $contact) : throw new ChatException('The outside contact is text.');
        if (mb_strlen($contact) > SettingsRegistry::PRIVATE_CHATS_OUTSIDE_CONTACT_MAX) {
            throw new ChatException('The outside contact is too long (' . SettingsRegistry::PRIVATE_CHATS_OUTSIDE_CONTACT_MAX . ' characters at most).', reason: 'contact_too_long', values: ['max' => SettingsRegistry::PRIVATE_CHATS_OUTSIDE_CONTACT_MAX]);
        }
        if ($this->workspace === null) {
            throw new ChatException('That is not available here.', 503);
        }
        $this->workspace->setTenant($tenantId, SettingsRegistry::PRIVATE_CHATS_OUTSIDE_CONTACT, $contact === '' ? null : $contact);
    }

    /**
     * The switches and the outside contact in one go: all of it or nothing.
     *
     * @param array<string, mixed> $changes
     * @param list<mixed>          $contact the outside contact when it was sent, or none
     * @return array{enabled: bool, groups_by: string, everyone_may_write: bool, may_reply_privately: bool, may_show_names: bool, may_send_files: bool, private_messages: bool, file_max_mb: int, read_only_after_days: int, keep_months: int, may_invite: bool, invite_role_id: int|null, invite_domains: string, invite_any_address: bool}
     */
    public function changeAll(int $tenantId, int $byProfileId, array $changes, array $contact): array
    {
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            foreach ($contact as $one) {
                $this->setOutsideContact($tenantId, $one);
            }
            $now = $this->change($tenantId, $byProfileId, $changes);
            if ($own) {
                $this->db->commit();
            }

            return $now;
        } finally {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }

    /**
     * How many chats would be planned for deletion tonight, a week from then, if
     * people could read them for only `$months` months. None while it is off.
     */
    public function wouldPlan(int $tenantId, mixed $months, int $now): int
    {
        [$least, $most, $words] = self::PERIODS['keep_months'];
        if (!is_string($months) || !ctype_digit($months) || (int) $months < $least || (int) $months > $most) {
            throw new ChatException("{$words} is a whole number from {$least} to {$most}.");
        }

        return $this->get($tenantId)['enabled'] ? PrivateChatKeeping::wouldPlan($this->db, $tenantId, (int) $months, $now) : 0;
    }

    /** How many people handle reports here. Turning private chats on asks for {@see PrivateChatModerators::NEEDED}. */
    public function moderators(int $tenantId): int
    {
        return count($this->moderators->all($tenantId));
    }

    /** @return array{enabled: bool, groups_by: string, everyone_may_write: bool, may_reply_privately: bool, may_show_names: bool, may_send_files: bool, private_messages: bool, file_max_mb: int, read_only_after_days: int, keep_months: int, may_invite: bool, invite_role_id: int|null, invite_domains: string, invite_any_address: bool} */
    public function get(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT enabled, groups_by, everyone_may_write, may_reply_privately, may_show_names, may_send_files, private_messages, file_max_mb, read_only_after_days, keep_months,
                    may_invite, invite_role_id, invite_domains, invite_any_address
               FROM private_chat_settings WHERE tenant_id = :tid'
        );
        $stmt->execute([':tid' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return self::DEFAULTS;
        }

        return [
            'enabled' => DbBool::of($row['enabled']),
            'groups_by' => (string) $row['groups_by'],
            'everyone_may_write' => DbBool::of($row['everyone_may_write']),
            'may_reply_privately' => DbBool::of($row['may_reply_privately']),
            'may_show_names' => DbBool::of($row['may_show_names']),
            'may_send_files' => DbBool::of($row['may_send_files']),
            'private_messages' => DbBool::of($row['private_messages']),
            'file_max_mb' => (int) $row['file_max_mb'],
            'read_only_after_days' => (int) $row['read_only_after_days'],
            'keep_months' => (int) $row['keep_months'],
            'may_invite' => DbBool::of($row['may_invite']),
            'invite_role_id' => $row['invite_role_id'] === null ? null : (int) $row['invite_role_id'],
            'invite_domains' => (string) $row['invite_domains'],
            'invite_any_address' => DbBool::of($row['invite_any_address']),
        ];
    }

    /**
     * @param array<mixed> $changes any of the settings; the others stay
     * @return array{enabled: bool, groups_by: string, everyone_may_write: bool, may_reply_privately: bool, may_show_names: bool, may_send_files: bool, private_messages: bool, file_max_mb: int, read_only_after_days: int, keep_months: int, may_invite: bool, invite_role_id: int|null, invite_domains: string, invite_any_address: bool}
     */
    public function change(int $tenantId, int $byProfileId, array $changes): array
    {
        $now = $this->get($tenantId);
        $groupsBy = $now['groups_by'];
        $fileMaxMb = $now['file_max_mb'];
        $periods = array_intersect_key($now, self::PERIODS);
        $roleId = $now['invite_role_id'];
        $domains = $now['invite_domains'];
        $on = array_diff_key($now, array_flip(self::OTHERS));
        foreach ($changes as $key => $value) {
            if ($key === 'groups_by') {
                if (!in_array($value, ['managers', 'admins'], true)) {
                    throw new ChatException('Groups are made by "managers" or by "admins".');
                }
                $groupsBy = $value;
            } elseif ($key === 'file_max_mb') {
                if (!is_int($value) || $value < 1 || $value > self::FILE_MAX_MB) {
                    throw new ChatException('The largest file is a number of MB from 1 to ' . self::FILE_MAX_MB . '.');
                }
                $fileMaxMb = $value;
            } elseif (isset(self::PERIODS[$key])) {
                [$least, $most, $words] = self::PERIODS[$key];
                if (!is_int($value) || $value < $least || $value > $most) {
                    throw new ChatException("{$words} is a whole number from {$least} to {$most}.");
                }
                $periods[$key] = $value;
            } elseif ($key === 'invite_role_id') {
                if ($value !== null && (!is_int($value) || !$this->mayInviteAs($tenantId, $value))) {
                    throw new ChatException('Choose a private role that is safe for customers.', reason: 'invite_role_unsafe');
                }
                $roleId = $value;
            } elseif ($key === 'invite_domains') {
                $domains = self::domains($value);
            } elseif (array_key_exists($key, $on)) {
                if (!is_bool($value)) {
                    throw new ChatException("{$key} is true or false.");
                }
                $on[$key] = $value;
            } else {
                throw new ChatException('That is not a setting of private chats.');
            }
        }
        if ($on['enabled'] && !$now['enabled'] && $this->moderators($tenantId) < PrivateChatModerators::NEEDED) {
            throw new ChatException('First let two people handle reported messages, in Roles. When a report is about one of them, the other handles it.', 409, 'moderators_missing');
        }
        if ($on['may_invite'] && $roleId === null) {
            throw new ChatException('First choose the role that invited people get.', 409, 'invite_role_missing');
        }
        if ($on['may_invite'] && $domains === '' && !$on['invite_any_address']) {
            throw new ChatException('First write the domains to invite at, or choose any address.', 409, 'invite_domains_missing');
        }
        if ($on['may_invite'] && !$now['may_invite'] && ($this->workspace?->effective($tenantId)[SettingsRegistry::CUSTOMER_AREA_ENABLED] ?? 'true') !== 'true') {
            throw new ChatException('First turn on the customer area in Settings. Invited people use it.', 409, 'customer_area_off');
        }
        $stmt = $this->db->prepare(
            'INSERT INTO private_chat_settings (tenant_id, enabled, groups_by, everyone_may_write, may_reply_privately, may_show_names, may_send_files, private_messages, file_max_mb, read_only_after_days, keep_months, may_invite, invite_role_id, invite_domains, invite_any_address, changed_by_profile_id, changed_at)
             VALUES (:tid, :enabled, :groups_by, :everyone_may_write, :may_reply_privately, :may_show_names, :may_send_files, :private_messages, :file_max_mb, :read_only_after_days, :keep_months, :may_invite, :invite_role_id, :invite_domains, :invite_any_address, :by, NOW())
             ON CONFLICT (tenant_id) DO UPDATE SET enabled = excluded.enabled, groups_by = excluded.groups_by, everyone_may_write = excluded.everyone_may_write,
                    may_reply_privately = excluded.may_reply_privately, may_show_names = excluded.may_show_names, may_send_files = excluded.may_send_files, private_messages = excluded.private_messages, file_max_mb = excluded.file_max_mb,
                    read_only_after_days = excluded.read_only_after_days, keep_months = excluded.keep_months,
                    may_invite = excluded.may_invite, invite_role_id = excluded.invite_role_id, invite_domains = excluded.invite_domains, invite_any_address = excluded.invite_any_address,
                    changed_by_profile_id = excluded.changed_by_profile_id, changed_at = excluded.changed_at'
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':by', $byProfileId, PDO::PARAM_INT);
        $stmt->bindValue(':groups_by', $groupsBy);
        $stmt->bindValue(':file_max_mb', $fileMaxMb, PDO::PARAM_INT);
        foreach ($periods as $key => $value) {
            $stmt->bindValue(':' . $key, $value, PDO::PARAM_INT);
        }
        $stmt->bindValue(':invite_role_id', $roleId, $roleId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':invite_domains', $domains);
        foreach ($on as $key => $value) {
            $stmt->bindValue(':' . $key, $value, PDO::PARAM_BOOL);
        }
        $stmt->execute();

        return $this->get($tenantId);
    }

    /**
     * The domain to offer this administrator: the one of their own confirmed
     * address, unless anybody can open an address there.
     */
    public function suggestedDomain(int $profileId): ?string
    {
        $stmt = $this->db->prepare('SELECT email FROM profile_emails WHERE profile_id = :id AND verified = TRUE ORDER BY is_primary DESC, id');
        $stmt->execute([':id' => $profileId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            $domain = strtolower(substr((string) $email, (int) strrpos((string) $email, '@') + 1));
            if (preg_match(self::DOMAIN, $domain) === 1 && !PublicMailDomains::has($domain)) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * Whether invited people may get this role: one of the workspace's own or a
     * global one that is private and holds nothing privileged. Asked when it is
     * chosen, before each email and when a link is used, because a role changes.
     */
    public function mayInviteAs(int $tenantId, int $roleId): bool
    {
        return in_array($roleId, $this->privateRoles($tenantId), true) && CustomerSafeRole::make($this->db)->isCustomerSafe($roleId, $tenantId);
    }

    /** @return list<array{id: int, name: string}> the roles to choose from */
    public function inviteRoles(int $tenantId): array
    {
        $private = $this->privateRoles($tenantId);

        return $private === [] ? [] : array_values(array_map(
            static fn (array $role): array => ['id' => $role['id'], 'name' => $role['name']],
            array_filter(CustomerSafeRole::make($this->db)->listForTenant($tenantId), static fn (array $role): bool => in_array($role['id'], $private, true)),
        ));
    }

    /** @return list<int> */
    private function privateRoles(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT id FROM roles WHERE (tenant_id = :tid OR tenant_id IS NULL) AND private_set_by IS NOT NULL');
        $stmt->execute([':tid' => $tenantId]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** "Example.com, two.test" => "example.com two.test" */
    private static function domains(mixed $value): string
    {
        $all = is_string($value) ? array_values(array_unique(preg_split('/[\s,;،]+/u', strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: [])) : [''];
        if (count($all) > self::DOMAINS_MAX) {
            throw new ChatException('Give ' . self::DOMAINS_MAX . ' domains at most.', reason: 'too_many_domains', values: ['max' => self::DOMAINS_MAX]);
        }
        foreach ($all as $domain) {
            if (strlen($domain) > 253 || preg_match(self::DOMAIN, $domain) !== 1) {
                throw new ChatException('Write each domain like example.com, with a space between them.', reason: 'bad_domain');
            }
        }

        return implode(' ', $all);
    }
}
