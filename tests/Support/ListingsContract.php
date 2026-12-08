<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Catalogue\Listing;
use Whity\Sdk\Catalogue\ListingPrice;
use Whity\Sdk\Catalogue\ListingPriceRequest;
use Whity\Sdk\Catalogue\ListingPricing;
use Whity\Sdk\Catalogue\Listings;

/**
 * What `Whity\Sdk\Catalogue\Listings` promises a plugin (SDK 1.196,
 * WHIT-1520), run against core's own service and against the fake plugins use
 * in their tests, so the two can't drift apart.
 */
trait ListingsContract
{
    protected const WRITER = 11;

    /**
     * The service with five listings, and their ids by name:
     * - `coffee`, live, 3.50 each, at most 20. It asks for one milk (whole 0.00, oat 0.50, soy 0.60 run out) and offers up to 2 extras (shot 1.00, syrup 0.40).
     * - `dates`, live, 8.00 a kilogram, sold by weight, from 0.250 to 5 kg.
     * - `bike`, live, 15.00, priced by {@see perDay()}.
     * - `cake`, live, with two variants: small 12.00, large 20.00.
     * - `soup`, sold out.
     *
     * @return array{listings: Listings, ids: array<string, int>}
     */
    abstract protected function menu(): array;

    /** A rental plugin's rule: the listing's price for each night. */
    public static function perDay(): ListingPricing
    {
        return new class () implements ListingPricing {
            public function key(): string
            {
                return 'rentals.per_day';
            }

            public function label(): array
            {
                return ['en' => 'Price per day', 'ar' => 'السعر لليوم'];
            }

            public function price(ListingPriceRequest $request): ListingPrice
            {
                $days = $request->options['days'] ?? null;
                if (!is_int($days) || $days < 1) {
                    throw new CatalogueRejected('For how many days?', 422, 'options');
                }

                return new ListingPrice($request->priceMinor * $days * $request->quantity->steps, ['en' => $days . ' days']);
            }
        };
    }

    public function testWhatCustomersSeeIsLiveOrSoldOut(): void
    {
        ['listings' => $listings, 'ids' => $ids] = $this->menu();

        $shown = $listings->onSale();
        self::assertCount(5, $shown);
        self::assertContains($ids['soup'], array_map(static fn (Listing $l): int => $l->id, $shown));
        self::assertCount(2, $listings->onSale(2));
        self::assertCount(1, $listings->onSale(10, 4));

        $draft = $listings->create(['name' => 'Tea', 'price_minor' => 200], self::WRITER);
        self::assertSame(Listing::DRAFT, $draft->status);
        self::assertSame(['Tea', 200], [$draft->name['en'] ?? null, $draft->priceMinor]);
        self::assertCount(5, $listings->onSale());
        self::assertSame(250, $listings->update($draft->id, ['price_minor' => 250], self::WRITER)->priceMinor);
        self::assertSame(250, $listings->get($draft->id)?->priceMinor);
        self::assertNull($listings->get(999999));
    }

    public function testAnAddOnCostsItsPriceForEachOne(): void
    {
        ['listings' => $listings, 'ids' => $ids] = $this->menu();
        $coffee = $listings->get($ids['coffee']);
        self::assertNotNull($coffee);
        [$milk, $extras] = $coffee->addOns;
        [$whole, $oat, $soy] = array_column($milk['choices'], 'id');
        [$shot, $syrup] = array_column($extras['choices'], 'id');

        $priced = $listings->price($coffee->id, '2', [$oat, $shot]);
        self::assertSame([700, 1000], [$priced->listingMinor, $priced->totalMinor]);
        self::assertSame([100, 200], array_column($priced->addOns, 'price_minor'));
        self::assertSame(['2', 'USD'], [$priced->quantity, $priced->currency]);
        self::assertSame(350, $listings->price($coffee->id, '1', [$whole])->totalMinor);

        foreach ([[], [$whole, $oat], [$soy], [$whole, $whole], [$whole, 999999]] as $choice) {
            $this->refuses(CatalogueRejected::ADD_ONS, fn () => $listings->price($coffee->id, '1', $choice));
        }
        self::assertSame(490, $listings->price($coffee->id, '1', [$whole, $shot, $syrup])->totalMinor);
    }

    public function testWholeOnesPartsAndLimits(): void
    {
        ['listings' => $listings, 'ids' => $ids] = $this->menu();

        self::assertSame(600, $listings->price($ids['dates'], '0.750')->totalMinor);
        self::assertSame(206, $listings->price($ids['dates'], '0.257')->totalMinor, 'rounded once: 2.056');
        foreach ([['dates', '0.1'], ['dates', '5.001'], ['dates', '0.2505'], ['dates', '0'], ['dates', 'many'], ['coffee', '21'], ['coffee', '0.5']] as [$what, $quantity]) {
            $this->refuses(CatalogueRejected::QUANTITY, fn () => $listings->price($ids[$what], $quantity));
        }
    }

    public function testAVariantIsChosenAndHasItsOwnPrice(): void
    {
        ['listings' => $listings, 'ids' => $ids] = $this->menu();
        $cake = $listings->get($ids['cake']);
        [$small, $large] = array_column($cake->variants ?? [], 'id');

        self::assertSame(2000, $listings->price($ids['cake'], '1', [], $large)->totalMinor);
        self::assertSame($small, $listings->price($ids['cake'], '1', [], $small)->variantId);
        $this->refuses(CatalogueRejected::INVALID, fn () => $listings->price($ids['cake']));
        $this->refuses(CatalogueRejected::INVALID, fn () => $listings->price($ids['cake'], '1', [], 999999));
    }

    public function testAPluginsRuleMakesThePrice(): void
    {
        ['listings' => $listings, 'ids' => $ids] = $this->menu();

        $priced = $listings->price($ids['bike'], '2', [], null, ['days' => 3]);
        self::assertSame([9000, ['en' => '3 days']], [$priced->totalMinor, $priced->note]);
        $this->refuses(CatalogueRejected::INVALID, fn () => $listings->price($ids['bike']));
    }

    public function testWhatIsntOnSaleHasNoPrice(): void
    {
        ['listings' => $listings, 'ids' => $ids] = $this->menu();

        $this->refuses(CatalogueRejected::NOT_ON_SALE, fn () => $listings->price($ids['soup']));
        $this->refuses(CatalogueRejected::NOT_ON_SALE, fn () => $listings->price($listings->create(['name' => 'Tea', 'price_minor' => 200], self::WRITER)->id));
        $this->refuses(CatalogueRejected::NOT_FOUND, fn () => $listings->price(999999));
    }

    private function refuses(string $reason, callable $work): CatalogueRejected
    {
        try {
            $work();
        } catch (CatalogueRejected $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());

            return $e;
        }
        self::fail('expected a refusal: ' . $reason);
    }
}
