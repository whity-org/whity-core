<?php

declare(strict_types=1);

namespace Tests\Integration\Accounting;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\EditorTemplateFixture;
use Tests\Support\FakeRenderServiceClient;
use Tests\Support\RefusedStatement;
use Tests\Support\SchemaFromMigrations;
use Tests\Unit\Core\Mail\CapturingMailer;
use Whity\Api\AccountingInvoicePapersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\InvoiceSending;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Print\InvoiceDocuments;
use Whity\Core\Accounting\Print\InvoiceFieldProvider;
use Whity\Core\Accounting\Print\InvoiceStarter;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Document\DocumentArtifactRepository;
use Whity\Core\Document\DocumentArtifactStore;
use Whity\Core\Document\DocumentIssuer;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentSourceRepository;
use Whity\Core\Document\DocumentSourceVersionRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Document\Issuing\TemplateIssuing;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Slots\TemplateSlotRegistry;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\ResourceRoleAssignmentRepository;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Core\Request;
use Whity\Core\Sales\TradingEmails;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Database\SequenceCounters;
use Whity\OpenAPI\AccountingApiSchemas;
use Whity\OpenAPI\CustomerAreaApiSchemas;
use Whity\Storage\LocalStorageDriver;

/**
 * An invoice on paper and by email (WHIT-1542, design section 32 §9.3, §7.4,
 * EM.1) against the real schema and the real issuing path, with a fake render
 * service: what a tax invoice prints (both tax numbers, a row per tax rate,
 * what is paid and still due, the e-invoice QR only once accepted), the
 * starter only naming fields the invoice fills, a copy made once until
 * something on it changes, the customer's download, sending by email with its
 * PDF and keeping the send, the permissions the routes need, and nothing
 * crossing from one workspace to another.
 *
 * Example Bakery (tenant 1, dinars, tax number 12345678) invoices Example
 * Café two birthday cakes (كعكة عيد ميلاد) at 16% and decorating, exempt.
 */
final class InvoicePapersRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private SettingsService $settings;
    private Invoices $invoices;
    private ItemService $items;
    private FakeRenderServiceClient $render;
    private InvoiceDocuments $documents;
    private InvoiceSending $sending;
    private CapturingMailer $mailer;
    private string $root;
    private int $invoiceId;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier, tax_number, email, address) VALUES
             (41, 1, 'Example Café', true, false, '87654321', 'orders@example.com', 'Rainbow Street 21, Amman'),
             (42, 1, 'Jordan Flour Mills', false, true, '', '', ''),
             (43, 2, 'Other Café', true, false, '', 'other@example.com', '')"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setGlobal('site_name', 'Example Bakery');
        $this->settings->setGlobal(SettingsRegistry::DOCUMENTS_RENDER_ENABLED, 'true');
        $this->settings->setTenant(1, SettingsRegistry::BILLING_DEFAULT_CURRENCY, 'JOD');
        $this->settings->setTenant(1, SettingsRegistry::COMPANY_NAME, 'Example Bakery');
        $this->settings->setTenant(1, SettingsRegistry::COMPANY_NAME_AR, 'مخبز المثال');
        $this->settings->setTenant(1, SettingsRegistry::COMPANY_TAX_ID, '12345678');
        // WHIT-1837: its country says which Arabic month names it prints.
        $this->settings->setTenant(1, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $this->settings->setTenant(1, SettingsRegistry::ACCOUNTING_INVOICE_PAYMENT_TERMS_DAYS, '30');

        $db = new AccountingDb($this->pdo);
        $hooks = new HookManager();
        $books = new AccountingWorkspace($db, static fn (int $t): string => $t === 1 ? 'JOD' : 'USD');
        $ledger = new Ledger($db, $books, new Periods($db, $books, $hooks), new SequenceCounters($this->pdo), $hooks);
        $invDb = new InventoryDb($this->pdo);
        $invWorkspace = new InventoryWorkspace($invDb);
        $units = new UnitCatalog($invDb, $invWorkspace);
        $this->items = new ItemService($invDb, $invWorkspace, $units, static fn (int $t): string => 'JOD', null, $hooks);
        $this->invoices = new Invoices(
            $db, $books, $ledger, new Taxes($db, $books), $this->items, $units, new SequenceCounters($this->pdo),
            fn (int $t): array => $this->settings->effective($t), $hooks, null,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-06'),
        );

        $this->root = sys_get_temp_dir() . '/whity-invoice-papers-' . bin2hex(random_bytes(6));
        $this->render = new FakeRenderServiceClient();
        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $database->setMaxLifetimeSeconds(86400);
        $database->setPingIntervalSeconds(86400);
        $database->forceConnect();
        $documents = new DocumentRepository($this->pdo);
        $artifacts = new DocumentArtifactRepository($this->pdo);
        $files = new DocumentArtifactStore(new LocalStorageDriver($this->root));
        $editor = new EditorTemplateFixture(
            $this->pdo, $this->settings, new RoleChecker($database, new PermissionRegistry()), $this->render, new DocumentIssuer($this->pdo, $documents, $artifacts, $files), $documents,
            new DocumentVisibilityPolicy(new RouteRecipientRepository($this->pdo), new ResourceRoleAssignmentRepository($this->pdo, new ResourceTypeRegistry())),
        );
        $editor->fields->add(new InvoiceFieldProvider($this->pdo, $this->settings));
        $issuing = new TemplateIssuing(
            $editor->issuing, $editor->fields, $this->settings, static fn (int $id, int $tenantId): ?array => $editor->sourceRepo->findById($id, $tenantId), new TemplateSlotRegistry(),
        );
        $this->documents = new InvoiceDocuments(
            $this->pdo, $editor->sourceRepo, $editor->versions, static fn (): TemplateIssuing => $issuing,
            static function (int $tenantId, int $documentId) use ($artifacts, $files): ?array {
                $a = $artifacts->findLatestForDocument($documentId, $tenantId);

                return $a === null ? null : ['bytes' => $files->get((string) $a['storage_key']), 'content_type' => (string) $a['content_type']];
            },
        );
        $this->mailer = new CapturingMailer();
        $sender = new BrandedEmailSender($this->mailer, new EmailLayout(), $this->settings);
        $sender->useGate(new EmailGate($this->settings, $this->pdo));
        $this->sending = new InvoiceSending(
            $this->pdo, $this->documents, new TradingEmails($sender, $this->settings),
            static fn (int $t, int $id): string => 'https://app.example.test/@example-bakery/bills/invoices/' . $id,
        );

        $this->invoiceId = $this->invoices->issue(1, $this->draft()['id'], self::AMRO)['id'];
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        if (is_dir($this->root)) {
            $tree = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($tree as $file) {
                /** @var \SplFileInfo $file */
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($this->root);
        }
    }

    public function testATaxInvoicePrintsBothTaxNumbersATaxRowPerRateAndWhatIsStillDue(): void
    {
        $v = $this->values();
        $number = $this->invoices->get(1, $this->invoiceId)['number'];

        self::assertSame('Tax invoice', $v['invoice.kind'], 'a seller with a tax number issues a tax invoice');
        self::assertSame('فاتورة ضريبية', $v['invoice.kind_ar']);
        self::assertSame($number, $v['invoice.number']);
        self::assertSame('6 December 2026', $v['invoice.issued_on']);
        self::assertSame('6 كانون الأول 2026', $v['invoice.issued_on_ar']);
        self::assertSame('5 January 2027', $v['invoice.due_date']);
        self::assertSame('5 كانون الثاني 2027', $v['invoice.due_date_ar']);
        $this->settings->setTenant(1, SettingsRegistry::TIMEZONE, 'Africa/Cairo');
        self::assertSame('6 ديسمبر 2026', $this->values()['invoice.issued_on_ar'], 'the names its country uses');
        self::assertSame('On credit', $v['invoice.payment_type']);
        self::assertSame('ذمم', $v['invoice.payment_type_ar']);
        self::assertSame('Example Bakery', $v['invoice.seller']);
        self::assertSame('مخبز المثال', $v['invoice.seller_ar']);
        self::assertSame('12345678', $v['invoice.seller_tax_number']);
        self::assertSame('Example Café', $v['invoice.customer']);
        self::assertSame('87654321', $v['invoice.customer_tax_number']);
        self::assertSame('Rainbow Street 21, Amman', $v['invoice.customer_address']);
        self::assertSame('Amro Saleh', $v['invoice.issued_by']);

        // 2 cakes at 45.000 with 16%, decorating 2.5 hours at 40.000 exempt.
        self::assertSame('2', $v['invoice.lines.count']);
        self::assertSame('Birthday cake', $v['invoice.lines.1.item']);
        self::assertSame('كعكة عيد ميلاد', $v['invoice.lines.1.item_ar']);
        self::assertSame('2 pc', $v['invoice.lines.1.quantity']);
        self::assertSame('JOD 45.000', $v['invoice.lines.1.unit_price'], 'three decimals for dinars (CU.2)');
        self::assertSame('16%', $v['invoice.lines.1.tax_rate']);
        self::assertSame('JOD 14.400', $v['invoice.lines.1.tax']);
        self::assertSame('0%', $v['invoice.lines.2.tax_rate']);
        self::assertSame('Sales tax 16%', $v['invoice.taxes.1.name']);
        self::assertSame('ضريبة المبيعات 16%', $v['invoice.taxes.1.name_ar']);
        self::assertSame('JOD 90.000', $v['invoice.taxes.1.net']);
        self::assertSame('JOD 14.400', $v['invoice.taxes.1.tax']);
        self::assertSame('JOD 100.000', $v['invoice.taxes.2.net'], 'the exempt line has its own row');
        self::assertSame('JOD 190.000', $v['invoice.subtotal']);
        self::assertSame('JOD 14.400', $v['invoice.tax']);
        self::assertSame('JOD 204.400', $v['invoice.total']);
        self::assertSame('JOD 0.000', $v['invoice.paid']);
        self::assertSame('JOD 204.400', $v['invoice.due']);
        self::assertNull($v['invoice.discount'], 'no discount, no discount line');
        self::assertNotNull($v['invoice.total_words_ar']);

        $this->pdo->exec("UPDATE acc_invoices SET paid_minor = 100000, status = 'partly_paid' WHERE id = {$this->invoiceId}");
        $v = $this->values();
        self::assertSame('JOD 100.000', $v['invoice.paid']);
        self::assertSame('JOD 104.400', $v['invoice.due']);
    }

    public function testWithoutATaxNumberItIsAnInvoiceAndTheTaxAuthoritysQrPrintsOnlyOnceAccepted(): void
    {
        $this->settings->setTenant(1, SettingsRegistry::COMPANY_TAX_ID, '');
        $this->pdo->exec("UPDATE acc_invoices SET einvoice_status = 'pending', einvoice_ref = 'JOF-1', einvoice_qr = 'QR-DATA' WHERE id = {$this->invoiceId}");
        $v = $this->values();
        self::assertSame('Invoice', $v['invoice.kind']);
        self::assertSame('فاتورة', $v['invoice.kind_ar']);
        self::assertNull($v['invoice.einvoice_qr'], 'not before the authority accepted it');
        self::assertNull($v['invoice.einvoice_ref']);

        $this->pdo->exec("UPDATE acc_invoices SET einvoice_status = 'accepted' WHERE id = {$this->invoiceId}");
        $v = $this->values();
        self::assertSame('QR-DATA', $v['invoice.einvoice_qr']);
        self::assertSame('JOF-1', $v['invoice.einvoice_ref']);
    }

    public function testACreditNotePrintsTheInvoiceItCorrectsAndNoDueDate(): void
    {
        $credit = $this->invoices->credit(1, $this->invoiceId, self::AMRO, ['reason' => 'One cake arrived broken'])['invoice'];
        $v = (new InvoiceFieldProvider($this->pdo, $this->settings))->values(1, self::AMRO, self::allowed(), (string) $credit['id'])['values'] ?? [];

        self::assertSame('Credit note', $v['invoice.kind']);
        self::assertSame('إشعار دائن', $v['invoice.kind_ar']);
        self::assertSame($this->invoices->get(1, $this->invoiceId)['number'], $v['invoice.credits_number']);
        self::assertNull($v['invoice.due_date']);
        self::assertNull($v['invoice.due']);
        self::assertSame('JOD 204.400', $this->values()['invoice.credited'], 'the invoice shows what was credited');
    }

    public function testNothingIsReadWithoutThePermissionFromAnotherWorkspaceOrFromABill(): void
    {
        $provider = new InvoiceFieldProvider($this->pdo, $this->settings);
        $none = static fn (string $permission): bool => false;
        $id = (string) $this->invoiceId;

        self::assertNull($provider->values(1, self::AMRO, $none, $id));
        self::assertSame([], $provider->records(1, self::AMRO, $none, '', 10));
        self::assertNull($provider->values(2, self::AMRO, self::allowed(), $id));
        self::assertSame([], $provider->records(2, self::AMRO, self::allowed(), '', 10));
        self::assertNull($provider->values(1, self::AMRO, self::allowed(), 'abc'));

        $this->pdo->exec("UPDATE acc_invoices SET kind = 'purchase', contact_id = 42 WHERE id = {$this->invoiceId}");
        self::assertNull($provider->values(1, self::AMRO, self::allowed(), $id), 'a supplier bill is the supplier\'s paper');
        $this->expectException(AccountingRejectedException::class);
        $this->documents->print(self::actor(1), $this->invoiceId, 'en');
    }

    public function testEachStarterOnlyNamesFieldsTheInvoiceFills(): void
    {
        $paths = [];
        $samples = array_column((new InvoiceFieldProvider($this->pdo, $this->settings))->groups(1)[0]['items'], 'sample', 'path');
        self::assertSame('6 كانون الأول 2026', $samples['invoice.issued_on_ar'], 'the example reads as the paper will');
        foreach ((new InvoiceFieldProvider($this->pdo))->groups(1) as $group) {
            foreach ($group['items'] as $item) {
                $paths[$item['path']] = true;
            }
        }
        foreach (['invoice', 'credit'] as $kind) {
            foreach (['en', 'ar', 'both'] as $lang) {
                $starter = (new InvoiceStarter())->build($kind, $lang);
                self::assertSame($lang, $starter['lang']);
                self::assertSame(InvoiceFieldProvider::RECORD_TYPE, $starter['record_type']);
                self::assertTrue($starter['page']['letterhead'], 'it prints on the workspace\'s letterhead, never Whity\'s');
                $used = self::fieldPaths($starter['blocks']);
                self::assertContains('invoice.einvoice_qr', $used);
                foreach ($used as $path) {
                    self::assertArrayHasKey(preg_replace('/\.\d+\./', '.*.', $path), $paths, "the {$kind} ({$lang}) prints {$path}");
                }
            }
        }
        self::assertStringNotContainsString('Whity', (string) json_encode((new InvoiceStarter())->build('invoice', 'both')));
    }

    public function testPrintingMakesOneCopyUntilAPaymentChangesWhatIsDue(): void
    {
        $first = $this->documents->print(self::actor(1), $this->invoiceId, 'en');
        self::assertNotNull($first['pdf']);
        self::assertSame("%PDF-1.4\nfake\n%%EOF", $first['pdf']['bytes']);
        $again = $this->documents->print(self::actor(1), $this->invoiceId, 'en');
        self::assertSame($first['document_id'], $again['document_id'], 'nothing changed, the same copy');
        self::assertTrue($again['replayed']);
        self::assertCount(1, $this->render->calls);
        self::assertSame($first['document_id'], (int) $this->scalar("SELECT document_id FROM acc_invoices WHERE id = {$this->invoiceId}"));

        $paper = (string) json_encode($this->render->calls, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['Tax invoice', 'Example Café', '87654321', '12345678', 'Sales tax 16%', 'JOD 204.400', 'Birthday cake'] as $words) {
            self::assertStringContainsString($words, $paper);
        }

        $this->pdo->exec("UPDATE acc_invoices SET paid_minor = 100000, status = 'partly_paid' WHERE id = {$this->invoiceId}");
        self::assertFalse($this->documents->keptIsCurrent(1, $this->invoiceId));
        $paid = $this->documents->print(self::actor(1), $this->invoiceId, 'en');
        self::assertNotSame($first['document_id'], $paid['document_id'], 'a payment makes a new copy; the old one never changes');
        self::assertTrue($this->documents->keptIsCurrent(1, $this->invoiceId));

        $both = $this->documents->print(self::actor(1), $this->invoiceId, 'both');
        $paper = (string) json_encode(end($this->render->calls), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['Tax invoice', 'فاتورة ضريبية', 'JOD 104.400', 'كعكة عيد ميلاد'] as $words) {
            self::assertStringContainsString($words, $paper);
        }
        self::assertNotSame($paid['document_id'], $both['document_id']);
    }

    public function testTheCustomersDownloadIsMadeAgainAsTheIssuerWhenItIsOutOfDate(): void
    {
        $asIssuer = static fn (int $t, int $profileId): ActingAs => self::actor($t, $profileId);
        $pdf = $this->documents->forCustomer(1, $this->invoiceId, 'ar', $asIssuer);
        self::assertNotNull($pdf);
        self::assertSame('application/pdf', $pdf['content_type']);
        $made = (int) $this->scalar("SELECT document_id FROM acc_invoices WHERE id = {$this->invoiceId}");
        self::assertSame((string) self::AMRO, (string) $this->scalar("SELECT created_by FROM documents WHERE id = {$made}"), 'made as the person who issued the invoice');

        $this->pdo->exec("UPDATE acc_invoices SET paid_minor = 204400, status = 'paid' WHERE id = {$this->invoiceId}");
        $nobody = static fn (int $t, int $profileId): ?ActingAs => null;
        self::assertNotNull($this->documents->forCustomer(1, $this->invoiceId, 'ar', $nobody), 'the copy last made when no one may make a new one');
        self::assertSame($made, (int) $this->scalar("SELECT document_id FROM acc_invoices WHERE id = {$this->invoiceId}"));

        $this->documents->forCustomer(1, $this->invoiceId, 'ar', $asIssuer);
        self::assertNotSame($made, (int) $this->scalar("SELECT document_id FROM acc_invoices WHERE id = {$this->invoiceId}"));
        self::assertNull($this->documents->forCustomer(2, $this->invoiceId, 'ar', $asIssuer), 'not through another workspace');
    }

    public function testSendingEmailsThePdfWithAButtonToTheCustomerAreaAndKeepsTheSend(): void
    {
        $number = (string) $this->invoices->get(1, $this->invoiceId)['number'];
        self::assertSame('orders@example.com', $this->sending->suggestedAddress(1, $this->invoiceId));

        $sent = $this->sending->send(self::actor(1), $this->invoiceId, ' accounts@example.com ', 'en', 'agent:7');

        self::assertCount(1, $this->mailer->sent);
        [$to, $subject, $text] = $this->mailer->sent[0];
        self::assertSame('accounts@example.com', $to, 'the address the person typed, not the contact\'s');
        self::assertSame('Invoice ' . $number . ' from Example Bakery: JOD 204.400', $subject);
        self::assertStringContainsString('View the invoice: https://app.example.test/@example-bakery/bills/invoices/' . $this->invoiceId, $text);
        self::assertStringContainsString('attached as a PDF', $text);
        self::assertNotNull($sent['document_id']);

        $sends = $this->sending->sends(1, $this->invoiceId);
        self::assertCount(1, $sends);
        self::assertSame('accounts@example.com', $sends[0]['sent_to']);
        self::assertSame('en', $sends[0]['language']);
        self::assertTrue($sends[0]['attached']);
        self::assertSame('Amro Saleh', $sends[0]['sent_by_name']);
        self::assertTrue($sends[0]['by_agent']);
        self::assertSame($sent['document_id'], $sends[0]['document_id']);
        self::assertSame([], $this->sending->sends(2, $this->invoiceId), 'another workspace sees none');
    }

    /** WHIT-2032: a second try must not send a second email, so the send is written down first. */
    public function testNoEmailGoesOutThatCannotBeWrittenDown(): void
    {
        RefusedStatement::on($this->pdo, 'INSERT INTO acc_invoice_sends');
        try {
            $this->sending->send(self::actor(1), $this->invoiceId, 'orders@example.com', 'en');
            self::fail('The send was not written down.');
        } catch (\PDOException) {
        }

        self::assertSame([], $this->mailer->sent);
    }

    public function testAnEmailThatDidNotGoOutIsNotInTheList(): void
    {
        $down = new class () implements \Whity\Core\Mail\Mailer {
            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                throw new \RuntimeException('The mail server is away.');
            }
        };
        $sender = new BrandedEmailSender($down, new EmailLayout(), $this->settings);
        $sender->useGate(new EmailGate($this->settings, $this->pdo));
        $sending = new InvoiceSending($this->pdo, null, new TradingEmails($sender, $this->settings), static fn (): string => '');
        try {
            $sending->send(self::actor(1), $this->invoiceId, 'orders@example.com', 'en');
            self::fail('The email went out.');
        } catch (AccountingRejectedException $e) {
            self::assertSame(503, $e->status);
        }

        self::assertSame([], $sending->sends(1, $this->invoiceId));
    }

    public function testSendingIsRefusedForADraftACreditNoteABadAddressAndAnotherWorkspace(): void
    {
        $refusals = [
            'a draft' => fn () => $this->sending->send(self::actor(1), $this->draft()['id'], 'orders@example.com', 'en'),
            'a credit note' => fn () => $this->sending->send(self::actor(1), $this->invoices->credit(1, $this->invoiceId, self::AMRO, [])['invoice']['id'], 'orders@example.com', 'en'),
            'not an address' => fn () => $this->sending->send(self::actor(1), $this->invoiceId, 'orders at example', 'en'),
            'another workspace' => fn () => $this->sending->send(self::actor(2), $this->invoiceId, 'orders@example.com', 'en'),
        ];
        foreach ($refusals as $why => $send) {
            try {
                $send();
                self::fail($why . ' is not sent');
            } catch (AccountingRejectedException $e) {
                self::assertContains($e->status, [404, 409, 422], $why);
            }
        }
        self::assertSame([], $this->mailer->sent);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM acc_invoice_sends'));
    }

    public function testTheHandlerAnswersAnotherWorkspacesInvoiceAsNotFound(): void
    {
        $handler = new AccountingInvoicePapersApiHandler($this->documents, $this->sending, $this->settings, $this->invoices, new BranchAccess($this->pdo, static fn (): array => [null]));
        TenantContext::setTenantId(2);
        $request = new Request('POST', '/api/v1/accounting/invoices/' . $this->invoiceId . '/send', ['Content-Type' => 'application/json'], (string) json_encode(['to' => 'orders@example.com']));
        $request->user = (object) ['profile_id' => self::AMRO];

        self::assertSame(404, $handler->send($request, ['id' => (string) $this->invoiceId])->getStatusCode());
        self::assertSame(404, $handler->sends($request, ['id' => (string) $this->invoiceId])->getStatusCode());
        self::assertSame([], $this->mailer->sent);
    }

    public function testTheRoutesNeedInvoicePermissionsAndTheCustomerAreaOnlyItsOwn(): void
    {
        $permissions = [];
        foreach (AccountingApiSchemas::routes() as $route) {
            $permissions[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
        }
        self::assertSame(CorePermissions::INVOICES_READ, $permissions['POST /api/accounting/invoices/{id:\d+}/print']);
        self::assertSame(CorePermissions::INVOICES_READ, $permissions['GET /api/accounting/invoices/{id:\d+}/sends']);
        self::assertSame(CorePermissions::INVOICES_WRITE, $permissions['POST /api/accounting/invoices/{id:\d+}/send'], 'sending is a write: an agent\'s send waits for approval');

        $paths = array_map(static fn (array $r): string => $r['path'], CustomerAreaApiSchemas::routes());
        self::assertContains('/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}/bills/invoices/{id:\d+}/pdf', $paths);
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /** @return array<string, string|null> */
    private function values(): array
    {
        $resolved = (new InvoiceFieldProvider($this->pdo, $this->settings))->values(1, self::AMRO, self::allowed(), (string) $this->invoiceId);
        self::assertNotNull($resolved);

        return $resolved['values'];
    }

    /** @return array<string, mixed> */
    private function draft(): array
    {
        $cake = $this->items->create(1, [
            'name' => ['en' => 'Birthday cake', 'ar' => 'كعكة عيد ميلاد'], 'unit' => 'pc', 'sale_price_minor' => 45000, 'tax_category' => 'standard',
        ], self::AMRO)['variants'][0]['id'];

        return $this->invoices->create(1, self::AMRO, [
            'contact_id' => 41,
            'lines' => [
                ['variant_id' => $cake, 'quantity' => '2'],
                ['description' => 'Decorating', 'quantity' => '2.5', 'unit_price_minor' => 40000, 'tax_category' => 'exempt', 'account_code' => '4200'],
            ],
        ])['invoice'];
    }

    private static function actor(int $tenantId, int $profileId = self::AMRO): ActingAs
    {
        return new ActingAs($tenantId, $profileId, static fn (string $permission): bool => true);
    }

    /** @return callable(string): bool */
    private static function allowed(): callable
    {
        return static fn (string $permission): bool => true;
    }

    /**
     * @param array<mixed> $node
     * @return list<string>
     */
    private static function fieldPaths(array $node): array
    {
        $paths = [];
        if (($node['type'] ?? null) === 'field' && is_string($node['path'] ?? null)) {
            $paths[] = $node['path'];
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $paths = [...$paths, ...self::fieldPaths($child)];
            }
        }

        return array_values(array_unique($paths));
    }
}
