<?php

declare(strict_types=1);

namespace Tests\Integration\Catalogue;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\ListingsContract;
use Tests\Support\MenuStructureContract;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CatalogueApiHandler;
use Whity\Api\PublicMenuApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Catalogue\AddOns;
use Whity\Core\Catalogue\Categories;
use Whity\Core\Catalogue\HostAddOnGroups;
use Whity\Core\Catalogue\HostCatalogueCalls;
use Whity\Core\Catalogue\HostListings;
use Whity\Core\Catalogue\HostSections;
use Whity\Core\Catalogue\ListingMedia;
use Whity\Core\Catalogue\Listings;
use Whity\Core\Catalogue\ListingSubject;
use Whity\Core\Catalogue\Menu;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Hours\HostOpeningHours;
use Whity\Core\Hours\OpeningHours;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\States\StateMachines;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\OpenAPI\CatalogueApiSchemas;
use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Catalogue\ListingPricing;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hours\OpeningHours as Subjects;
use Whity\Storage\LocalStorageDriver;

/**
 * What a workspace sells, on a real database (WHIT-1520, design section 45
 * §6.1, §6.5): the SDK's promises, the routes from adding to selling out, the
 * photos, the hours, the public page, and workspaces apart from each other.
 */
final class CatalogueRealEngineTest extends TestCase
{
    use ListingsContract;
    use MenuStructureContract;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private PDO $pdo;
    private HookManager $hooks;
    private ItemService $items;
    private Listings $listings;
    private Categories $categories;
    private AddOns $addOns;
    private OpeningHours $hours;
    private CatalogueApiHandler $handler;
    private PublicMenuApiHandler $public;
    private string $root;
    private int $actor = 11;
    /** @var list<ListingPricing> */
    private array $rules = [];
    /** @var list<string> permissions nobody holds here */
    private array $without = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other', 'other')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (21, 'Someone Else', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active'), (21, 2, {$role}, 'active')");
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug, time_zone) VALUES (5, 1, 'Dubai branch', 'dubai', 'Asia/Dubai')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->hooks = new HookManager();
        $db = new InventoryDb($this->pdo);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setTenant(1, 'timezone', 'Asia/Amman');
        $workspace = new InventoryWorkspace($db);
        $this->items = new ItemService($db, $workspace, new UnitCatalog($db, $workspace), static fn (int $t): string => 'USD', null, $this->hooks);
        $exists = static fn (string $table): \Closure => static fn (int $tenantId, int $id): bool => $db->one('SELECT id FROM ' . $table . ' WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) !== null;
        $this->hours = new OpeningHours($db, static fn (int $tenantId): \DateTimeZone => new \DateTimeZone((string) $settings->effective($tenantId)['timezone']), [
            Subjects::WORKSPACE => static fn (int $tenantId, int $id): bool => $id === 0,
            Subjects::BRANCH => $exists('organizational_units'),
            Subjects::LISTING => $exists('cat_listings'),
        ]);
        $this->root = sys_get_temp_dir() . '/whity_catalogue_' . bin2hex(random_bytes(6));
        mkdir($this->root);
        $categories = $this->categories = new Categories($db);
        $addOns = $this->addOns = new AddOns($db, $this->items);
        $media = new ListingMedia($db, new LocalStorageDriver($this->root));
        $this->listings = new Listings($db, $this->items, $categories, $addOns, $media, $this->hours, fn (int $tenantId): array => $this->rules, null, $this->hooks);
        $this->hooks->listen(Events::CATALOGUE_LISTING_TRANSITIONED, function (mixed $data): void {
            self::assertIsArray($data);
            $this->listings->onTransitioned($data);
        });
        $may = fn (int $profile, string $permission, int $tenantId): bool => !in_array($permission, $this->without, true) && $tenantId === ($profile === 21 ? 2 : 1);
        $states = new StateMachines($db, $may, $this->hooks);
        $states->register(new ListingSubject($db));
        $roleChecker = $this->createStub(RoleChecker::class);
        $roleChecker->method('hasPermissionForProfile')->willReturnCallback($may);

        $this->handler = new CatalogueApiHandler($this->listings, $categories, $addOns, $media, $this->hours, $states, $settings, $roleChecker, static fn (int $t): string => 'USD', new TenantHostRepository($this->pdo), 'https://app.whity.test/');
        $tenants = new TenantHostRepository($this->pdo);
        $this->public = new PublicMenuApiHandler(
            new Menu($this->listings, $categories, $this->hours),
            $media,
            $settings,
            $tenants,
            new HostResolver($tenants, 'whity.test'),
            new DatabaseSharedStore($this->pdo),
            new BrandingService($settings),
        );
        $this->enter(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    protected function menu(): array
    {
        $this->rules = [self::perDay()];
        $milk = $this->group('Milk', [['name' => 'Whole'], ['name' => 'Oat', 'price_minor' => 50], ['name' => 'Soy', 'price_minor' => 60, 'available' => false]], 1, 1);
        $extras = $this->group('Extras', [['name' => 'Shot', 'price_minor' => 100], ['name' => 'Syrup', 'price_minor' => 40]], 0, 2);
        $cake = $this->items->create(1, ['name' => 'Cake', 'kind' => 'made', 'variants' => [
            ['options' => ['Size' => 'Small'], 'sale_price_minor' => 1200], ['options' => ['Size' => 'Large'], 'sale_price_minor' => 2000],
        ]], 11);
        $ids = [
            'coffee' => $this->live(['name' => 'Coffee', 'price_minor' => 350, 'max_quantity' => '20', 'addon_group_ids' => [$milk, $extras]]),
            'dates' => $this->live(['name' => 'Dates', 'price_minor' => 800, 'unit' => 'kg', 'sell_by' => 'weight', 'min_quantity' => '0.250', 'max_quantity' => '5']),
            'bike' => $this->live(['name' => 'Bike', 'price_minor' => 1500, 'pricing_key' => 'rentals.per_day']),
            'cake' => $this->live(['item_id' => $cake['id'], 'price_minor' => 1200]),
            'soup' => $this->live(['name' => 'Soup', 'price_minor' => 400]),
        ];
        $this->step($ids['soup'], 'sold_out');

        return ['listings' => $this->host(), 'ids' => $ids];
    }

    protected function menuStructure(): array
    {
        $calls = new HostCatalogueCalls(new InventoryDb($this->pdo), static fn (): bool => true, static fn (): int => 1);

        return ['sections' => new HostSections($this->categories, $calls), 'groups' => new HostAddOnGroups($this->addOns, $calls), 'listings' => $this->host()];
    }

    public function testAPluginsSectionsAndGroupsAreThoseOfTheWorkspaceItRunsInAndItsPerson(): void
    {
        ['sections' => $sections, 'groups' => $groups, 'listings' => $listings] = $this->menuStructure();
        $drinks = $sections->create(['name' => 'Drinks'], 11);
        $milk = $groups->create(['name' => 'Milk', 'choices' => [['name' => 'Oat', 'price_minor' => 50]]], 11);
        $latte = $listings->create(['name' => 'Latte', 'price_minor' => 350, 'category_id' => $drinks->id, 'addon_group_ids' => [$milk->id]], 11);
        self::assertSame(1, $sections->get($drinks->id)?->listingCount);
        self::assertSame(1, $groups->get($milk->id)?->usedBy);
        self::assertSame([$drinks->id], array_column($this->ok($this->call('categories')), 'id'), 'the route sees what the plugin made');

        $groups->delete($milk->id, 11);
        self::assertSame([], $listings->get($latte->id)?->addOns, 'a group deleted is asked by no listing');
        $sections->delete($drinks->id, 11);
        self::assertNull($listings->get($latte->id)->categoryId, 'its listings stay, without a section');

        $this->without = ['catalogue:write'];
        $db = new InventoryDb($this->pdo);
        $may = fn (int $profile, string $permission, int $tenantId): bool => !in_array($permission, $this->without, true) && $tenantId === ($profile === 21 ? 2 : 1);
        $mine = new HostCatalogueCalls($db, $may, static fn (): int => 1);
        $this->menuRefuses(CatalogueRejected::FORBIDDEN, fn () => (new HostSections($this->categories, $mine))->create(['name' => 'Lunch'], 11));
        $this->menuRefuses(CatalogueRejected::FORBIDDEN, fn () => (new HostAddOnGroups($this->addOns, $mine))->create(['name' => 'Size', 'choices' => [['name' => 'Small']]], 11));
        $this->without = [];
        $this->menuRefuses(CatalogueRejected::FORBIDDEN, fn () => (new HostSections($this->categories, $mine))->create(['name' => 'Lunch'], 21));

        $kept = $sections->create(['name' => 'Kept'], 11);
        $group = $groups->create(['name' => 'Size', 'choices' => [['name' => 'Small']]], 11);
        $other = new HostCatalogueCalls($db, $may, static fn (): int => 2);
        $theirs = new HostSections($this->categories, $other);
        $theirGroups = new HostAddOnGroups($this->addOns, $other);
        self::assertSame([null, [], null, []], [$theirs->get($kept->id), $theirs->list(), $theirGroups->get($group->id), $theirGroups->list()]);
        $this->menuRefuses(CatalogueRejected::NOT_FOUND, fn () => $theirs->update($kept->id, ['name' => 'Mine'], 21));
        $this->menuRefuses(CatalogueRejected::NOT_FOUND, fn () => $theirGroups->delete($group->id, 21));
        $this->menuRefuses(CatalogueRejected::NO_WORKSPACE, fn () => (new HostSections($this->categories, new HostCatalogueCalls($db, $may, static fn (): ?int => null)))->list());
        self::assertSame(['en' => 'Kept'], $sections->get($kept->id)?->name);
    }

    public function testEveryRouteIsRegisteredWithItsPermission(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
        $routes = CatalogueApiSchemas::routes();
        self::assertCount(32, $routes);
        foreach ($routes as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            $permission = match (true) {
                str_starts_with($route['path'], '/api/public/') => null,
                str_starts_with($route['path'], '/api/catalogue/promotions/issued') => 'promotions:issued:read',
                str_starts_with($route['path'], '/api/catalogue/promotions') => $route['method'] === 'GET' ? 'promotions:read' : 'promotions:write',
                $route['method'] === 'GET' => 'catalogue:read',
                $route['path'] === '/api/catalogue/settings' => 'settings:write',
                default => 'catalogue:write',
            };
            self::assertSame($permission, $route['requiredPermission'], $key);
            $gate = $permission === null ? 'null\);' : 'null, null, CorePermissions::' . strtoupper(str_replace(':', '_', $permission)) . '\);';
            self::assertMatchesRegularExpression('#\$router->register\(\'' . $route['method'] . '\',\s+\'' . preg_quote($route['path'], '#') . '\',\s+\[\$\w+, \'\w+\'\],\s+' . $gate . '#', $index, $key);
        }
    }

    public function testFromAddingToSellingOut(): void
    {
        /** @var \ArrayObject<int, array<string, mixed>> $published */
        $published = new \ArrayObject();
        $this->hooks->listen(Events::CATALOGUE_LISTING_PUBLISHED, static function (mixed $data) use ($published): void {
            $published[] = $data;
        });
        $section = $this->ok($this->call('createCategory', ['name' => ['en' => 'Breakfast', 'ar' => 'الفطور']]), 201);
        $row = $this->ok($this->call('createListing', ['name' => ['en' => 'Manakish', 'ar' => 'مناقيش'], 'price_minor' => 250, 'category_id' => $section['id']]), 201);
        $id = $row['id'];
        self::assertSame(['draft', 'USD', 250, 'pc', false, null], [$row['status'], $row['currency'], $row['price_minor'], $row['unit']['code'], $row['has_own_name'], $row['published_at']]);

        $shown = $this->ok($this->call('listing', null, ['id' => $id]));
        self::assertSame([['to' => 'live', 'label' => ['en' => 'Put on sale', 'ar' => 'اعرضه للبيع'], 'needs_reason' => false]], $shown['steps']);
        $live = $this->step($id, 'live');
        self::assertSame(['live', ['sold_out', 'hidden']], [$live['status'], array_column($live['steps'], 'to')]);
        self::assertNotNull($live['published_at']);
        $this->step($id, 'sold_out');
        $this->step($id, 'live');
        self::assertCount(1, $published, 'back from sold out is not news');
        $event = $published[0] ?? [];
        self::assertSame([$id, $row['item_id'], 11], [$event['id'] ?? null, $event['item_id'] ?? null, $event['acting_profile_id'] ?? null]);

        $history = $this->ok($this->call('listingHistory', null, ['id' => $id]));
        self::assertSame([['live', 'Amro Saleh'], ['sold_out', 'Amro Saleh'], ['live', 'Amro Saleh']], array_map(static fn (array $h): array => [$h['to'], $h['person']], $history));
        self::assertSame('نفدت الكمية', $history[1]['to_label']['ar']);

        // Its own words, and back to the item's.
        self::assertSame('Zaatar manakish', $this->ok($this->call('updateListing', ['name' => 'Zaatar manakish'], ['id' => $id]))['name']['en']);
        self::assertSame('Manakish', $this->ok($this->call('updateListing', ['name' => null], ['id' => $id]))['name']['en']);

        self::assertSame(1, $this->body($this->call('listings', null, [], '?q=manak'))['pagination']['total']);
        self::assertSame(0, $this->body($this->call('listings', null, [], '?status=hidden'))['pagination']['total']);
        $this->ok($this->call('deleteListing', null, ['id' => $id]));
        self::assertSame(404, $this->call('listing', null, ['id' => $id])->getStatusCode());
        self::assertSame(404, $this->call('listingHistory', null, ['id' => $id])->getStatusCode());
    }

    public function testRefusalsNameTheField(): void
    {
        $id = $this->live(['name' => 'Coffee', 'price_minor' => 350]);
        $items = $this->rows('inv_items');
        foreach ([
            'name' => ['price_minor' => 100],
            'price_minor' => ['name' => 'Tea'],
            'item_id' => ['item_id' => 999999],
            'category_id' => ['name' => 'Tea', 'price_minor' => 1, 'category_id' => 999999],
            'addon_group_ids' => ['name' => 'Tea', 'price_minor' => 1, 'addon_group_ids' => [999999]],
            'pricing_key' => ['name' => 'Tea', 'price_minor' => 1, 'pricing_key' => 'rentals.per_day'],
            'sell_by' => ['name' => 'Tea', 'price_minor' => 1, 'sell_by' => 'weight'],
            'currency' => ['name' => 'Tea', 'price_minor' => 1, 'currency' => 'dollars'],
        ] as $field => $body) {
            $this->refused(422, $field, $this->call('createListing', $body));
        }
        foreach ([
            'price_minor' => ['price_minor' => 3.5],
            'currency' => ['currency' => 'JOD'],
            'status' => ['status' => 'hidden'],
            'max_quantity' => ['min_quantity' => '3', 'max_quantity' => '2'],
            'when_out' => ['when_out' => 'shrug'],
            'position' => ['position' => -1],
        ] as $field => $body) {
            $this->refused(422, $field, $this->call('updateListing', $body, ['id' => $id]));
        }
        self::assertSame(409, $this->call('stepListing', ['to' => 'draft'], ['id' => $id])->getStatusCode());
        $this->refused(422, 'choices', $this->call('createAddOnGroup', ['name' => 'Milk', 'choices' => []]));
        $this->refused(422, 'min_choices', $this->call('createAddOnGroup', ['name' => 'Milk', 'choices' => [['name' => 'Oat']], 'min_choices' => 2]));

        $this->without = ['inventory:write'];
        $this->refused(403, 'item_id', $this->call('createListing', ['name' => 'Tea', 'price_minor' => 100]));
        self::assertSame($items, $this->rows('inv_items'), 'what was refused left no item behind');
        self::assertSame(1, $this->rows('cat_listings'));
    }

    public function testTheMenusOrderAndSections(): void
    {
        $drinks = $this->ok($this->call('createCategory', ['name' => 'Drinks']), 201)['id'];
        $food = $this->ok($this->call('createCategory', ['name' => 'Food']), 201)['id'];
        $ids = [];
        foreach (['Tea', 'Coffee', 'Juice'] as $name) {
            $ids[$name] = $this->live(['name' => $name, 'price_minor' => 100, 'category_id' => $drinks]);
        }
        $this->live(['name' => 'Soup', 'price_minor' => 100]);
        $names = fn (): array => array_map(static fn (array $l): string => $l['name']['en'], $this->ok($this->call('listings')));

        self::assertSame(['Tea', 'Coffee', 'Juice', 'Soup'], $names(), 'what has no section is last');
        $this->ok($this->call('updateListing', ['position' => 0], ['id' => $ids['Juice']]));
        self::assertSame(['Juice', 'Tea', 'Coffee', 'Soup'], $names());
        $this->ok($this->call('updateListing', ['category_id' => $food], ['id' => $ids['Tea']]));
        self::assertSame(['Juice', 'Coffee', 'Tea', 'Soup'], $names());
        $this->ok($this->call('updateCategory', ['position' => 0], ['id' => $food]));
        self::assertSame(['Tea', 'Juice', 'Coffee', 'Soup'], $names());
        self::assertSame([['Food', 1], ['Drinks', 2]], array_map(static fn (array $c): array => [$c['name']['en'], $c['listing_count']], $this->ok($this->call('categories'))));
        $this->ok($this->call('deleteCategory', null, ['id' => $drinks]));
        self::assertCount(4, $names(), 'what was in it stays');
    }

    public function testChangingAGroupChangesItForEverythingThatUsesIt(): void
    {
        $milk = $this->group('Milk', [['name' => 'Whole'], ['name' => 'Oat', 'price_minor' => 50]], 1, 1);
        $latte = $this->live(['name' => 'Latte', 'price_minor' => 400, 'addon_group_ids' => [$milk]]);
        $mocha = $this->live(['name' => 'Mocha', 'price_minor' => 450, 'addon_group_ids' => [$milk]]);
        $group = $this->ok($this->call('addOnGroups'))[0];
        self::assertSame(2, $group['used_by']);
        $oat = $group['choices'][1]['id'];

        $this->ok($this->call('updateAddOnGroup', ['choices' => [['id' => $oat, 'name' => 'Oat', 'price_minor' => 70], ['name' => 'Almond']]], ['id' => $milk]));
        foreach ([$latte, $mocha] as $id) {
            $choices = $this->listings->show(1, $id)['addon_groups'][0]['choices'];
            self::assertSame([['Oat', 70], ['Almond', 0]], array_map(static fn (array $c): array => [$c['name']['en'], $c['price_minor']], $choices));
            self::assertSame($oat, $choices[0]['id'], 'a choice that stays keeps its id');
        }
        $this->ok($this->call('updateListing', ['addon_group_ids' => []], ['id' => $mocha]));
        self::assertSame(1, $this->ok($this->call('addOnGroups'))[0]['used_by']);
        $this->ok($this->call('deleteAddOnGroup', null, ['id' => $milk]));
        self::assertSame([], $this->listings->show(1, $latte)['addon_groups']);
    }

    public function testPhotos(): void
    {
        $id = $this->live(['name' => 'Cake', 'price_minor' => 900]);
        $first = $this->ok($this->photo($id), 201)['media'][0]['id'];
        $second = $this->ok($this->photo($id), 201)['media'][1]['id'];
        $moved = $this->ok($this->call('updatePhoto', ['position' => 0, 'alt' => ['en' => 'A cake', 'ar' => 'كعكة']], ['id' => $id, 'photo_id' => $second]));
        self::assertSame([$second, $first], array_column($moved['media'], 'id'));
        self::assertSame('كعكة', $moved['media'][0]['alt']['ar']);

        $bytes = $this->call('photo', null, ['id' => $first]);
        self::assertSame([200, 'image/png', base64_decode(self::PNG)], [$bytes->getStatusCode(), $bytes->getHeaders()['content-type'] ?? null, $bytes->getBody()]);
        self::assertSame('private, no-cache', $bytes->getHeaders()['cache-control'] ?? null, 'a copy is checked before each use');
        $plain = (string) base64_decode(self::PNG);
        $note = 'eXIfplace 31.95N 35.91E';
        $noted = substr($plain, 0, 33) . pack('N', strlen($note) - 4) . $note . pack('N', crc32($note)) . substr($plain, 33);
        $third = $this->ok($this->photo($id, $noted), 201)['media'][2]['id'];
        self::assertSame($plain, $this->call('photo', null, ['id' => $third])->getBody(), 'the camera\'s notes are not kept');
        $this->ok($this->call('deletePhoto', null, ['id' => $id, 'photo_id' => $third]));
        $this->refused(422, 'file', $this->photo($id, '<svg xmlns="http://www.w3.org/2000/svg"/>'));
        self::assertSame(2, $this->rows('stored_files'));

        $this->ok($this->call('deletePhoto', null, ['id' => $id, 'photo_id' => $first]));
        self::assertSame(1, $this->rows('stored_files'));
        self::assertSame(404, $this->call('photo', null, ['id' => $first])->getStatusCode());
        $tea = $this->live(['name' => 'Tea', 'price_minor' => 100]);
        self::assertSame(404, $this->call('deletePhoto', null, ['id' => $tea, 'photo_id' => $second])->getStatusCode(), 'another listing\'s photo');
    }

    public function testHoursOfTheWorkspaceABranchAndAListing(): void
    {
        $week = static fn (string $opens, string $closes): array => array_map(static fn (int $d): array => ['weekday' => $d, 'opens' => $opens, 'closes' => $closes], range(1, 7));
        $hours = $this->ok($this->call('openingHours', null, ['type' => 'workspace', 'id' => 0]));
        self::assertSame([false, true, 'Asia/Amman'], [$hours['own']['is_set'], $hours['own']['open_now'], $hours['own']['time_zone']], 'with none it is always open');

        $this->ok($this->call('replaceOpeningHours', ['weekly' => $week('08:00', '18:00'), 'dates' => [
            ['date' => '2027-03-10', 'times' => [], 'note' => ['en' => 'Eid', 'ar' => 'العيد']],
        ]], ['type' => 'workspace', 'id' => 0]));
        $branch = $this->ok($this->call('openingHours', null, ['type' => 'ou', 'id' => 5]));
        self::assertSame([false, true, 'Asia/Dubai'], [$branch['own']['is_set'], $branch['in_force']['is_set'], $branch['in_force']['time_zone']]);
        self::assertSame('العيد', $branch['in_force']['dates'][0]['note']['ar']);
        $sdk = new HostOpeningHours($this->hours, static fn (): int => 1);
        $moment = new \DateTimeImmutable('2027-03-09 04:30', new \DateTimeZone('UTC'));
        self::assertTrue($sdk->of(Subjects::BRANCH, 5)->isOpen($moment), '08:30 in Dubai');
        self::assertFalse($sdk->of(Subjects::WORKSPACE)->isOpen($moment), '07:30 in Amman');

        $id = $this->live(['name' => 'Pancakes', 'price_minor' => 700]);
        $this->ok($this->call('replaceOpeningHours', ['weekly' => $week('08:00', '11:00')], ['type' => 'listing', 'id' => $id]));
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable('2027-03-09 ' . $time, new \DateTimeZone('Asia/Amman'));
        self::assertSame(700, $this->listings->price(1, $id, '1', at: $at('09:00'))->totalMinor);
        $this->refuses(CatalogueRejected::NOT_ON_SALE, fn () => $this->listings->price(1, $id, '1', at: $at('12:00')));
        $this->ok($this->call('replaceOpeningHours', [], ['type' => 'listing', 'id' => $id]));
        self::assertSame(700, $this->listings->price(1, $id, '1', at: $at('12:00'))->totalMinor);

        $this->refused(422, 'weekly', $this->call('replaceOpeningHours', ['weekly' => [['weekday' => 1, 'opens' => '8', 'closes' => '9']]], ['type' => 'workspace', 'id' => 0]));
        self::assertCount(7, $this->ok($this->call('openingHours', null, ['type' => 'workspace', 'id' => 0]))['own']['weekly'], 'what was refused changed nothing');
        self::assertSame(404, $this->call('openingHours', null, ['type' => 'planet', 'id' => 1])->getStatusCode());
    }

    public function testThePublicMenuShowsOnlyWhatIsForCustomers(): void
    {
        ['ids' => $ids] = $this->menu();
        $draft = $this->ok($this->call('createListing', ['name' => 'Secret', 'price_minor' => 1]), 201)['id'];
        $hiddenPhoto = $this->ok($this->photo($draft), 201)['media'][0]['id'];
        $shownPhoto = $this->ok($this->photo($ids['coffee']), 201)['media'][0]['id'];
        self::assertSame(404, $this->open('menu', ['workspace' => 'example-bakery'])->getStatusCode(), 'it is off until someone turns it on');
        $this->enter(1);
        $this->refused(422, 'menu_page_enabled', $this->call('updateSettings', ['menu_page_enabled' => 'yes']));
        $settings = $this->ok($this->call('updateSettings', ['menu_page_enabled' => true]));
        self::assertSame(['https://app.whity.test/menu/example-bakery', 'saturday'], [$settings['menu_page_url'], $settings['week_start']]);
        self::assertSame(['draft', 'live', 'sold_out', 'hidden'], array_slice(array_column($settings['states'], 'key'), 0, 4));
        self::assertSame([true, 'USD', ['rentals.per_day']], [$settings['menu_page_enabled'], $settings['currency'], array_column($settings['pricing_rules'], 'key')]);

        $response = $this->open('menu', ['workspace' => 'example-bakery']);
        $menu = $this->ok($response);
        self::assertSame(['name' => 'Example Bakery', 'slug' => 'example-bakery'], $menu['workspace']);
        self::assertArrayHasKey('brand', $menu);
        $shown = array_column($menu['sections'][0]['listings'], null, 'id');
        self::assertSame([$ids['coffee'], $ids['dates'], $ids['bike'], $ids['cake'], $ids['soup']], array_keys($shown));
        self::assertTrue($shown[$ids['soup']]['sold_out']);
        self::assertTrue($shown[$ids['bike']]['priced_by_rule']);
        self::assertStringNotContainsString('on_hand', $response->getBody());
        self::assertStringNotContainsString('variant_quantity', $response->getBody());

        self::assertSame(200, $this->open('photo', ['workspace' => 'example-bakery', 'id' => (string) $shownPhoto])->getStatusCode());
        self::assertSame(404, $this->open('photo', ['workspace' => 'example-bakery', 'id' => (string) $hiddenPhoto])->getStatusCode(), 'a draft\'s photo');
        self::assertSame(404, $this->open('menu', ['workspace' => 'other'])->getStatusCode());
        self::assertSame(404, $this->open('photo', ['workspace' => 'other', 'id' => (string) $shownPhoto])->getStatusCode());
        self::assertSame(404, $this->open('menu', ['workspace' => 'no-such-place'])->getStatusCode());

        // The rental plugin goes off: its listing is off the menu and can't be bought.
        $this->rules = [];
        self::assertNotContains($ids['bike'], array_column($this->ok($this->open('menu', ['workspace' => 'example-bakery']))['sections'][0]['listings'], 'id'));
        $this->refuses(CatalogueRejected::NOT_ON_SALE, fn () => $this->host()->price($ids['bike'], '1', [], null, ['days' => 1]));
    }

    public function testAnArchivedItemIsOffTheMenuAndCantGoOnSale(): void
    {
        $row = $this->ok($this->call('createListing', ['name' => 'Tea', 'price_minor' => 100]), 201);
        $this->items->archive(1, $row['item_id'], true, 11);

        $refused = $this->call('stepListing', ['to' => 'live'], ['id' => $row['id']]);
        self::assertSame(409, $refused->getStatusCode());
        self::assertStringContainsString('archived in Inventory', $refused->getBody());
        self::assertFalse($this->listings->show(1, $row['id'])['sellable']);
    }

    public function testAnotherWorkspaceSeesAndChangesNothing(): void
    {
        $milk = $this->group('Milk', [['name' => 'Oat']], 0, 1);
        $section = $this->ok($this->call('createCategory', ['name' => 'Drinks']), 201)['id'];
        $id = $this->live(['name' => 'Coffee', 'price_minor' => 350, 'addon_group_ids' => [$milk], 'category_id' => $section]);
        $item = $this->listings->show(1, $id)['item_id'];
        $photo = $this->ok($this->photo($id), 201)['media'][0]['id'];
        $this->ok($this->call('replaceOpeningHours', ['weekly' => [['weekday' => 1, 'opens' => '08:00', 'closes' => '09:00']]], ['type' => 'listing', 'id' => $id]));

        $this->enter(2);
        $this->actor = 21;
        foreach ([
            ['listing', null, ['id' => $id]],
            ['updateListing', ['price_minor' => 1], ['id' => $id]],
            ['deleteListing', null, ['id' => $id]],
            ['stepListing', ['to' => 'hidden'], ['id' => $id]],
            ['listingHistory', null, ['id' => $id]],
            ['updatePhoto', ['position' => 0], ['id' => $id, 'photo_id' => $photo]],
            ['deletePhoto', null, ['id' => $id, 'photo_id' => $photo]],
            ['photo', null, ['id' => $photo]],
            ['updateCategory', ['name' => 'Mine'], ['id' => $section]],
            ['deleteCategory', null, ['id' => $section]],
            ['updateAddOnGroup', ['name' => 'Mine'], ['id' => $milk]],
            ['deleteAddOnGroup', null, ['id' => $milk]],
            ['openingHours', null, ['type' => 'listing', 'id' => $id]],
            ['replaceOpeningHours', [], ['type' => 'listing', 'id' => $id]],
            ['replaceOpeningHours', [], ['type' => 'ou', 'id' => 5]],
        ] as [$method, $body, $params]) {
            self::assertSame(404, $this->call($method, $body, $params)->getStatusCode(), $method);
        }
        self::assertSame(404, $this->photo($id)->getStatusCode());
        self::assertSame([[], [], []], [$this->ok($this->call('listings')), $this->ok($this->call('categories')), $this->ok($this->call('addOnGroups'))]);
        $this->refused(422, 'item_id', $this->call('createListing', ['item_id' => $item, 'price_minor' => 1]));
        $this->refused(422, 'category_id', $this->call('createListing', ['name' => 'Tea', 'price_minor' => 1, 'category_id' => $section]));
        $this->refused(422, 'addon_group_ids', $this->call('createListing', ['name' => 'Tea', 'price_minor' => 1, 'addon_group_ids' => [$milk]]));
        $host = new HostListings($this->listings, new InventoryDb($this->pdo), static fn (): bool => true, static fn (): int => 2);
        self::assertNull($host->get($id));
        $this->refuses(CatalogueRejected::FORBIDDEN, static fn () => $host->create(['name' => 'Tea', 'price_minor' => 1], 11));

        $this->enter(1);
        $this->actor = 11;
        $still = $this->ok($this->call('listing', null, ['id' => $id]));
        self::assertSame([350, 'live', 1, 1], [$still['price_minor'], $still['status'], count($still['media']), count($still['addon_groups'])]);
        self::assertTrue($this->hours->own(1, Subjects::LISTING, $id)->isSet());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function enter(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
    }

    private function host(): HostListings
    {
        return new HostListings($this->listings, new InventoryDb($this->pdo), static fn (): bool => true, static fn (): int => 1);
    }

    /** @param list<array<string, mixed>> $choices */
    private function group(string $name, array $choices, int $min, ?int $max): int
    {
        return $this->ok($this->call('createAddOnGroup', ['name' => $name, 'choices' => $choices, 'min_choices' => $min, 'max_choices' => $max]), 201)['id'];
    }

    /** @param array<string, mixed> $body */
    private function live(array $body): int
    {
        $id = $this->ok($this->call('createListing', $body), 201)['id'];
        $this->step($id, 'live');

        return $id;
    }

    /** @return array<mixed> */
    private function step(int $id, string $to): array
    {
        return $this->ok($this->call('stepListing', ['to' => $to], ['id' => $id]));
    }

    private function photo(int $id, ?string $bytes = null): Response
    {
        $boundary = 'b' . bin2hex(random_bytes(8));
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"cake.png\"\r\nContent-Type: image/png\r\n\r\n" . ($bytes ?? base64_decode(self::PNG)) . "\r\n--{$boundary}--\r\n";
        $request = new Request('POST', '/', ['Content-Type' => 'multipart/form-data; boundary=' . $boundary], $body);
        $request->user = (object) ['profile_id' => $this->actor];

        return $this->handler->addPhoto($request, ['id' => (string) $id]);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, int|string> $params
     */
    private function call(string $method, ?array $body = null, array $params = [], string $query = ''): Response
    {
        $_GET = [];
        $request = new Request('POST', '/api/catalogue' . $query, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode((object) $body));
        $request->user = (object) ['profile_id' => $this->actor];
        $response = $params === [] ? $this->handler->{$method}($request) : $this->handler->{$method}($request, array_map(strval(...), $params));
        self::assertInstanceOf(Response::class, $response);

        return $response;
    }

    /**
     * As anyone, signed out.
     *
     * @param array<string, string> $params
     */
    private function open(string $method, array $params): Response
    {
        TenantContext::reset();
        $response = $this->public->{$method}(new Request('GET', '/', ['Host' => 'whity.test'], ''), $params);
        self::assertInstanceOf(Response::class, $response);

        return $response;
    }

    /** @return array<mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body, $response->getBody());

        return $body;
    }

    /** @return array<mixed> */
    private function ok(Response $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return $this->body($response)['data'];
    }

    private function refused(int $status, string $field, Response $response): void
    {
        $body = $this->body($response);
        self::assertSame([$status, $field], [$response->getStatusCode(), $body['details']['field'] ?? $body['field'] ?? null], $response->getBody());
    }

    private function rows(string $table): int
    {
        $found = $this->pdo->query('SELECT COUNT(*) FROM ' . $table);
        self::assertNotFalse($found);

        return (int) $found->fetchColumn();
    }
}
