<?php

declare(strict_types=1);

namespace Tests\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Tests\Support\ListingsContract;
use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Catalogue\Listing;
use Whity\Sdk\Testing\FakeListings;

/** The fake keeps what `Catalogue\Listings` promises (SDK 1.196, WHIT-1520). */
final class FakeListingsTest extends TestCase
{
    use ListingsContract;

    protected function menu(): array
    {
        $choice = static fn (int $id, string $name, int $price, bool $available = true): array => [
            'id' => $id, 'name' => ['en' => $name], 'price_minor' => $price, 'variant_id' => null, 'variant_quantity' => null, 'is_default' => false, 'available' => $available,
        ];
        $row = static fn (int $id, string $name, int $price, array $more = []): Listing => Listing::fromArray($more + [
            'id' => $id, 'item_id' => $id, 'name' => ['en' => $name], 'price_minor' => $price, 'currency' => 'USD', 'status' => 'live', 'sell_by' => 'unit', 'unit' => ['code' => 'pc'],
        ]);
        $fake = (new FakeListings())
            ->rule(self::perDay())
            ->put($row(1, 'Coffee', 350, ['max_quantity' => '20', 'addon_groups' => [
                ['id' => 1, 'name' => ['en' => 'Milk'], 'min_choices' => 1, 'max_choices' => 1, 'choices' => [$choice(1, 'Whole', 0), $choice(2, 'Oat', 50), $choice(3, 'Soy', 60, false)]],
                ['id' => 2, 'name' => ['en' => 'Extras'], 'min_choices' => 0, 'max_choices' => 2, 'choices' => [$choice(4, 'Shot', 100), $choice(5, 'Syrup', 40)]],
            ]]))
            ->put($row(2, 'Dates', 800, ['unit' => ['code' => 'kg'], 'sell_by' => 'weight', 'min_quantity' => '0.250', 'max_quantity' => '5']), 3)
            ->put($row(3, 'Bike', 1500, ['pricing_key' => 'rentals.per_day']))
            ->put($row(4, 'Cake', 1200, ['variants' => [['id' => 41, 'options' => ['Size' => 'Small'], 'price_minor' => 1200], ['id' => 42, 'options' => ['Size' => 'Large'], 'price_minor' => 2000]]]))
            ->put($row(5, 'Soup', 400, ['status' => 'sold_out']));

        return ['listings' => $fake, 'ids' => ['coffee' => 1, 'dates' => 2, 'bike' => 3, 'cake' => 4, 'soup' => 5]];
    }

    public function testAPriceTooLargeToCountIsRefused(): void
    {
        $fake = (new FakeListings())->put(Listing::fromArray([
            'id' => 1, 'item_id' => 1, 'name' => ['en' => 'Gold'], 'price_minor' => 100_000_000_000, 'currency' => 'USD', 'status' => 'live', 'sell_by' => 'weight', 'unit' => ['code' => 'kg'],
        ]), 3);

        self::assertSame(100_000_000_000, $fake->price(1)->totalMinor);
        $this->refuses(CatalogueRejected::QUANTITY, static fn () => $fake->price(1, '900000'));
    }

    public function testWithItsPluginOffAListingIsntSold(): void
    {
        ['listings' => $listings, 'ids' => $ids] = $this->menu();
        $bike = $listings->get($ids['bike']);
        self::assertNotNull($bike);

        $this->refuses(CatalogueRejected::NOT_ON_SALE, static fn () => (new FakeListings())->put($bike)->price($bike->id, '1', [], null, ['days' => 1]));
    }
}
