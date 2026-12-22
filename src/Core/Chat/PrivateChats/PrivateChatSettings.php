<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Chat\ChatException;
use Whity\Core\Db\DbBool;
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
    ];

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
            throw new ChatException('The outside contact is too long (' . SettingsRegistry::PRIVATE_CHATS_OUTSIDE_CONTACT_MAX . ' characters at most).');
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
     * @return array{enabled: bool, groups_by: string, everyone_may_write: bool, may_reply_privately: bool, may_show_names: bool, may_send_files: bool, private_messages: bool, file_max_mb: int}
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

    /** How many people handle reports here. Turning private chats on asks for {@see PrivateChatModerators::NEEDED}. */
    public function moderators(int $tenantId): int
    {
        return count($this->moderators->all($tenantId));
    }

    /** @return array{enabled: bool, groups_by: string, everyone_may_write: bool, may_reply_privately: bool, may_show_names: bool, may_send_files: bool, private_messages: bool, file_max_mb: int} */
    public function get(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT enabled, groups_by, everyone_may_write, may_reply_privately, may_show_names, may_send_files, private_messages, file_max_mb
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
        ];
    }

    /**
     * @param array<mixed> $changes any of the settings; the others stay
     * @return array{enabled: bool, groups_by: string, everyone_may_write: bool, may_reply_privately: bool, may_show_names: bool, may_send_files: bool, private_messages: bool, file_max_mb: int}
     */
    public function change(int $tenantId, int $byProfileId, array $changes): array
    {
        $now = $this->get($tenantId);
        $groupsBy = $now['groups_by'];
        $fileMaxMb = $now['file_max_mb'];
        $on = array_diff_key($now, ['groups_by' => true, 'file_max_mb' => true]);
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
            throw new ChatException('First let two people handle reported messages, in Roles. When a report is about one of them, the other handles it.', 409);
        }
        $stmt = $this->db->prepare(
            'INSERT INTO private_chat_settings (tenant_id, enabled, groups_by, everyone_may_write, may_reply_privately, may_show_names, may_send_files, private_messages, file_max_mb, changed_by_profile_id, changed_at)
             VALUES (:tid, :enabled, :groups_by, :everyone_may_write, :may_reply_privately, :may_show_names, :may_send_files, :private_messages, :file_max_mb, :by, NOW())
             ON CONFLICT (tenant_id) DO UPDATE SET enabled = excluded.enabled, groups_by = excluded.groups_by, everyone_may_write = excluded.everyone_may_write,
                    may_reply_privately = excluded.may_reply_privately, may_show_names = excluded.may_show_names, may_send_files = excluded.may_send_files, private_messages = excluded.private_messages, file_max_mb = excluded.file_max_mb,
                    changed_by_profile_id = excluded.changed_by_profile_id, changed_at = excluded.changed_at'
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':by', $byProfileId, PDO::PARAM_INT);
        $stmt->bindValue(':groups_by', $groupsBy);
        $stmt->bindValue(':file_max_mb', $fileMaxMb, PDO::PARAM_INT);
        foreach ($on as $key => $value) {
            $stmt->bindValue(':' . $key, $value, PDO::PARAM_BOOL);
        }
        $stmt->execute();

        return $this->get($tenantId);
    }
}
