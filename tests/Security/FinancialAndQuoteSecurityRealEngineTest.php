<?php

declare(strict_types=1);

namespace Tests\Security;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\InvoiceQuoteConversion;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Sales\QuoteSnapshot;
use Whity\Sdk\Sales\QuoteSnapshotLine;

/**
 * Automated security regression tests for #2551 (InvoiceQuoteConversion RBAC & currency match).
 */
final class FinancialAndQuoteSecurityRealEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
    }

    /** #2551: InvoiceQuoteConversion must enforce invoices:write and refuse foreign-currency quotes. */
    public function testInvoiceQuoteConversionEnforcesPermissionAndCurrencyMatch(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Bakery', 'bakery')");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (11, 'Amro', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (41, 1, 'Cafe', true, false)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new AccountingDb($this->pdo);
        $hooks = new HookManager();
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $periods = new Periods($db, $books, $hooks);
        $ledger = new Ledger($db, $books, $periods, new SequenceCounters($this->pdo), $hooks);
        $taxes = new Taxes($db, $books);
        $invDb = new InventoryDb($this->pdo);
        $invWs = new InventoryWorkspace($invDb);
        $units = new UnitCatalog($invDb, $invWs);
        $items = new ItemService($invDb, $invWs, $units, static fn (int $t): string => 'JOD', null, $hooks);
        $invoices = new Invoices(
            $db, $books, $ledger, $taxes, $items, $units, new SequenceCounters($this->pdo),
            static fn (int $t): array => ['accounting.invoice_payment_terms_days' => '30'],
            $hooks, static fn () => null,
            static fn (): DateTimeImmutable => new DateTimeImmutable('2026-11-22'),
        );

        $roles = new class extends RoleChecker {
            public bool $allowInvoicesWrite = false;

            public function __construct()
            {
            }

            public function hasPermissionForProfile(
                int $profileId,
                string $permission,
                int $tenantId,
                ?string $resourceType = null,
                ?int $resourceId = null,
            ): bool {
                return $this->allowInvoicesWrite && $permission === CorePermissions::INVOICES_WRITE;
            }
        };

        $conversion = new InvoiceQuoteConversion($invoices, $units, static fn (): int => 1, $roles);
        $line = new QuoteSnapshotLine(1, null, null, 'Cake', '1', null, 5000, 0, 'exempt', 0, 5000);
        $jodQuote = new QuoteSnapshot(1, 'QUO-0001', 1, 41, 'Cafe', 'JOD', false, 5000, 0, 5000, '2026-12-22', '', '', [$line]);
        $usdQuote = new QuoteSnapshot(2, 'QUO-0002', 1, 41, 'Cafe', 'USD', false, 5000, 0, 5000, '2026-12-22', '', '', [$line]);

        // 1. Caller without invoices:write is refused
        self::assertFalse($conversion->canConvert($jodQuote, 11)->possible);
        try {
            $conversion->convert($jodQuote, 11);
            self::fail('Expected HookVetoException when lacking invoices:write');
        } catch (HookVetoException $e) {
            self::assertStringContainsString('permission', strtolower($e->reason()));
        }

        // 2. Caller WITH invoices:write still refused on USD quote against JOD books
        $roles->allowInvoicesWrite = true;
        self::assertFalse($conversion->canConvert($usdQuote, 11)->possible);
        try {
            $conversion->convert($usdQuote, 11);
            self::fail('Expected HookVetoException on currency mismatch');
        } catch (HookVetoException $e) {
            self::assertStringContainsString('USD', $e->reason());
        }

        // 3. Matching JOD quote + invoices:write succeeds
        self::assertTrue($conversion->canConvert($jodQuote, 11)->possible);
        $result = $conversion->convert($jodQuote, 11);
        self::assertGreaterThan(0, $result->id);
    }
}
