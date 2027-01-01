<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AccountingApiHandler;
use Whity\Api\AccountingReportsApiHandler;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingReports;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\BooksClosing;
use Whity\Core\Accounting\ChartOfAccounts;
use Whity\Core\Accounting\FinancialReports;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\ManualEntries;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;
use Whity\OpenAPI\AccountingApiSchemas;

/**
 * The accounting routes of phase A1 (WHIT-1318): that each declares the
 * permission design section 32 §9.1 says and is registered with it, a manual
 * entry from draft to the trial balance, the refusals people see, and that
 * another workspace's ids answer 404.
 */
final class AccountingApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private AccountingApiHandler $handler;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $db = new AccountingDb($this->pdo);
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $periods = new Periods($db, $books);
        $ledger = new Ledger($db, $books, $periods, new SequenceCounters($this->pdo));
        $this->handler = new AccountingApiHandler(
            $books,
            new ChartOfAccounts($db, $books),
            $ledger,
            new ManualEntries($db, $books, $ledger),
            $periods,
            new AccountingReports($db, $books, $periods),
            new BranchAccess($this->pdo, static fn (): array => [null]),
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testEveryRouteDeclaresTheDesignsPermission(): void
    {
        $byRoute = [];
        foreach (AccountingApiSchemas::routes() as $route) {
            if (self::isInvoiceRoute($route['path']) || self::isPaymentRoute($route['path']) || self::isBillRoute($route['path']) || self::isExpenseRoute($route['path']) || self::isStockRoute($route['path']) || self::isReportRoute($route['path'])) {
                continue;
            }
            $byRoute[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
        }
        self::assertCount(22, $byRoute);
        $constants = [
            'accounting:read' => 'ACCOUNTING_READ',
            'accounting:post' => 'ACCOUNTING_POST',
            'accounting:close' => 'ACCOUNTING_CLOSE',
            'accounting:settings' => 'ACCOUNTING_SETTINGS',
        ];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach ($byRoute as $route => $permission) {
            // Design 32 §9.1: reading is accounting:read; entries are :post;
            // months are :close; the chart is :settings.
            $expected = match (true) {
                str_starts_with($route, 'GET ') => 'accounting:read',
                str_contains($route, '/periods/') => 'accounting:close',
                str_contains($route, '/accounts') => 'accounting:settings',
                default => 'accounting:post',
            };
            self::assertSame($expected, $permission, $route);
            [$method, $path] = explode(' ', $route, 2);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $method . '\',\s+\'' . preg_quote($path, '#') . '\',\s+\[\$accounting(Reports)?Handler, \'\w+\'\],\s+null, null, CorePermissions::' . $constants[$expected] . '\);#',
                $index,
                $route . ' is registered with its permission'
            );
        }
    }

    public function testEveryInvoiceRouteDeclaresTheDesignsPermission(): void
    {
        $byRoute = [];
        foreach (AccountingApiSchemas::routes() as $route) {
            if (self::isInvoiceRoute($route['path'])) {
                $byRoute[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
            }
        }
        self::assertCount(18, $byRoute);
        $constants = ['invoices:read' => 'INVOICES_READ', 'invoices:write' => 'INVOICES_WRITE', 'accounting:settings' => 'ACCOUNTING_SETTINGS'];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach ($byRoute as $route => $permission) {
            // Design 32 §9.1: reading invoices is invoices:read, changing them
            // invoices:write, and the invoice settings accounting:settings.
            $expected = match (true) {
                // Counting a code's items is a step of archiving it (WHIT-2334).
                str_ends_with($route, '/tax-codes/{id:\d+}/items') => 'accounting:settings',
                str_starts_with($route, 'GET ') => 'invoices:read',
                // Printing makes a copy to read; sending is a change (WHIT-1542).
                str_ends_with($route, '/print') => 'invoices:read',
                str_contains($route, '/invoice-settings'), str_contains($route, '/tax-codes') => 'accounting:settings',
                default => 'invoices:write',
            };
            self::assertSame($expected, $permission, $route);
            [$method, $path] = explode(' ', $route, 2);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $method . '\',\s+\'' . preg_quote($path, '#') . '\',\s+\[\$accountingInvoice(?:s|Papers)Handler, \'\w+\'\],\s+null, null, CorePermissions::' . $constants[$expected] . '\);#',
                $index,
                $route . ' is registered with its permission'
            );
        }
    }

    public function testEveryPaymentRouteDeclaresTheDesignsPermission(): void
    {
        $byRoute = [];
        foreach (AccountingApiSchemas::routes() as $route) {
            if (self::isPaymentRoute($route['path'])) {
                $byRoute[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
            }
        }
        self::assertCount(9, $byRoute);
        $constants = ['payments:read' => 'PAYMENTS_READ', 'payments:write' => 'PAYMENTS_WRITE', 'invoices:read' => 'INVOICES_READ'];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach ($byRoute as $route => $permission) {
            // Design 32 §9.1: payments are payments:read and :write; what
            // customers owe reads like their invoices.
            $expected = match (true) {
                str_contains($route, '/aged-receivables'), str_contains($route, '/customers/') => 'invoices:read',
                str_starts_with($route, 'GET ') => 'payments:read',
                default => 'payments:write',
            };
            self::assertSame($expected, $permission, $route);
            [$method, $path] = explode(' ', $route, 2);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $method . '\',\s+\'' . preg_quote($path, '#') . '\',\s+\[\$accountingPaymentsHandler, \'\w+\'\],\s+null, null, CorePermissions::' . $constants[$expected] . '\);#',
                $index,
                $route . ' is registered with its permission'
            );
        }
    }

    public function testEveryBillRouteDeclaresTheDesignsPermission(): void
    {
        $byRoute = [];
        foreach (AccountingApiSchemas::routes() as $route) {
            if (self::isBillRoute($route['path'])) {
                $byRoute[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
            }
        }
        self::assertCount(12, $byRoute);
        $constants = ['bills:read' => 'BILLS_READ', 'bills:write' => 'BILLS_WRITE', 'payments:write' => 'PAYMENTS_WRITE', 'accounting:settings' => 'ACCOUNTING_SETTINGS'];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach ($byRoute as $route => $permission) {
            // Design 32 §9.1: bills are bills:read and :write, paying is
            // payments:write, the bill route is a setting.
            $expected = match (true) {
                str_contains($route, '/payments-made') => 'payments:write',
                str_contains($route, '/bill-settings') && str_starts_with($route, 'PATCH') => 'accounting:settings',
                str_starts_with($route, 'GET ') => 'bills:read',
                default => 'bills:write',
            };
            self::assertSame($expected, $permission, $route);
            [$method, $path] = explode(' ', $route, 2);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $method . '\',\s+\'' . preg_quote($path, '#') . '\',\s+\[\$accountingBillsHandler, \'\w+\'\],\s+null, null, CorePermissions::' . $constants[$expected] . '\);#',
                $index,
                $route . ' is registered with its permission'
            );
        }
    }

    public function testEveryExpenseRouteDeclaresItsPermission(): void
    {
        $byRoute = [];
        foreach (AccountingApiSchemas::routes() as $route) {
            if (self::isExpenseRoute($route['path'])) {
                $byRoute[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
            }
        }
        self::assertCount(6, $byRoute);
        $constants = ['expenses:submit' => 'EXPENSES_SUBMIT', 'payments:read' => 'PAYMENTS_READ', 'payments:write' => 'PAYMENTS_WRITE'];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach ($byRoute as $route => $permission) {
            // A person files and reads their own claims; paying back and
            // petty cash move money.
            $expected = match (true) {
                str_contains($route, '/reimburse'), $route === 'POST /api/accounting/petty-cash/spends' => 'payments:write',
                str_contains($route, '/petty-cash') => 'payments:read',
                default => 'expenses:submit',
            };
            self::assertSame($expected, $permission, $route);
            [$method, $path] = explode(' ', $route, 2);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $method . '\',\s+\'' . preg_quote($path, '#') . '\',\s+\[\$accountingExpensesHandler, \'\w+\'\],\s+null, null, CorePermissions::' . $constants[$expected] . '\);#',
                $index,
                $route . ' is registered with its permission'
            );
        }
    }

    public function testEveryStockRouteDeclaresItsPermission(): void
    {
        $byRoute = [];
        foreach (AccountingApiSchemas::routes() as $route) {
            if (self::isStockRoute($route['path'])) {
                $byRoute[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
            }
        }
        self::assertCount(5, $byRoute);
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach ($byRoute as $route => $permission) {
            $expected = str_starts_with($route, 'GET ') ? 'accounting:read' : 'accounting:settings';
            self::assertSame($expected, $permission, $route);
            [$method, $path] = explode(' ', $route, 2);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $method . '\',\s+\'' . preg_quote($path, '#') . '\',\s+\[\$accountingStockHandler, \'\w+\'\],\s+null, null, CorePermissions::' . ($expected === 'accounting:read' ? 'ACCOUNTING_READ' : 'ACCOUNTING_SETTINGS') . '\);#',
                $index,
                $route . ' is registered with its permission'
            );
        }
    }

    /**
     * A5 (design 32 §9.1): reports, the checklists and the export read with
     * accounting:read; closing a year is accounting:close.
     */
    public function testEveryReportRouteDeclaresItsPermission(): void
    {
        $byRoute = [];
        foreach (AccountingApiSchemas::routes() as $route) {
            if (self::isReportRoute($route['path'])) {
                $byRoute[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
            }
        }
        self::assertCount(12, $byRoute);
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach ($byRoute as $route => $permission) {
            $expected = str_starts_with($route, 'GET ') ? 'accounting:read' : 'accounting:close';
            self::assertSame($expected, $permission, $route);
            [$method, $path] = explode(' ', $route, 2);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $method . '\',\s+\'' . preg_quote($path, '#') . '\',\s+\[\$accountingReportsHandler, \'\w+\'\],\s+null, null, CorePermissions::' . ($expected === 'accounting:read' ? 'ACCOUNTING_READ' : 'ACCOUNTING_CLOSE') . '\);#',
                $index,
                $route . ' is registered with its permission'
            );
        }
    }

    public function testAManualEntryFromDraftToTheTrialBalance(): void
    {
        TenantContext::setTenantId(1);
        $books = $this->call('showBooks', 'GET', '/api/accounting/books');
        self::assertSame('JOD', $books['body']['data']['base_currency']);

        $accounts = array_column($this->call('listAccounts', 'GET', '/api/accounting/accounts')['body']['data'], 'id', 'code');
        $draft = $this->call('createManualEntry', 'POST', '/api/accounting/manual-entries', [
            'date' => gmdate('Y-m-d'),
            'memo' => 'Rent for the shop',
            'lines' => [['account_id' => $accounts['6200'], 'debit' => '350'], ['account_id' => $accounts['1110'], 'credit' => '350.000']],
        ]);
        self::assertSame(201, $draft['status']);
        self::assertTrue($draft['body']['data']['balanced']);

        $posted = $this->call('postManualEntry', 'POST', '/api/accounting/manual-entries/x/post', null, ['id' => (string) $draft['body']['data']['id']]);
        self::assertSame('posted', $posted['body']['data']['status']);
        $again = $this->call('postManualEntry', 'POST', '/api/accounting/manual-entries/x/post', null, ['id' => (string) $draft['body']['data']['id']]);
        self::assertSame(409, $again['status'], 'posted once');

        $tb = $this->call('trialBalance', 'GET', '/api/accounting/reports/trial-balance');
        self::assertTrue($tb['body']['data']['balanced']);
        self::assertSame(350000, $tb['body']['data']['totals']['debit_minor']);

        $entryId = (string) $posted['body']['data']['entry_id'];
        $reversed = $this->call('reverseEntry', 'POST', '/api/accounting/entries/x/reverse', ['note' => 'Wrong month'], ['id' => $entryId]);
        self::assertSame(201, $reversed['status']);
        self::assertSame('Wrong month', $reversed['body']['data']['memo']);

        $refused = $this->call('createManualEntry', 'POST', '/api/accounting/manual-entries', [
            'date' => gmdate('Y-m-d'),
            'lines' => [['account_id' => $accounts['6200'], 'debit' => '1.0005'], ['account_id' => $accounts['1110'], 'credit' => '1']],
        ]);
        self::assertSame(422, $refused['status'], 'more decimals than dinars have');
        self::assertSame('lines[0].debit', $refused['body']['details']['field'] ?? null);

        $noReason = $this->call('reopenPeriod', 'POST', '/api/accounting/periods/x/reopen', ['reason' => ''], ['id' => '1']);
        self::assertSame(422, $noReason['status']);

        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame(404, $this->call('showEntry', 'GET', '/api/accounting/entries/x', null, ['id' => $entryId])['status']);
        self::assertSame(404, $this->call('showAccount', 'GET', '/api/accounting/accounts/x', null, ['id' => (string) $accounts['6200']])['status']);
    }

    /**
     * WHIT-1462: reopening a closed year is for owners only, on top of
     * accounting:close, and needs a reason.
     */
    public function testOnlyAnOwnerReopensAClosedYear(): void
    {
        TenantContext::setTenantId(1);
        $db = new AccountingDb($this->pdo);
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $periods = new Periods($db, $books);
        $ledger = new Ledger($db, $books, $periods, new SequenceCounters($this->pdo));
        $reports = new AccountingReports($db, $books, $periods);
        $closing = new BooksClosing($db, $books, $periods, $ledger, $reports);
        $financial = new FinancialReports($db, $books, $periods, new Receivables($db, $books));
        $handler = fn (bool $owner): AccountingReportsApiHandler => new AccountingReportsApiHandler(
            $financial,
            $closing,
            $reports,
            $db,
            $books,
            new BranchAccess($this->pdo, static fn (): array => [null]),
            static fn (int $tenantId, int $profileId): bool => $owner && $tenantId === 1 && $profileId === 11,
        );
        $books->ensure(1);
        $periods->periodFor(1, gmdate('Y-m-d'));
        $year = $closing->years(1)[0];
        $closing->closeYear(1, $year['id'], 11, '2099-01-01');

        $call = static function (AccountingReportsApiHandler $h, array $body) use ($year): array {
            $request = new Request('POST', '/api/accounting/years/x/reopen', ['Content-Type' => 'application/json'], (string) json_encode($body));
            $request->user = (object) ['profile_id' => 11];
            $response = $h->reopenYear($request, ['id' => (string) $year['id']]);
            $decoded = json_decode($response->getBody(), true);

            return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
        };

        $notOwner = $call($handler(false), ['reason' => 'Correction']);
        self::assertSame(403, $notOwner['status'], 'accounting:close alone does not reopen a year');
        self::assertSame('closed', $closing->years(1)[0]['status']);

        self::assertSame(422, $call($handler(true), ['reason' => ''])['status']);
        $done = $call($handler(true), ['reason' => 'Correction']);
        self::assertSame(200, $done['status']);
        self::assertSame('open', $done['body']['data']['status']);
    }

    /**
     * WHIT-2146: accounting:read opens the Overview, but the invoices and the
     * bills it names need their own permission, and an app's token its scope.
     */
    public function testTheOverviewNamesInvoicesAndBillsOnlyToWhoMayReadThem(): void
    {
        TenantContext::setTenantId(1);
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (41, 1, 'Example Cafe', true, true)");
        $this->pdo->exec(
            "INSERT INTO acc_invoices (tenant_id, kind, number, contact_id, issue_date, due_date, status, currency, total_minor, issued_at) VALUES
             (1, 'sale', 'INV-1', 41, '2025-06-01', '2025-07-01', 'issued', 'JOD', 1000, '2025-06-01 09:00:00'),
             (1, 'purchase', 'BILL-1', 41, '2025-06-01', '2025-07-01', 'issued', 'JOD', 2000, '2025-06-01 09:00:00')"
        );
        $db = new AccountingDb($this->pdo);
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $periods = new Periods($db, $books);
        $reports = new AccountingReports($db, $books, $periods);
        $closing = new BooksClosing($db, $books, $periods, new Ledger($db, $books, $periods, new SequenceCounters($this->pdo)), $reports);
        $financial = new FinancialReports($db, $books, $periods, new Receivables($db, $books));
        $everyone = new BranchAccess($this->pdo, static fn (): array => [null]);
        $overview = static function (?array $holds, array $user = []) use ($financial, $closing, $reports, $db, $books, $everyone): array {
            $handler = new AccountingReportsApiHandler(
                $financial,
                $closing,
                $reports,
                $db,
                $books,
                $everyone,
                null,
                $holds === null ? null : static fn (int $tenantId, int $profileId, string $permission): bool => $tenantId === 1 && $profileId === 11 && in_array($permission, $holds, true),
            );
            $request = new Request('GET', '/api/accounting/overview', [], '');
            $request->user = (object) ($user + ['profile_id' => 11]);
            $response = $handler->overview($request);
            self::assertSame(200, $response->getStatusCode());

            return json_decode($response->getBody(), true)['data'];
        };

        $both = $overview(['invoices:read', 'bills:read']);
        self::assertSame(['INV-1'], array_column($both['ask_first'], 'number'));
        self::assertSame(['BILL-1'], array_column($both['pay_next'], 'number'));

        $invoices = $overview(['invoices:read']);
        self::assertCount(1, $invoices['ask_first']);
        self::assertNull($invoices['pay_next']);

        foreach ([$overview([]), $overview(null), $overview(['invoices:read', 'bills:read'], ['profile_id' => 12])] as $neither) {
            self::assertNull($neither['ask_first']);
            self::assertNull($neither['pay_next']);
            self::assertStringNotContainsString('Example Cafe', (string) json_encode($neither));
        }

        // An app connected with accounting:read alone gets no more than that.
        $app = $overview(['invoices:read', 'bills:read'], ['type' => 'mcp', 'scope' => ['accounting:read']]);
        self::assertNull($app['ask_first']);
        self::assertNull($app['pay_next']);
    }

    private static function isInvoiceRoute(string $path): bool
    {
        return str_contains($path, '/invoices') || str_contains($path, '/tax-codes') || str_contains($path, '/invoice-settings');
    }

    private static function isPaymentRoute(string $path): bool
    {
        return !self::isBillRoute($path)
            && (str_contains($path, '/payments') || str_contains($path, '/transfers') || str_contains($path, '/aged-receivables') || str_contains($path, '/customers/'));
    }

    private static function isReportRoute(string $path): bool
    {
        return str_contains($path, '/overview') || str_contains($path, '/profit-and-loss') || str_contains($path, '/balance-sheet')
            || str_contains($path, '/cash-flow') || str_contains($path, '/checklist') || str_contains($path, '/accounting/years')
            || str_contains($path, '/accounting/export/') || str_contains($path, '/accounting/branches');
    }

    private static function isStockRoute(string $path): bool
    {
        return str_contains($path, '/accounting/stock');
    }

    private static function isExpenseRoute(string $path): bool
    {
        return str_contains($path, '/expense-claims') || str_contains($path, '/petty-cash');
    }

    private static function isBillRoute(string $path): bool
    {
        return str_contains($path, '/bills') || str_contains($path, '/payments-made') || str_contains($path, '/aged-payables')
            || str_contains($path, '/suppliers/') || str_contains($path, '/bill-settings');
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $params
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, string $http, string $path, ?array $body = null, array $params = []): array
    {
        $request = new Request($http, $path, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => 11];
        $response = $params === [] ? $this->handler->{$method}($request) : $this->handler->{$method}($request, $params);
        $decoded = json_decode($response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
