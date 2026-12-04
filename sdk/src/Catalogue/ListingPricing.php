<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * Another way to price a listing than price times quantity, such as a price
 * per day for a rental (SDK 1.196, WHIT-1520). A workspace chooses it on the
 * listing; its price is then what this rule multiplies.
 */
interface ListingPricing
{
    /** `<your plugin's slug>.<name>`, such as `rentals.per_day`. Kept on listings: never change it. */
    public function key(): string;

    /** @return array{en: string, ar: string} what people choose, such as "Price per day" */
    public function label(): array;

    /**
     * The price for what was asked. Pure: it is called to show a price as
     * often as to charge it.
     *
     * @throws CatalogueRejected when the options don't make sense; the message is shown to the buyer
     */
    public function price(ListingPriceRequest $request): ListingPrice;
}
