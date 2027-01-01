<?php

declare(strict_types=1);

namespace Tests\Integration\Proposals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\EditorTemplateFixture;
use Tests\Support\FakeRenderServiceClient;
use Tests\Support\SchemaFromMigrations;
use Tests\Unit\Core\Mail\CapturingMailer;
use Whity\Api\ProposalsApiHandler;
use Whity\Api\PublicProposalsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Document\DocumentArtifactRepository;
use Whity\Core\Document\DocumentArtifactStore;
use Whity\Core\Document\DocumentIssuer;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Document\Issuing\StarterTemplates;
use Whity\Core\Document\Issuing\TemplateIssuing;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Signing\InstanceSealKeys;
use Whity\Core\Document\Slots\TemplateSlotRegistry;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Proposals\Print\ProposalDocuments;
use Whity\Core\Proposals\Print\ProposalFieldProvider;
use Whity\Core\Proposals\Print\ProposalStarter;
use Whity\Core\Proposals\ProposalAnswers;
use Whity\Core\Proposals\ProposalDelivery;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsFactory;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\Rates;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\ResourceRoleAssignmentRepository;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Sales\TradingEmails;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Storage\LocalStorageDriver;

/**
 * A proposal on paper and the customer's answer (WHIT-1480, design section 44
 * §10, PQ.18-PQ.21): the PDF and the email it goes out with, the two links,
 * accepting a phase with what proves it, a copy signed on paper, and
 * workspaces kept apart.
 *
 * The Whity team proposes an ordering app to Example Bakery in two phases.
 */
final class ProposalAnswersRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const BASE = 'https://app.example.com';
    private const STROKES = ['width' => 300, 'height' => 100, 'strokes' => [[[10, 10], [60, 40], [120, 20], [150, 60], [180, 30], [210, 70], [240, 40], [260, 50]]]];
    private const SCAN = "%PDF-1.7\nsigned\n%%EOF";

    private PDO $pdo;
    private InventoryDb $db;
    private Proposals $proposals;
    private ProposalDocuments $documents;
    private ProposalDelivery $delivery;
    private ProposalAnswers $answers;
    private FakeRenderServiceClient $render;
    private CapturingMailer $mailer;
    private SettingsService $settings;
    private ArraySharedStore $store;
    private string $root;
    private int $catalogId;
    /** @var array<string, int> option key => id */
    private array $options = [];

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, company_id, is_customer, is_supplier, email) VALUES
             (41, 1, 'Example Bakery', 'company', NULL, true, false, ''), (42, 1, 'Ibrahim Mansour', 'person', 41, true, false, 'ibrahim@example.com')"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setTenant(1, SettingsRegistry::BILLING_DEFAULT_CURRENCY, 'JOD');
        $this->settings->setGlobal(SettingsRegistry::DOCUMENTS_RENDER_ENABLED, 'true');
        $this->db = new InventoryDb($this->pdo);
        $this->proposals = ProposalsFactory::reader($this->pdo, $this->settings);
        $this->seedCatalog();

        $this->root = sys_get_temp_dir() . '/whity-proposals-' . bin2hex(random_bytes(6));
        $driver = new LocalStorageDriver($this->root);
        $this->render = new FakeRenderServiceClient();
        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $database->setMaxLifetimeSeconds(86400);
        $database->setPingIntervalSeconds(86400);
        $database->forceConnect();
        $documents = new DocumentRepository($this->pdo);
        $artifacts = new DocumentArtifactRepository($this->pdo);
        $files = new DocumentArtifactStore($driver);
        $editor = new EditorTemplateFixture(
            $this->pdo, $this->settings, new RoleChecker($database, new PermissionRegistry()), $this->render, new DocumentIssuer($this->pdo, $documents, $artifacts, $files), $documents,
            new DocumentVisibilityPolicy(new RouteRecipientRepository($this->pdo), new ResourceRoleAssignmentRepository($this->pdo, new ResourceTypeRegistry())),
        );
        $editor->fields->add($this->provider());
        $issuing = new TemplateIssuing(
            $editor->issuing, $editor->fields, $this->settings, static fn (int $id, int $tenantId): ?array => $editor->sourceRepo->findById($id, $tenantId), new TemplateSlotRegistry(),
        );
        $this->documents = new ProposalDocuments(
            $this->proposals, new StarterTemplates($this->pdo, $editor->sourceRepo, $editor->versions), static fn (): TemplateIssuing => $issuing,
            static function (int $tenantId, int $id) use ($artifacts): ?array {
                $a = $artifacts->findLatestForDocument($id, $tenantId);

                return $a === null ? null : ['storage_key' => (string) $a['storage_key'], 'content_type' => (string) $a['content_type'], 'sha256' => (string) $a['checksum_sha256']];
            },
            static fn (string $key): string => $files->get($key),
        );
        $this->mailer = new CapturingMailer();
        $sender = new BrandedEmailSender($this->mailer, new EmailLayout(), $this->settings);
        $sender->useGate(new EmailGate($this->settings, $this->pdo));
        $this->delivery = new ProposalDelivery($this->proposals, self::BASE . '/', $this->documents, new TradingEmails($sender, $this->settings), self::actingAs());
        $this->answers = new ProposalAnswers(
            $this->proposals, $this->db, 'pepper', new InstanceSealKeys($this->pdo, new EncryptedSecretStore(['v1' => 'proposal-answers-test-key-32-chars!'], 'v1')), $this->documents, $driver,
        );
        $this->store = new ArraySharedStore();
        TenantContext::reset();
        TenantContext::setTenantId(1);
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

    public function testItGoesOutWithItsPdfTheScopeLinkAndAnEmail(): void
    {
        $id = $this->draft('both');
        $sent = $this->delivery->send(1, $id, self::AMRO);

        self::assertTrue($sent['sent']);
        self::assertTrue($sent['emailed']);
        self::assertNotNull($sent['document_id']);
        self::assertSame($sent['document_id'], $sent['proposal']['document_id']);
        [$to, $subject, $text] = $this->mailer->sent[0];
        self::assertSame(['ibrahim@example.com', 'PRP-0001'], [$to, $sent['proposal']['number']]);
        self::assertStringContainsString('PRP-0001', $subject);
        self::assertStringContainsString((string) $sent['link'], $text);
        self::assertStringContainsString('JOD 1,', $text);

        $paper = (string) json_encode($this->render->calls, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['Online ordering', 'الطلب عبر الإنترنت', 'Delivery', 'Sales tax 16%'] as $words) {
            self::assertStringContainsString($words, $paper);
        }
        self::assertSame("%PDF-1.4\nfake\n%%EOF", $this->answers->pdf(1, $id)['bytes']);

        // Sending again without an email, and a customer without one.
        $quiet = $this->delivery->send(1, $this->draft(), self::AMRO, false, false);
        self::assertSame([true, false], [$quiet['sent'], $quiet['emailed']]);
        self::assertCount(1, $this->mailer->sent);
        self::assertStringStartsWith(self::BASE . '/proposal/', $this->delivery->newLink(1, $id));
    }

    /** WHIT-2334: archiving a rate used to turn the drafts under it to no tax, and they could go out like that. */
    public function testADraftWhoseTaxIsArchivedWaitsForAnotherAndWhatWentOutStays(): void
    {
        $accounting = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        $taxes = new \Whity\Core\Accounting\Taxes($accounting, new \Whity\Core\Accounting\AccountingWorkspace($accounting, static fn (int $t): string => 'JOD'));
        $about = fn (int $id): array => array_intersect_key($this->proposals->get(1, $id), ['tax_bp' => 1, 'tax_over' => 1]) + ['total' => $this->proposals->get(1, $id)['totals']['total_minor']];

        $none = $this->draft();
        $p = $this->proposals->update(1, $none, ['tax_category' => 'luxury']);
        self::assertSame([0, false, []], [$p['tax_bp'], $p['tax_over'], $p['problems']], 'a category no code here ever had stays as it was');

        $standard = (int) array_column($taxes->list(1), 'id', 'code')['JO-GST-16'];
        $taxes->create(1, ['code' => 'GST-8.5', 'name' => 'Reduced', 'direction' => 'output', 'rate_bp' => 850]);
        [$sent] = $this->sent();
        [$accepted] = $this->sent();
        foreach ($this->phases($accepted) as $phase) {
            $this->pdo->exec("UPDATE sales_quotes SET status = 'accepted' WHERE id = (SELECT quote_id FROM prop_phase_quotes WHERE id = {$phase})");
        }
        $draft = $this->draft();
        $before = [$about($sent), $about($accepted)];
        self::assertSame([1600, 1600], [$before[0]['tax_bp'], $about($draft)['tax_bp']]);

        $taxes->archive(1, $standard);
        self::assertSame($before, [$about($sent), $about($accepted)]);
        $p = $this->proposals->get(1, $draft);
        self::assertSame([0, true, ['tax_over']], [$p['tax_bp'], $p['tax_over'], array_column($p['problems'], 'code')]);
        self::assertSame(['code:gst-8.5', 'exempt', 'zero'], array_column($p['tax_rates'], 'category'));
        $code = function () use ($draft): string {
            try {
                $this->proposals->send(1, $draft, self::AMRO, true);
            } catch (\Whity\Core\Proposals\ProposalsRejectedException $e) {
                return (string) $e->extra['code'];
            }
            self::fail('It went out without tax');
        };
        self::assertSame('tax_over', $code());

        $p = $this->proposals->update(1, $draft, ['tax_category' => 'code:gst-8.5']);
        self::assertSame([850, false, []], [$p['tax_bp'], $p['tax_over'], $p['problems']]);
        $out = $this->proposals->send(1, $draft, self::AMRO, true)['proposal'];
        self::assertSame(['sent', 850, $p['totals']['total_minor']], [$out['status'], $out['tax_bp'], $out['totals']['total_minor']]);

        $free = $this->draft();
        self::assertSame([], $this->proposals->update(1, $free, ['tax_category' => 'zero'])['problems'], 'no tax is a choice');
        $this->refused('tax_category', fn () => $this->proposals->update(1, $free, ['tax_category' => 'code:' . str_repeat('a', 36)]));
    }

    public function testItGoesOutEvenWhenThePaperCannotBeMade(): void
    {
        $this->render->throwOnRender = true;
        $sent = $this->delivery->send(1, $this->draft(), self::AMRO);

        self::assertTrue($sent['sent']);
        self::assertNotNull($sent['link']);
        self::assertSame('sent', $sent['proposal']['status']);
    }

    public function testADraftPrintsAWorkingCopyAgainOnlyWhenItChanges(): void
    {
        $id = $this->draft();
        $actor = self::actingAs()(1, self::AMRO);
        $first = $this->documents->print($actor, $id);
        self::assertNotNull($first['pdf']);
        self::assertSame($first['document_id'], $this->documents->print($actor, $id)['document_id']);
        $this->proposals->removeItem(1, $id, $this->options['driver']);
        self::assertNotSame($first['document_id'], $this->documents->print($actor, $id)['document_id']);
        self::assertNull($this->proposals->get(1, $id)['document_id'], 'a working copy is not the paper it goes out as');
    }

    /** WHIT-2334: the paper says what the screen does, in a template nobody has to change. */
    public function testADraftPrintedWhileItsTaxIsArchivedSaysItsTotalHasNone(): void
    {
        $accounting = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        $taxes = new \Whity\Core\Accounting\Taxes($accounting, new \Whity\Core\Accounting\AccountingWorkspace($accounting, static fn (int $t): string => 'JOD'));
        $standard = (int) array_column($taxes->list(1), 'id', 'code')['JO-GST-16'];
        $actor = self::actingAs()(1, self::AMRO);
        $yes = static fn (string $permission): bool => true;
        $values = fn (int $id): array => $this->provider()->values(1, self::AMRO, $yes, (string) $id)['values'] ?? [];
        $about = static fn (array $all): array => array_filter($all, static fn (string $path): bool => preg_match('/^proposal\.(tax|total|totals\..*|phases\.\d+\.(tax|total))$/', $path) === 1, ARRAY_FILTER_USE_KEY);
        $rtl = static fn (string $text): string => "\u{2067}" . $text . "\u{2069}";

        $drafts = ['en' => $this->draft('en'), 'ar' => $this->draft('ar'), 'both' => $this->draft('both')];
        [$sent] = $this->sent();
        [$accepted] = $this->sent();
        $this->answers->accept(1, $accepted, $this->phases($accepted)[0], ['name' => 'Ibrahim Mansour', 'agreed' => true, 'language' => 'en'], '203.0.113.9');
        $usable = $about($values($drafts['en']));
        self::assertSame([
            'proposal.tax' => 'JOD 192.800', 'proposal.total' => 'JOD 1,397.800',
            'proposal.totals.1.label' => 'Price before tax', 'proposal.totals.1.label_ar' => $rtl('السعر قبل الضريبة'), 'proposal.totals.1.amount' => 'JOD 1,205.000',
            'proposal.totals.2.label' => 'Sales tax 16%', 'proposal.totals.2.label_ar' => $rtl('ضريبة المبيعات 16%'), 'proposal.totals.2.amount' => 'JOD 192.800',
            'proposal.totals.3.label' => 'Total with tax', 'proposal.totals.3.label_ar' => $rtl('الإجمالي مع الضريبة'), 'proposal.totals.3.amount' => 'JOD 1,397.800',
            'proposal.totals.count' => '3',
        ], array_filter($usable, static fn (string $path): bool => !str_contains($path, 'phases'), ARRAY_FILTER_USE_KEY), 'a tax that can be used prints as it did');
        self::assertSame('JOD 620.600', $usable['proposal.phases.1.total']);

        $print = fn (int $id): array => $this->documents->print($actor, $id);
        $before = array_map($print, $drafts + ['sent' => $sent, 'accepted' => $accepted]);
        $out = [$values($sent), $values($accepted)];
        $kept = $this->documentsKept();
        $taxes->archive(1, $standard);

        self::assertSame($out, [$values($sent), $values($accepted)], 'what went out prints the same');
        foreach (['sent' => $sent, 'accepted' => $accepted] as $which => $id) {
            self::assertSame($before[$which], $print($id));
        }
        $said = ['en' => ['Not counted', 'JOD 1,205.000 without tax'], 'ar' => ['غير محسوبة', 'JOD 1,205.000 بدون ضريبة'], 'both' => ['Not counted · ' . $rtl('غير محسوبة'), 'JOD 1,205.000 without tax · ' . $rtl('بدون ضريبة')]];
        foreach ($drafts as $language => $id) {
            $now = $values($id);
            self::assertSame($said[$language], [$now['proposal.tax'], $now['proposal.total']]);
            self::assertSame($said[$language][0], $now['proposal.phases.1.tax']);
            self::assertStringStartsWith('JOD ', $now['proposal.phases.1.total']);
            self::assertStringEndsWith(substr($said[$language][1], strlen('JOD 1,205.000')), $now['proposal.phases.1.total']);
            self::assertSame(
                [['Price before tax', $rtl('السعر قبل الضريبة'), 'JOD 1,205.000'], ['Total without tax', $rtl('الإجمالي بدون ضريبة'), 'JOD 1,205.000'],
                    ['No tax is counted here. The tax this proposal had can\'t be used any more.', $rtl('لا ضريبة محسوبة هنا. لم يعد ممكنًا استخدام ضريبة هذا العرض.'), null]],
                array_map(static fn (int $i): array => [$now["proposal.totals.{$i}.label"], $now["proposal.totals.{$i}.label_ar"], $now["proposal.totals.{$i}.amount"]], [1, 2, 3])
            );
            self::assertSame('3', $now['proposal.totals.count']);
            self::assertNotSame($before[$language]['document_id'], $print($id)['document_id'], 'a new copy, not the one printed with tax');
        }
        self::assertSame($kept, array_intersect_key($this->documentsKept(), $kept), 'the papers already made are untouched');

        $taxes->archive(1, $standard, false);
        self::assertSame($usable, $about($values($drafts['en'])));
        self::assertSame($before['en'], $print($drafts['en']), 'the copy it had');
    }

    /** A rate of 0% leaves the amounts as they were, so only the words tell the two papers apart. */
    public function testADraftPrintedAgainOnceItsZeroRateIsArchivedIsANewCopy(): void
    {
        $accounting = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        $taxes = new \Whity\Core\Accounting\Taxes($accounting, new \Whity\Core\Accounting\AccountingWorkspace($accounting, static fn (int $t): string => 'JOD'));
        $exempt = (int) array_column($taxes->list(1), 'id', 'code')['JO-EXEMPT'];
        $actor = self::actingAs()(1, self::AMRO);
        $id = $this->draft();
        $this->proposals->update(1, $id, ['tax_category' => 'exempt']);
        $first = $this->documents->print($actor, $id)['document_id'];
        $taxes->archive(1, $exempt);

        self::assertNotSame($first, $this->documents->print($actor, $id)['document_id']);
    }

    /** @return array<int, string> document => the hash of its PDF */
    private function documentsKept(): array
    {
        $rows = $this->pdo->query('SELECT a.document_id, f.checksum_sha256 FROM document_artifacts a JOIN stored_files f ON f.id = a.stored_file_id ORDER BY a.id');
        self::assertNotFalse($rows);

        return array_column($rows->fetchAll(PDO::FETCH_ASSOC), 'checksum_sha256', 'document_id');
    }

    public function testTheStarterOnlyNamesFieldsAProposalFills(): void
    {
        $paths = [];
        foreach ($this->provider()->groups(1) as $group) {
            foreach ($group['items'] as $item) {
                $paths[$item['path']] = true;
            }
        }
        foreach (['en', 'ar', 'both'] as $lang) {
            $used = self::fieldPaths((new ProposalStarter())->build($lang)['blocks']);
            self::assertContains('proposal.link', $used, 'the QR opens the full scope');
            foreach ($used as $path) {
                self::assertTrue(str_starts_with($path, 'company.') || str_starts_with($path, 'document.') || isset($paths[$path]), "the proposal ({$lang}) prints {$path}");
            }
        }
        $template = $this->documents->templateId(1, 'both');
        self::assertSame($template, $this->documents->templateId(1, 'both'), 'seeded once');
        self::assertNotSame($template, $this->documents->templateId(2, 'both'), 'each workspace has its own');
    }

    public function testNothingPrintsWithoutThePermissionOrFromAnotherWorkspace(): void
    {
        $id = (string) $this->draft();
        $provider = $this->provider();
        $yes = static fn (string $permission): bool => true;

        self::assertNotNull($provider->values(1, self::AMRO, $yes, $id));
        self::assertNull($provider->values(1, self::AMRO, static fn (string $permission): bool => false, $id));
        self::assertNull($provider->values(2, self::AMRO, $yes, $id));
        self::assertSame([], $provider->records(2, self::AMRO, $yes, '', 10));
    }

    public function testACustomerAcceptsOnePhaseAndWhatProvesItIsSealed(): void
    {
        [$id, $token] = $this->sent();
        [$launch, $delivery] = $this->phases($id);
        $this->refused('agreed', fn () => $this->answers->accept(1, $id, $launch, ['name' => 'Ibrahim Mansour'], '203.0.113.9'));
        $this->refused('name', fn () => $this->answers->accept(1, $id, $launch, ['name' => ' ', 'agreed' => true], '203.0.113.9'));

        $page = $this->answers->accept(1, $id, $launch, ['name' => 'Ibrahim Mansour', 'agreed' => true, 'language' => 'en'], '203.0.113.9');
        self::assertSame(['accepted', 'sent'], array_column($page['phases'], 'status'));
        self::assertSame('Ibrahim Mansour', $page['phases'][0]['decided_by_name']);

        $kept = $this->answers->evidence(1, $id, $launch);
        $e = $kept['evidence'];
        self::assertNotNull($e);
        self::assertSame(['PRP-0001', 'online', 'Ibrahim Mansour', 'JOD'], [$e['proposal'], $e['how'], $e['name'], $e['currency']]);
        self::assertSame('I accept "First launch", its scope in Annex A and its terms.', $e['agreed']);
        self::assertSame(hash('sha256', "%PDF-1.4\nfake\n%%EOF"), $e['document_sha256']);
        self::assertStringNotContainsString('203.0.113.9', (string) json_encode($e), 'only a hash of the address is kept');
        self::assertSame([true, true, true], [$kept['sealed'], $kept['seal_valid'], $kept['content_unchanged']]);

        // Changing what was kept, or what was agreed to, shows.
        $this->pdo->exec("UPDATE prop_phase_quotes SET evidence = REPLACE(evidence, 'Ibrahim', 'Emad') WHERE id = {$launch}");
        self::assertFalse($this->answers->evidence(1, $id, $launch)['seal_valid']);
        $this->pdo->exec("UPDATE prop_proposal_items SET price_minor = price_minor - 1000 WHERE proposal_id = {$id}");
        self::assertFalse($this->answers->evidence(1, $id, $launch)['content_unchanged']);

        self::assertSame('declined', $this->answers->decline(1, $id, $delivery, 'Ibrahim Mansour', 'Next year')['phases'][1]['status']);
        $this->assertStatus(409, fn () => $this->answers->accept(1, $id, $delivery, ['name' => 'Ibrahim Mansour', 'agreed' => true], null));
        self::assertNull($this->answers->evidence(1, $id, $delivery)['evidence']);
        self::assertSame(['tenant_id' => 1, 'proposal_id' => $id], $this->answers->byToken($token));
    }

    public function testASignatureIsDrawnWhenTheProposalAsksForOne(): void
    {
        [$id] = $this->sent(['ask_signature' => true]);
        [$launch] = $this->phases($id);
        self::assertTrue($this->answers->page(1, $id)['ask_signature']);
        $this->refused('signature', fn () => $this->answers->accept(1, $id, $launch, ['name' => 'Ibrahim Mansour', 'agreed' => true], null));
        $this->answers->accept(1, $id, $launch, ['name' => 'Ibrahim Mansour', 'agreed' => true, 'language' => 'ar', 'signature' => self::STROKES], null);

        $kept = $this->answers->evidence(1, $id, $launch);
        self::assertTrue($kept['seal_valid']);
        self::assertCount(1, $kept['evidence']['signature']['strokes'] ?? []);
        self::assertStringContainsString('«الإطلاق الأول»', $kept['evidence']['agreed'] ?? '');
    }

    public function testAPhaseSignedOnPaperKeepsTheScan(): void
    {
        [$id] = $this->sent();
        [$launch, $delivery] = $this->phases($id);
        $handler = $this->staff();
        $params = ['id' => (string) $id, 'phaseId' => (string) $launch];

        self::assertSame(422, $handler->acceptOnPaper($this->form('', self::SCAN), $params)->getStatusCode(), 'who signed');
        self::assertSame(422, $handler->acceptOnPaper($this->form('Ibrahim Mansour', 'MZ not a scan'), $params)->getStatusCode());
        $done = $handler->acceptOnPaper($this->form('Ibrahim Mansour', self::SCAN), $params);
        self::assertSame(200, $done->getStatusCode(), $done->getBody());
        self::assertSame(409, $handler->acceptOnPaper($this->form('Ibrahim Mansour', self::SCAN), $params)->getStatusCode());

        $scan = $handler->scan($this->get(), $params);
        self::assertSame([200, self::SCAN, 'application/pdf'], [$scan->getStatusCode(), $scan->getBody(), self::header($scan, 'Content-Type')]);
        $kept = self::data($handler->evidence($this->get(), $params));
        self::assertSame(['paper', hash('sha256', self::SCAN), true], [$kept['evidence']['how'], $kept['evidence']['scan_sha256'], $kept['seal_valid']]);
        self::assertSame('signed.pdf', $kept['scan']['filename']);
        self::assertSame(404, $handler->scan($this->get(), ['id' => (string) $id, 'phaseId' => (string) $delivery])->getStatusCode());

        $printed = $handler->print($this->get(), ['id' => (string) $id]);
        self::assertSame([200, 'application/pdf'], [$printed->getStatusCode(), self::header($printed, 'Content-Type')]);
    }

    public function testThePublicPagesOpenByTheirOwnLinkOnly(): void
    {
        $sent = $this->proposals->send(1, $this->draft(), self::AMRO);
        $token = (string) $sent['token'];
        $scope = (string) $sent['scope_token'];
        $handler = new PublicProposalsApiHandler($this->answers, $this->store, null, static fn (int $tenantId): string => 'Whity team');
        $open = static function (string $what, string $link, array $more = [], ?array $body = null) use ($handler): Response {
            // The link, not the caller, says which workspace it is.
            TenantContext::reset();
            $request = new Request($body === null ? 'GET' : 'POST', '/x', ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));

            return $handler->{$what}($request, ['token' => $link] + $more);
        };

        $page = self::data($open('show', $token));
        self::assertSame(['PRP-0001', 'Example Bakery', 'Whity team'], [$page['number'], $page['customer'], $page['workspace']['name']]);
        self::assertSame(['First launch', 'Delivery'], array_map(static fn (array $p): string => $p['names']['en'], $page['phases']));
        self::assertSame(array_sum(array_map(static fn (array $p): int => array_column($p['totals'], 'minor', 'key')['total'], $page['phases'])), array_column($page['totals'], 'minor', 'key')['total']);
        self::assertStringNotContainsString('Amro', (string) json_encode($page), 'nobody on the team by name');

        $annex = self::data($open('scope', $scope));
        self::assertStringNotContainsString('minor', (string) json_encode($annex), 'no prices');
        self::assertStringNotContainsString('Example Bakery', (string) json_encode($annex), 'nothing about the customer');
        self::assertSame(404, $open('show', $scope)->getStatusCode(), 'the scope link opens only the scope');
        self::assertSame(404, $open('scope', $token)->getStatusCode());
        self::assertSame(404, $open('show', str_repeat('0', 64))->getStatusCode());

        $phase = ['phaseId' => (string) $page['phases'][0]['id']];
        self::assertSame(422, $open('accept', $token, $phase, ['name' => 'Ibrahim Mansour'])->getStatusCode());
        self::assertSame(404, $open('accept', $token, ['phaseId' => '999999'], ['name' => 'Ibrahim Mansour', 'agreed' => true])->getStatusCode());
        $accepted = $open('accept', $token, $phase, ['name' => 'Ibrahim Mansour', 'agreed' => true]);
        self::assertSame([200, 'no-store'], [$accepted->getStatusCode(), self::header($accepted, 'Cache-Control')]);
        self::assertSame(200, $open('decline', $token, ['phaseId' => (string) $page['phases'][1]['id']], ['reason' => 'Next year'])->getStatusCode());
        self::assertSame(404, $open('pdf', $token)->getStatusCode(), 'sent without its paper');

        $new = $this->proposals->newLink(1, $page['phases'] === [] ? 0 : (int) $sent['proposal']['id']);
        self::assertSame(404, $open('show', $token)->getStatusCode(), 'the old link stops working');
        self::assertSame(200, $open('show', $new)->getStatusCode());
    }

    public function testAnotherWorkspaceReachesNothing(): void
    {
        [$id] = $this->sent();
        [$launch] = $this->phases($id);
        $this->assertStatus(404, fn () => $this->answers->evidence(2, $id, $launch));
        $this->assertStatus(404, fn () => $this->answers->scan(2, $id, $launch));
        $this->assertStatus(404, fn () => $this->answers->accept(2, $id, $launch, ['name' => 'X', 'agreed' => true], null));
        $this->assertStatus(404, fn () => $this->answers->acceptOnPaper(2, $id, $launch, 'X', ['bytes' => self::SCAN, 'filename' => 'x.pdf'], self::AMRO));
        $this->assertStatus(404, fn () => $this->answers->pdf(2, $id));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function seedCatalog(): void
    {
        $jod = static fn (int $t): string => 'JOD';
        $catalog = new Catalog($this->db, $jod);
        $this->catalogId = $catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات'], 'round_to_minor' => 5000], self::AMRO)['id'];
        $launch = $catalog->createGroup(1, $this->catalogId, ['key' => 'launch', 'name' => ['en' => 'First launch', 'ar' => 'الإطلاق الأول'], 'is_phase' => true])['id'];
        $delivery = $catalog->createGroup(1, $this->catalogId, ['key' => 'delivery', 'name' => ['en' => 'Delivery', 'ar' => 'التوصيل'], 'is_phase' => true])['id'];
        $server = (new PriceBook($this->db))->create(1, [
            'provider' => 'Example Hosting', 'item' => ['en' => 'Server', 'ar' => 'خادم'], 'unit' => 'month', 'price_minor' => 9000, 'currency' => 'JOD',
            'source_url' => 'https://example.com/prices', 'checked_on' => gmdate('Y-m-d'),
        ], self::AMRO)['id'];
        foreach ([
            ['order', $launch, 'Online ordering', 'الطلب عبر الإنترنت', 960, ['includes' => ['en' => "- A basket\n- Order history", 'ar' => "- سلة\n- سجل الطلبات"], 'costs' => [['price_entry_id' => $server, 'quantity' => 1]]]],
            ['driver', $delivery, 'Driver app', 'تطبيق السائق', 1200, []],
        ] as [$key, $group, $en, $ar, $minutes, $more]) {
            $option = $catalog->createOption(1, $this->catalogId, ['key' => $key, 'group_id' => $group, 'name' => ['en' => $en, 'ar' => $ar], 'default_minutes' => $minutes] + $more, self::AMRO);
            $this->options[$key] = $option['id'];
            $catalog->publish(1, $option['id'], 'First version', self::AMRO);
        }
        (new Rates($this->db))->approve(1, $this->catalogId, ['rate_minor' => 33500], self::AMRO);
    }

    /** @param array<string, mixed> $more */
    private function draft(string $language = 'en', array $more = []): int
    {
        $id = $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'contact_id' => 42, 'title' => 'Ordering app', 'language' => $language] + $more)['proposal']['id'];
        foreach ($this->options as $option) {
            $this->proposals->addItem(1, $id, ['option_id' => $option]);
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $more
     * @return array{0: int, 1: string} the proposal and the customer's token
     */
    private function sent(array $more = []): array
    {
        $id = $this->draft('en', $more);
        $link = (string) $this->delivery->send(1, $id, self::AMRO, false, false)['link'];

        return [$id, substr($link, -64)];
    }

    /** @return list<int> */
    private function phases(int $id): array
    {
        return array_column($this->proposals->get(1, $id)['contracts'], 'phase_id');
    }

    private function provider(): ProposalFieldProvider
    {
        return new ProposalFieldProvider($this->pdo, fn (): Proposals => $this->proposals, $this->settings);
    }

    private function staff(): ProposalsApiHandler
    {
        return new ProposalsApiHandler(
            $this->proposals, new Rates($this->db), static fn (int $t, ?int $actor): DealViewer => DealViewer::everyone(), $this->delivery, $this->answers, $this->documents, self::actingAs(),
        );
    }

    /** @return \Closure(int, int): ActingAs */
    private static function actingAs(): \Closure
    {
        return static fn (int $tenantId, int $profileId): ActingAs => new ActingAs($tenantId, $profileId, static fn (string $permission): bool => true);
    }

    private function get(): Request
    {
        $request = new Request('GET', '/x', [], '');
        $request->user = (object) ['profile_id' => self::AMRO];

        return $request;
    }

    private function form(string $name, string $bytes): Request
    {
        $b = 'whityproposal';
        $body = "--{$b}\r\nContent-Disposition: form-data; name=\"name\"\r\n\r\n{$name}\r\n"
            . "--{$b}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"signed.pdf\"\r\nContent-Type: application/pdf\r\n\r\n{$bytes}\r\n--{$b}--\r\n";
        $request = new Request('POST', '/x', ['Content-Type' => 'multipart/form-data; boundary=' . $b], $body);
        $request->user = (object) ['profile_id' => self::AMRO];

        return $request;
    }

    private function refused(string $field, \Closure $work): void
    {
        try {
            $work();
            self::fail('refused: ' . $field);
        } catch (ProposalsRejectedException $e) {
            self::assertSame($field, $e->extra['field'] ?? null, $e->clientMessage);
        }
    }

    private function assertStatus(int $status, \Closure $work): void
    {
        try {
            $work();
            self::fail('refused: ' . $status);
        } catch (ProposalsRejectedException $e) {
            self::assertSame($status, $e->status, $e->clientMessage);
        }
    }

    private static function header(Response $response, string $name): ?string
    {
        return array_change_key_case($response->getHeaders())[strtolower($name)] ?? null;
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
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
