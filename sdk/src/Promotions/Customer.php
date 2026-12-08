<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/**
 * Who is buying, as far as anybody knows: a promotion that each customer may
 * use a set number of times needs one of these (SDK 1.197, WHIT-1520).
 *
 * Two uses are the same customer's when any of the three is the same.
 */
final class Customer
{
    /**
     * @param int|null $profileId who is signed in
     * @param int|null $contactId the workspace's contact
     * @param string|null $guestKey for a guest: a confirmed phone number or
     *        email address. Kept only as a hash
     */
    public function __construct(
        public readonly ?int $profileId = null,
        public readonly ?int $contactId = null,
        public readonly ?string $guestKey = null,
    ) {
    }

    public function isKnown(): bool
    {
        return $this->profileId !== null || $this->contactId !== null || $this->guestHash() !== null;
    }

    public function guestHash(): ?string
    {
        $key = mb_strtolower((string) preg_replace('/\s+/u', '', $this->guestKey ?? ''));

        return $key === '' ? null : hash('sha256', $key);
    }
}
