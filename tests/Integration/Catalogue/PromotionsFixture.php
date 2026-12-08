<?php

declare(strict_types=1);

namespace Tests\Integration\Catalogue;

use PDO;
use Whity\Core\Catalogue\AddOns;
use Whity\Core\Catalogue\Categories;
use Whity\Core\Catalogue\ListingMedia;
use Whity\Core\Catalogue\Listings;
use Whity\Core\Catalogue\Promotions;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Hours\OpeningHours;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Storage\LocalStorageDriver;

/** The promotions service as the host wires it, for {@see PromotionsRealEngineTest} and the processes it races. */
final class PromotionsFixture
{
    /** @param (\Closure(int): list<\Whity\Sdk\Promotions\PromotionCondition>)|null $conditions */
    public static function service(PDO $pdo, string $now, ?\Closure $conditions = null): Promotions
    {
        $db = new InventoryDb($pdo);
        $workspace = new InventoryWorkspace($db);
        $hooks = new HookManager();
        $usd = static fn (int $tenantId): string => 'USD';
        $items = new ItemService($db, $workspace, new UnitCatalog($db, $workspace), $usd, null, $hooks);
        $categories = new Categories($db);
        $listings = new Listings(
            $db,
            $items,
            $categories,
            new AddOns($db, $items),
            new ListingMedia($db, new LocalStorageDriver(sys_get_temp_dir())),
            new OpeningHours($db, static fn (int $tenantId): \DateTimeZone => new \DateTimeZone('UTC'), []),
            static fn (int $tenantId): array => [],
            null,
            $hooks,
        );

        return new Promotions($db, $listings, $categories, $usd, $conditions ?? static fn (int $tenantId): array => [], static fn (): \DateTimeImmutable => new \DateTimeImmutable($now));
    }
}
