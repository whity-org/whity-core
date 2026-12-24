<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

/**
 * One person on a list and the address they can be invited at (SDK 1.246,
 * WHIT-1749), from {@see ChatListInviteSource::invitees()}.
 */
final class ChatListInvitee
{
    /**
     * @param string $key   your own id for them, up to 64 characters. It comes back in
     *                      `annotations.chat_list.person` of `membership.customer_joined`
     * @param string $name  1 to 200 characters, for the list's managers and the email
     * @param string $email one address. Core compares it without regard to case
     * @param int|null $profileId their account, once you know it. Without it core looks
     *                      for one with this address, confirmed
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $email,
        public readonly ?int $profileId = null,
    ) {
        if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $key) !== 1) {
            throw new \InvalidArgumentException('A key is 1 to 64 letters, digits, _, ., : or -.');
        }
        if (trim($name) === '' || preg_match('/^[^\p{Cc}]{1,200}$/Du', $name) !== 1) {
            throw new \InvalidArgumentException('A person needs a name of 1 to 200 characters.');
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('That is not an email address.');
        }
        if ($profileId !== null && $profileId <= 0) {
            throw new \InvalidArgumentException('That is not a profile id.');
        }
    }
}
