<?php

declare(strict_types=1);

namespace Whity\Sdk\Customers;

/**
 * Whether a customer agreed to a use of their data (SDK 1.220, design section
 * 45 §5.3). A host service, resolved from the container:
 *
 *     $consents = \Whity\app(\Whity\Sdk\Customers\Consents::class);
 *     if ($consents?->allows($profileId, Consents::MARKETING)) {
 *         // add them to this workspace's mailing list
 *     }
 *
 * THE WORKSPACE is the one the call runs in, never an argument: a workspace
 * learns only what a person said to it, never what they said to another one.
 * A person who never answered, or isn't a customer here, is a no.
 *
 * Purposes:
 * - {@see self::FULFIL}: what a workspace needs to deliver the person's OWN
 *   orders and bookings: name, phone, address and notes. There is no box to
 *   tick; it is allowed from the order until 30 days after it ends.
 * - {@see self::MARKETING}: offers and news from this workspace (or, with
 *   {@see self::allowsOnPlatform()}, from the platform it owns).
 * - {@see self::PROFILE_SHARE}: the platform may give the person's profile to
 *   its vendors beyond what an order needs.
 * - A plugin's own, declared with
 *   {@see \Whity\Sdk\Contribute\ConsentPurposesInterface}.
 *
 * Absent (null from the container) on a host older than 1.220.
 */
interface Consents
{
    public const FULFIL = 'fulfil';
    public const MARKETING = 'marketing';
    public const PROFILE_SHARE = 'profile_share';

    /** Whether the person said yes to this workspace for this purpose, and has not taken it back. */
    public function allows(int $profileId, string $purpose): bool;

    /**
     * Whether the person said yes to the platform this workspace OWNS. False
     * from any other workspace, and for a person who isn't the platform's
     * customer.
     */
    public function allowsOnPlatform(int $profileId, string $purpose): bool;
}
