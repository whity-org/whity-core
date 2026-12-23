<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Core\Chat\Lists\PrivateChatRule;

/**
 * Whether private chats have a place in somebody's menu, and how much waits
 * there (WHIT-1745, design section 51 §12): only for those on a list or with a
 * chat already, so nobody else ever sees that there is such a thing.
 */
final class PrivateChatHome
{
    public function __construct(
        private readonly PrivateChatRule $rule,
        private readonly PrivateGroups $groups,
        private readonly PrivateDirects $directs,
    ) {
    }

    public function isFor(int $tenantId, int $profileId): bool
    {
        return $this->groups->on($tenantId) && $this->rule->isHere($tenantId, $profileId)
            && ($this->rule->readable($tenantId, $profileId) !== [] || $this->directs->mine($tenantId, $profileId) !== []);
    }

    /** The menu entry of a private person in the main app. The staff have theirs in Chat. */
    public function inMenu(int $profileId, int $tenantId): bool
    {
        return !$this->rule->isStaff($tenantId, $profileId) && $this->isFor($tenantId, $profileId);
    }

    /** Chats with something new in them. */
    public function waiting(int $tenantId, int $profileId): int
    {
        return count(array_filter(
            [...$this->groups->mine($tenantId, $profileId), ...$this->directs->mine($tenantId, $profileId)],
            static fn (array $chat): bool => $chat['unread'] > 0
        ));
    }
}
