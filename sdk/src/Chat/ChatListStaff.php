<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

/** One person on the staff side of a {@see ChatList} (SDK 1.243, WHIT-1741). */
final class ChatListStaff
{
    /**
     * @param int  $profileId           their Whity profile
     * @param bool $manages             they make the list's group and change its settings. Somebody
     *                                  who doesn't is a helper: they write, and change nothing. A
     *                                  private person is always a helper, whatever is said here
     * @param bool $takesPrivateMessages people on this list may write to them one to one. False for
     *                                  somebody who only looks after the list. They can turn it off
     *                                  for themselves too
     */
    public function __construct(
        public readonly int $profileId,
        public readonly bool $manages = true,
        public readonly bool $takesPrivateMessages = true,
    ) {
        if ($profileId <= 0) {
            throw new \InvalidArgumentException('A profile id is a positive number.');
        }
    }
}
