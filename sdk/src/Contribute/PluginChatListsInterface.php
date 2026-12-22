<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Chat\ChatListSource;

/**
 * A plugin that says who is on its lists, so the people on one may chat
 * (SDK 1.243, WHIT-1741, design section 51).
 *
 * A class, a course or a club: some staff, and the private people they look
 * after. Private people stay out of team chat. They and the staff of a list
 * they are on can write to each other, and nobody else. Core owns the chats
 * and the rules; the plugin only answers who is on each list.
 *
 * ```php
 * public function getChatLists(): array
 * {
 *     return [new ClassChatList($this->classes)];   // type() is 'acme_classes:class'
 * }
 * ```
 *
 * Core keeps its own copy. Call {@see \Whity\Sdk\Chat\ChatLists::changed()}
 * after you save a change to a list and the copy follows within a minute. A
 * nightly check catches a call that was missed.
 *
 * Checked when the plugin loads: a source whose type is not the plugin's own
 * is left out with a logged reason, and the plugin keeps loading. When the
 * plugin is off for a workspace, its lists count for nothing there.
 */
interface PluginChatListsInterface
{
    /** @return list<ChatListSource> one for each kind of list */
    public function getChatLists(): array;
}
