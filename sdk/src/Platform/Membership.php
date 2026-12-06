<?php

declare(strict_types=1);

namespace Whity\Sdk\Platform;

/** A workspace's place on a platform, as a plugin reads it (SDK 1.198). */
final class Membership
{
    /**
     * @param int    $vendorId The vendor's own number on the platform, which its owner's API uses.
     * @param string $status   `applied`, `approved` or `suspended`.
     */
    public function __construct(
        public readonly int $platformId,
        public readonly int $vendorId,
        public readonly string $status,
    ) {
    }

    /** Whether it may sell there now. */
    public function sells(): bool
    {
        return $this->status === 'approved';
    }
}
