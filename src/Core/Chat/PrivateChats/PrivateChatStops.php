<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Chat\ChatException;

/**
 * Who may not write in a group: for a day, a week, or until somebody undoes it
 * (WHIT-1744, design section 51 §6). They go on reading.
 */
final class PrivateChatStops
{
    /** How long => days; null is until it is undone. */
    private const FOR = ['day' => 1, 'week' => 7, 'undone' => null];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{until: string|null}|null null when they are not stopped */
    public function of(int $tenantId, int $id, int $profileId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT until FROM private_chat_stopped WHERE tenant_id = :tid AND conversation_id = :id AND profile_id = :pid AND (until IS NULL OR until > :now)'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':pid' => $profileId, ':now' => gmdate('Y-m-d H:i:s')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : ['until' => $row['until'] === null ? null : PrivateChatLines::iso((string) $row['until'])];
    }

    /** @return list<array{profile_id: int, name: string, until: string|null}> */
    public function all(int $tenantId, int $id): array
    {
        $stmt = $this->db->prepare(
            'SELECT s.profile_id, s.until, p.display_name FROM private_chat_stopped s JOIN profiles p ON p.id = s.profile_id
              WHERE s.tenant_id = :tid AND s.conversation_id = :id AND (s.until IS NULL OR s.until > :now) ORDER BY p.display_name, p.id'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':now' => gmdate('Y-m-d H:i:s')]);

        return array_values(array_map(static fn (array $row): array => [
            'profile_id' => (int) $row['profile_id'],
            'name' => (string) $row['display_name'],
            'until' => $row['until'] === null ? null : PrivateChatLines::iso((string) $row['until']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Throws on a length of time it doesn't know. */
    public static function check(mixed $for): string
    {
        if (!is_string($for) || !array_key_exists($for, self::FOR)) {
            throw new ChatException('Say for how long: "day", "week" or "undone".');
        }

        return $for;
    }

    public function stop(int $tenantId, int $id, int $profileId, int $by, string $for): void
    {
        $days = self::FOR[self::check($for)];
        $this->db->prepare(
            'INSERT INTO private_chat_stopped (conversation_id, profile_id, tenant_id, until, by_profile_id) VALUES (:id, :pid, :tid, :until, :by)
             ON CONFLICT (conversation_id, profile_id) DO UPDATE SET until = excluded.until, by_profile_id = excluded.by_profile_id'
        )->execute([':id' => $id, ':pid' => $profileId, ':tid' => $tenantId, ':until' => $days === null ? null : gmdate('Y-m-d H:i:s', time() + $days * 86400), ':by' => $by]);
    }

    public function undo(int $tenantId, int $id, int $profileId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM private_chat_stopped WHERE tenant_id = :tid AND conversation_id = :id AND profile_id = :pid');
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':pid' => $profileId]);

        return $stmt->rowCount() > 0;
    }
}
