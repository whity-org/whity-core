<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Tests\Support\SkippedRowsInAnyLanguage;
use Whity\Api\SourceImportApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\ChartOfAccounts;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Import\ImportKinds;
use Whity\Core\Import\Sources\SourceFile;
use Whity\Core\Import\Sources\SourceFiles;
use Whity\Core\Import\Sources\SourceImportRejectedException;
use Whity\Core\Import\Sources\SourceImports;
use Whity\Core\Import\Sources\SourceLinks;
use Whity\Core\Import\Sources\Writers\AccountWriter;
use Whity\Core\Import\Sources\Writers\ContactWriter;
use Whity\Core\Import\Sources\Writers\DealWriter;
use Whity\Core\Import\Sources\Writers\InvoiceWriter;
use Whity\Core\Import\Sources\Writers\ItemWriter;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Contribute\WorkspaceEInvoicing;

/**
 * "Bring in from…" against the real schema (WHIT-1585): every sample export
 * in `fixtures/` is matched without anyone choosing a column; a check says
 * what each row will do and changes nothing; an import makes the records,
 * links rows to records already in Whity and skips the rest with reasons;
 * bringing the same file in again never makes anything twice; and undo puts
 * everything back. Example Bakery (tenant 1), books in JOD.
 */
final class SourceImportsRealEngineTest extends TestCase
{
    use SkippedRowsInAnyLanguage;

    private const AMRO = 11;

    private PDO $pdo;
    private SourceImports $imports;
    private ContactRepository $contacts;
    private ItemService $items;
    private Invoices $invoices;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $hooks = new HookManager();
        $invDb = new InventoryDb($this->pdo);
        $invWorkspace = new InventoryWorkspace($invDb);
        $units = new UnitCatalog($invDb, $invWorkspace);
        $currency = static fn (int $t): string => 'JOD';
        $this->items = new ItemService($invDb, $invWorkspace, $units, $currency, null, $hooks);
        $this->contacts = new ContactRepository($this->pdo);
        $pipelines = new Pipelines($invDb);
        $deals = new Deals($invDb, $pipelines, new SequenceCounters($this->pdo), $currency, $hooks);
        $accDb = new AccountingDb($this->pdo);
        $books = new AccountingWorkspace($accDb, $currency);
        $this->invoices = new Invoices(
            $accDb,
            $books,
            new Ledger($accDb, $books, new Periods($accDb, $books), new SequenceCounters($this->pdo)),
            new Taxes($accDb, $books),
            $this->items,
            $units,
            new SequenceCounters($this->pdo),
            static fn (int $t): array => [],
            $hooks,
            static fn (): ?WorkspaceEInvoicing => null,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-10'),
        );
        $this->imports = new SourceImports($this->pdo, new SourceLinks($this->pdo), [
            'contact' => new ContactWriter($this->pdo, $this->contacts),
            'deal' => new DealWriter($this->pdo, $deals, $pipelines, $currency),
            'item' => new ItemWriter($this->pdo, $this->items),
            'account' => new AccountWriter($accDb, new ChartOfAccounts($accDb, $books)),
            'invoice' => new InvoiceWriter($accDb, $this->invoices),
        ]);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function exports(): iterable
    {
        yield 'hubspot contacts' => ['hubspot', 'contacts', 'hubspot-contacts.csv'];
        yield 'hubspot companies' => ['hubspot', 'companies', 'hubspot-companies.csv'];
        yield 'hubspot deals' => ['hubspot', 'deals', 'hubspot-deals.csv'];
        yield 'odoo contacts' => ['odoo', 'contacts', 'odoo-contacts.csv'];
        yield 'odoo products' => ['odoo', 'products', 'odoo-products.csv'];
        yield 'odoo invoices' => ['odoo', 'invoices', 'odoo-invoices.csv'];
        yield 'quickbooks customers' => ['quickbooks', 'customers', 'quickbooks-customers.csv'];
        yield 'quickbooks suppliers' => ['quickbooks', 'suppliers', 'quickbooks-suppliers.csv'];
        yield 'quickbooks items' => ['quickbooks', 'items', 'quickbooks-items.csv'];
        yield 'quickbooks accounts' => ['quickbooks', 'accounts', 'quickbooks-accounts.csv'];
        yield 'quickbooks open invoices' => ['quickbooks', 'open_invoices', 'quickbooks-open-invoices.csv'];
    }

    #[DataProvider('exports')]
    public function testEverySampleExportIsMatchedWithoutChoosingAColumn(string $source, string $file, string $fixture): void
    {
        $export = SourceImports::file($source, $file);
        $import = $this->upload($export, $fixture);

        $matched = $this->suggested($import);
        foreach ($export->required as $target) {
            self::assertContains($target, $matched, $fixture . ' matches its ' . $target . ' column');
        }
        self::assertContains($export->idTarget, $matched, $fixture . ' matches the column that names each row');
        $checked = $this->imports->check(1, $export, $import['id'], ['mapping' => $this->mapping($import)]);
        self::assertSame('checked', $checked['status']);
    }

    public function testHubSpotCompaniesThenContactsAreLinkedAndNeverMadeTwice(): void
    {
        $companies = $this->bringIn('hubspot', 'companies', 'hubspot-companies.csv');
        self::assertSame([2, 0, 0], $this->counts($companies));
        $cafe = $this->contact('name', 'Example Cafe');
        self::assertSame('company', $cafe['kind'] ?? null);
        self::assertSame('examplecafe.com', $cafe['website'] ?? null);

        $people = $this->checked('hubspot', 'contacts', 'hubspot-contacts.csv');
        self::assertSame([2, 0, 1], $this->counts($people), 'nothing is written by a check');
        self::assertSame(['The email address doesn\'t look right'], $this->reasons($people));
        self::assertNull($this->contacts->findBy(1, 'email', 'ahmad@examplecafe.com'));
        $this->imports->run(1, SourceImports::file('hubspot', 'contacts'), $people['id'], self::AMRO);

        $ahmad = $this->contact('email', 'ahmad@examplecafe.com');
        self::assertSame('Ahmad Khalil', $ahmad['name'] ?? null);
        self::assertSame('person', $ahmad['kind'] ?? null);
        self::assertSame((int) $cafe['id'], (int) $ahmad['company_id'], 'the person is linked to the company brought in first');
        self::assertSame('+962795550101', $ahmad['mobile'] ?? null);

        $again = $this->checked('hubspot', 'contacts', 'hubspot-contacts.csv');
        self::assertSame([0, 0, 3], $this->counts($again));
        self::assertSame(['Brought in already', 'Brought in already', 'The email address doesn\'t look right'], $this->reasons($again));
        self::assertSame(4, (int) $this->value('SELECT COUNT(*) FROM contacts WHERE tenant_id = 1'));
    }

    public function testOdooContactsFillWhatAContactLacksAndAddRoles(): void
    {
        $this->contacts->insert(1, ['name' => 'Awss Haddad', 'email' => 'awss@examplebakerysupplies.com', 'phone' => '+96265550999', 'is_customer' => true, 'is_supplier' => false, 'kind' => 'person'], self::AMRO);

        $import = $this->bringIn('odoo', 'contacts', 'odoo-contacts.csv');

        self::assertSame([2, 1, 0], $this->counts($import));
        $awss = $this->contact('email', 'awss@examplebakerysupplies.com');
        self::assertSame('+96265550999', $awss['phone'] ?? null, 'what the contact has stays');
        self::assertSame('+962795550102', $awss['mobile'] ?? null, 'what it lacks is filled');
        self::assertTrue((bool) $awss['is_supplier'], 'a row adds a role');
        self::assertTrue((bool) $awss['is_customer'], 'and never takes one away');
        $supplies = $this->contact('name', 'Example Bakery Supplies');
        self::assertSame('company', $supplies['kind'] ?? null);
        self::assertSame('JO123456', $supplies['tax_number'] ?? null);
        self::assertTrue((bool) $supplies['is_customer'] && (bool) $supplies['is_supplier']);
        self::assertSame('Wasfi Al-Tal St, Amman, Jordan', $supplies['address'] ?? null);
    }

    public function testUndoRemovesWhatItMadePutsBackWhatItFilledAndForgetsTheLinks(): void
    {
        $this->contacts->insert(1, ['name' => 'Awss Haddad', 'email' => 'awss@examplebakerysupplies.com', 'is_customer' => true, 'kind' => 'person'], self::AMRO);
        $export = SourceImports::file('odoo', 'contacts');
        $import = $this->bringIn('odoo', 'contacts', 'odoo-contacts.csv');
        self::assertTrue($import['can_undo']);

        $undone = $this->imports->undo(1, $export, $import['id']);

        self::assertSame('undone', $undone['status']);
        self::assertNull($this->contacts->findBy(1, 'name', 'Example Cafe'));
        $awss = $this->contact('email', 'awss@examplebakerysupplies.com'); // a contact it only linked stays
        self::assertSame('', (string) $awss['mobile']);
        self::assertFalse((bool) $awss['is_supplier']);
        self::assertSame([2, 1, 0], $this->counts($this->checked('odoo', 'contacts', 'odoo-contacts.csv')), 'after undo the file comes in again');
    }

    public function testUndoLeavesWhatWasDoneAfterwards(): void
    {
        $id = $this->contacts->insert(1, ['name' => 'Awss Haddad', 'email' => 'awss@examplebakerysupplies.com', 'is_customer' => true, 'kind' => 'person'], self::AMRO);
        $import = $this->bringIn('odoo', 'contacts', 'odoo-contacts.csv');
        $this->contacts->update(1, $id, ['mobile' => '+962790000000']);
        $cafe = (int) $this->contact('name', 'Example Cafe')['id'];
        $this->pdo->exec("INSERT INTO crm_activities (tenant_id, kind, contact_id, body) VALUES (1, 'call', {$cafe}, 'Wants a price for wedding cakes')");

        $undone = $this->imports->undo(1, SourceImports::file('odoo', 'contacts'), $import['id']);

        $awss = $this->contact('email', 'awss@examplebakerysupplies.com');
        self::assertSame('+962790000000', (string) $awss['mobile'], 'the corrected number stays');
        self::assertFalse((bool) $awss['is_supplier'], 'the role nobody touched goes back');
        self::assertNotNull($this->contacts->find(1, $cafe)['archived_at'] ?? null, 'archived, with its call');
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM crm_activities WHERE contact_id = {$cafe}"));
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM contacts WHERE name = 'Example Bakery Supplies'"));
        self::assertSame([1, 1], [$undone['summary']['kept']['changed'], $undone['summary']['kept']['archived']]);
        self::assertSame(['Awss Haddad' => 'changed', 'Example Cafe' => 'archived'], $this->kept($undone));
    }

    public function testUndoArchivesACompanyThatHasADeal(): void
    {
        $companies = $this->bringIn('hubspot', 'companies', 'hubspot-companies.csv');
        $this->bringIn('hubspot', 'deals', 'hubspot-deals.csv');
        $cafe = (int) $this->contact('name', 'Example Cafe')['id'];
        self::assertSame('archived', $this->kept($this->imports->undo(1, SourceImports::file('hubspot', 'companies'), $companies['id']))['Example Cafe'] ?? null);
        self::assertNotNull($this->contacts->find(1, $cafe)['archived_at'] ?? null);
    }

    /** Example Cafe has no email or phone in the file: its number in HubSpot says it is the same company. */
    public function testACompanyAnUndoArchivedComesBackByItsNumber(): void
    {
        $companies = $this->bringIn('hubspot', 'companies', 'hubspot-companies.csv');
        $cafe = (int) $this->contact('name', 'Example Cafe')['id'];
        $this->pdo->exec("INSERT INTO crm_activities (tenant_id, kind, contact_id, body) VALUES (1, 'call', {$cafe}, 'Wants a price for wedding cakes')");
        $this->imports->undo(1, SourceImports::file('hubspot', 'companies'), $companies['id']);
        $this->pdo->exec("UPDATE contacts SET name = 'Example Cafe Irbid', address = '' WHERE id = {$cafe}");

        $again = $this->bringIn('hubspot', 'companies', 'hubspot-companies.csv');

        self::assertSame([1, 1, 0], $this->counts($again));
        self::assertSame([$cafe => 'by_undo'], array_column($again['summary']['archived']['rows'], 'result', 'contact_id'));
        $contact = $this->contacts->find(1, $cafe);
        self::assertNotNull($contact);
        self::assertNull($contact['archived_at']);
        self::assertSame('Example Cafe Irbid', $contact['name'], 'only what is empty is filled in');
        self::assertStringContainsString('Irbid', (string) $contact['address']);
        self::assertSame([0, 0, 2], $this->counts($this->checked('hubspot', 'companies', 'hubspot-companies.csv')), 'both are linked again');

        $this->imports->undo(1, SourceImports::file('hubspot', 'companies'), $again['id']);
        $contact = $this->contacts->find(1, $cafe);
        self::assertNotNull($contact['archived_at'] ?? null, 'archived again');
        self::assertSame('', (string) ($contact['address'] ?? ''));
    }

    public function testUndoLeavesADraftInvoiceSomebodyWorkedOn(): void
    {
        $this->bringIn('quickbooks', 'customers', 'quickbooks-customers.csv');
        $invoices = $this->bringIn('quickbooks', 'open_invoices', 'quickbooks-open-invoices.csv');
        $this->pdo->exec("UPDATE acc_invoices SET notes = 'Agreed by phone', updated_at = '2099-01-01 00:00:00' WHERE external_ref = 'quickbooks:open_invoices:1043'");
        $undone = $this->imports->undo(1, SourceImports::file('quickbooks', 'open_invoices'), $invoices['id']);
        self::assertSame(['1043'], array_map(static fn (array $r): string => substr((string) $r['external_ref'], -4), $this->rows("SELECT external_ref FROM acc_invoices WHERE external_ref LIKE 'quickbooks:%'")));
        self::assertSame(['Draft invoice, Example Cafe' => 'changed'], $this->kept($undone));
    }

    public function testUndoLeavesAnAccountSomebodyChangedAfterwards(): void
    {
        $import = $this->bringIn('quickbooks', 'accounts', 'quickbooks-accounts.csv');
        $this->pdo->exec("UPDATE acc_accounts SET name = 'Current account', updated_at = '2099-01-01 00:00:00' WHERE tenant_id = 1 AND code = '7010'");

        $undone = $this->imports->undo(1, SourceImports::file('quickbooks', 'accounts'), $import['id']);

        self::assertSame(['7010 Current account' => 'changed'], $this->kept($undone));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM acc_accounts WHERE tenant_id = 1 AND code = '7010'"));
    }

    public function testHubSpotDealsComeInOpenAtTheirStage(): void
    {
        $this->bringIn('hubspot', 'companies', 'hubspot-companies.csv');
        $import = $this->bringIn('hubspot', 'deals', 'hubspot-deals.csv');

        self::assertSame([2, 0, 1], $this->counts($import));
        self::assertSame(['Won already; only open deals come in'], $this->reasons($import));
        // #3480: after the import has run, its file still says why in the reader's language.
        $kinds = new ImportKinds();
        SourceFiles::register($kinds);
        $file = $this->imports->skippedCsv(1, SourceImports::file('hubspot', 'deals'), $import['id'], true, self::skippedRowWords('ar', $kinds));
        self::assertStringContainsString('السبب', $file);
        self::assertStringNotContainsString('Won already', $file);
        $cakes = $this->row("SELECT d.value_minor, d.currency, d.expected_close_on, d.company_id, d.source, s.name AS stage FROM crm_deals d JOIN crm_stages s ON s.id = d.stage_id WHERE d.title = 'Example Cafe wedding cakes'");
        self::assertSame(1200000, (int) $cakes['value_minor']);
        self::assertSame('JOD', $cakes['currency']);
        self::assertSame('2027-01-15', substr((string) $cakes['expected_close_on'], 0, 10));
        self::assertSame('Qualified', $cakes['stage']);
        self::assertSame('import', $cakes['source']);
        self::assertSame((int) $this->contact('name', 'Example Cafe')['id'], (int) $cakes['company_id']);
        $bread = $this->row("SELECT d.value_minor, d.expected_close_on, s.name AS stage FROM crm_deals d JOIN crm_stages s ON s.id = d.stage_id WHERE d.title = 'Bread for the hotel'");
        self::assertSame(2500500, (int) $bread['value_minor']);
        self::assertSame('2027-01-31', substr((string) $bread['expected_close_on'], 0, 10));
        self::assertSame('New', $bread['stage'], 'a stage Whity doesn’t have goes to the first');

        self::assertSame([0, 0, 3], $this->counts($this->checked('hubspot', 'deals', 'hubspot-deals.csv')));
    }

    public function testProductsComeInAsItemsAndBundlesStayOut(): void
    {
        $odoo = $this->bringIn('odoo', 'products', 'odoo-products.csv');
        self::assertSame([2, 0, 1], $this->counts($odoo));
        self::assertSame(['Bundles don’t come in; bring in what they hold'], $this->reasons($odoo));
        $croissant = $this->items->show(1, (int) $this->items->itemIdBySku(1, 'CRS-01'));
        self::assertSame(1500, $croissant['sale_price_minor']);
        self::assertSame(400, $croissant['purchase_price_minor']);
        self::assertSame('stocked', $croissant['kind']);
        self::assertSame('service', $this->value("SELECT kind FROM inv_items WHERE name = 'Delivery'"));

        $qb = $this->bringIn('quickbooks', 'items', 'quickbooks-items.csv');
        self::assertSame([2, 0, 0], $this->counts($qb));
        self::assertSame([0, 0, 2], $this->counts($this->checked('quickbooks', 'items', 'quickbooks-items.csv')));
        self::assertSame([0, 0, 3], $this->counts($this->checked('odoo', 'products', 'odoo-products.csv')));
    }

    public function testAQuickBooksChartOfAccountsComesInBesideTheBooksOwn(): void
    {
        $import = $this->bringIn('quickbooks', 'accounts', 'quickbooks-accounts.csv');

        self::assertSame([2, 1, 1], $this->counts($import), 'Petty cash is one of the books’ own accounts, so it is linked');
        self::assertSame(['The type Unknown type isn’t one Whity knows'], $this->reasons($import));
        self::assertSame('1120', $this->value("SELECT a.code FROM import_source_links l JOIN acc_accounts a ON a.id = l.entity_id WHERE l.external_id = 'petty cash'"));
        $rows = $this->rows("SELECT code, name, type, subtype FROM acc_accounts WHERE tenant_id = 1 AND (code = '7010' OR code LIKE 'QB-%') ORDER BY code");
        self::assertSame([
            ['code' => '7010', 'name' => 'Checking at Example Bank', 'type' => 'asset', 'subtype' => 'bank'],
            ['code' => 'QB-0001', 'name' => 'Electricity', 'type' => 'expense', 'subtype' => 'other'],
        ], $rows);
        self::assertSame([0, 0, 4], $this->counts($this->checked('quickbooks', 'accounts', 'quickbooks-accounts.csv')));

        $this->imports->undo(1, SourceImports::file('quickbooks', 'accounts'), $import['id']);
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM acc_accounts WHERE tenant_id = 1 AND (code = '7010' OR code LIKE 'QB-%')"));
    }

    public function testQuickBooksOpenInvoicesBecomeDraftsForWhatIsStillOwed(): void
    {
        $before = $this->checked('quickbooks', 'open_invoices', 'quickbooks-open-invoices.csv');
        self::assertSame([0, 0, 3], $this->counts($before));
        self::assertSame('No contact named Example Cafe in Whity; bring in your customers first', $this->reasons($before)[0]);

        $this->bringIn('quickbooks', 'customers', 'quickbooks-customers.csv');
        $export = SourceImports::file('quickbooks', 'open_invoices');
        $import = $this->bringIn('quickbooks', 'open_invoices', 'quickbooks-open-invoices.csv');

        self::assertSame([2, 0, 1], $this->counts($import), 'the report’s title, blank line and total are not rows');
        self::assertSame(['Not an invoice (Credit Memo)'], $this->reasons($import));
        $invoice = $this->row("SELECT id, status, issue_date, due_date, prices_include_tax, external_ref FROM acc_invoices WHERE external_ref = 'quickbooks:open_invoices:1043'");
        self::assertSame('draft', $invoice['status']);
        self::assertSame('2026-11-02', substr((string) $invoice['issue_date'], 0, 10));
        self::assertSame('2026-12-02', substr((string) $invoice['due_date'], 0, 10));
        $line = $this->row('SELECT description, total_minor FROM acc_invoice_lines WHERE invoice_id = ' . (int) $invoice['id']);
        self::assertSame(750000, (int) $line['total_minor'], 'what is still owed, tax included');
        self::assertSame('QuickBooks invoice 1043, still owed of 1000.000 JOD', $line['description']);

        self::assertSame([0, 0, 3], $this->counts($this->checked('quickbooks', 'open_invoices', 'quickbooks-open-invoices.csv')));

        $this->imports->undo(1, $export, $import['id']);
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM acc_invoices WHERE external_ref LIKE 'quickbooks:%'"));
    }

    public function testOdooInvoicesAndBillsAndAnIssuedDraftStopsTheUndo(): void
    {
        $this->bringIn('odoo', 'contacts', 'odoo-contacts.csv');
        $export = SourceImports::file('odoo', 'invoices');
        $import = $this->bringIn('odoo', 'invoices', 'odoo-invoices.csv');

        self::assertSame([2, 0, 2], $this->counts($import));
        self::assertSame(['Nothing is owed on it', 'No contact named Unknown Hotel in Whity; bring in your customers first'], $this->reasons($import));
        $bill = $this->row("SELECT kind, supplier_number, status FROM acc_invoices WHERE external_ref = 'odoo:invoices:__export__.account_move_13'");
        self::assertSame(['kind' => 'purchase', 'supplier_number' => 'BILL/2026/0004', 'status' => 'draft'], $bill);

        $this->pdo->exec("UPDATE acc_invoices SET status = 'issued' WHERE external_ref = 'odoo:invoices:__export__.account_move_11'");
        try {
            $this->imports->undo(1, $export, $import['id'], true);
            self::fail('an issued invoice stops the undo');
        } catch (SourceImportRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM acc_invoices WHERE external_ref LIKE 'odoo:%'"), 'nothing is undone halfway');
    }

    /** Entering a supplier bill by hand needs `bills:write`, so bringing one in does too. */
    public function testBillsAreLeftOutForSomebodyWhoCannotEnterThem(): void
    {
        $this->bringIn('odoo', 'contacts', 'odoo-contacts.csv');
        $import = $this->upload(SourceImports::file('odoo', 'invoices'), 'odoo-invoices.csv');
        $mapping = ['mapping' => $this->mapping($import)];

        // Checked by somebody who may enter bills, and run by somebody who may not.
        $both = $this->api(['invoices:write', 'bills:write']);
        self::assertSame([2, 0, 2], $this->counts($this->ask($both, 'check', $import['id'], $mapping)));
        $sales = $this->api(['invoices:write']);
        $ran = $this->ask($sales, 'runImport', $import['id']);

        self::assertSame([1, 0, 3], $this->counts($ran));
        self::assertContains('You can’t enter supplier bills', $this->reasons($ran));
        self::assertSame(['sale'], array_column($this->rows("SELECT kind FROM acc_invoices WHERE external_ref LIKE 'odoo:%'"), 'kind'));

        // Somebody who may brings in the bill that was left out.
        $again = $this->upload(SourceImports::file('odoo', 'invoices'), 'odoo-invoices.csv');
        self::assertSame([0, 0, 4], $this->counts($this->ask($sales, 'check', $again['id'], $mapping)), 'the check says so too');
        $this->ask($both, 'check', $again['id'], $mapping);
        self::assertSame([1, 0, 3], $this->counts($this->ask($both, 'runImport', $again['id'])));
        self::assertSame(['purchase', 'sale'], array_column($this->rows("SELECT kind FROM acc_invoices WHERE external_ref LIKE 'odoo:%' ORDER BY kind"), 'kind'));
    }

    public function testUndoingBillsNeedsWhatEnteringThemNeeds(): void
    {
        $this->bringIn('odoo', 'contacts', 'odoo-contacts.csv');
        $import = $this->bringIn('odoo', 'invoices', 'odoo-invoices.csv');
        $count = "SELECT COUNT(*) FROM acc_invoices WHERE external_ref LIKE 'odoo:%'";

        try {
            $this->imports->undo(1, SourceImports::file('odoo', 'invoices'), $import['id']);
            self::fail('the bill went');
        } catch (SourceImportRejectedException $e) {
            self::assertSame(403, $e->status);
        }
        self::assertSame(2, (int) $this->value($count), 'nothing is undone halfway');

        $this->ask($this->api(['invoices:write', 'bills:write']), 'undo', $import['id']);
        self::assertSame(0, (int) $this->value($count));
    }

    public function testAnotherWorkspaceSeesNoneOfIt(): void
    {
        $import = $this->bringIn('hubspot', 'companies', 'hubspot-companies.csv');
        $export = SourceImports::file('hubspot', 'companies');

        try {
            $this->imports->show(2, $export, $import['id']);
            self::fail('another workspace’s import is not found');
        } catch (SourceImportRejectedException $e) {
            self::assertSame(404, $e->status);
        }
        $other = $this->upload($export, 'hubspot-companies.csv', 2);
        $checked = $this->imports->check(2, $export, $other['id'], ['mapping' => $this->mapping($other)]);
        self::assertSame([2, 0, 0], $this->counts($checked), 'links are per workspace');
    }

    public function testCheckingRefusesAMatchingWithoutTheNeededColumn(): void
    {
        $export = SourceImports::file('quickbooks', 'open_invoices');
        $import = $this->upload($export, 'quickbooks-open-invoices.csv');

        $this->expectException(SourceImportRejectedException::class);
        $this->expectExceptionMessage('Choose the column with the customer or supplier');
        $mapping = array_filter($this->mapping($import), static fn (string $t): bool => $t !== 'contact');
        $this->imports->check(1, $export, $import['id'], ['mapping' => $mapping]);
    }

    public function testEveryExportIsAKindOnTheSharedImportScreen(): void
    {
        $kinds = new \Whity\Core\Import\ImportKinds();
        SourceFiles::register($kinds);
        self::assertCount(11, $kinds->all());
        self::assertSame('contacts|companies|deals|products|invoices|customers|suppliers|items|accounts|open_invoices', SourceFiles::filePattern(), 'public/index.php and ImportApiSchemas spell the routes out literally');
        $quickbooks = $kinds->forPerson(1, static fn (string $p): bool => true, 'from.quickbooks');
        self::assertSame(['from.quickbooks.customers', 'from.quickbooks.suppliers', 'from.quickbooks.items', 'from.quickbooks.accounts', 'from.quickbooks.open_invoices'], array_column($quickbooks, 'key'));
        self::assertSame('/api/v1/imports/from/quickbooks/open_invoices', $quickbooks[4]['path']);
        self::assertSame([], $kinds->forPerson(1, static fn (string $p): bool => true), 'the plain import screen doesn’t list other tools’ exports');
        self::assertCount(11, $kinds->forPerson(1, static fn (string $p): bool => true, 'from'));
        self::assertCount(6, $kinds->forPerson(1, static fn (string $p): bool => $p !== 'contacts:import', 'from'), 'an export needs its permission');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $import
     * @return array<string, string> what stayed after the undo, by name
     */
    private function kept(array $import): array
    {
        $kept = array_column($import['summary']['kept']['rows'], 'result', 'name');
        ksort($kept);

        return $kept;
    }

    /** @param list<string> $holds */
    private function api(array $holds): SourceImportApiHandler
    {
        return new SourceImportApiHandler($this->imports, new class ($holds) extends RoleChecker {
            /** @param list<string> $holds */
            public function __construct(private readonly array $holds)
            {
            }

            public function hasPermissionForProfile(int $profileId, string $permission, int $tenantId, ?string $resourceType = null, ?int $resourceId = null): bool
            {
                return in_array($permission, $this->holds, true);
            }
        });
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed> The Odoo invoices import as answered.
     */
    private function ask(SourceImportApiHandler $api, string $method, int $id, array $body = []): array
    {
        TenantContext::reset();
        TenantContext::setTenantId(1);
        $request = new Request('POST', '/x', [], (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::AMRO];
        $response = $api->{$method}($request, ['source' => 'odoo', 'file' => 'invoices', 'id' => (string) $id]);
        TenantContext::reset();
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    /** @return array<string, mixed> */
    private function row(string $sql): array
    {
        $row = $this->rows($sql)[0] ?? null;
        self::assertIsArray($row, $sql);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function value(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function contact(string $by, string $value): array
    {
        $contact = $this->contacts->findBy(1, $by, $value);
        self::assertNotNull($contact, $value);

        return $contact;
    }

    /** @return array<string, mixed> */
    private function upload(SourceFile $export, string $fixture, int $tenantId = 1): array
    {
        $bytes = file_get_contents(__DIR__ . '/fixtures/' . $fixture);
        self::assertIsString($bytes);

        return $this->imports->upload($tenantId, $export, self::AMRO, $fixture, $bytes);
    }

    /** @return array<string, mixed> */
    private function checked(string $source, string $file, string $fixture): array
    {
        $export = SourceImports::file($source, $file);
        $import = $this->upload($export, $fixture);

        return $this->imports->check(1, $export, $import['id'], ['mapping' => $this->mapping($import)], true);
    }

    /** @return array<string, mixed> */
    private function bringIn(string $source, string $file, string $fixture): array
    {
        $checked = $this->checked($source, $file, $fixture);

        return $this->imports->run(1, SourceImports::file($source, $file), $checked['id'], self::AMRO, true);
    }

    /**
     * @param array<string, mixed> $import
     * @return array<string, string>
     */
    private function mapping(array $import): array
    {
        $out = [];
        foreach ($import['columns'] as $column) {
            if (!$column['empty'] && ($column['suggestion']['target'] ?? null) !== null) {
                $out[(string) $column['index']] = $column['suggestion']['target'];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $import
     * @return list<string>
     */
    private function suggested(array $import): array
    {
        return array_values($this->mapping($import));
    }

    /**
     * @param array<string, mixed> $import
     * @return array{0: int, 1: int, 2: int}
     */
    private function counts(array $import): array
    {
        return [(int) $import['summary']['create'], (int) $import['summary']['update'], (int) $import['summary']['skip']];
    }

    /**
     * @param array<string, mixed> $import
     * @return list<string>
     */
    private function reasons(array $import): array
    {
        $out = [];
        foreach ($import['summary']['rows'] as $row) {
            if ($row['action'] === 'skip') {
                $out[] = (string) $row['reason'];
            }
        }

        return $out;
    }
}
