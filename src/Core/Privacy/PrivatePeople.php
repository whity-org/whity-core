<?php

declare(strict_types=1);

namespace Whity\Core\Privacy;

use PDO;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * Private people (WHIT-1735): the people whose roles in a workspace are all
 * private (`roles.private_set_by`), such as the learners of a school.
 *
 * Core's lists of people leave them out for connected AI apps. This class is
 * the one place that says who they are and who does not see them, so a list
 * needs one call:
 *
 *     WHERE ... AND m.status = 'active'" . PrivatePeople::leaveOut('m.profile_id', 'm.tenant_id')
 *
 * WHO: somebody with a private role here and no ACTIVE ordinary one. A learner
 * who also teaches is staff. A suspended learner stays private: every status
 * of the private membership counts.
 *
 * FOR WHOM: a call that came in over MCP. API keys are not affected, an
 * administrator creates them on purpose. A list that must leave private people
 * out for everybody uses {@see self::condition()} directly.
 *
 * NAMES ON A RECORD. A document's route, a form's answers or the audit log can
 * name a private person. The record stays, and the name reads as {@see self::NAME}:
 * {@see self::names()} and {@see self::onRecords()}.
 *
 * NUMBERS STAY. How many people hold a role or work in a unit is not about one
 * person, so those counts still include them. A list's own total counts what
 * the list shows.
 */
final class PrivatePeople
{
    /** What a private person is called on a record the caller can open. */
    public const NAME = 'A private person';

    /** Whether the caller of this request gets lists without private people. */
    public static function areLeftOut(): bool
    {
        return McpCallerScope::active() !== null;
    }

    /**
     * ` AND NOT (...)` for a WHERE clause, or '' when the caller sees everybody.
     * It binds nothing.
     *
     * @param string      $profile SQL expression of the profile id, qualified (`m.profile_id`)
     * @param string|null $tenant  SQL expression of the workspace id, qualified; null for a
     *                             list that spans workspaces: private in any of them
     */
    public static function leaveOut(string $profile, ?string $tenant): string
    {
        return self::areLeftOut() ? ' AND NOT ' . self::condition($profile, $tenant) : '';
    }

    /** The rule as a SQL condition. The arguments are code, never input. */
    public static function condition(string $profile, ?string $tenant): string
    {
        $here = $tenant === null ? '' : " AND private_m.tenant_id = {$tenant}";

        return "EXISTS (
            SELECT 1 FROM memberships private_m
              JOIN roles private_r ON private_r.id = private_m.role_id
             WHERE private_m.profile_id = {$profile}{$here} AND private_r.private_set_by IS NOT NULL
               AND NOT EXISTS (
                   SELECT 1 FROM memberships ordinary_m
                     JOIN roles ordinary_r ON ordinary_r.id = ordinary_m.role_id
                    WHERE ordinary_m.profile_id = private_m.profile_id AND ordinary_m.tenant_id = private_m.tenant_id
                      AND ordinary_m.status = 'active' AND ordinary_r.private_set_by IS NULL
               )
        )";
    }

    /**
     * Whether this person is private here, whoever asks. For a route every
     * member may use that is not for private people (WHIT-1751).
     */
    public static function includes(PDO $db, int $profileId, int $tenantId): bool
    {
        $stmt = $db->query('SELECT CASE WHEN ' . self::condition((string) $profileId, (string) $tenantId) . ' THEN 1 ELSE 0 END');

        return $stmt !== false && (int) $stmt->fetchColumn() === 1;
    }

    /**
     * Whether this one person must read as absent to the caller.
     *
     * @param int $tenantId 0, the system workspace, asks about any workspace
     */
    public static function hides(PDO $db, int $profileId, int $tenantId): bool
    {
        return self::hiddenAmong($db, [$profileId], $tenantId) !== [];
    }

    /**
     * People's names for the caller, by profile id: a private person reads as
     * {@see self::NAME}. For what is shown only. A name that is stored, sent to
     * somebody or printed on a document stays the person's own.
     *
     * @template TKey of int|string
     * @param array<TKey, string> $names
     * @param int $tenantId 0, the system workspace, asks about any workspace
     * @return array<TKey, string>
     */
    public static function names(PDO $db, array $names, int $tenantId): array
    {
        $hidden = self::hiddenAmong($db, array_map(intval(...), array_keys($names)), $tenantId);
        foreach ($names as $id => $name) {
            $names[$id] = in_array((int) $id, $hidden, true) ? self::NAME : $name;
        }

        return $names;
    }

    /**
     * The same for rows that carry a name next to the person's id.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, string>      $names   name column => profile id column
     * @param array<string, string>      $details column emptied for a private person, such as an address => profile id column
     * @return list<array<string, mixed>>
     */
    public static function onRecords(PDO $db, array $rows, int $tenantId, array $names, array $details = []): array
    {
        if ($rows === [] || !self::areLeftOut()) {
            return $rows;
        }
        $ids = [];
        foreach (array_unique([...array_values($names), ...array_values($details)]) as $column) {
            foreach ($rows as $row) {
                if (is_numeric($row[$column] ?? null)) {
                    $ids[(int) $row[$column]] = true;
                }
            }
        }
        $hidden = array_flip(self::hiddenAmong($db, array_keys($ids), $tenantId));
        if ($hidden === []) {
            return $rows;
        }
        foreach ($rows as $i => $row) {
            foreach ($names as $name => $id) {
                if (isset($row[$name], $row[$id]) && isset($hidden[(int) $row[$id]])) {
                    $rows[$i][$name] = self::NAME;
                }
            }
            foreach ($details as $detail => $id) {
                if (isset($row[$detail], $row[$id]) && isset($hidden[(int) $row[$id]])) {
                    $rows[$i][$detail] = null;
                }
            }
        }

        return $rows;
    }

    /**
     * Which of these people must read as absent to the caller.
     *
     * @param list<int> $profileIds
     * @return list<int>
     */
    public static function hiddenAmong(PDO $db, array $profileIds, int $tenantId): array
    {
        if ($profileIds === [] || !self::areLeftOut()) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($profileIds), '?'));
        // The workspace id is an int of ours, written in place because the condition binds nothing.
        $stmt = $db->prepare("SELECT p.id FROM profiles p WHERE p.id IN ({$marks}) AND " . self::condition('p.id', $tenantId === 0 ? null : (string) $tenantId));
        $stmt->execute($profileIds);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
