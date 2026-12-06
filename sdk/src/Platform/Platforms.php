<?php

declare(strict_types=1);

namespace Whity\Sdk\Platform;

/**
 * Platforms, for a plugin (SDK 1.198, WHIT-1519, design section 45 §4): the
 * marketplace the workspace the call runs in is on, or owns, and its rules.
 *
 * A host service, resolved from the container:
 *
 *     $platforms = \Whity\app(\Whity\Sdk\Platform\Platforms::class);
 *     $membership = $platforms?->membership();
 *     if ($membership?->sells()) {
 *         $fee = $platforms->rule($membership->platformId, 'delivery.base_fee_minor');
 *     }
 *
 * THE WORKSPACE is the one the call runs in, never an argument. A platform it
 * is not on and does not own is refused, so a platform id from a request opens
 * nothing.
 *
 * Absent (null from the container) on a host older than 1.198.
 */
interface Platforms
{
    /** This workspace's place on a platform, or null when it is on none. */
    public function membership(): ?Membership;

    /** The platform this workspace owns, or null. Its owner reads your platform tables by this id. */
    public function owned(): ?int;

    /**
     * What a rule is, or was at a moment: an order keeps the rules of the day it
     * was made.
     *
     * @throws PlatformRefused `not_found` for a platform that isn't this workspace's, or a rule nobody registered
     */
    public function rule(int $platformId, string $key, ?\DateTimeImmutable $at = null): int|bool|string;

    /**
     * The commission that counts for a vendor, in basis points: its own, its
     * plan's, or the platform's.
     *
     * @throws PlatformRefused `not_found`
     */
    public function commission(int $platformId, int $vendorId, ?\DateTimeImmutable $at = null): int;

    /** What this workspace's plan on its platform limits (`listings.max`), or null for no limit. */
    public function limit(string $key): ?int;
}
