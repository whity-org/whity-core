<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Sdk\Catalogue\AddOn;
use Whity\Sdk\Catalogue\AddOnGroups;
use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Catalogue\Listings;
use Whity\Sdk\Catalogue\Section;
use Whity\Sdk\Catalogue\Sections;

/**
 * What `Catalogue\Sections` and `Catalogue\AddOnGroups` promise a plugin (SDK
 * 1.208, WHIT-1578), run against core's own services and against the fakes,
 * so the two can't drift apart. It brings a small till menu in, as an
 * importer would.
 */
trait MenuStructureContract
{
    protected const MENU_WRITER = 11;

    /**
     * Empty services for one workspace, the listings wired to them.
     *
     * @return array{sections: Sections, groups: AddOnGroups, listings: Listings}
     */
    abstract protected function menuStructure(): array;

    public function testSectionsAreAddedInOrderRenamedMovedAndDeleted(): void
    {
        ['sections' => $sections] = $this->menuStructure();
        $breakfast = $sections->create(['name' => ['en' => 'Breakfast', 'ar' => 'فطور']], self::MENU_WRITER);
        $drinks = $sections->create(['name' => 'Drinks'], self::MENU_WRITER);
        $desserts = $sections->create(['name' => 'Desserts'], self::MENU_WRITER);

        self::assertSame(['ar' => 'فطور', 'en' => 'Breakfast'], $breakfast->name);
        self::assertSame([['ar' => 'فطور', 'en' => 'Breakfast'], ['en' => 'Drinks'], ['en' => 'Desserts']], array_map(static fn (Section $s): array => $s->name, $sections->list()));
        self::assertSame([0, 1, 2], array_map(static fn (Section $s): int => $s->position, $sections->list()));

        $moved = $sections->update($desserts->id, ['position' => 0, 'name' => ['en' => 'Sweets']], self::MENU_WRITER);
        self::assertSame([0, ['en' => 'Sweets']], [$moved->position, $moved->name]);
        self::assertSame([$desserts->id, $breakfast->id, $drinks->id], array_map(static fn (Section $s): int => $s->id, $sections->list()));
        self::assertSame(['en' => 'Drinks'], $sections->update($drinks->id, [], self::MENU_WRITER)->name);

        $sections->delete($breakfast->id, self::MENU_WRITER);
        self::assertNull($sections->get($breakfast->id));
        self::assertSame([$desserts->id, $drinks->id], array_map(static fn (Section $s): int => $s->id, $sections->list()));

        self::assertSame('name', $this->menuRefuses(CatalogueRejected::INVALID, static fn () => $sections->create(['name' => ''], self::MENU_WRITER))->field);
        $this->menuRefuses(CatalogueRejected::NOT_FOUND, static fn () => $sections->update($breakfast->id, ['name' => 'Again'], self::MENU_WRITER));
        $this->menuRefuses(CatalogueRejected::NOT_FOUND, static fn () => $sections->delete($breakfast->id, self::MENU_WRITER));
    }

    public function testAddOnGroupsAreMadeAndTheirChoicesReplacedAsAWholeList(): void
    {
        ['groups' => $groups] = $this->menuStructure();
        $milk = $groups->create([
            'name' => ['en' => 'Milk', 'ar' => 'الحليب'], 'min_choices' => 1, 'max_choices' => 1,
            'choices' => [['name' => 'Whole', 'is_default' => true], ['name' => 'Oat', 'price_minor' => 50], ['name' => 'Soy', 'price_minor' => 60, 'available' => false]],
        ], self::MENU_WRITER);

        self::assertSame([['ar' => 'الحليب', 'en' => 'Milk'], 'USD', 1, 1], [$milk->name, $milk->currency, $milk->minChoices, $milk->maxChoices]);
        self::assertSame([['Whole', 0, true, true], ['Oat', 50, false, true], ['Soy', 60, false, false]], array_map(
            static fn (AddOn $c): array => [$c->name['en'], $c->priceMinor, $c->isDefault, $c->available],
            $milk->choices,
        ));
        [$whole, $oat] = $milk->choices;
        self::assertSame($oat, $milk->choice($oat->id));
        self::assertEquals($milk, $groups->get($milk->id));

        $changed = $groups->update($milk->id, ['max_choices' => null, 'choices' => [
            ['id' => $oat->id, 'name' => 'Oat', 'price_minor' => 70], ['id' => $whole->id, 'name' => 'Whole'], ['name' => 'Almond', 'price_minor' => 80],
        ]], self::MENU_WRITER);
        self::assertSame([null, 1], [$changed->maxChoices, $changed->minChoices]);
        self::assertSame([[$oat->id, 'Oat', 70], [$whole->id, 'Whole', 0]], array_map(static fn (AddOn $c): array => [$c->id, $c->name['en'], $c->priceMinor], array_slice($changed->choices, 0, 2)));
        self::assertSame(['Oat', 'Whole', 'Almond'], array_map(static fn (AddOn $c): string => $c->name['en'], $changed->choices), 'Soy was left out, so it went');
        self::assertSame(['ar' => 'الحليب', 'en' => 'Milk'], $changed->name);

        $extras = $groups->create(['name' => 'Extras', 'choices' => [['name' => 'Shot', 'price_minor' => 100]]], self::MENU_WRITER);
        self::assertSame([0, null], [$extras->minChoices, $extras->maxChoices]);
        self::assertSame([$extras->id, $milk->id], array_map(static fn ($g): int => $g->id, $groups->list()), 'by name');

        foreach ([
            'choices' => ['name' => 'Size', 'choices' => []],
            'min_choices' => ['name' => 'Size', 'choices' => [['name' => 'Small']], 'min_choices' => 2],
            'max_choices' => ['name' => 'Size', 'choices' => [['name' => 'Small']], 'max_choices' => 0],
            'name' => ['choices' => [['name' => 'Small']]],
        ] as $field => $data) {
            self::assertSame($field, $this->menuRefuses(CatalogueRejected::INVALID, static fn () => $groups->create($data, self::MENU_WRITER))->field, $field);
        }
        self::assertSame('choices', $this->menuRefuses(CatalogueRejected::INVALID, static fn () => $groups->update($extras->id, ['choices' => [['id' => $oat->id, 'name' => 'Oat']]], self::MENU_WRITER))->field);
        self::assertSame('choices', $this->menuRefuses(CatalogueRejected::INVALID, static fn () => $groups->create(['name' => 'Size', 'choices' => [['name' => 'Big', 'price_minor' => -1]]], self::MENU_WRITER))->field);

        $groups->delete($extras->id, self::MENU_WRITER);
        self::assertNull($groups->get($extras->id));
        $this->menuRefuses(CatalogueRejected::NOT_FOUND, static fn () => $groups->update($extras->id, ['name' => 'Back'], self::MENU_WRITER));
        $this->menuRefuses(CatalogueRejected::NOT_FOUND, static fn () => $groups->delete($extras->id, self::MENU_WRITER));
    }

    public function testAnImportedListingGoesInItsSectionAndAsksItsGroups(): void
    {
        ['sections' => $sections, 'groups' => $groups, 'listings' => $listings] = $this->menuStructure();
        $drinks = $sections->create(['name' => 'Drinks'], self::MENU_WRITER);
        $milk = $groups->create(['name' => 'Milk', 'min_choices' => 1, 'max_choices' => 1, 'choices' => [['name' => 'Whole'], ['name' => 'Oat', 'price_minor' => 50]]], self::MENU_WRITER);
        $extras = $groups->create(['name' => 'Extras', 'choices' => [['name' => 'Shot', 'price_minor' => 100]]], self::MENU_WRITER);

        $latte = $listings->create(['name' => 'Latte', 'price_minor' => 350, 'category_id' => $drinks->id, 'addon_group_ids' => [$milk->id, $extras->id]], self::MENU_WRITER);
        self::assertSame($drinks->id, $latte->categoryId);
        self::assertSame([$milk->id, $extras->id], array_column($latte->addOns, 'id'));
        self::assertSame(array_map(static fn (AddOn $c): int => $c->id, $milk->choices), array_column($latte->addOns[0]['choices'], 'id'));
        self::assertSame(50, $latte->addOns[0]['choices'][1]['price_minor']);

        $moved = $listings->update($latte->id, ['addon_group_ids' => [$extras->id]], self::MENU_WRITER);
        self::assertSame([$extras->id], array_column($moved->addOns, 'id'));
        self::assertSame($drinks->id, $moved->categoryId);

        self::assertSame('addon_group_ids', $this->menuRefuses(CatalogueRejected::INVALID, static fn () => $listings->update($latte->id, ['addon_group_ids' => [$extras->id + $milk->id + 100]], self::MENU_WRITER))->field);
        self::assertSame('addon_group_ids', $this->menuRefuses(CatalogueRejected::INVALID, static fn () => $listings->update($latte->id, ['addon_group_ids' => [$milk->id, $milk->id]], self::MENU_WRITER))->field);
        self::assertSame('category_id', $this->menuRefuses(CatalogueRejected::INVALID, static fn () => $listings->update($latte->id, ['category_id' => $drinks->id + 100], self::MENU_WRITER))->field);
    }

    private function menuRefuses(string $reason, callable $work): CatalogueRejected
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
