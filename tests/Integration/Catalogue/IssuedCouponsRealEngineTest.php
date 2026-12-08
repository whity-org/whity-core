<?php

declare(strict_types=1);

namespace Tests\Integration\Catalogue;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CouponIssuerContract;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CataloguePromotionsApiHandler;
use Whity\Api\IssuedCouponsApiHandler;
use Whity\Core\Catalogue\HostCouponIssuer;
use Whity\Core\Catalogue\HostPromotions;
use Whity\Core\Catalogue\IssuedCoupons;
use Whity\Core\Catalogue\Promotions;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\BasketLine;
use Whity\Sdk\Promotions\CouponIssuer;
use Whity\Sdk\Promotions\Customer;
use Whity\Sdk\Promotions\NewCoupon;
use Whity\Sdk\Promotions\PromotionRejected;
use Whity\Sdk\Promotions\Promotions as SdkPromotions;

/**
 * Coupons given to one customer, on a real database (WHIT-1552, SDK 1.203):
 * the SDK's promises, the routes that read them, and workspaces apart.
 *
 * Example Bakery (1): Amro (7) is a member, Ahmad (8) a contact who signed
 * in. Other (2): Emad (9). Nobody (99) is anybody's.
 */
final class IssuedCouponsRealEngineTest extends TestCase
{
    use CouponIssuerContract;

    private const NOW = '2027-01-10T12:00:00Z';

    private PDO $pdo;
    private Promotions $promotions;
    private IssuedCoupons $issued;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other', 'other')");
        foreach ([7 => 'Amro Saleh', 8 => 'Ahmad Khalil', 9 => 'Emad Nasser', 99 => 'Ibrahim Mansour'] as $id => $name) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, '{$name}', 'x', FALSE, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
        }
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'customer', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (7, 1, 901, 'active', 'member', CURRENT_TIMESTAMP), (9, 2, 901, 'active', 'customer', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier, profile_id) VALUES (61, 1, 'Ahmad Khalil', TRUE, FALSE, 8)");
        $this->pdo->exec("INSERT INTO inv_units (id, tenant_id, code, name, names, decimals) VALUES (1, 1, 'pc', 'Piece', '{}', 0), (2, 2, 'pc', 'Piece', '{}', 0)");
        $this->pdo->exec("INSERT INTO inv_items (id, tenant_id, name, names, base_unit_id) VALUES (1, 1, 'Bread', '{}', 1), (2, 2, 'Theirs', '{}', 2)");
        $this->pdo->exec("INSERT INTO cat_listings (id, tenant_id, item_id, price_minor, currency) VALUES (1, 1, 1, 1000, 'USD'), (2, 2, 2, 1000, 'USD')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->promotions = PromotionsFixture::service($this->pdo, self::NOW);
        $this->issued = new IssuedCoupons(new InventoryDb($this->pdo), static fn (int $tenantId): string => 'USD', static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::NOW));
        $this->enter(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function coupons(): CouponIssuer
    {
        return new HostCouponIssuer($this->issued);
    }

    private function promotions(): SdkPromotions
    {
        return new HostPromotions($this->promotions);
    }

    private function listing(): int
    {
        return 1;
    }

    public function testTwoWorkspacesNeverSeeEachOthersCoupons(): void
    {
        $ours = $this->coupons()->issue(self::newCoupon(1));
        $this->enter(2);
        self::assertNull($this->coupons()->find('referrals.attribution', 1));
        self::assertNull($this->coupons()->revoke('referrals.attribution', 1));
        $theirs = $this->coupons()->issue(self::newCoupon(1, 3000, profileId: 9));
        self::assertNotSame($ours->id, $theirs->id, 'the same source in another workspace is another coupon');
        $off = $this->promotions()->discounts(new Basket('USD', [new BasketLine(2, 1000)], 0, $ours->code, new Customer(7)));
        self::assertSame(PromotionRejected::NOT_FOUND, $off->code?->reason, 'our code means nothing there');
        try {
            $this->coupons()->issue(self::newCoupon(2, profileId: 7));
            self::fail('a member of Example Bakery is nobody at Other');
        } catch (PromotionRejected $e) {
            self::assertSame(PromotionRejected::NOT_A_CUSTOMER, $e->reason);
        }

        $this->enter(1);
        self::assertNull($this->coupons()->find('referrals.attribution', 2));
        self::assertSame([$ours->id, 1000], [$this->coupons()->find('referrals.attribution', 1)?->id, $this->coupons()->find('referrals.attribution', 1)?->percentBp]);
    }

    public function testAContactWhoSignedInCanBeGivenOne(): void
    {
        $coupon = $this->coupons()->issue(new NewCoupon(8, 'support.apology', 3, ['en' => 'Sorry'], amountMinor: 250));

        self::assertSame([8, 250, 'USD'], [$coupon->profileId, $coupon->amountMinor, $coupon->currency]);
        self::assertSame(250, $this->promotions()->discounts(new Basket('USD', [new BasketLine(1, 1000)], 0, $coupon->code, new Customer(8)))->goods?->amountMinor);
    }

    public function testAWorkspaceIsNeeded(): void
    {
        TenantContext::reset();
        try {
            $this->coupons()->issue(self::newCoupon(1));
            self::fail('issued with no workspace');
        } catch (PromotionRejected $e) {
            self::assertSame(PromotionRejected::NO_WORKSPACE, $e->reason);
        }
    }

    public function testAnEndInThePastIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->coupons()->issue(self::newCoupon(1, expires: '2027-01-10T12:00:00Z'));
    }

    public function testTheRoutesSayWhoHasWhichAndTheCouponsListDoesNot(): void
    {
        $friend = $this->coupons()->issue(self::newCoupon(1));
        $sorry = $this->coupons()->issue(new NewCoupon(8, 'support.apology', 3, ['en' => 'Sorry'], amountMinor: 250));
        $this->coupons()->revoke('support.apology', 3);
        $handler = new IssuedCouponsApiHandler($this->issued);

        $all = self::ok(200, $handler->list(self::request()))['data'];
        self::assertSame([[$sorry->id, 'Ahmad Khalil', 'revoked'], [$friend->id, 'Amro Saleh', 'live']], array_map(static fn (array $c): array => [$c['id'], $c['profile']['name'], $c['state']], $all));
        self::assertSame([$friend->id], array_column(self::ok(200, $handler->list(self::request('?state=live')))['data'], 'id'));
        self::assertSame([$sorry->id], array_column(self::ok(200, $handler->list(self::request('?profile_id=8')))['data'], 'id'));
        self::assertSame([$friend->id], array_column(self::ok(200, $handler->list(self::request('?source_type=referrals.attribution')))['data'], 'id'));
        foreach (['?state=gone', '?profile_id=me', '?source_type=Not%20A%20Type'] as $wrong) {
            self::assertSame(422, $handler->list(self::request($wrong))->getStatusCode(), $wrong);
        }
        $one = self::ok(200, $handler->show(self::request(), ['id' => (string) $friend->id]))['data'];
        self::assertSame([$friend->code, 'referrals.attribution', 1, true, 0], [$one['code'], $one['source_type'], $one['source_id'], $one['single_use'], $one['used_count']]);

        $made = self::ok(201, (new CataloguePromotionsApiHandler($this->promotions))->create(new Request('POST', '/api/catalogue/promotions', ['content-type' => 'application/json'], (string) json_encode(['kind' => 'code', 'name' => 'Welcome', 'code' => 'WELCOME', 'percent_bp' => 500]))))['data'];
        self::assertSame([$made['id']], array_column(self::ok(200, (new CataloguePromotionsApiHandler($this->promotions))->list(self::request()))['data'], 'id'), 'given coupons are not in the list of coupons and offers');
        self::assertSame(404, $handler->show(self::request(), ['id' => (string) $made['id']])->getStatusCode(), 'a coupon for everybody is not a given one');

        $this->enter(2);
        self::assertSame(404, $handler->show(self::request(), ['id' => (string) $friend->id])->getStatusCode());
        self::assertSame([], self::ok(200, $handler->list(self::request()))['data']);
    }

    public function testTheDatabaseItselfRefusesASecondCouponForOneSource(): void
    {
        $this->coupons()->issue(self::newCoupon(5));
        $this->coupons()->revoke('referrals.attribution', 5);
        $inserted = $this->pdo->exec("INSERT INTO promo_rules (tenant_id, kind, name, names, code, percent_bp, currency, issued_to_profile_id, source_type, source_id)
                          VALUES (1, 'code', 'Second', '{}', 'FRIEND-SECOND00', 1000, 'USD', 7, 'referrals.attribution', 5) ON CONFLICT DO NOTHING");
        self::assertSame(0, $inserted, 'so two issues racing for one source make one, even after a revoke');
    }

    private function enter(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
    }

    private static function request(string $query = ''): Request
    {
        $_GET = [];

        return new Request('GET', '/api/catalogue/promotions/issued' . $query, [], '');
    }

    /** @return array<string, mixed> */
    private static function ok(int $status, Response $response): array
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
