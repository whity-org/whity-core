<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Whity\Core\Privacy\PrivatePeople;

/**
 * May this person be in a chat with that one, or in this group?
 *
 * The one rule about private people ({@see PrivatePeople}, WHIT-1735) in team
 * chat. The answer for them is no: they are not in the staff directory, can't
 * start or join a chat, and a chat they were in before gives them nothing. It
 * holds for everybody, not only for connected AI apps.
 *
 * Everything asks {@see self::allows()}: the people list, who may open Chat,
 * and, through {@see self::memberStays()}, every read of a chat's members, so
 * the list of chats, search, files, live updates and notifications follow.
 *
 * TO OPEN A CHAT for private people (a learner with their own teacher, a group
 * made for a course), change `allows()`, and only for the chat or the person it
 * is given. {@see ChatRepository::isStaff()} asks without either, and stays the
 * check on everything that is for staff: the directory, channels, starting a
 * group. The guards in ChatApiHandler use it too, so they need a check of their
 * own for somebody who may be in one chat only.
 */
final class ChatAudience
{
    /**
     * The rule as a SQL condition. The arguments are SQL expressions from code,
     * never input, and it binds nothing.
     *
     * @param string      $person whose place in the chat it is, qualified
     * @param string      $tenant the workspace, qualified
     * @param string|null $chat   the conversation id, qualified; null for no chat in particular
     * @param string|null $other  the person they would talk with; null for a group, or anybody
     */
    public static function allows(string $person, string $tenant, ?string $chat = null, ?string $other = null): string
    {
        // Nobody private is let into any chat yet, so $chat and $other change nothing.
        unset($chat, $other);

        return 'NOT ' . PrivatePeople::condition($person, $tenant);
    }

    /** ` AND ...`: this `chat_members` row still counts. An agent's place is its person's. */
    public static function memberStays(string $alias): string
    {
        return ' AND ' . self::allows("COALESCE({$alias}.profile_id, {$alias}.works_for_profile_id)", "{$alias}.tenant_id", "{$alias}.conversation_id");
    }

    /** Whether the person may be in this chat (0 for no chat in particular), or talk with this person. */
    public static function mayBeIn(PDO $db, int $tenantId, int $profileId, int $chatId = 0, int $otherProfileId = 0): bool
    {
        $rule = self::allows(
            (string) $profileId,
            (string) $tenantId,
            $chatId > 0 ? (string) $chatId : null,
            $otherProfileId > 0 ? (string) $otherProfileId : null
        );
        $stmt = $db->query("SELECT CASE WHEN {$rule} THEN 1 ELSE 0 END");

        return $stmt !== false && (int) $stmt->fetchColumn() === 1;
    }
}
