<?php

declare(strict_types=1);

namespace Tests\Integration\Platform;

use Database\Migrations\CreatePlatforms;
use Database\Migrations\CreatePlatformCustomers;
use Database\Migrations\CreatePlatformSubscriptions;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Platform\OwnedPlatform;
use Whity\Core\Platform\PlatformCategories;
use Whity\Core\Platform\PlatformEntitlements;
use Whity\Core\Platform\PlatformMembership;
use Whity\Core\Platform\PlatformPlans;
use Whity\Core\Platform\PlatformRejectedException;
use Whity\Core\Platform\PlatformRuleRegistry;
use Whity\Core\Platform\PlatformRules;
use Whity\Core\Platform\Platforms;
use Whity\Core\Platform\PlatformVendors;
use Whity\Database\Database;
use Whity\Sdk\Platform\PlatformRule;
use Whity\Sdk\Schema\SchemaInspector;

/**
 * Platforms, their rules, plans, categories and vendors against the real schema
 * (WHIT-1519, design section 45 §4): starting, opening and pausing one; rules
 * that are only ever added; the commission of a vendor, its plan and the
 * platform; a plan whose price stays; the category tree; applying, inviting,
 * approving, refusing, suspending and leaving; one platform at a time; and what
 * the database itself refuses.
 *
 * Example Market (tenant 1) is a platform. Example Bakery (2) and Example Café
 * (3) sell on it. Other Market (4) is another platform.
 */
final class PlatformsRealEngineTest extends TestCase
{
    private const MARKET = 1;
    private const BAKERY = 2;
    private const CAFE = 3;
    private const OTHER_MARKET = 4;
    private const AMRO = 11;
    private const AWSS = 12;

    private PDO $pdo;
    private \DateTimeImmutable $now;
    private Platforms $platforms;
    private PlatformRuleRegistry $registry;
    private PlatformRules $rules;
    private PlatformPlans $plans;
    private PlatformCategories $categories;
    private PlatformVendors $vendors;
    private PlatformMembership $membership;
    private PlatformEntitlements $entitlements;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
        $this->pdo->exec(
            "INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Market', 'example-market'), (2, 'Example Bakery', 'example-bakery'),
             (3, 'Example Café', 'example-cafe'), (4, 'Other Market', 'other-market')"
        );
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->now = new \DateTimeImmutable('2027-01-04 09:00:00', new \DateTimeZone('UTC'));
        $clock = fn (): \DateTimeImmutable => $this->now;
        $db = new InventoryDb($this->pdo);
        $this->platforms = new Platforms($db, static fn (int $t): string => 'JOD', static fn (int $t, int $form): bool => $t === 1 && $form === 7);
        $this->registry = new PlatformRuleRegistry();
        $this->rules = new PlatformRules($db, $this->registry, $clock);
        $this->plans = new PlatformPlans($db, $this->rules);
        $this->categories = new PlatformCategories($db);
        $this->vendors = new PlatformVendors($db, $this->plans, $this->categories, $this->rules, $clock);
        $this->membership = new PlatformMembership($db, $this->rules, $clock);
        $this->entitlements = new PlatformEntitlements($db);
    }

    // ---- the platform ----

    public function testAWorkspaceStartsOnePlatformInItsCurrencyAndOpensIt(): void
    {
        $platform = $this->platforms->create(self::MARKET, ['name' => ['en' => 'Example Market', 'ar' => 'سوق المثال']], self::AMRO);
        self::assertEquals(['en' => 'Example Market', 'ar' => 'سوق المثال'], $platform['name']);
        self::assertSame(['draft', 'approval', 'JOD', 'example-market'], [$platform['status'], $platform['join_mode'], $platform['currency'], $platform['handle']]);
        self::assertNull($this->platforms->live(self::MARKET), 'a draft shows to nobody');
        self::assertNull($this->platforms->get(self::BAKERY));

        self::assertSame('exists', $this->refused(fn () => $this->platforms->create(self::MARKET, ['name' => 'Again'], null))->extra['code']);
        self::assertSame(409, $this->refused(fn () => $this->platforms->create(0, ['name' => 'Whity'], null))->status, 'tenant 0 is the console');
        self::assertSame('status', $this->refused(fn () => $this->platforms->update($this->market(), ['status' => 'paused']))->extra['field'], 'nothing to pause yet');

        $changed = $this->platforms->update($this->market(), ['status' => 'live', 'about' => 'Food from near you', 'signup_form_id' => 7, 'join_mode' => 'open', 'name' => 'The Market']);
        self::assertEquals(['en' => 'The Market', 'ar' => 'سوق المثال'], $changed['name'], 'plain text changes the English alone');
        self::assertSame([7, ['en' => 'Food from near you'], 'open'], [$changed['signup_form_id'], $changed['about'], $changed['join_mode']]);
        self::assertSame('The Market', $this->platforms->live(self::MARKET)['name']['en'] ?? null);

        self::assertSame(['signup_form_id', 'form_gone'], self::why($this->refused(fn () => $this->platforms->update($this->market(), ['signup_form_id' => 8]))), 'not one of its published forms');
        $this->platforms->update($this->market(), ['status' => 'paused', 'about' => '']);
        self::assertNull($this->platforms->live(self::MARKET));
        self::assertSame([], $this->platforms->get(self::MARKET)['about'] ?? null);
        self::assertSame('status', $this->refused(fn () => $this->platforms->update($this->market(), ['status' => 'draft']))->extra['field']);
    }

    public function testTheCurrencyStaysOnceThereArePlans(): void
    {
        $market = $this->open(self::MARKET);
        self::assertSame('USD', $this->platforms->update($market, ['currency' => 'USD'])['currency']);
        $this->plans->create($this->market(), ['key' => 'starter', 'name' => 'Starter', 'price_minor' => 900], self::AMRO);
        self::assertSame(409, $this->refused(fn () => $this->platforms->update($this->market(), ['currency' => 'JOD']))->status);
        self::assertSame('USD', $this->platforms->update($this->market(), ['currency' => 'USD', 'name' => 'Same'])['currency'], 'the same one is no change');
    }

    // ---- rules ----

    public function testARuleIsAddedFromAMomentOnAndThePastKeepsItsOwn(): void
    {
        $market = $this->open(self::MARKET);
        $key = PlatformRuleRegistry::COMMISSION;
        self::assertSame(0, $this->rules->value($market->id, $key));
        $this->rules->set($market, $key, 1000, self::AMRO);
        $before = $this->now;
        $this->now = $this->now->modify('+10 days');
        $this->rules->set($market, $key, 1200, self::AMRO, '2027-02-01T00:00:00Z');

        self::assertSame(1000, $this->rules->value($market->id, $key), 'the next one waits');
        $shown = $this->rules->list($market);
        self::assertSame([$key], array_column($shown, 'key'), 'a rule nothing follows yet is not shown');
        self::assertSame([1000, false, ['value' => 1200, 'from' => '2027-02-01T00:00:00Z']], [$shown[0]['value'], $shown[0]['is_default'], $shown[0]['next']]);

        $this->now = $this->now->modify('+60 days');
        self::assertSame(1200, $this->rules->value($market->id, $key));
        self::assertSame(1000, $this->rules->value($market->id, $key, $before), 'what was sold in January keeps January\'s');
        $history = $this->rules->history($market->id, $key);
        self::assertSame([1200, 1000], array_column($history, 'value'));
        self::assertSame(['id' => self::AMRO, 'name' => 'Amro Saleh'], $history[0]['set_by']);

        self::assertSame(['from', 'from_past'], self::why($this->refused(fn () => $this->rules->set($market, $key, 1, self::AMRO, '2027-01-01T00:00:00Z'))), 'never before now');
        self::assertSame(['value', 'value_high'], self::why($this->refused(fn () => $this->rules->set($market, $key, 10001, self::AMRO))));
        self::assertSame(404, $this->refused(fn () => $this->rules->set($market, 'no.such.rule', 1, self::AMRO))->status);
    }

    public function testTheDatabaseItselfRefusesToChangeOrRemoveARule(): void
    {
        $market = $this->open(self::MARKET);
        $id = $this->rules->set($market, PlatformRuleRegistry::COMMISSION, 1000, self::AMRO)['id'];
        $changes = ["UPDATE platform_rules SET value = '1' WHERE id = {$id}", "DELETE FROM platform_rules WHERE id = {$id}"];
        if (SchemaInspector::driver($this->pdo) === 'pgsql') {
            $changes[] = 'TRUNCATE platform_rules CASCADE';
        }
        foreach ($changes as $sql) {
            try {
                $this->pdo->exec($sql);
                self::fail($sql);
            } catch (\PDOException $e) {
                self::assertStringContainsString('a rule never changes', $e->getMessage());
            }
        }
        self::assertSame(1000, $this->rules->value($market->id, PlatformRuleRegistry::COMMISSION));

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/check constraint/i');
        $this->pdo->exec("INSERT INTO platform_rules (platform_id, key, value, effective_from) VALUES ({$market->id}, 'commission.default', '1', '2020-01-01 00:00:00')");
    }

    public function testAPluginAddsRulesUnderItsOwnNameOnly(): void
    {
        $market = $this->open(self::MARKET);
        $fee = new PlatformRule('delivery.base_fee_minor', PlatformRule::INT, 250, ['en' => 'Delivery fee', 'ar' => 'رسوم التوصيل'], min: 0, unit: 'money');
        $this->registry->register('Delivery', 'delivery', $fee);
        self::assertSame(['core', 'Delivery'], array_column($this->rules->list($market), 'source'));
        self::assertSame(250, $this->rules->value($market->id, 'delivery.base_fee_minor'));

        $this->expectException(\InvalidArgumentException::class);
        $this->registry->register('Delivery', 'delivery', new PlatformRule(PlatformRuleRegistry::COMMISSION, PlatformRule::INT, 0, ['en' => 'Mine', 'ar' => 'لي']));
    }

    public function testTheCommissionIsTheVendorsThenItsPlansThenThePlatforms(): void
    {
        $market = $this->open(self::MARKET);
        $this->rules->set($market, PlatformRuleRegistry::COMMISSION, 1500, self::AMRO);
        $plan = $this->plans->create($market, ['key' => 'pro', 'name' => 'Pro', 'price_minor' => 49000, 'commission_bp' => 800], self::AMRO);
        self::assertSame(800, $plan['commission_bp']);
        $vendor = $this->vendor(self::BAKERY);
        self::assertSame([null, 1500], [$vendor['own_commission_bp'], $vendor['commission_bp']]);

        $vendor = $this->vendors->update($market, $vendor['id'], ['plan_id' => $plan['id']], self::AMRO);
        self::assertSame([null, 800], [$vendor['own_commission_bp'], $vendor['commission_bp']]);
        $before = $this->now;
        $this->now = $this->now->modify('+1 day');
        $vendor = $this->vendors->update($market, $vendor['id'], ['own_commission_bp' => 500], self::AMRO);
        self::assertSame([500, 500], [$vendor['own_commission_bp'], $vendor['commission_bp']]);
        self::assertSame($plan['id'], $vendor['plan']['id'] ?? null, 'what was not sent stays');

        self::assertSame(500, $this->rules->commission($market->id, $vendor['id'], $plan['id']));
        self::assertSame(800, $this->rules->commission($market->id, $vendor['id'], $plan['id'], $before), 'yesterday it was the plan\'s');
        $this->now = $this->now->modify('+1 day');
        self::assertSame([null, 800], array_values(array_intersect_key($this->vendors->update($market, $vendor['id'], ['own_commission_bp' => null], self::AMRO), ['own_commission_bp' => 0, 'commission_bp' => 0])));
        self::assertNull($this->plans->update($market, $plan['id'], ['commission_bp' => null], self::AMRO)['commission_bp']);
        self::assertSame(1500, $this->membership->of(self::BAKERY)['current']['commission_bp'] ?? null, 'the vendor sees what counts for it');
        $rows = (int) $this->scalar('SELECT COUNT(*) FROM platform_rules');
        $this->vendors->update($market, $vendor['id'], ['own_commission_bp' => null], self::AMRO);
        self::assertSame($rows, (int) $this->scalar('SELECT COUNT(*) FROM platform_rules'), 'the same again adds nothing');
    }

    // ---- plans and what they limit ----

    public function testAPlanAVendorIsOnKeepsItsPrice(): void
    {
        $market = $this->open(self::MARKET);
        $plan = $this->plans->create($market, ['key' => 'starter', 'name' => ['en' => 'Starter', 'ar' => 'البداية'], 'price_minor' => 9000, 'limits' => ['listings.max' => 20, 'orders.per_month' => null]], self::AMRO);
        self::assertSame(['JOD', 'month', ['listings.max' => 20]], [$plan['currency'], $plan['interval'], $plan['limits']]);
        self::assertSame(10000, $this->plans->update($market, $plan['id'], ['price_minor' => 10000], self::AMRO)['price_minor'], 'nobody is on it');
        self::assertSame(['key', 'key_taken'], self::why($this->refused(fn () => $this->plans->create($market, ['key' => 'starter', 'name' => 'Again'], self::AMRO))));
        self::assertSame(['limits', 'limit_wrong'], self::why($this->refused(fn () => $this->plans->create($market, ['key' => 'odd', 'name' => 'Odd', 'limits' => ['listings' => 3]], self::AMRO))));

        $vendor = $this->vendor(self::BAKERY, ['plan_id' => $plan['id']]);
        self::assertSame([$plan['id'] => 1], $this->plans->vendorCounts($market));
        self::assertSame('in_use', $this->refused(fn () => $this->plans->update($market, $plan['id'], ['price_minor' => 12000], self::AMRO))->extra['code']);
        $changed = $this->plans->update($market, $plan['id'], ['price_minor' => 10000, 'limits' => ['listings.max' => 30], 'archived' => true], self::AMRO);
        self::assertSame([true, ['listings.max' => 30]], [$changed['archived'], $changed['limits']]);
        self::assertSame([], $this->plans->list($market->id));

        self::assertSame($plan['id'], $this->vendors->update($market, $vendor['id'], ['plan_id' => $plan['id']], self::AMRO)['plan']['id'] ?? null, 'one on it stays');
        $other = $this->vendor(self::CAFE);
        self::assertSame(['plan_id', 'plan_gone'], self::why($this->refused(fn () => $this->vendors->update($market, $other['id'], ['plan_id' => $plan['id']], self::AMRO))), 'nobody new');
    }

    public function testAVendorsLimitIsItsPlansWhileItIsOnThePlatform(): void
    {
        $market = $this->open(self::MARKET);
        $plan = $this->plans->create($market, ['key' => 'starter', 'name' => 'Starter', 'limits' => [PlatformEntitlements::LISTINGS => 2]], self::AMRO);
        $vendor = $this->vendor(self::BAKERY, ['plan_id' => $plan['id']]);
        self::assertSame(2, $this->entitlements->limit(self::BAKERY, PlatformEntitlements::LISTINGS));
        self::assertTrue($this->entitlements->allowsOneMore(self::BAKERY, PlatformEntitlements::LISTINGS, 1));
        self::assertFalse($this->entitlements->allowsOneMore(self::BAKERY, PlatformEntitlements::LISTINGS, 2));
        self::assertNull($this->entitlements->limit(self::BAKERY, PlatformEntitlements::ORDERS));
        self::assertNull($this->entitlements->limit(self::CAFE, PlatformEntitlements::LISTINGS));
        $this->vendors->remove($market, $vendor['id'], 'Closed', self::AMRO);
        self::assertNull($this->entitlements->limit(self::BAKERY, PlatformEntitlements::LISTINGS));
    }

    // ---- categories ----

    public function testTheCategoryTreeIsInOrderAndThreeDeep(): void
    {
        $market = $this->open(self::MARKET);
        $food = $this->categories->create($market, ['key' => 'food', 'name' => ['en' => 'Food', 'ar' => 'طعام']]);
        $home = $this->categories->create($market, ['key' => 'home', 'name' => 'Home']);
        $sweets = $this->categories->create($market, ['key' => 'sweets', 'name' => 'Sweets', 'parent_id' => $food['id']]);
        $cakes = $this->categories->create($market, ['key' => 'cakes', 'name' => 'Cakes', 'parent_id' => $sweets['id']]);
        self::assertSame(['food', 'sweets', 'cakes', 'home'], array_column($this->categories->list($market->id), 'key'));
        self::assertSame([1, 2, 3, 1], array_column($this->categories->list($market->id), 'level'));

        self::assertSame(['parent_id', 'too_deep'], self::why($this->refused(fn () => $this->categories->create($market, ['key' => 'deep', 'name' => 'Deep', 'parent_id' => $cakes['id']]))));
        self::assertSame(['parent_id', 'parent_inside'], self::why($this->refused(fn () => $this->categories->update($market, $food['id'], ['parent_id' => $cakes['id']]))), 'not under itself');
        self::assertSame(['parent_id', 'too_deep'], self::why($this->refused(fn () => $this->categories->update($market, $food['id'], ['parent_id' => $home['id']]))), 'four deep');
        self::assertSame(2, $this->categories->update($market, $sweets['id'], ['parent_id' => $home['id'], 'name' => 'Sweet things'])['level']);
        self::assertSame(['key', 'key_taken'], self::why($this->refused(fn () => $this->categories->create($market, ['key' => 'food', 'name' => 'Food']))));

        $vendor = $this->vendor(self::BAKERY, ['category_ids' => [$cakes['id']]]);
        self::assertSame([$vendor['id']], array_column($this->vendors->list($market, ['category_id' => $cakes['id']])['data'], 'id'));
        self::assertSame([], $this->vendors->list($market, ['category_id' => $food['id']])['data']);
        self::assertSame('in_use', $this->refused(fn () => $this->categories->delete($market, $cakes['id']))->extra['code']);
        self::assertSame('in_use', $this->refused(fn () => $this->categories->delete($market, $home['id']))->extra['code']);
        $this->vendors->update($market, $vendor['id'], ['category_ids' => []], self::AMRO);
        $this->categories->delete($market, $cakes['id']);
        self::assertSame(['food', 'home', 'sweets'], array_column($this->categories->list($market->id), 'key'));
    }

    // ---- vendors ----

    public function testAVendorAppliesAndIsApprovedWithAPlan(): void
    {
        $market = $this->open(self::MARKET);
        $plan = $this->plans->create($market, ['key' => 'starter', 'name' => 'Starter'], self::AMRO);
        $applied = $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS, ['delivery.area' => 'Amman']);
        self::assertFalse($applied['at_once']);
        self::assertFalse($this->membership->admit(self::MARKET, self::BAKERY, $applied['vendor_id'], $applied['application_id']), 'only an open platform lets one in by itself');
        self::assertNull($this->membership->platformId(self::BAKERY), 'it sells nothing yet');

        $list = $this->vendors->list($market);
        self::assertSame(['Example Bakery', 'example-bakery', 'applied'], [$list['data'][0]['name'], $list['data'][0]['handle'], $list['data'][0]['status']]);
        self::assertSame([1, 1], [$list['total'], $list['counts']['applied']]);
        self::assertArrayNotHasKey('tenant_id', $list['data'][0], 'the owner has no use for a workspace\'s id');

        $this->now = $this->now->modify('+1 hour');
        $vendor = $this->vendors->approve($market, $applied['vendor_id'], $applied['application_id'], ['plan_id' => $plan['id']], self::AMRO);
        self::assertSame(['approved', $plan['id'], '2027-01-04T10:00:00Z'], [$vendor['status'], $vendor['plan']['id'] ?? null, $vendor['decided_at']]);
        self::assertSame(['id' => self::AMRO, 'name' => 'Amro Saleh'], $vendor['decided_by']);
        self::assertSame($market->id, $this->membership->platformId(self::BAKERY));
        $application = $this->vendors->applications($market, $vendor['id'])[0];
        self::assertSame([['id' => self::AWSS, 'name' => 'Awss Haddad'], ['delivery.area' => 'Amman'], 'approved'], [$application['applicant'], $application['answers'], $application['outcome']]);

        self::assertSame('wrong_status', $this->refused(fn () => $this->vendors->approve($market, $vendor['id'], $applied['application_id'], [], self::AMRO))->extra['code'], 'two people can\'t both decide');
        self::assertSame('wrong_status', $this->refused(fn () => $this->vendors->refuse($market, $vendor['id'], $applied['application_id'], 'No', self::AMRO))->extra['code']);
    }

    public function testARefusedVendorIsToldWhyAndMayApplyAgain(): void
    {
        $market = $this->open(self::MARKET);
        ['vendor_id' => $id, 'application_id' => $application] = $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS);
        self::assertSame(['reason', 'reason_needed'], self::why($this->refused(fn () => $this->vendors->refuse($market, $id, $application, ' ', self::AMRO))));
        $this->vendors->refuse($market, $id, $application, 'We are full this month.', self::AMRO);
        $seen = $this->membership->of(self::BAKERY);
        self::assertNull($seen['current']);
        self::assertSame(['refused', 'We are full this month.'], [$seen['last']['status'] ?? null, $seen['last']['reason'] ?? null]);
        self::assertStringNotContainsString('Amro', json_encode($seen, JSON_THROW_ON_ERROR), 'the platform answered, not a person');

        self::assertSame($id, $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS)['vendor_id'], 'the same row');
        self::assertSame([null, 'refused'], array_column($this->vendors->applications($market, $id), 'outcome'));
        self::assertNull($this->vendors->get($market, $id)['reason']);
    }

    public function testAnInvitationHoldsNoPlaceAndIsAcceptedOnItsTerms(): void
    {
        $market = $this->open(self::MARKET, 'closed');
        $other = $this->open(self::OTHER_MARKET, 'open');
        self::assertSame('not_open', $this->refused(fn () => $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS))->extra['code']);
        $vendor = $this->vendors->invite($market, '@Example-Bakery', ['own_commission_bp' => 300], self::AMRO);
        self::assertSame(['invited', 300], [$vendor['status'], $vendor['own_commission_bp']]);
        self::assertSame(400, $this->vendors->invite($market, 'example-bakery', ['own_commission_bp' => 400], self::AMRO)['commission_bp'], 'inviting again changes the terms');
        $this->vendors->invite($other, 'example-bakery', [], self::AMRO);

        $seen = $this->membership->of(self::BAKERY);
        self::assertNull($seen['current']);
        self::assertEqualsCanonicalizing(['example-market', 'other-market'], array_column(array_column($seen['invitations'], 'platform'), 'handle'));
        self::assertSame('invited', $this->refused(fn () => $this->membership->apply(self::OTHER_MARKET, self::BAKERY, self::AWSS))->extra['code'], 'it answers the invitation, which shows the terms');
        $terms = $this->offered(self::BAKERY, $vendor['id']);
        $this->vendors->invite($market, 'example-bakery', ['own_commission_bp' => 9000], self::AMRO);
        self::assertSame('terms_changed', $this->refused(fn () => $this->membership->accept(self::BAKERY, $vendor['id'], $terms, self::AWSS))->extra['code'], 'nobody accepts 4% and gets 90%');
        $this->vendors->invite($market, 'example-bakery', ['own_commission_bp' => 400], self::AMRO);
        self::assertSame(404, $this->refused(fn () => $this->vendors->invite($market, 'nobody-here', [], self::AMRO))->status);
        self::assertSame(404, $this->refused(fn () => $this->membership->accept(self::CAFE, $vendor['id'], $terms, self::AWSS))->status, 'somebody else\'s');
        $this->membership->accept(self::BAKERY, $vendor['id'], $terms, self::AWSS);
        self::assertSame('approved', $this->membership->of(self::BAKERY)['current']['status'] ?? null);
        self::assertSame(400, $this->vendors->get($market, $vendor['id'])['own_commission_bp'], 'what it was offered');

        $waiting = $this->membership->of(self::BAKERY)['invitations'][0]['id'];
        self::assertSame('already_vendor', $this->refused(fn () => $this->membership->accept(self::BAKERY, $waiting, $this->offered(self::BAKERY, $waiting), self::AWSS))->extra['code'], 'one at a time');
        $this->membership->decline(self::BAKERY, $waiting);
        self::assertSame([], $this->membership->of(self::BAKERY)['invitations']);
        self::assertSame(404, $this->refused(fn () => $this->membership->decline(self::BAKERY, $waiting))->status);
        self::assertSame('already_vendor', $this->refused(fn () => $this->vendors->invite($market, 'example-bakery', [], self::AMRO))->extra['code']);
    }

    public function testADraftMayGatherItsFirstVendorsAndAPausedOneTakesNobody(): void
    {
        $this->platforms->create(self::MARKET, ['name' => 'Example Market', 'join_mode' => 'closed'], self::AMRO);
        $market = $this->market();
        $bakery = $this->vendors->invite($market, 'example-bakery', [], self::AMRO);
        $cafe = $this->vendors->invite($market, 'example-cafe', [], self::AMRO);
        $this->membership->accept(self::BAKERY, $bakery['id'], $this->offered(self::BAKERY, $bakery['id']), self::AWSS);
        $this->platforms->update($market, ['status' => 'live']);
        $this->platforms->update($market, ['status' => 'paused']);
        self::assertSame('not_open', $this->refused(fn () => $this->membership->accept(self::CAFE, $cafe['id'], $this->offered(self::CAFE, $cafe['id']), self::AWSS))->extra['code']);
        $this->vendors->withdrawInvitation($market, $cafe['id']);
        self::assertSame([], $this->membership->of(self::CAFE)['invitations']);
    }

    public function testADecisionIsAboutTheApplicationThatWasRead(): void
    {
        $market = $this->open(self::MARKET);
        $read = $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS, ['sells' => 'bread']);
        $this->membership->leave(self::BAKERY);
        $now = $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS, ['sells' => 'something else']);
        self::assertSame($read['vendor_id'], $now['vendor_id']);
        $cafe = $this->membership->apply(self::MARKET, self::CAFE, self::AWSS);

        foreach ([$read['application_id'], $cafe['application_id'], 0] as $other) {
            self::assertSame('wrong_status', $this->refused(fn () => $this->vendors->approve($market, $now['vendor_id'], $other, [], self::AMRO))->extra['code']);
            self::assertSame('wrong_status', $this->refused(fn () => $this->vendors->refuse($market, $now['vendor_id'], $other, 'No', self::AMRO))->extra['code']);
        }
        self::assertSame('applied', $this->vendors->get($market, $now['vendor_id'])['status'], 'and the vendor was not moved');
        self::assertSame([null, 'withdrawn'], array_column($this->vendors->applications($market, $now['vendor_id']), 'outcome'));
        self::assertSame('approved', $this->vendors->approve($market, $now['vendor_id'], $now['application_id'], [], self::AMRO)['status']);
    }

    public function testAVendorIsSuspendedResumedRemovedAndComesBackWithoutItsOldTerms(): void
    {
        $market = $this->open(self::MARKET, 'open');
        $plan = $this->plans->create($market, ['key' => 'starter', 'name' => 'Starter'], self::AMRO);
        $id = $this->joinAtOnce();
        $this->vendors->update($market, $id, ['plan_id' => $plan['id'], 'own_commission_bp' => 100], self::AMRO);
        self::assertSame('suspended', $this->vendors->suspend($market, $id, 'Late orders', self::AMRO)['status']);
        self::assertNull($this->membership->platformId(self::BAKERY));
        self::assertSame('already_vendor', $this->refused(fn () => $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS))->extra['code'], 'applying again is no way out of a suspension');
        self::assertSame(['approved', null], array_values(array_intersect_key($this->vendors->resume($market, $id, self::AMRO), ['status' => 0, 'reason' => 0])));
        $this->vendors->remove($market, $id, 'Closed for good', self::AMRO);
        self::assertSame('wrong_status', $this->refused(fn () => $this->vendors->update($market, $id, [], self::AMRO))->extra['code']);

        self::assertSame([$id, false], array_values(array_intersect_key($this->membership->apply(self::MARKET, self::BAKERY, self::AWSS), ['vendor_id' => 0, 'at_once' => 0])), 'the platform is open, but somebody decides about one that was here before');
        $back = $this->vendors->get($market, $id);
        self::assertSame(['applied', null, null, 0], [$back['status'], $back['plan'], $back['own_commission_bp'], $back['commission_bp']]);
        self::assertSame(0, $this->rules->commission($market->id, $id, null));
    }

    public function testLeavingIsNoWayOutOfASuspension(): void
    {
        $market = $this->open(self::MARKET, 'open');
        $id = $this->joinAtOnce();
        $this->vendors->update($market, $id, ['own_commission_bp' => 3000], self::AMRO);
        $this->vendors->suspend($market, $id, 'Late orders', self::AMRO);
        self::assertSame('suspended', $this->membership->leave(self::BAKERY)['was']);
        self::assertFalse($this->membership->apply(self::MARKET, self::BAKERY, self::AWSS)['at_once']);
        self::assertNull($this->membership->platformId(self::BAKERY));
    }

    public function testWhatTheCallerLoadedEarlierNeverWins(): void
    {
        $old = $this->open(self::MARKET);
        $this->platforms->update($this->market(), ['currency' => 'JOD']);
        $this->platforms->update($old, ['name' => 'Renamed']);
        self::assertSame('JOD', $this->platforms->get(self::MARKET)['currency'] ?? null);
        self::assertSame('JOD', $this->plans->create($old, ['key' => 'starter', 'name' => 'Starter', 'price_minor' => 5000], self::AMRO)['currency']);
        $this->platforms->update($old, ['status' => 'paused']);
        self::assertSame(404, $this->refused(fn () => $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS))->status, 'paused since the page was opened');
    }

    public function testAFormAnswerIsThisPersonsToThisPlatformsFormAndCountsOnce(): void
    {
        $market = $this->open(self::MARKET);
        $this->open(self::OTHER_MARKET);
        $next = 6;
        $form = function (int $tenant, string $key) use (&$next): int {
            return (int) $this->scalar("INSERT INTO forms (id, tenant_id, form_key, name, status) VALUES (" . ++$next . ", {$tenant}, '{$key}', 'Join us', 'published') RETURNING id");
        };
        $answer = fn (int $tenant, int $form, int $person): int => (int) $this->scalar("INSERT INTO form_submissions (tenant_id, form_id, submitted_by_profile_id) VALUES ({$tenant}, {$form}, {$person}) RETURNING id");
        $ours = $form(self::MARKET, 'join');
        $this->platforms->update($market, ['signup_form_id' => $ours]);
        $wrong = [
            'another form of the platform' => $answer(self::MARKET, $form(self::MARKET, 'other'), self::AWSS),
            'another platform\'s form' => $answer(self::OTHER_MARKET, $form(self::OTHER_MARKET, 'join'), self::AWSS),
            'another person\'s answers' => $answer(self::MARKET, $ours, self::AMRO),
        ];
        foreach ($wrong as $what => $id) {
            self::assertSame(['form_submission_id', 'form_needed'], self::why($this->refused(fn () => $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS, [], $id))), $what);
        }
        self::assertSame('form_submission_id', $this->refused(fn () => $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS))->extra['field'], 'the form can\'t be skipped');
        self::assertSame([], $this->vendors->list($market)['data']);
        $good = $answer(self::MARKET, $ours, self::AWSS);
        $vendor = $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS, [], $good)['vendor_id'];
        self::assertSame($good, $this->vendors->applications($market, $vendor)[0]['form_submission_id']);
        self::assertSame('form_submission_id', $this->refused(fn () => $this->membership->apply(self::MARKET, self::CAFE, self::AWSS, [], $good))->extra['field'], 'used already');
    }

    public function testAVendorLeavesOrTakesItsApplicationBack(): void
    {
        $market = $this->open(self::MARKET);
        $id = $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS)['vendor_id'];
        self::assertSame(['vendor_id' => $id, 'platform_id' => $market->id, 'was' => 'applied'], $this->membership->leave(self::BAKERY));
        self::assertSame('withdrawn', $this->vendors->applications($market, $id)[0]['outcome']);
        self::assertSame('wrong_status', $this->refused(fn () => $this->membership->leave(self::BAKERY))->extra['code']);
        $this->vendor(self::BAKERY);
        self::assertSame('approved', $this->membership->leave(self::BAKERY)['was']);
        self::assertSame('approved', $this->vendors->applications($market, $id)[0]['outcome'], 'it was approved; leaving later does not change that');
    }

    public function testAWorkspaceIsOnOnePlatformAtATimeEvenWhenTwoRace(): void
    {
        $market = $this->open(self::MARKET);
        $other = $this->open(self::OTHER_MARKET);
        $this->vendor(self::BAKERY);
        self::assertSame('already_vendor', $this->refused(fn () => $this->membership->apply(self::OTHER_MARKET, self::BAKERY, self::AWSS))->extra['code']);
        self::assertSame([], $this->vendors->list($other)['data'], 'and nothing of it is left behind');

        // The database refuses it by itself, whatever the code above checked.
        try {
            $this->pdo->exec("INSERT INTO platform_vendors (platform_id, tenant_id, status) VALUES ({$other->id}, 2, 'applied')");
            self::fail('on two platforms');
        } catch (\PDOException $e) {
            self::assertTrue(InventoryDb::isUniqueViolation($e));
        }
        $this->membership->leave(self::BAKERY);
        self::assertSame($other->id, $this->membership->apply(self::OTHER_MARKET, self::BAKERY, self::AWSS)['platform_id']);
        self::assertSame(1, $this->vendors->counts($market)['left']);
    }

    public function testTheListIsSearchedFilteredAndPaged(): void
    {
        $market = $this->open(self::MARKET);
        $this->vendor(self::BAKERY);
        $this->membership->apply(self::MARKET, self::CAFE, self::AWSS);
        $names = fn (array $filter, int $limit = 50, int $offset = 0): array => array_column($this->vendors->list($market, $filter, $limit, $offset)['data'], 'name');
        self::assertSame(['Example Café', 'Example Bakery'], $names([]), 'who waits comes first');
        self::assertSame(['Example Bakery'], $names(['q' => '@Example-Bak']));
        self::assertSame([], $names(['q' => '%']), 'a sign is a letter, not a wildcard');
        self::assertSame(['Example Café'], $names(['status' => 'applied']));
        self::assertSame(['Example Bakery'], $names([], 1, 1));
        self::assertSame(2, $this->vendors->list($market, [], 1)['total']);
        self::assertSame('status', $this->refused(fn () => $this->vendors->list($market, ['status' => 'gone']))->extra['field']);
    }

    // ---- what the database holds by itself ----

    public function testAVendorCantBeOnAnotherPlatformsPlanNorAnApplicationOnAnothersRow(): void
    {
        $market = $this->open(self::MARKET);
        $other = $this->open(self::OTHER_MARKET);
        $theirs = $this->plans->create($other, ['key' => 'starter', 'name' => 'Starter'], self::AMRO);
        $ours = $this->plans->create($market, ['key' => 'starter', 'name' => 'Starter'], self::AMRO);
        $rule = $this->rules->set($other, PlatformRuleRegistry::COMMISSION, 900, self::AMRO)['id'];
        $vendor = $this->vendor(self::BAKERY);
        self::assertSame('plan_id', $this->refused(fn () => $this->vendors->update($market, $vendor['id'], ['plan_id' => $theirs['id']], self::AMRO))->extra['field']);
        foreach ([
            "UPDATE platform_vendors SET plan_id = {$theirs['id']} WHERE id = {$vendor['id']}",
            "UPDATE platform_vendors SET commission_rule_id = {$rule} WHERE id = {$vendor['id']}",
            "UPDATE platform_plans SET commission_rule_id = {$rule} WHERE id = {$ours['id']}",
            "INSERT INTO platform_applications (platform_id, tenant_id, platform_vendor_id) VALUES ({$other->id}, 2, {$vendor['id']})",
            "INSERT INTO platform_applications (platform_id, tenant_id, platform_vendor_id) VALUES ({$market->id}, 3, {$vendor['id']})",
        ] as $sql) {
            try {
                $this->pdo->exec($sql);
                self::fail($sql);
            } catch (\PDOException $e) {
                self::assertStringContainsStringIgnoringCase('foreign key', $e->getMessage());
            }
        }
    }

    public function testAPlatformKeepsItsOwner(): void
    {
        $this->open(self::MARKET);
        $this->pdo->exec('UPDATE platforms SET owner_tenant_id = owner_tenant_id WHERE owner_tenant_id = 1');
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/keeps its owner/');
        $this->pdo->exec('UPDATE platforms SET owner_tenant_id = 2 WHERE owner_tenant_id = 1');
    }

    public function testDeletingAWorkspaceTakesItsPlatformOrItsMembershipAlong(): void
    {
        $market = $this->open(self::MARKET);
        $other = $this->open(self::OTHER_MARKET);
        $plan = $this->plans->create($market, ['key' => 'pro', 'name' => 'Pro', 'commission_bp' => 800], self::AMRO);
        $food = $this->categories->create($market, ['key' => 'food', 'name' => 'Food']);
        $this->categories->create($market, ['key' => 'sweets', 'name' => 'Sweets', 'parent_id' => $food['id']]);
        $bakery = $this->vendor(self::BAKERY, ['plan_id' => $plan['id'], 'own_commission_bp' => 200]);
        $this->pdo->exec("INSERT INTO platform_subscriptions (platform_id, tenant_id, platform_vendor_id, plan_id) VALUES ({$market->id}, 2, {$bakery['id']}, {$plan['id']})");
        $this->vendor(self::CAFE);
        $this->rules->set($other, PlatformRuleRegistry::COMMISSION, 900, self::AMRO);

        $this->pdo->exec('DELETE FROM tenants WHERE id = 3');
        self::assertSame(['Example Bakery'], array_column($this->vendors->list($market)['data'], 'name'));
        $this->pdo->exec('DELETE FROM tenants WHERE id = 1');
        foreach (['platforms' => 1, 'platform_rules' => 1, 'platform_plans' => 0, 'platform_categories' => 0, 'platform_vendors' => 0, 'platform_applications' => 0, 'platform_subscriptions' => 0] as $table => $left) {
            self::assertSame($left, (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $table);
        }
        self::assertSame(['current' => null, 'invitations' => [], 'last' => null], $this->membership->of(self::BAKERY));
    }

    public function testTheMigrationRunsAgainAndComesBackOut(): void
    {
        require_once dirname(__DIR__, 3) . '/database/migrations/406_create_platforms.php';
        require_once dirname(__DIR__, 3) . '/database/migrations/413_create_platform_subscriptions.php';
        require_once dirname(__DIR__, 3) . '/database/migrations/434_create_platform_customers.php';
        $db = Database::withFactory(fn (): PDO => $this->pdo);
        CreatePlatforms::up($db);
        CreatePlatformSubscriptions::up($db);
        CreatePlatformCustomers::up($db);
        CreatePlatformCustomers::down($db);
        CreatePlatformSubscriptions::down($db);
        CreatePlatforms::down($db);
        self::assertFalse(SchemaInspector::tableExists($this->pdo, 'platforms'));
        self::assertFalse(SchemaInspector::tableExists($this->pdo, 'platform_rules'));
        if (SchemaInspector::driver($this->pdo) !== 'pgsql') {
            return; // SERIAL means nothing to SQLite; the test schema translates it.
        }
        CreatePlatforms::up($db);
        CreatePlatformSubscriptions::up($db);
        CreatePlatformCustomers::up($db);
        $this->open(self::MARKET);
        self::assertSame('approved', $this->vendor(self::BAKERY)['status']);
    }

    // ---- helpers ----

    /** Example Bakery joins Example Market, which is open. */
    private function joinAtOnce(): int
    {
        $applied = $this->membership->apply(self::MARKET, self::BAKERY, self::AWSS);
        self::assertTrue($applied['at_once']);
        self::assertTrue($this->membership->admit(self::MARKET, self::BAKERY, $applied['vendor_id'], $applied['application_id']));
        self::assertFalse($this->membership->admit(self::MARKET, self::BAKERY, $applied['vendor_id'], $applied['application_id']), 'once');

        return $applied['vendor_id'];
    }

    private function open(int $tenant, string $mode = 'approval'): OwnedPlatform
    {
        $this->platforms->create($tenant, ['name' => 'A market', 'join_mode' => $mode], self::AMRO);
        $platform = $this->platforms->owned($tenant);
        self::assertNotNull($platform);
        $this->platforms->update($platform, ['status' => 'live']);

        return $platform;
    }

    private function market(): OwnedPlatform
    {
        $platform = $this->platforms->owned(self::MARKET);
        self::assertNotNull($platform);

        return $platform;
    }

    private function offered(int $tenant, int $vendorId): string
    {
        $invitation = array_column($this->membership->of($tenant)['invitations'], null, 'id')[$vendorId] ?? null;
        self::assertIsArray($invitation);

        return (string) $invitation['terms'];
    }

    /**
     * An approved vendor of Example Market.
     *
     * @param array<string, mixed> $terms
     * @return array{id: int, status: string, own_commission_bp: ?int, commission_bp: int, plan: array{id: int, name: array<string, string>}|null}
     */
    private function vendor(int $tenant, array $terms = []): array
    {
        $applied = $this->membership->apply(self::MARKET, $tenant, self::AWSS);

        return $this->vendors->approve($this->market(), $applied['vendor_id'], $applied['application_id'], $terms, self::AMRO);
    }

    private function refused(\Closure $do): PlatformRejectedException
    {
        try {
            $do();
        } catch (PlatformRejectedException $e) {
            return $e;
        }
        self::fail('it was allowed');
    }

    private function scalar(string $sql): mixed
    {
        $found = $this->pdo->query($sql);
        self::assertNotFalse($found);

        return $found->fetchColumn();
    }

    /**
     * Which field was refused, and the code a screen words it by (#3480).
     *
     * @return array{?string, ?string}
     */
    private static function why(PlatformRejectedException $refused): array
    {
        return [$refused->extra['field'] ?? null, $refused->extra['code'] ?? null];
    }
}
