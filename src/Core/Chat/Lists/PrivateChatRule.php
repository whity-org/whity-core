<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Lists;

use PDO;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * Who may chat with private people (WHIT-1741, design section 51 §5). The one
 * place that decides it: asked when a private chat opens and at every send.
 *
 * A private person and a member of staff may write to each other while an open
 * list has both of them and that member of staff takes private messages. Two
 * private people never can, one to one.
 *
 * The lists say who is on which side. This class adds what a list can't know:
 *
 * - somebody whose membership of the workspace isn't active is on no list;
 * - only the workspace's own ordinary staff may manage or chat one to one from
 *   the staff side. A private person there, a learner who helps out, is a
 *   helper: they write in the group and nothing more;
 * - a list counts until 14 days after its last day, or what the workspace chose, and only while the plugin
 *   that supplies it is on;
 * - a connected AI app gets no for every question.
 */
final class PrivateChatRule
{
    /** How long after a list's last day people can still write, unless the workspace chose otherwise. */
    public const DAYS_AFTER_END = 14;

    /** Runs the group: writes, and changes its settings. */
    public const MANAGER = 'manager';
    /** Writes in the group as its managers do, and changes nothing. */
    public const HELPER = 'helper';
    /** One of the private people the list is for. */
    public const PERSON = 'person';

    public function __construct(private readonly PDO $db, private readonly ChatListRegistry $registry)
    {
    }

    /**
     * The open lists that let these two write to each other one to one, by
     * name; empty when they may not. The order of the two doesn't matter.
     *
     * @return list<array{id: int, name_en: string, name_ar: ?string, staff: int, person: int}>
     */
    public function shared(int $tenantId, int $one, int $other): array
    {
        if ($one === $other || McpCallerScope::active() !== null) {
            return [];
        }
        $stmt = $this->db->prepare(
            "SELECT l.id, l.list_type, l.name_en, l.name_ar, s.profile_id AS staff, p.profile_id AS person
               FROM chat_lists l
               JOIN chat_list_people s ON s.chat_list_id = l.id AND s.tenant_id = l.tenant_id AND s.side = 'staff' AND s.takes_private_messages
               JOIN chat_list_people p ON p.chat_list_id = l.id AND p.tenant_id = l.tenant_id AND p.side = 'person'
              WHERE l.tenant_id = :tid AND " . self::open() . '
                AND ((s.profile_id = :a1 AND p.profile_id = :b1) OR (s.profile_id = :b2 AND p.profile_id = :a2))
                AND ' . self::ordinaryStaff('s') . ' AND ' . self::belongs('p') . '
              ORDER BY l.name_en, l.id'
        );
        $stmt->execute([':tid' => $tenantId, ':since' => $this->since($tenantId), ':a1' => $one, ':a2' => $one, ':b1' => $other, ':b2' => $other]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($this->registry->source((string) $row['list_type'], $tenantId) !== null) {
                $out[] = [
                    'id' => (int) $row['id'],
                    'name_en' => (string) $row['name_en'],
                    'name_ar' => $row['name_ar'] === null ? null : (string) $row['name_ar'],
                    'staff' => (int) $row['staff'],
                    'person' => (int) $row['person'],
                ];
            }
        }

        return $out;
    }

    /**
     * What this person is on one open list: {@see self::MANAGER},
     * {@see self::HELPER} or {@see self::PERSON}. Null when they are not on it,
     * or the list no longer counts.
     */
    public function roleOn(int $tenantId, int $listId, int $profileId): ?string
    {
        if (McpCallerScope::active() !== null) {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT l.list_type, x.side, CASE WHEN x.manages AND " . self::ordinaryStaff('x') . " THEN 1 ELSE 0 END AS manages
               FROM chat_lists l
               JOIN chat_list_people x ON x.chat_list_id = l.id AND x.tenant_id = l.tenant_id
              WHERE l.tenant_id = :tid AND l.id = :list AND x.profile_id = :pid AND " . self::open() . ' AND ' . self::belongs('x')
        );
        $stmt->execute([':tid' => $tenantId, ':list' => $listId, ':pid' => $profileId, ':since' => $this->since($tenantId)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $this->registry->source((string) $row['list_type'], $tenantId) === null) {
            return null;
        }

        return self::role($row);
    }

    /**
     * The lists whose group this person may read, and what they are on each:
     * keyed by list id. Unlike {@see roleOn()} it goes on after a list has
     * ended or its plugin is off, when the group is read-only. Somebody taken
     * off the list, or no longer active in the workspace, has nothing.
     *
     * @return array<int, string>
     */
    public function readable(int $tenantId, int $profileId, ?int $listId = null): array
    {
        if (McpCallerScope::active() !== null) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT x.chat_list_id, x.side, CASE WHEN x.manages AND ' . self::ordinaryStaff('x') . ' THEN 1 ELSE 0 END AS manages
               FROM chat_list_people x
              WHERE x.tenant_id = :tid AND x.profile_id = :pid AND ' . self::belongs('x') . ($listId === null ? '' : ' AND x.chat_list_id = :list')
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId] + ($listId === null ? [] : [':list' => $listId]));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['chat_list_id']] = self::role($row);
        }

        return $out;
    }

    /** Whether the list still counts: it hasn't ended, and its plugin is on. */
    public function counts(int $tenantId, int $listId): bool
    {
        $stmt = $this->db->prepare('SELECT l.list_type FROM chat_lists l WHERE l.tenant_id = :tid AND l.id = :list AND ' . self::open());
        $stmt->execute([':tid' => $tenantId, ':list' => $listId, ':since' => $this->since($tenantId)]);
        $type = $stmt->fetchColumn();

        return $type !== false && $this->registry->source((string) $type, $tenantId) !== null;
    }

    /**
     * The lists that count and have no group yet: those this person manages,
     * or every one when `$managerId` is null.
     *
     * @return list<array{type: string, id: string, name: array{en: string, ar: string|null}}>
     */
    public function listsWithoutGroup(int $tenantId, ?int $managerId): array
    {
        if (McpCallerScope::active() !== null) {
            return [];
        }
        $managed = $managerId === null ? '' : " AND EXISTS (SELECT 1 FROM chat_list_people x WHERE x.chat_list_id = l.id AND x.tenant_id = l.tenant_id
                AND x.profile_id = :me AND x.side = 'staff' AND x.manages AND " . self::ordinaryStaff('x') . ')';
        $stmt = $this->db->prepare(
            'SELECT l.list_type, l.list_key, l.name_en, l.name_ar FROM chat_lists l
              WHERE l.tenant_id = :tid AND ' . self::open() . '
                AND NOT EXISTS (SELECT 1 FROM private_chats g WHERE g.tenant_id = l.tenant_id AND g.chat_list_id = l.id)' . $managed . '
              ORDER BY l.name_en, l.id'
        );
        $stmt->execute([':tid' => $tenantId, ':since' => $this->since($tenantId)] + ($managerId === null ? [] : [':me' => $managerId]));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($this->registry->source((string) $row['list_type'], $tenantId) !== null) {
                $out[] = [
                    'type' => (string) $row['list_type'],
                    'id' => (string) $row['list_key'],
                    'name' => ['en' => (string) $row['name_en'], 'ar' => $row['name_ar'] === null ? null : (string) $row['name_ar']],
                ];
            }
        }

        return $out;
    }

    /**
     * Everybody on the list who is active in the workspace: managers first,
     * then helpers, then private people, by name.
     *
     * @return list<array{profile_id: int, name: string, role: string}>
     */
    public function everybodyOn(int $tenantId, int $listId): array
    {
        $stmt = $this->db->prepare(
            'SELECT x.profile_id, x.side, CASE WHEN x.manages AND ' . self::ordinaryStaff('x') . ' THEN 1 ELSE 0 END AS manages, p.display_name
               FROM chat_list_people x JOIN profiles p ON p.id = x.profile_id
              WHERE x.tenant_id = :tid AND x.chat_list_id = :list AND ' . self::belongs('x') . '
              ORDER BY p.display_name, x.profile_id'
        );
        $stmt->execute([':tid' => $tenantId, ':list' => $listId]);
        $by = [self::MANAGER => [], self::HELPER => [], self::PERSON => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $role = self::role($row);
            $by[$role][] = ['profile_id' => (int) $row['profile_id'], 'name' => (string) $row['display_name'], 'role' => $role];
        }

        return [...$by[self::MANAGER], ...$by[self::HELPER], ...$by[self::PERSON]];
    }

    /** @param array<string, mixed> $row with `side` and `manages` as 1 or 0 */
    private static function role(array $row): string
    {
        if ($row['side'] === 'person') {
            return self::PERSON;
        }

        return (int) $row['manages'] === 1 ? self::MANAGER : self::HELPER;
    }

    /**
     * The staff this person may write to one to one, by name, each with the
     * lists that join them (WHIT-1743).
     *
     * @return list<array{profile_id: int, name: string, lists: non-empty-list<array{en: string, ar: string|null}>}>
     */
    public function staffFor(int $tenantId, int $profileId): array
    {
        $out = [];
        foreach ($this->partners($tenantId, $profileId, 'person', null) as $row) {
            $id = (int) $row['other'];
            $lists = [...($out[$id]['lists'] ?? []), self::name($row)];
            $out[$id] = ['profile_id' => $id, 'name' => (string) $row['display_name'], 'lists' => $lists];
        }

        return array_values($out);
    }

    /**
     * The open lists on which this member of staff takes private messages, by
     * name, each with how many people they may write to there.
     *
     * @return list<array{id: int, name: array{en: string, ar: string|null}, people: int}>
     */
    public function listsToWriteTo(int $tenantId, int $profileId): array
    {
        $out = [];
        foreach ($this->partners($tenantId, $profileId, 'staff', null) as $row) {
            $id = (int) $row['id'];
            $out[$id] = ['id' => $id, 'name' => self::name($row), 'people' => ($out[$id]['people'] ?? 0) + 1];
        }
        usort($out, static fn (array $a, array $b): int => [$a['name']['en'], $a['id']] <=> [$b['name']['en'], $b['id']]);

        return $out;
    }

    /**
     * The people on one list this member of staff may write to one to one, by
     * name. Empty for a list they are not such staff on.
     *
     * @return list<array{profile_id: int, name: string}>
     */
    public function peopleToWriteTo(int $tenantId, int $profileId, int $listId): array
    {
        return array_map(
            static fn (array $row): array => ['profile_id' => (int) $row['other'], 'name' => (string) $row['display_name']],
            $this->partners($tenantId, $profileId, 'staff', $listId)
        );
    }

    /** Whether they are active in the workspace, on any side. */
    public function isHere(int $tenantId, int $profileId): bool
    {
        return McpCallerScope::active() === null && $this->holds(self::belongs('x'), $tenantId, $profileId);
    }

    /** Whether they are the workspace's own staff, and not a private person. */
    public function isStaff(int $tenantId, int $profileId): bool
    {
        return McpCallerScope::active() === null && $this->holds(self::ordinaryStaff('x'), $tenantId, $profileId);
    }

    /** @return list<int> everybody {@see isStaff()} says yes to */
    public function staff(int $tenantId): array
    {
        return McpCallerScope::active() === null ? $this->staffWhoeverAsks($tenantId) : [];
    }

    /**
     * {@see staff()}, whoever asks: only to count them, and never to answer who.
     *
     * @return list<int>
     */
    public function staffWhoeverAsks(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT DISTINCT x.profile_id FROM memberships x WHERE x.tenant_id = :tid AND ' . self::ordinaryStaff('x') . ' ORDER BY x.profile_id');
        $stmt->execute([':tid' => $tenantId]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Everybody this person and one other may write to each other with, for
     * each list that joins them: the rule of {@see shared()}, from one side.
     *
     * @param 'staff'|'person' $as the side they are on themselves
     * @return list<array<string, mixed>>
     */
    private function partners(int $tenantId, int $profileId, string $as, ?int $listId): array
    {
        if (McpCallerScope::active() !== null) {
            return [];
        }
        [$mine, $other] = $as === 'staff' ? ['s', 'p'] : ['p', 's'];
        $stmt = $this->db->prepare(
            "SELECT l.id, l.list_type, l.name_en, l.name_ar, {$other}.profile_id AS other, who.display_name
               FROM chat_lists l
               JOIN chat_list_people s ON s.chat_list_id = l.id AND s.tenant_id = l.tenant_id AND s.side = 'staff' AND s.takes_private_messages
               JOIN chat_list_people p ON p.chat_list_id = l.id AND p.tenant_id = l.tenant_id AND p.side = 'person'
               JOIN profiles who ON who.id = {$other}.profile_id
              WHERE l.tenant_id = :tid AND {$mine}.profile_id = :me AND " . self::open() . '
                AND ' . self::ordinaryStaff('s') . ' AND ' . self::belongs('p') . ($listId === null ? '' : ' AND l.id = :list') . '
              ORDER BY who.display_name, who.id, l.name_en, l.id'
        );
        $stmt->execute([':tid' => $tenantId, ':me' => $profileId, ':since' => $this->since($tenantId)] + ($listId === null ? [] : [':list' => $listId]));

        return array_values(array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            fn (array $row): bool => $this->registry->source((string) $row['list_type'], $tenantId) !== null
        ));
    }

    /** @param string $condition one of this class's own, about the row `x` */
    private function holds(string $condition, int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM memberships x WHERE x.tenant_id = :tid AND x.profile_id = :pid AND {$condition}");
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{en: string, ar: string|null}
     */
    private static function name(array $row): array
    {
        return ['en' => (string) $row['name_en'], 'ar' => $row['name_ar'] === null ? null : (string) $row['name_ar']];
    }

    /** Whether the list `l` still counts. Binds `:since`. */
    private static function open(): string
    {
        return 'l.gone_at IS NULL AND (l.ends_on IS NULL OR l.ends_on >= :since)';
    }

    /** The first last day with which a list still counts here. */
    public function since(int $tenantId, ?int $now = null): string
    {
        $stmt = $this->db->prepare('SELECT read_only_after_days FROM private_chat_settings WHERE tenant_id = :tid');
        $stmt->execute([':tid' => $tenantId]);
        $days = $stmt->fetchColumn();

        return gmdate('Y-m-d', ($now ?? time()) - ($days === false ? self::DAYS_AFTER_END : (int) $days) * 86400);
    }

    /** Whether the person of this row of chat_list_people has an active membership here, of either kind. */
    private static function belongs(string $row): string
    {
        return "EXISTS (SELECT 1 FROM memberships here WHERE here.profile_id = {$row}.profile_id AND here.tenant_id = {$row}.tenant_id AND here.status = 'active')";
    }

    /** Whether they are the workspace's own staff, and not a private person. */
    private static function ordinaryStaff(string $row): string
    {
        return "EXISTS (SELECT 1 FROM memberships works WHERE works.profile_id = {$row}.profile_id AND works.tenant_id = {$row}.tenant_id AND works.kind = 'member' AND works.status = 'active')
                AND NOT " . PrivatePeople::condition("{$row}.profile_id", "{$row}.tenant_id");
    }
}
