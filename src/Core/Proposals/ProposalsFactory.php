<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use PDO;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\FinancialReports;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\TimeLog\TimeLog;
use Whity\Database\SequenceCounters;

/**
 * Proposals for reading, where the web app's services are not wired (WHIT-1480):
 * the queue worker and the command line fill a document's fields from one.
 */
final class ProposalsFactory
{
    private function __construct()
    {
    }

    /**
     * What {@see ProposalsMonthlyJob} works with.
     *
     * @return array{0: InventoryDb, 1: Rates, 2: RateWorking, 3: Calibration}
     */
    public static function monthly(PDO $pdo, SettingsService $settings, ?HookManager $hooks): array
    {
        $db = new InventoryDb($pdo);
        $currency = static function (int $tenantId) use ($settings): string {
            $code = $settings->effective($tenantId)[SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? '';

            return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : 'USD';
        };
        $accounting = new AccountingDb($pdo);
        $books = new AccountingWorkspace($accounting, $currency);
        $financial = new FinancialReports($accounting, $books, new Periods($accounting, $books), new Receivables($accounting, $books));

        return [$db, new Rates($db, $hooks), new RateWorking($db, $financial->profitAndLoss(...)), new Calibration($db, new Catalog($db, $currency, $hooks), new TimeLog($db))];
    }

    public static function reader(PDO $pdo, SettingsService $settings): Proposals
    {
        $db = new InventoryDb($pdo);
        $workspace = new InventoryWorkspace($db);
        $units = new UnitCatalog($db, $workspace);
        $sequences = new SequenceCounters($pdo);
        $currency = static function (int $tenantId) use ($settings): string {
            $code = $settings->effective($tenantId)[SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? '';

            return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : 'USD';
        };
        $accounting = new AccountingDb($pdo);
        $taxes = new Taxes($accounting, new AccountingWorkspace($accounting, $currency));

        return new Proposals(
            $db,
            new Catalog($db, $currency),
            new PriceBook($db),
            new Rates($db),
            new Quotes($db, $workspace, new ItemService($db, $workspace, $units, $currency), $units, $sequences, new QuoteConversions(), static fn (int $tenantId): array => $settings->effective($tenantId), $currency),
            new Deals($db, new Pipelines($db), $sequences, $currency),
            $sequences,
            static fn (int $tenantId, string $category, string $date): int => (int) ($taxes->codeFor($tenantId, $category, 'output', $date)['rate_bp'] ?? 0),
        );
    }
}
