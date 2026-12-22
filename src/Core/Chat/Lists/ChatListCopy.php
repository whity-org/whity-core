<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Lists;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatLists;

/**
 * Keeps core's copy of plugins' lists equal to what the plugins say
 * (WHIT-1741, design section 51 §4). Run from jobs with the workspace set.
 *
 * The copy holds what the plugin said, not who may chat: whether somebody
 * still belongs to the workspace is asked each time, by {@see PrivateChatRule}.
 */
final class ChatListCopy
{
    /** A list longer than this is a mistake in the plugin; the copy stays as it was. */
    public const MAX_PEOPLE = 20000;

    private const TRIES = 5;

    public function __construct(private readonly PDO $db, private readonly ChatListRegistry $registry)
    {
    }

    /**
     * Ask the plugin who is on one list and make the copy say the same.
     * Whatever the plugin throws goes up, and the copy stays as it was.
     */
    public function refresh(int $tenantId, string $type, string $key): void
    {
        $source = $this->registry->source($type, $tenantId);
        if ($source === null || preg_match(ChatLists::ID_PATTERN, $key) !== 1) {
            return;
        }
        for ($try = 1; $try <= self::TRIES; $try++) {
            // Read the version before asking: if another refresh wrote in the
            // meantime, this answer may be the older one, so ask again.
            $seen = $this->row($tenantId, $type, $key);
            $list = $source->list($key);
            if ($list !== null && count($list->staff) + count($list->people) > self::MAX_PEOPLE) {
                throw new \LengthException("{$type} list has more than " . self::MAX_PEOPLE . ' people');
            }
            if ($list === null && $seen === null) {
                return;
            }
            if ($this->write($tenantId, $type, $key, $seen, $list)) {
                return;
            }
        }
        throw new \RuntimeException("{$type} list kept changing while it was copied");
    }

    /**
     * Every open list of the workspace, and every copied one that still
     * counts. One that fails doesn't stop the others.
     *
     * @return array{checked: int, failed: int}
     */
    public function check(int $tenantId): array
    {
        $checked = 0;
        $failed = 0;
        foreach ($this->registry->types($tenantId) as $type) {
            $keys = [];
            try {
                foreach ($this->registry->source($type, $tenantId)?->openIds() ?? [] as $key) {
                    $keys[(string) $key] = true;
                }
            } catch (\Throwable $e) {
                $failed++;
                ScrubbedErrorLog::failure("[chat lists] {$type} could not say which lists are open", $e);
            }
            foreach ($this->copiedKeys($tenantId, $type) as $key) {
                $keys[$key] = true;
            }
            foreach (array_keys($keys) as $key) {
                try {
                    $this->refresh($tenantId, $type, (string) $key);
                    $checked++;
                } catch (\Throwable $e) {
                    $failed++;
                    ScrubbedErrorLog::failure("[chat lists] a {$type} list could not be copied", $e);
                }
            }
        }

        return ['checked' => $checked, 'failed' => $failed];
    }

    /** @return list<int> the workspaces where some plugin supplies a list */
    public function workspaces(): array
    {
        if ($this->registry->isEmpty()) {
            return [];
        }
        $ids = $this->db->query('SELECT id FROM tenants WHERE id > 0 ORDER BY id');

        return $ids === false ? [] : array_values(array_filter(
            array_map(intval(...), $ids->fetchAll(PDO::FETCH_COLUMN)),
            fn (int $id): bool => $this->registry->types($id) !== [],
        ));
    }

    /** @return array{id: int, version: int}|null */
    private function row(int $tenantId, string $type, string $key): ?array
    {
        $stmt = $this->db->prepare('SELECT id, version FROM chat_lists WHERE tenant_id = :tid AND list_type = :type AND list_key = :key');
        $stmt->execute([':tid' => $tenantId, ':type' => $type, ':key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : ['id' => (int) $row['id'], 'version' => (int) $row['version']];
    }

    /** @return list<string> */
    private function copiedKeys(int $tenantId, string $type): array
    {
        // One that ended a month ago counts for nothing; the plugin's own openIds() brings it back if it is extended.
        $stmt = $this->db->prepare('SELECT list_key FROM chat_lists WHERE tenant_id = :tid AND list_type = :type AND gone_at IS NULL AND (ends_on IS NULL OR ends_on >= :since)');
        $stmt->execute([':tid' => $tenantId, ':type' => $type, ':since' => gmdate('Y-m-d', time() - 30 * 86400)]);

        return array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @param array{id: int, version: int}|null $seen
     * @return bool false when another refresh wrote first
     */
    private function write(int $tenantId, string $type, string $key, ?array $seen, ?ChatList $list): bool
    {
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            $id = $this->claim($tenantId, $type, $key, $seen, $list);
            if ($id !== null) {
                $this->people($tenantId, $id, $list);
            }
            if ($own) {
                $this->db->commit();
            }

            return $id !== null;
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** @param array{id: int, version: int}|null $seen */
    private function claim(int $tenantId, string $type, string $key, ?array $seen, ?ChatList $list): ?int
    {
        if ($list === null) {
            if ($seen === null) {
                return null;
            }
            $stmt = $this->db->prepare(
                'UPDATE chat_lists SET version = version + 1, without_account = 0, refreshed_at = NOW(), gone_at = COALESCE(gone_at, NOW())
                  WHERE tenant_id = :tid AND id = :id AND version = :version'
            );
            $stmt->execute([':tid' => $tenantId, ':id' => $seen['id'], ':version' => $seen['version']]);

            return $stmt->rowCount() === 1 ? $seen['id'] : null;
        }

        $values = [
            ':name_en' => is_array($list->name) ? $list->name['en'] : $list->name,
            ':name_ar' => is_array($list->name) ? ($list->name['ar'] ?? null) : null,
            ':without_account' => $list->withoutAccount,
            ':ends_on' => $list->endsOn,
            ':defaults' => json_encode((object) $list->defaults, JSON_THROW_ON_ERROR),
        ];
        if ($seen === null) {
            $stmt = $this->db->prepare(
                'INSERT INTO chat_lists (tenant_id, list_type, list_key, name_en, name_ar, without_account, ends_on, defaults)
                 VALUES (:tid, :type, :key, :name_en, :name_ar, :without_account, :ends_on, :defaults)
                 ON CONFLICT (tenant_id, list_type, list_key) DO NOTHING RETURNING id'
            );
            $stmt->execute([':tid' => $tenantId, ':type' => $type, ':key' => $key] + $values);
            $id = $stmt->fetchColumn();

            return $id === false ? null : (int) $id;
        }
        $stmt = $this->db->prepare(
            'UPDATE chat_lists SET name_en = :name_en, name_ar = :name_ar, without_account = :without_account, ends_on = :ends_on,
                    defaults = :defaults, version = version + 1, refreshed_at = NOW(), gone_at = NULL
              WHERE tenant_id = :tid AND id = :id AND version = :version'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $seen['id'], ':version' => $seen['version']] + $values);

        return $stmt->rowCount() === 1 ? $seen['id'] : null;
    }

    private function people(int $tenantId, int $listId, ?ChatList $list): void
    {
        /** @var array<int, string> $want "side|manages|takes private messages" by profile */
        $want = [];
        foreach ($list->people ?? [] as $profileId) {
            $want[$profileId] = 'person|0|0';
        }
        foreach ($list->staff ?? [] as $one) {
            $want[$one->profileId] = 'staff|' . (int) $one->manages . '|' . (int) $one->takesPrivateMessages;
        }

        $stmt = $this->db->prepare(
            'SELECT profile_id, side, CASE WHEN manages THEN 1 ELSE 0 END AS manages, CASE WHEN takes_private_messages THEN 1 ELSE 0 END AS takes
               FROM chat_list_people WHERE tenant_id = :tid AND chat_list_id = :list'
        );
        $stmt->execute([':tid' => $tenantId, ':list' => $listId]);
        $have = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $have[(int) $row['profile_id']] = $row['side'] . '|' . (int) $row['manages'] . '|' . (int) $row['takes'];
        }

        $off = array_keys(array_filter($have, static fn (string $was, int $id): bool => ($want[$id] ?? null) !== $was, ARRAY_FILTER_USE_BOTH));
        foreach (array_chunk($off, 500) as $ids) {
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            $this->db->prepare("DELETE FROM chat_list_people WHERE tenant_id = ? AND chat_list_id = ? AND profile_id IN ({$marks})")
                ->execute([$tenantId, $listId, ...$ids]);
        }

        // By kind, so the true and false can be written as SQL. An id that is
        // no profile is left out by the SELECT.
        $byKind = [];
        foreach ($want as $id => $kind) {
            if (($have[$id] ?? null) !== $kind) {
                $byKind[$kind][] = $id;
            }
        }
        foreach ($byKind as $kind => $all) {
            [$side, $manages, $takes] = explode('|', $kind);
            $manages = $manages === '1' ? 'TRUE' : 'FALSE';
            $takes = $takes === '1' ? 'TRUE' : 'FALSE';
            foreach (array_chunk($all, 500) as $ids) {
                $marks = implode(', ', array_fill(0, count($ids), '?'));
                $this->db->prepare(
                    "INSERT INTO chat_list_people (tenant_id, chat_list_id, profile_id, side, manages, takes_private_messages)
                     SELECT l.tenant_id, l.id, p.id, '" . ($side === 'staff' ? 'staff' : 'person') . "', {$manages}, {$takes}
                       FROM chat_lists l CROSS JOIN profiles p
                      WHERE l.tenant_id = ? AND l.id = ? AND p.id IN ({$marks})"
                )->execute([$tenantId, $listId, ...$ids]);
            }
        }
    }
}
