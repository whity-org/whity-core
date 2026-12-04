<?php

declare(strict_types=1);

namespace Tests\Integration\Catalogue;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\PromotionsContract;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CataloguePromotionsApiHandler;
use Whity\Core\Catalogue\HostPromotions;
use Whity\Core\Catalogue\Promotions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\BasketLine;
use Whity\Sdk\Promotions\Customer;
use Whity\Sdk\Promotions\PromotionCondition;
use Whity\Sdk\Promotions\PromotionRejected;
use Whity\Sdk\Promotions\Promotions as SdkPromotions;

/**
 * Coupons and offers on what a workspace sells, on a real database (WHIT-1520,
 * design section 45 §6.2): the SDK's promises, the routes, limits with many
 * people at once, and workspaces apart from each other.
 */
final class PromotionsRealEngineTest extends TestCase
{
    use PromotionsContract;

    private const NOW = '2027-01-10T12:00:00Z';

    private PDO $pdo;
    private Promotions $promotions;
    private CataloguePromotionsApiHandler $handler;
    /** @var list<PromotionCondition> */
    private array $conditions = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other', 'other')");
        $this->pdo->exec("INSERT INTO inv_units (id, tenant_id, code, name, names, decimals) VALUES (1, 1, 'pc', 'Piece', '{}', 0), (2, 2, 'pc', 'Piece', '{}', 0)");
        foreach ([1 => 1, 2 => 1, 3 => 2] as $id => $tenant) {
            $this->pdo->exec("INSERT INTO inv_items (id, tenant_id, name, names, base_unit_id) VALUES ({$id}, {$tenant}, 'Item {$id}', '{}', {$tenant})");
        }
        $this->pdo->exec("INSERT INTO cat_categories (id, tenant_id, name) VALUES (1, 1, 'Cakes'), (2, 2, 'Theirs')");
        $this->pdo->exec("INSERT INTO cat_listings (id, tenant_id, item_id, price_minor, currency, category_id) VALUES (1, 1, 1, 1000, 'USD', NULL), (2, 1, 2, 1000, 'USD', 1), (3, 2, 3, 1000, 'USD', 2)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->promotions = PromotionsFixture::service($this->pdo, self::NOW, fn (): array => $this->conditions);
        $this->handler = new CataloguePromotionsApiHandler($this->promotions);
        $this->enter(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testFromMakingOneToSeeingWhatItTookOff(): void
    {
        $made = self::ok(201, $this->handler->create(self::request('POST', [
            'kind' => 'code', 'name' => ['en' => 'Welcome', 'ar' => 'أهلاً'], 'code' => ' welcome10 ', 'percent_bp' => 1000,
            'category_ids' => [1], 'ends_at' => '2027-02-01T00:00:00+03:00', 'max_uses' => 1,
        ])))['data'];
        self::assertSame(
            ['WELCOME10', 'running', 'USD', [1], [], '2027-01-31T21:00:00Z', 0, 0, null],
            [$made['code'], $made['state'], $made['currency'], $made['category_ids'], $made['listing_ids'], $made['ends_at'], $made['used_count'], $made['discounted_minor'], $made['max_per_customer']]
        );
        $id = (string) $made['id'];

        $off = $this->promotions->discounts(1, new Basket('USD', [new BasketLine(2, 999, 1)], 0, 'WELCOME10'));
        $this->promotions->redeem(1, $off, 'order', 5, new Customer());
        $shown = self::ok(200, $this->handler->show(self::request('GET'), ['id' => $id]))['data'];
        self::assertSame(['used_up', 1, 100], [$shown['state'], $shown['used_count'], $shown['discounted_minor']]);

        $changed = self::ok(200, $this->handler->update(self::request('PATCH', ['percent_bp' => null, 'amount_minor' => 250, 'max_uses' => null, 'paused' => true]), ['id' => $id]))['data'];
        self::assertSame(['paused', 250, null, 'WELCOME10', 100], [$changed['state'], $changed['amount_minor'], $changed['percent_bp'], $changed['code'], $changed['discounted_minor']], 'what it took off stays');

        $list = self::ok(200, $this->handler->list(self::request('GET')));
        self::assertSame([1, 1], [count($list['data']), $list['pagination']['total']]);
        self::ok(200, $this->handler->delete(self::request('DELETE'), ['id' => $id]));
        self::assertSame(404, $this->handler->show(self::request('GET'), ['id' => $id])->getStatusCode());
        self::ok(201, $this->handler->create(self::request('POST', ['kind' => 'code', 'name' => 'Again', 'code' => 'WELCOME10', 'percent_bp' => 500])));
    }

    public function testWhatDoesntAddUpIsRefusedByItsField(): void
    {
        self::ok(201, $this->handler->create(self::request('POST', ['kind' => 'code', 'name' => 'One', 'code' => 'TAKEN', 'percent_bp' => 500])));
        $base = ['kind' => 'code', 'name' => 'Two', 'code' => 'FREE1', 'percent_bp' => 500];
        foreach ([
            'kind' => ['kind' => 'sponsored'], 'name' => ['name' => ''], 'percent_bp' => ['percent_bp' => 10_001], 'amount_minor' => ['percent_bp' => null, 'amount_minor' => 0],
            'starts_at' => ['starts_at' => '2027-01-10'], 'ends_at' => ['starts_at' => self::NOW, 'ends_at' => self::NOW], 'max_uses' => ['max_uses' => 0],
            'max_per_customer' => ['max_per_customer' => '1'], 'min_subtotal_minor' => ['min_subtotal_minor' => -1], 'conditions' => ['conditions' => ['loyalty.members']],
            'listing_ids' => ['listing_ids' => [3]], 'category_ids' => ['category_ids' => [2]], 'first_order' => ['first_order' => 'yes'], 'paused' => ['paused' => 'no'],
        ] as $field => $wrong) {
            self::assertRefused($field, $this->handler->create(self::request('POST', $wrong + $base)));
        }
        self::assertRefused('code', $this->handler->create(self::request('POST', ['code' => 'taken'] + $base)));
        self::assertRefused('code', $this->handler->create(self::request('POST', ['code' => null] + $base)));
        self::assertRefused('code', $this->handler->create(self::request('POST', ['code' => 'two words'] + $base)));
        self::assertRefused('code', $this->handler->create(self::request('POST', ['kind' => 'automatic'] + $base)));
        self::assertRefused('percent_bp', $this->handler->create(self::request('POST', ['amount_minor' => 5] + $base)));
        self::assertRefused('percent_bp', $this->handler->create(self::request('POST', ['percent_bp' => null] + $base)));
        self::assertRefused('percent_bp', $this->handler->create(self::request('POST', ['kind' => 'free_delivery'] + $base)));
    }

    public function testAConditionStaysChosenWhileItsPluginIsOff(): void
    {
        $members = $this->createStub(PromotionCondition::class);
        $members->method('key')->willReturn('loyalty.members');
        $members->method('label')->willReturn(['en' => 'Only for members', 'ar' => 'للأعضاء فقط']);
        $members->method('holds')->willReturn(true);
        $this->conditions = [$members];
        $id = $this->offer(['kind' => 'automatic', 'percent_bp' => 1000, 'conditions' => ['loyalty.members']]);
        self::assertSame('loyalty.members', self::ok(200, $this->handler->list(self::request('GET')))['conditions'][0]['key']);
        $basket = new Basket('USD', [new BasketLine(1, 1000)]);
        self::assertSame(100, $this->promotions->discounts(1, $basket)->totalMinor());

        $this->conditions = [];
        self::assertSame(0, $this->promotions->discounts(1, $basket)->totalMinor(), 'nobody gets it without its condition');
        $kept = self::ok(200, $this->handler->update(self::request('PATCH', ['name' => 'Renamed']), ['id' => (string) $id]))['data'];
        self::assertSame(['loyalty.members'], $kept['conditions']);
    }

    public function testAnotherWorkspaceSeesAndUsesNothing(): void
    {
        $id = $this->offer(['kind' => 'code', 'code' => 'OURS', 'percent_bp' => 1000]);
        $off = $this->promotions->discounts(1, new Basket('USD', [new BasketLine(1, 1000)], 0, 'OURS'));
        $this->promotions->redeem(1, $off, 'order', 5, new Customer());

        $this->enter(2);
        $params = ['id' => (string) $id];
        foreach ([
            $this->handler->show(self::request('GET'), $params),
            $this->handler->update(self::request('PATCH', ['paused' => true]), $params),
            $this->handler->delete(self::request('DELETE'), $params),
        ] as $response) {
            self::assertSame(404, $response->getStatusCode());
        }
        self::assertSame([], self::ok(200, $this->handler->list(self::request('GET')))['data']);
        $theirs = $this->promotions();
        self::assertSame(PromotionRejected::NOT_FOUND, $theirs->discounts(new Basket('USD', [new BasketLine(1, 1000)], 0, 'OURS'))->code?->reason);
        self::assertSame(0, $theirs->release('order', 5));
        try {
            $theirs->redeem($off, 'order', 6);
            self::fail('Another workspace used it.');
        } catch (PromotionRejected $e) {
            self::assertSame(PromotionRejected::NOT_FOUND, $e->reason);
        }
        self::ok(201, $this->handler->create(self::request('POST', ['kind' => 'code', 'name' => 'Same words', 'code' => 'OURS', 'percent_bp' => 500])));
        $this->enter(1);
        self::assertSame([1, 100], [self::ok(200, $this->handler->show(self::request('GET'), $params))['data']['used_count'], $off->totalMinor()]);

        TenantContext::reset();
        self::assertSame(403, $this->handler->list(self::request('GET'))->getStatusCode());
        $this->expectException(PromotionRejected::class);
        $this->promotions()->release('order', 5);
    }

    public function testAUseIsUndoneWithTheOrderItBelongsTo(): void
    {
        $this->offer(['kind' => 'automatic', 'percent_bp' => 1000, 'max_uses' => 1]);
        $off = $this->promotions->discounts(1, new Basket('USD', [new BasketLine(1, 1000)]));
        $this->pdo->beginTransaction();
        $this->promotions->redeem(1, $off, 'order', 5, new Customer());
        $this->pdo->rollBack();
        $this->promotions->redeem(1, $off, 'order', 6, new Customer());
        self::assertSame('6', (string) $this->scalar('SELECT subject_id FROM promo_redemptions WHERE tenant_id = 1'));
    }

    /** 12 people at once for 3 uses, each in a process of their own; then one person 6 times at once. */
    public function testOfManyAtOnceOnlyAsManyAsThereAreGetIt(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs separate Postgres connections.');
        }
        $this->offer(['kind' => 'code', 'code' => 'THREE', 'percent_bp' => 1000, 'max_uses' => 3]);
        $this->offer(['kind' => 'code', 'code' => 'EACH', 'percent_bp' => 1000, 'max_per_customer' => 1]);

        $outcomes = array_count_values($this->race('THREE', range(1, 12), true));
        self::assertSame(['used' => 3, 'used_up' => 9], [...['used' => 0, 'used_up' => 0], ...$outcomes]);
        $outcomes = array_count_values($this->race('EACH', range(21, 26), false));
        self::assertSame(['used' => 1, 'already_used' => 5], [...['used' => 0, 'already_used' => 0], ...$outcomes]);
        self::assertSame(4, $this->scalar('SELECT COUNT(*) FROM promo_redemptions WHERE tenant_id = 1 AND voided_at IS NULL'));
    }

    /**
     * @param list<int> $orders
     * @return list<string>
     */
    private function race(string $code, array $orders, bool $differentPeople): array
    {
        $base = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN'));
        $dsn = preg_replace('/dbname=[^;]+/', 'dbname=' . $this->scalar('SELECT current_database()'), $base) ?? $base;
        $user = (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity');
        $password = (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev');
        $procs = $pipes = $outcomes = [];
        foreach ($orders as $i => $order) {
            $person = 'guest' . ($differentPeople ? $order : 0) . '@example.com';
            $procs[$i] = proc_open(
                [PHP_BINARY, __DIR__ . '/fixtures/redeem-once.php', $dsn, $user, $password, (string) $this->scalar('SELECT current_schema()'), self::NOW, $code, (string) $order, $person],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$i],
            );
        }
        foreach ($procs as $i => $proc) {
            $outcomes[] = trim((string) stream_get_contents($pipes[$i][1])) . trim((string) stream_get_contents($pipes[$i][2]));
            if (is_resource($proc)) {
                proc_close($proc);
            }
        }

        return $outcomes;
    }

    private function promotions(): SdkPromotions
    {
        return new HostPromotions($this->promotions);
    }

    private function menu(): array
    {
        return [1, 2, 1];
    }

    private function offer(array $fields): int
    {
        return (int) $this->promotions->create(1, $fields + ['name' => 'Offer'], null)['id'];
    }

    private function enter(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
    }

    /** @param array<string, mixed>|null $body */
    private static function request(string $method, ?array $body = null): Request
    {
        return new Request($method, '/api/catalogue/promotions', ['content-type' => 'application/json'], $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private static function ok(int $status, Response $response): array
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function assertRefused(string $field, Response $response): void
    {
        self::assertSame([422, $field], [$response->getStatusCode(), self::ok(422, $response)['details']['field'] ?? $response->getBody()]);
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
