<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * The sections of the workspace's menu, for a plugin (SDK 1.208, WHIT-1578,
 * design section 45 §6.8), such as an importer bringing a till's menu in.
 *
 * A host service, resolved from the container:
 *
 *     $sections = \Whity\app(\Whity\Sdk\Catalogue\Sections::class);
 *     $drinks = $sections?->create(['name' => ['en' => 'Drinks', 'ar' => 'مشروبات']], $profileId);
 *     $listings->update($coffeeId, ['category_id' => $drinks->id], $profileId);
 *
 * THE WORKSPACE is the one the call runs in, never an argument. Reads are not
 * permission-checked: show a person only what theirs allow (`catalogue:read`).
 * WRITES act as `$actingProfileId`, an active member who needs
 * `catalogue:write`, and do what `POST`, `PATCH` and `DELETE
 * /api/catalogue/categories` do, with the same body.
 *
 * A listing goes into a section through {@see Listings::create()} or
 * {@see Listings::update()} with `category_id`.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakeSections}. Absent (null from the
 * container) on a host older than 1.208.
 */
interface Sections
{
    /**
     * In the order customers read them.
     *
     * @return list<Section>
     * @throws CatalogueRejected
     */
    public function list(): array;

    /** @throws CatalogueRejected */
    public function get(int $sectionId): ?Section;

    /**
     * Added last.
     *
     * @param array<string, mixed> $data `name`: text, or text by language
     * @throws CatalogueRejected
     */
    public function create(array $data, int $actingProfileId): Section;

    /**
     * Fields left out keep their value.
     *
     * @param array<string, mixed> $changes `name`, `position` (0 is first; the others move along)
     * @throws CatalogueRejected
     */
    public function update(int $sectionId, array $changes, int $actingProfileId): Section;

    /**
     * Its listings stay, without a section.
     *
     * @throws CatalogueRejected
     */
    public function delete(int $sectionId, int $actingProfileId): void;
}
