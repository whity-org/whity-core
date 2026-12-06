<?php

declare(strict_types=1);

namespace Tests\Core\Calendar;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Calendar\CustomerPrices;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * WHIT-1535 (owner, 6 Dec 2026): a workspace chooses how its prices show to
 * customers. "Prices plus tax" (the default) shows $28.00 plus tax and the
 * invoice adds the tax; "Prices include tax" shows $32.48. Display only: the
 * split is the invoice's own, from the same tax code and setting.
 */
final class CustomerPricesTest extends TestCase
{
    private const TENANT = 7;

    private PDO $pdo;
    private TenantSettingsRepository $store;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->store = new TenantSettingsRepository($this->pdo);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (7, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO calendar_services (id, tenant_id, name, duration_minutes, price_minor, currency) VALUES (31, 7, '{\"en\":\"Haircut\"}', 30, 2800, 'USD')");
    }

    private function taxCode(string $category, int $rateBp, string $code = 'S16'): void
    {
        $stmt = $this->pdo->prepare("INSERT INTO acc_tax_codes (tenant_id, code, name, direction, rate_bp, category) VALUES (7, :code, :code, 'output', :rate, :cat)");
        $stmt->execute([':code' => $code, ':rate' => $rateBp, ':cat' => $category]);
    }

    private function prices(): CustomerPrices
    {
        return new CustomerPrices($this->pdo, static fn (): string => '2026-12-06');
    }

    public function testPlusTaxIsTheDefaultAndShowsThePriceBeforeTax(): void
    {
        $this->taxCode('standard', 1600);

        self::assertSame(CustomerPrices::PLUS_TAX, $this->prices()->mode(self::TENANT));
        self::assertSame(['price_shown_minor' => 2800, 'price_tax' => 'plus'], $this->prices()->show(self::TENANT, 31, 2800));
    }

    public function testIncludeTaxShowsWhatTheInvoiceWillCharge(): void
    {
        $this->taxCode('standard', 1600);
        $this->store->set(self::TENANT, 'accounting.customer_prices', 'include_tax');

        self::assertSame(['price_shown_minor' => 3248, 'price_tax' => 'included'], $this->prices()->show(self::TENANT, 31, 2800));
    }

    public function testWhenInvoicePricesIncludeTaxTheStoredPriceAlreadyHasIt(): void
    {
        $this->taxCode('standard', 1600);
        $this->store->set(self::TENANT, 'accounting.prices_include_tax', 'true');

        // Plus tax: the part before tax, as the invoice would split it.
        self::assertSame(['price_shown_minor' => 2800, 'price_tax' => 'plus'], $this->prices()->show(self::TENANT, 31, 3248));

        $this->store->set(self::TENANT, 'accounting.customer_prices', 'include_tax');
        self::assertSame(['price_shown_minor' => 3248, 'price_tax' => 'included'], $this->prices()->show(self::TENANT, 31, 3248));
    }

    public function testNoTaxCodeOrNoPriceSaysNothingAboutTax(): void
    {
        self::assertSame(['price_shown_minor' => 2800, 'price_tax' => null], $this->prices()->show(self::TENANT, 31, 2800), 'accounting not set up');
        $codes = $this->pdo->query('SELECT COUNT(*) FROM acc_tax_codes');
        self::assertNotFalse($codes);
        self::assertSame(0, (int) $codes->fetchColumn(), 'it never sets accounting up');

        $this->taxCode('standard', 1600);
        self::assertSame(['price_shown_minor' => null, 'price_tax' => null], $this->prices()->show(self::TENANT, 31, null));
        self::assertSame(['price_shown_minor' => 0, 'price_tax' => null], $this->prices()->show(self::TENANT, 31, 0));
    }

    public function testTheServicesItemDecidesTheRate(): void
    {
        $this->taxCode('standard', 1600);
        $this->taxCode('exempt', 0, 'Z0');
        $this->pdo->exec("INSERT INTO inv_units (id, tenant_id, code, name) VALUES (5, 7, 'ea', 'Each')");
        $this->pdo->exec("INSERT INTO inv_items (id, tenant_id, name, kind, base_unit_id, tax_category) VALUES (9, 7, 'Haircut', 'service', 5, 'exempt')");
        $this->pdo->exec('UPDATE calendar_services SET item_id = 9 WHERE id = 31');

        self::assertSame(['price_shown_minor' => 2800, 'price_tax' => null], $this->prices()->show(self::TENANT, 31, 2800));
    }

    public function testABookingOfSeveralServicesAddsUpEachPart(): void
    {
        $this->taxCode('standard', 1600);
        $this->store->set(self::TENANT, 'accounting.customer_prices', 'include_tax');

        $total = $this->prices()->showTotal(self::TENANT, 31, 3800, [
            ['service_id' => 31, 'price_minor' => 2800],
            ['service_id' => 31, 'price_minor' => 1000],
        ]);
        self::assertSame(['price_shown_minor' => 3248 + 1160, 'price_tax' => 'included'], $total);
    }
}
