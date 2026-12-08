<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * The workspace's add-on groups, for a plugin (SDK 1.208, WHIT-1578, design
 * section 45 §6.8): choices such as milk, size or extras, written once and
 * shared by every listing that asks them.
 *
 * A host service, resolved from the container:
 *
 *     $groups = \Whity\app(\Whity\Sdk\Catalogue\AddOnGroups::class);
 *     $milk = $groups?->create([
 *         'name' => ['en' => 'Milk', 'ar' => 'الحليب'],
 *         'min_choices' => 1, 'max_choices' => 1,
 *         'choices' => [['name' => 'Whole', 'is_default' => true], ['name' => 'Oat', 'price_minor' => 500]],
 *     ], $profileId);
 *     $listings->update($coffeeId, ['addon_group_ids' => [$milk->id]], $profileId);
 *
 * THE WORKSPACE is the one the call runs in, never an argument. Reads are not
 * permission-checked: show a person only what theirs allow (`catalogue:read`).
 * WRITES act as `$actingProfileId`, an active member who needs
 * `catalogue:write`, and do what `POST`, `PATCH` and `DELETE
 * /api/catalogue/addon-groups` do, with the same body. A group is priced in
 * the workspace's currency.
 *
 * A listing asks groups through {@see Listings::create()} or
 * {@see Listings::update()} with `addon_group_ids`, the whole list in order.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakeAddOnGroups}. Absent (null from
 * the container) on a host older than 1.208.
 */
interface AddOnGroups
{
    /** Choices in one group, at most. */
    public const MAX_CHOICES = 50;
    /** Groups one listing asks, at most. */
    public const MAX_PER_LISTING = 20;

    /**
     * @return list<AddOnGroup>
     * @throws CatalogueRejected
     */
    public function list(): array;

    /** @throws CatalogueRejected */
    public function get(int $groupId): ?AddOnGroup;

    /**
     * @param array<string, mixed> $data `name`, `min_choices` (0 by default), `max_choices` (null: no limit),
     *                                   `choices`: 1 to 50 of {`name`, `price_minor`, `variant_id`, `variant_quantity`, `is_default`, `available`}
     * @throws CatalogueRejected
     */
    public function create(array $data, int $actingProfileId): AddOnGroup;

    /**
     * Fields left out keep their value. `choices`, when given, is the whole
     * list: one with an `id` changes, one without is added, one left out goes.
     *
     * @param array<string, mixed> $changes
     * @throws CatalogueRejected
     */
    public function update(int $groupId, array $changes, int $actingProfileId): AddOnGroup;

    /**
     * Listings that asked it no longer do.
     *
     * @throws CatalogueRejected
     */
    public function delete(int $groupId, int $actingProfileId): void;
}
