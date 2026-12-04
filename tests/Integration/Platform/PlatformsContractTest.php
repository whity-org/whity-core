<?php

declare(strict_types=1);

namespace Tests\Integration\Platform;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Platform\Host\HostPlatforms;
use Whity\Core\Platform\OwnedPlatform;
use Whity\Core\Platform\PlatformCategories;
use Whity\Core\Platform\PlatformEntitlements;
use Whity\Core\Platform\PlatformMembership;
use Whity\Core\Platform\PlatformPlans;
use Whity\Core\Platform\PlatformRuleRegistry;
use Whity\Core\Platform\PlatformRules;
use Whity\Core\Platform\Platforms as CorePlatforms;
use Whity\Core\Platform\PlatformVendors;
use Whity\Sdk\Platform\Membership;
use Whity\Sdk\Platform\PlatformRefused;
use Whity\Sdk\Platform\Platforms;
use Whity\Sdk\Testing\FakePlatforms;

/**
 * `Whity\Sdk\Platform\Platforms` (SDK 1.198, WHIT-1519): the same questions to
 * core's service on the real schema and to the fake plugins test with. They
 * answer and refuse alike, or a plugin's green tests mean nothing.
 *
 * Example Market owns a platform. Example Bakery sells on it, on a plan and with
 * a commission of its own; Example Café has applied; Example Shop is on none.
 * Other Market owns another platform.
 */
final class PlatformsContractTest extends TestCase
{
    private int $market = 1;
    private int $other = 2;
    private int $bakery = 1;
    private int $cafe = 2;

    private ?InventoryDb $db = null;

    /** @return iterable<string, array{bool}> */
    public static function services(): iterable
    {
        yield 'core' => [true];
        yield 'the fake' => [false];
    }

    #[DataProvider('services')]
    public function testEachWorkspaceKnowsItsPlace(bool $core): void
    {
        $owner = $this->as($core, 'market');
        self::assertSame([$this->market, null], [$owner->owned(), $owner->membership()]);

        $bakery = $this->as($core, 'bakery');
        self::assertNull($bakery->owned());
        self::assertEquals(new Membership($this->market, $this->bakery, 'approved'), $bakery->membership());
        self::assertTrue($bakery->membership()?->sells());

        $cafe = $this->as($core, 'cafe')->membership();
        self::assertSame(['applied', false], [$cafe?->status, $cafe?->sells()]);

        $shop = $this->as($core, 'shop');
        self::assertSame([null, null, null], [$shop->owned(), $shop->membership(), $shop->limit('listings.max')]);
    }

    #[DataProvider('services')]
    public function testARuleIsReadAsItWasByThoseOnThePlatform(bool $core): void
    {
        foreach (['market', 'bakery', 'cafe'] as $who) {
            self::assertSame(800, $this->as($core, $who)->rule($this->market, 'commission.default'));
        }
        self::assertSame(0, $this->as($core, 'bakery')->rule($this->market, 'commission.default', new \DateTimeImmutable('-2 days')));
        $this->refuses(fn () => $this->as($core, 'shop')->rule($this->market, 'commission.default'));
        $this->refuses(fn () => $this->as($core, 'bakery')->rule($this->other, 'commission.default'));
        $this->refuses(fn () => $this->as($core, 'market')->rule($this->other, 'commission.default'));
        $this->refuses(fn () => $this->as($core, 'market')->rule($this->market, 'no.such_rule'));
    }

    #[DataProvider('services')]
    public function testACommissionIsTheVendorsOwnThenThePlatforms(bool $core): void
    {
        self::assertSame(500, $this->as($core, 'market')->commission($this->market, $this->bakery));
        self::assertSame(500, $this->as($core, 'bakery')->commission($this->market, $this->bakery));
        self::assertSame(800, $this->as($core, 'cafe')->commission($this->market, $this->cafe));
        $this->refuses(fn () => $this->as($core, 'bakery')->commission($this->market, $this->cafe));
        $this->refuses(fn () => $this->as($core, 'shop')->commission($this->market, $this->bakery));
        $this->refuses(fn () => $this->as($core, 'other')->commission($this->market, $this->bakery));
        $this->refuses(fn () => $this->as($core, 'other')->commission($this->other, $this->bakery));
        $this->refuses(fn () => $this->as($core, 'market')->commission($this->market, 999));
    }

    #[DataProvider('services')]
    public function testAPlanLimitsOnlyWhoIsOnIt(bool $core): void
    {
        self::assertSame([50, null], [$this->as($core, 'bakery')->limit('listings.max'), $this->as($core, 'bakery')->limit('orders.per_month')]);
        self::assertNull($this->as($core, 'cafe')->limit('listings.max'));
        self::assertNull($this->as($core, 'market')->limit('listings.max'));
    }

    /** @param \Closure(): mixed $ask */
    private function refuses(\Closure $ask): void
    {
        try {
            $ask();
        } catch (PlatformRefused $e) {
            self::assertSame('not_found', $e->reason);

            return;
        }
        self::fail('it answered');
    }

    private function as(bool $core, string $who): Platforms
    {
        return $core ? $this->host($who) : $this->fake($who);
    }

    private function fake(string $who): FakePlatforms
    {
        $fake = new FakePlatforms();
        $fake->set($this->market, 'commission.default', 800, new \DateTimeImmutable('-1 day'));
        $fake->commissions = [$this->market => [$this->bakery => 500]];
        $fake->own = ['market' => $this->market, 'other' => $this->other][$who] ?? null;
        $fake->place = match ($who) {
            'bakery' => new Membership($this->market, $this->bakery, 'approved'),
            'cafe' => new Membership($this->market, $this->cafe, 'applied'),
            default => null,
        };
        $fake->limits = in_array($who, ['bakery', 'cafe'], true) ? ['listings.max' => 50] : [];

        return $fake;
    }

    private function host(string $who): HostPlatforms
    {
        $db = $this->db ??= $this->world();
        $rules = new PlatformRules($db, new PlatformRuleRegistry());
        $tenant = ['market' => 1, 'bakery' => 2, 'cafe' => 3, 'other' => 4, 'shop' => 5][$who];

        return new HostPlatforms($db, $rules, new PlatformMembership($db, $rules), new PlatformEntitlements($db), static fn (): int => $tenant);
    }

    private function world(): InventoryDb
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Market', 'example-market'), (2, 'Example Bakery', 'example-bakery'), (3, 'Example Café', 'example-cafe'), (4, 'Other Market', 'other-market'), (5, 'Example Shop', 'example-shop')");
        SchemaFromMigrations::syncSequences($pdo);
        $db = new InventoryDb($pdo);
        $yesterday = static fn (): \DateTimeImmutable => new \DateTimeImmutable('-1 day');
        $rules = new PlatformRules($db, new PlatformRuleRegistry(), $yesterday);
        $platforms = new CorePlatforms($db, static fn (int $t): string => 'USD', static fn (int $t, int $form): bool => false);
        foreach ([1 => 'Example Market', 4 => 'Other Market'] as $tenant => $name) {
            $platforms->create($tenant, ['name' => $name], null);
        }
        $market = OwnedPlatform::of($db, 1) ?? throw new \LogicException('no platform');
        $this->market = $market->id;
        $this->other = OwnedPlatform::of($db, 4)->id ?? 0;
        $platforms->update($market, ['status' => 'live']);
        $rules->set($market, 'commission.default', 800, null);

        $plans = new PlatformPlans($db, $rules);
        $plan = $plans->create($market, ['key' => 'starter', 'name' => 'Starter', 'limits' => ['listings.max' => 50]], null);
        $vendors = new PlatformVendors($db, $plans, new PlatformCategories($db), $rules);
        $membership = new PlatformMembership($db, $rules);
        $this->bakery = $vendors->invite($market, 'example-bakery', ['plan_id' => $plan['id'], 'own_commission_bp' => 500], null)['id'];
        $membership->accept(2, $this->bakery, (string) $membership->of(2)['invitations'][0]['terms'], null);
        $this->cafe = $membership->apply(1, 3, null)['vendor_id'];

        return $db;
    }
}
