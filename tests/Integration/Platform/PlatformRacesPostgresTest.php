<?php

declare(strict_types=1);

namespace Tests\Integration\Platform;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Platform\OwnedPlatform;
use Whity\Core\Platform\PlatformCategories;
use Whity\Core\Platform\PlatformMembership;
use Whity\Core\Platform\PlatformPlans;
use Whity\Core\Platform\PlatformRejectedException;
use Whity\Core\Platform\PlatformRuleRegistry;
use Whity\Core\Platform\PlatformRules;
use Whity\Core\Platform\Platforms;
use Whity\Core\Platform\PlatformVendors;

/**
 * The owner and a vendor acting at the same moment (WHIT-1519): two connections
 * to one database, with the first one's change not committed yet. The second
 * must wait for it, then decide by what it became. SQLite lets one writer in at
 * a time, so there is nothing to prove there.
 */
final class PlatformRacesPostgresTest extends TestCase
{
    private const MARKET = 1;
    private const BAKERY = 2;

    private PDO $a;
    private PDO $b;
    private OwnedPlatform $market;

    protected function setUp(): void
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? (getenv('PHPUNIT_PG_DSN') ?: ''));
        if ($dsn === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        $this->a = SchemaFromMigrations::make(true);
        $place = $this->a->query('SELECT current_database() AS db, current_schema() AS schema');
        self::assertNotFalse($place);
        $at = $place->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($at);
        $this->b = new PDO(
            (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $at['db'], $dsn),
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? (getenv('PHPUNIT_PG_USER') ?: 'whity')),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? (getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev')),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->b->exec('SET search_path TO "' . $at['schema'] . '", public');
        $this->b->exec("SET lock_timeout = '300ms'");
        $this->a->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Market', 'example-market'), (2, 'Example Bakery', 'example-bakery')");
        SchemaFromMigrations::syncSequences($this->a);

        $db = new InventoryDb($this->a);
        $this->platforms($db)->create(self::MARKET, ['name' => 'Example Market', 'join_mode' => 'open'], null);
        $this->market = OwnedPlatform::of($db, self::MARKET) ?? throw new \LogicException('no platform');
        $this->platforms($db)->update($this->market, ['status' => 'live']);
    }

    protected function tearDown(): void
    {
        if (isset($this->a) && $this->a->inTransaction()) {
            $this->a->rollBack();
        }
    }

    public function testAnInvitationBeingTakenBackCantBeAccepted(): void
    {
        $id = $this->vendors($this->a)->invite($this->market, 'example-bakery', [], null)['id'];
        $terms = (string) $this->membership($this->b)->of(self::BAKERY)['invitations'][0]['terms'];
        $accept = function () use ($id, $terms): void {
            $this->membership($this->b)->accept(self::BAKERY, $id, $terms, null);
        };

        $this->a->beginTransaction();
        $this->vendors($this->a)->withdrawInvitation($this->market, $id);
        $this->assertWaits($accept);
        $this->a->commit();
        $this->assertRefused(404, $accept);
    }

    public function testTermsBeingChangedCantBeAcceptedAsTheyWere(): void
    {
        $id = $this->vendors($this->a)->invite($this->market, 'example-bakery', ['own_commission_bp' => 300], null)['id'];
        $terms = (string) $this->membership($this->b)->of(self::BAKERY)['invitations'][0]['terms'];
        $accept = function () use ($id, $terms): void {
            $this->membership($this->b)->accept(self::BAKERY, $id, $terms, null);
        };

        $this->a->beginTransaction();
        $this->vendors($this->a)->invite($this->market, 'example-bakery', ['own_commission_bp' => 9000], null);
        $this->assertWaits($accept);
        $this->a->commit();
        $this->assertRefused(409, $accept);
    }

    public function testNobodyJoinsAPlatformBeingPaused(): void
    {
        $apply = fn (): array => $this->membership($this->b)->apply(self::MARKET, self::BAKERY, null);

        $this->a->beginTransaction();
        $this->platforms(new InventoryDb($this->a))->update($this->market, ['status' => 'paused']);
        $this->assertWaits($apply);
        $this->a->commit();
        $this->assertRefused(404, $apply);
    }

    public function testTwoPeopleChangingDifferentTermsBothKeepTheirs(): void
    {
        $plan = (new PlatformPlans(new InventoryDb($this->a), $this->rules($this->a)))->create($this->market, ['key' => 'pro', 'name' => 'Pro'], null);
        $id = $this->membership($this->a)->apply(self::MARKET, self::BAKERY, null)['vendor_id'];
        $commission = fn (): array => $this->vendors($this->b)->update($this->market, $id, ['own_commission_bp' => 700], null);

        $this->a->beginTransaction();
        $this->vendors($this->a)->update($this->market, $id, ['plan_id' => $plan['id']], null);
        $this->assertWaits($commission);
        $this->a->commit();
        $now = $commission();
        self::assertSame([$plan['id'], 700], [$now['plan']['id'] ?? null, $now['own_commission_bp']]);
    }

    public function testACategoryBeingGivenToAVendorCantBeDeleted(): void
    {
        $food = (new PlatformCategories(new InventoryDb($this->a)))->create($this->market, ['key' => 'food', 'name' => 'Food']);
        $id = $this->membership($this->a)->apply(self::MARKET, self::BAKERY, null)['vendor_id'];
        $delete = function () use ($food): void {
            (new PlatformCategories(new InventoryDb($this->b)))->delete($this->market, $food['id']);
        };

        $this->a->beginTransaction();
        $this->vendors($this->a)->update($this->market, $id, ['category_ids' => [$food['id']]], null);
        $this->assertWaits($delete);
        $this->a->commit();
        $this->assertRefused(409, $delete);
    }

    public function testJoiningLeavingAndJoiningAtOnceStillWaitsForAPerson(): void
    {
        // Both read that this workspace was never here; the other one then joins and leaves.
        $this->membership($this->a)->apply(self::MARKET, self::BAKERY, null);
        $this->membership($this->a)->leave(self::BAKERY);
        $this->assertRefused(409, fn () => PlatformMembership::place(new InventoryDb($this->b), $this->rules($this->b), $this->market->id, self::BAKERY, 'approved', '2027-01-04 09:00:00', [null]));
        self::assertSame('left', $this->membership($this->a)->of(self::BAKERY)['last']['status'] ?? null);
    }

    // ---- helpers ----

    private function assertWaits(\Closure $do): void
    {
        try {
            $do();
            self::fail('it did not wait for the change being made');
        } catch (\PDOException $e) {
            self::assertSame('55P03', $e->getCode(), $e->getMessage()); // lock_not_available
        }
    }

    private function assertRefused(int $status, \Closure $do): void
    {
        try {
            $do();
            self::fail('it was allowed');
        } catch (PlatformRejectedException $e) {
            self::assertSame($status, $e->status);
        }
    }

    private function platforms(InventoryDb $db): Platforms
    {
        return new Platforms($db, static fn (int $t): string => 'USD', static fn (int $t, int $form): bool => false);
    }

    private function rules(PDO $pdo): PlatformRules
    {
        return new PlatformRules(new InventoryDb($pdo), new PlatformRuleRegistry());
    }

    private function membership(PDO $pdo): PlatformMembership
    {
        return new PlatformMembership(new InventoryDb($pdo), $this->rules($pdo));
    }

    private function vendors(PDO $pdo): PlatformVendors
    {
        $db = new InventoryDb($pdo);

        return new PlatformVendors($db, new PlatformPlans($db, $this->rules($pdo)), new PlatformCategories($db), $this->rules($pdo));
    }
}
