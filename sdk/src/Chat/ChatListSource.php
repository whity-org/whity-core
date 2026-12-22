<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

/**
 * One kind of list a plugin supplies (SDK 1.243, WHIT-1741), returned from
 * {@see \Whity\Sdk\Contribute\PluginChatListsInterface}.
 *
 * Core calls it from a job, with the workspace already set, never while
 * somebody sends a message. Throwing is safe: core keeps the copy it has and
 * tries again.
 */
interface ChatListSource
{
    /** Your plugin's name as a slug, a colon and the kind: `acme_classes:class`. */
    public function type(): string;

    /** Everyone on this list of the current workspace, or null when there is no such list any more. */
    public function list(string $id): ?ChatList;

    /** @return iterable<string> the ids of the current workspace's lists that are open now, for the nightly check */
    public function openIds(): iterable;
}
