<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

/**
 * A {@see ChatListSource} that can also say how to reach its private people
 * (SDK 1.246, WHIT-1749), so that a manager can invite those with no account.
 *
 * Core invites nobody else: no address is ever typed in Whity. It asks when a
 * manager opens the group's page and again just before each email, so whoever
 * left the list in between gets none. An invitation makes a customer of the
 * workspace, never a member of staff.
 *
 * When one is accepted, `membership.customer_joined` says so with
 * `annotations.chat_list`: `type` and `id` of the list, `person`, your
 * key, and the name you gave.
 * Store the profile id with that person and call {@see ChatLists::changed()}
 * for each of their lists.
 */
interface ChatListInviteSource extends ChatListSource
{
    /**
     * The private people on this list, with an account or without: core finds
     * out who has one here. Leave out whoever you have no address for.
     *
     * @return iterable<ChatListInvitee>
     */
    public function invitees(string $id): iterable;
}
