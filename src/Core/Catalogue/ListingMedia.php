<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Storage\PictureMetadata;
use Whity\Core\Storage\StoredFiles;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;

/**
 * Photos of what is sold (WHIT-1520, design section 45 §6.1), in the
 * workspace's own storage. The first one is the one the menu shows.
 *
 * A photo is public once its listing is on the menu, and only then: the
 * public route asks {@see bytes()} with `$onMenuOnly`. TENANT-OWNED.
 */
final class ListingMedia
{
    public const MAX_PHOTOS = 10;
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_SIDE = 8000;
    private const STORAGE_SEGMENT = 'catalogue';
    private const TYPES = [IMAGETYPE_JPEG => ['image/jpeg', 'jpg'], IMAGETYPE_PNG => ['image/png', 'png'], IMAGETYPE_WEBP => ['image/webp', 'webp']];

    public function __construct(
        private readonly InventoryDb $db,
        private readonly ?StorageDriverInterface $storage,
    ) {
    }

    /**
     * @param list<int> $listingIds
     * @return array<int, list<array{id: int, alt: ?array<string, string>}>>
     */
    public function ofListings(int $tenantId, array $listingIds): array
    {
        $out = array_fill_keys($listingIds, []);
        foreach ($listingIds === [] ? [] : $this->db->all(
            'SELECT id, listing_id, alt FROM cat_media WHERE tenant_id = :tenant_id AND listing_id IN (' . implode(',', array_map(intval(...), $listingIds)) . ') ORDER BY position, id',
            [':tenant_id' => $tenantId]
        ) as $row) {
            $alt = LocalizedText::decode($row['alt']);
            $out[(int) $row['listing_id']][] = ['id' => (int) $row['id'], 'alt' => $alt === [] ? null : $alt];
        }

        return $out;
    }

    /** Keeps a photo at the end of the listing's. */
    public function add(int $tenantId, int $listingId, string $bytes, ?string $filename, ?int $actor): void
    {
        $this->listing($tenantId, $listingId);
        if (count($this->ofListings($tenantId, [$listingId])[$listingId]) >= self::MAX_PHOTOS) {
            throw CatalogueRejectedException::field('file', 'There are ' . self::MAX_PHOTOS . ' photos already. Remove one first.', code: 'photos_many', values: ['max' => self::MAX_PHOTOS]);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw CatalogueRejectedException::field('file', 'A photo can be up to 10 MB.', code: 'photo_large');
        }
        $size = @getimagesizefromstring($bytes);
        $type = $size === false ? null : self::TYPES[$size[2]] ?? null;
        if ($size === false || $type === null || $size[0] < 1 || $size[1] < 1 || max($size[0], $size[1]) > self::MAX_SIDE) {
            throw CatalogueRejectedException::field('file', 'Choose a JPEG, PNG or WebP photo, at most ' . self::MAX_SIDE . ' pixels on a side.', code: 'photo_kind', values: ['max' => self::MAX_SIDE]);
        }
        if ($this->storage === null) {
            throw new CatalogueRejectedException('Photos can\'t be kept here right now.', 503, ['code' => 'no_storage']);
        }
        try {
            $stored = StoredFiles::store($this->storage, $tenantId, self::STORAGE_SEGMENT, (string) $listingId, PictureMetadata::strip($bytes), $type[0], $type[1]);
        } catch (StorageException) {
            throw new CatalogueRejectedException('The photo could not be kept. Try again.', 503, ['code' => 'photo_not_kept']);
        }
        $fileId = StoredFiles::remember($this->db->pdo, $tenantId, StoredFiles::CATALOGUE_PHOTO, $stored, StoredFiles::safeFilename($filename), $actor);
        $this->db->run(
            'INSERT INTO cat_media (tenant_id, listing_id, stored_file_id, position)
             VALUES (:tenant_id, :listing, :file, (SELECT COALESCE(MAX(position), -1) + 1 FROM cat_media WHERE tenant_id = :tenant_id AND listing_id = :listing))',
            [':tenant_id' => $tenantId, ':listing' => $listingId, ':file' => $fileId]
        );
    }

    /** @param array<string, mixed> $input `alt`, `position` */
    public function update(int $tenantId, int $listingId, int $id, array $input): void
    {
        $this->row($tenantId, $listingId, $id);
        if (array_key_exists('alt', $input)) {
            $alt = CatalogueRejectedException::text($input['alt'], 'alt', 300, false);
            $this->db->run('UPDATE cat_media SET alt = :alt WHERE tenant_id = :tenant_id AND id = :id', [':alt' => $alt === [] ? null : LocalizedText::encode($alt), ':tenant_id' => $tenantId, ':id' => $id]);
        }
        if (array_key_exists('position', $input)) {
            $ids = array_column($this->ofListings($tenantId, [$listingId])[$listingId], 'id');
            $moved = Positions::moved($ids, $id, Positions::of($input['position']));
            $this->db->transaction(function () use ($tenantId, $moved): void {
                foreach ($moved as $at => $one) {
                    $this->db->run('UPDATE cat_media SET position = :at WHERE tenant_id = :tenant_id AND id = :id', [':at' => $at, ':tenant_id' => $tenantId, ':id' => $one]);
                }
            });
        }
    }

    public function remove(int $tenantId, int $listingId, int $id): void
    {
        $key = (string) $this->row($tenantId, $listingId, $id)['storage_key'];
        $this->db->run('DELETE FROM cat_media WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        try {
            $this->storage?->delete($key);
        } catch (\Throwable) {
            // Nothing points at it any more.
        }
        StoredFiles::forget($this->db->pdo, $tenantId, $key);
    }

    /**
     * @return array{bytes: string, content_type: string}
     */
    public function bytes(int $tenantId, int $id, bool $onMenuOnly): array
    {
        $row = $this->db->one(
            'SELECT f.storage_key, f.content_type FROM cat_media m
               JOIN stored_files f ON f.tenant_id = m.tenant_id AND f.id = m.stored_file_id
               JOIN cat_listings l ON l.tenant_id = m.tenant_id AND l.id = m.listing_id
              WHERE m.tenant_id = :tenant_id AND m.id = :id AND l.archived_at IS NULL' . ($onMenuOnly ? " AND l.status IN ('live', 'sold_out')" : ''),
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        if ($row === null || $this->storage === null) {
            throw CatalogueRejectedException::notFound('Photo');
        }
        try {
            return ['bytes' => $this->storage->get((string) $row['storage_key']), 'content_type' => (string) $row['content_type']];
        } catch (StorageException) {
            throw CatalogueRejectedException::notFound('Photo');
        }
    }

    private function listing(int $tenantId, int $listingId): void
    {
        if ($this->db->one('SELECT id FROM cat_listings WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL', [':tenant_id' => $tenantId, ':id' => $listingId]) === null) {
            throw CatalogueRejectedException::notFound('Listing');
        }
    }

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $listingId, int $id): array
    {
        $this->listing($tenantId, $listingId);

        return $this->db->one(
            'SELECT m.id, f.storage_key FROM cat_media m JOIN stored_files f ON f.tenant_id = m.tenant_id AND f.id = m.stored_file_id
              WHERE m.tenant_id = :tenant_id AND m.listing_id = :listing AND m.id = :id',
            [':tenant_id' => $tenantId, ':listing' => $listingId, ':id' => $id]
        ) ?? throw CatalogueRejectedException::notFound('Photo');
    }
}
