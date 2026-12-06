<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Catalogue\ListingPricing;

/**
 * Pricing rules a plugin adds to what a workspace sells (SDK 1.196, WHIT-1520,
 * design section 45 §6.6): a rental by the day, a ticket by the seat.
 *
 * Implement it on the plugin's main class. A rule whose key doesn't start with
 * the plugin's slug is dropped with a logged reason. While the plugin is off,
 * a listing that uses its rule is not on sale: nobody is ever charged a price
 * the rule didn't make.
 */
interface ListingPricingInterface
{
    /** @return list<ListingPricing> */
    public function getListingPricing(): array;
}
