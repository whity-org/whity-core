<?php

declare(strict_types=1);

namespace Tests\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Tests\Support\MenuStructureContract;
use Whity\Sdk\Testing\FakeAddOnGroups;
use Whity\Sdk\Testing\FakeListings;
use Whity\Sdk\Testing\FakeSections;

/** The fakes keep what `Catalogue\Sections` and `Catalogue\AddOnGroups` promise (SDK 1.208, WHIT-1578). */
final class FakeMenuStructureTest extends TestCase
{
    use MenuStructureContract;

    protected function menuStructure(): array
    {
        $sections = new FakeSections();
        $groups = new FakeAddOnGroups();

        return ['sections' => $sections, 'groups' => $groups, 'listings' => (new FakeListings())->useSections($sections)->useAddOnGroups($groups)];
    }

    public function testWithoutGroupsGivenTheFakeListingsKeepTheirOldWays(): void
    {
        $listing = (new FakeListings())->create(['name' => 'Tea', 'category_id' => 7, 'addon_group_ids' => [3]], self::MENU_WRITER);

        self::assertSame([7, []], [$listing->categoryId, $listing->addOns]);
    }

    public function testACountGivenToTheFakeIsTheSectionsListingCount(): void
    {
        $sections = new FakeSections();
        $drinks = $sections->create(['name' => 'Drinks'], self::MENU_WRITER);

        self::assertSame(4, $sections->count($drinks->id, 4)->get($drinks->id)?->listingCount);
    }
}
