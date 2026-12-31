<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Form\FormRepository;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Search\CoreSearchSources;
use Whity\Core\Search\DocumentsSearchSource;
use Whity\Core\Search\RankedSearchSource;
use Whity\Core\Search\SearchContext;
use Whity\Core\Search\SearchIndex;
use Whity\Core\Search\SearchQuery;
use Whity\Core\Search\SearchService;
use Whity\Core\Text\SearchText;

/**
 * `GET /api/search` on a real engine (WHIT-783): Arabic folding in SQL agrees
 * with the PHP fold, each type is searched only with its list permission, the
 * document rule matches the document list's, and no tenant leaks into another.
 */
final class SearchRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const OTHER  = 2;
    private const ME     = 101;
    private const PEER   = 202;
    private const ROLE   = 301;

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->seed();
    }

    // ---- folding ----

    public function testTheSqlFoldAgreesWithThePhpFold(): void
    {
        $samples = ['أحمد', 'إبراهيم', 'آمنة', 'مدرسة', 'مستشفى', 'مُحَمَّد', 'العـــربية', 'ٱلله', 'Example Bakery', 'INVOICE'];
        $expr    = SearchText::sqlFold(':value');
        foreach ($samples as $sample) {
            $stmt = $this->pdo->prepare('SELECT ' . $expr . ' AS folded');
            $stmt->execute([':value' => $sample]);
            self::assertSame(SearchText::fold($sample), $stmt->fetchColumn(), $sample);
        }
    }

    public function testTheQueryFoldsDigitsAndSpaces(): void
    {
        self::assertSame('فاتوره 2026', SearchText::fold('  فاتورة   ٢٠٢٦ '));
        self::assertSame('احمد', SearchText::fold('أَحْمَد'));
    }

    // ---- with and without the index ----

    /** PostgreSQL without pg_trgm finds the same, only slower. */
    public function testTheIndexChangesNothingThatIsFound(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Only PostgreSQL has the index.');
        }
        foreach (array_keys(SearchIndex::COLUMNS) as $table) {
            self::assertTrue(SearchIndex::isBuilt($this->pdo, $table), $table);
        }
        $all = [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL];
        $typed = ['example', 'recipt bakery', 'مدرسه احمد', 'المدرسة', 'مدرصة', 'bakery nowhere', 'private memo', 'ab', 'withdrawn', 'today'];
        $with = array_map(fn (string $q): array => $this->search($q, $all), $typed);

        foreach (array_keys(SearchIndex::COLUMNS) as $table) {
            $this->pdo->exec('DROP INDEX ' . SearchIndex::name($table));
        }
        (new \ReflectionProperty(SearchIndex::class, 'built'))->setValue(null, null);
        self::assertFalse(SearchIndex::isBuilt($this->pdo, 'documents'));

        self::assertSame($with, array_map(fn (string $q): array => $this->search($q, $all), $typed));
    }

    /** The database uses the index only for the very expression it holds. */
    public function testTheDatabaseCanUseTheIndex(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Only PostgreSQL has the index.');
        }
        $this->pdo->exec('SET enable_seqscan = off');
        foreach (array_keys(SearchIndex::COLUMNS) as $table) {
            $plan = $this->pdo->query("EXPLAIN SELECT x.id FROM {$table} x WHERE " . SearchIndex::words($table, 'x') . " ~ 'bakery'");
            self::assertNotFalse($plan);
            self::assertStringContainsString(SearchIndex::name($table), implode("\n", $plan->fetchAll(PDO::FETCH_COLUMN)));
        }
    }

    // ---- money and bookings ----

    public function testMoneyIsFoundOnlyWithItsOwnPermissionAndInTheReadersBranches(): void
    {
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, created_at) VALUES
            (71, 1, NULL, 'North', 'north', CURRENT_TIMESTAMP), (72, 1, NULL, 'South', 'south', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (81, 1, 'Orbit Repairs'), (82, 2, 'Orbit Elsewhere')");
        $this->pdo->exec("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, due_date, status, currency, total_minor) VALUES
            (91, 1, 'sale', 'INV-91', 81, '2026-12-04', '2027-01-04', 'issued', 'USD', 52250), (92, 1, 'sale', 'INV-92', 81, '2026-12-05', '2027-01-04', 'issued', 'JOD', 522500),
            (93, 1, 'purchase', 'BILL-93', 81, '2026-12-05', '2027-01-04', 'issued', 'USD', 100), (94, 2, 'sale', 'INV-94', 82, '2026-12-05', '2027-01-04', 'issued', 'USD', 52200)");
        $this->pdo->exec("INSERT INTO acc_accounts (id, tenant_id, code, name, type) VALUES (1, 1, '4000', 'Sales', 'income')");
        $this->pdo->exec("INSERT INTO acc_tax_codes (id, tenant_id, code, name, direction) VALUES (1, 1, 'none', 'None', 'sale')");
        $this->pdo->exec('INSERT INTO acc_invoice_lines (tenant_id, invoice_id, line_no, quantity, unit_price_minor, tax_code_id, total_minor, account_id, ou_id) VALUES (1, 91, 1, 1, 1, 1, 1, 1, 71), (1, 92, 1, 1, 1, 1, 1, 1, 72)');
        $this->pdo->exec("INSERT INTO sales_quotes (id, tenant_id, number, status, contact_id, issue_date, valid_until, currency, total_minor, replaces_id) VALUES
            (95, 1, 'QT-95', 'sent', 81, '2026-12-05', '2027-01-05', 'USD', 100, NULL), (96, 1, 'QT-96', 'replaced', 81, '2026-12-05', '2027-01-05', 'USD', 100, NULL), (97, 1, 'QT-97', 'draft', 81, '2026-12-05', '2027-01-05', 'USD', 100, 95)");
        $everything = [CorePermissions::INVOICES_READ, CorePermissions::BILLS_READ, CorePermissions::QUOTES_READ, CorePermissions::CONTACTS_READ];

        self::assertSame(['bill' => ['93'], 'contact' => ['81'], 'invoice' => ['92', '91'], 'quote' => ['95']], $this->ids('orbit', $everything));
        // The customer's name on an invoice is no way around the permission for either.
        self::assertSame(['invoice' => ['92', '91']], $this->ids('orbit', [CorePermissions::INVOICES_READ]));
        self::assertSame(['contact' => ['81']], $this->ids('orbit', [CorePermissions::CONTACTS_READ]));
        self::assertSame(['invoice' => ['92', '91']], $this->ids('522', [CorePermissions::INVOICES_READ]));

        foreach (['orbit', 'orbti', '522', 'unpaid', 'december 2026', 'invoice orbit'] as $typed) {
            self::assertSame(['invoice' => ['91']], $this->ids($typed, [CorePermissions::INVOICES_READ], [71]), $typed);
        }
        self::assertSame([], $this->ids('INV-92', [CorePermissions::INVOICES_READ], [71]));
        self::assertSame([], $this->ids('orbit', [CorePermissions::INVOICES_READ], []));
        self::assertSame([], $this->ids('orbit', [CorePermissions::BILLS_READ], [71]));
    }

    /** Text inside a record is found by those who may open the record and read that text, and by nobody else. */
    public function testTextInsideRecordsIsFoundOnlyByThoseWhoMayReadIt(): void
    {
        $pdo = $this->pdo;
        $note = $pdo->prepare('INSERT INTO crm_activities (tenant_id, kind, deal_id, contact_id, lead_id, body, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $pdo->exec("INSERT INTO contacts (id, tenant_id, name, notes) VALUES (81, 1, 'Orbit Repairs', 'Fixes the walnut cabinets'), (82, 2, 'Orbit Elsewhere', 'walnut'), (83, 1, 'Learnco', ''), (84, 1, 'Sunrise', '')");
        $pdo->exec("INSERT INTO crm_pipelines (id, tenant_id, name) VALUES (1, 1, 'Sales')");
        $pdo->exec("INSERT INTO crm_stages (id, tenant_id, pipeline_id, name) VALUES (1, 1, 1, 'New')");
        $pdo->exec("INSERT INTO crm_deals (id, tenant_id, number, title, pipeline_id, stage_id, currency, contact_id, owner_profile_id) VALUES
            (51, 1, 'D-51', 'Mine', 1, 1, 'USD', 83, " . self::ME . "), (52, 1, 'D-52', 'Theirs', 1, 1, 'USD', 83, " . self::PEER . ")");
        $pdo->exec("INSERT INTO crm_leads (id, tenant_id, name, currency, owner_profile_id) VALUES (41, 1, 'Maya', 'USD', " . self::PEER . ')');
        foreach ([[51, 83, null, 'A walnut allergy', null], [52, 83, null, 'Wants a pistachio cake', null], [51, 83, null, 'It was about marzipan', '2026-12-01 10:00:00'], [null, 84, null, 'Asked for hazelnut', null], [null, null, 41, 'Loves almonds', null]] as [$deal, $contact, $lead, $body, $gone]) {
            $note->execute([1, 'note', $deal, $contact, $lead, $body, $gone]);
        }
        $this->letter(71, self::TENANT, 'To the landlord', ['secretkey' => 'The chestnut tree is old', 'photo' => 'data:image/png;base64,macadamia']);
        $all = [CorePermissions::CONTACTS_READ, CorePermissions::DEALS_READ, CorePermissions::DEALS_MANAGE, CorePermissions::LEADS_READ, CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL];

        self::assertSame(['contact' => ['81'], 'deal' => ['51']], $this->ids('walnut', $all));
        self::assertSame([['reason' => 'inside', 'word' => 'walnut']], $this->search('walnut', [CorePermissions::CONTACTS_READ])[0]['results'][0]['why']);
        self::assertSame(['contact' => ['84']], $this->ids('hazelnut', $all));
        self::assertSame(['lead' => ['41']], $this->ids('almonds', $all));
        self::assertSame([], $this->ids('marzipan', $all), 'a deleted note is gone');

        // What was written with the sales permission stays behind it, also on a contact.
        self::assertSame([], $this->ids('hazelnut', [CorePermissions::CONTACTS_READ]));
        self::assertSame([], $this->ids('almonds', [CorePermissions::DEALS_READ, CorePermissions::CONTACTS_READ]));

        // Own deals only: a note on somebody else's deal isn't found, nor through its contact.
        self::assertSame(['deal' => ['52']], $this->ids('pistachio', $all));
        $pdo->exec("INSERT INTO tenant_settings (tenant_id, setting_key, value) VALUES (1, 'crm.own_deals_only', 'true')");
        $own = array_values(array_diff($all, [CorePermissions::DEALS_MANAGE]));
        foreach (['pistachio', 'pistachio cake', 'learnco pistachio', 'almonds'] as $typed) {
            self::assertNotContains('52', $this->ids($typed, $own)['deal'] ?? [], $typed);
            self::assertArrayNotHasKey('lead', $this->ids($typed, $own), $typed);
        }
        self::assertSame([], $this->ids('pistachio', $own));

        // A document by what was filled in, not by the names of its fields or a picture kept as text.
        self::assertSame(['document' => ['71']], $this->ids('chestnut tree', $all));
        self::assertSame([], $this->ids('chestnut', [CorePermissions::DOCUMENTS_READ]));
        self::assertSame([], $this->ids('secretkey', $all));
        self::assertSame([], $this->ids('macadamia', $all));
        self::assertSame([], $this->ids('chesnut', $all), 'inside, a word is there as typed or not at all');
    }

    /**
     * A document keeps every field of its record, and not all of them may be for its readers.
     * Only what its page prints counts, and the rest changes nothing: not what is found, nor the order, nor why.
     */
    public function testAFieldThatADocumentDoesNotPrintIsNeverFoundOrHintedAt(): void
    {
        $all = [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL];
        $this->letter(71, self::TENANT, 'Contract with Maya', ['secretkey' => 'She starts in spring']);
        $this->letter(72, self::TENANT, 'Contract with Omar', ['secretkey' => 'He starts in autumn']);
        $searches = ['chestnut', 'chestnut allergy', 'maya chestnut', 'contract maya chestnut', 'contract chestnut', 'spring chestnut', 'spring allergy', 'mayaa chestnut', 'letter chestnut', 'cntract chestnut', 'contract starts chestnut', '48213', 'contract 48213', 'salary'];
        $found = fn (): array => array_combine($searches, array_map(fn (string $typed): array => $this->search($typed, $all), $searches));
        $before = $found();
        self::assertSame(['document' => ['71']], $this->ids('spring', $all));

        $this->pdo->prepare('UPDATE documents SET variable_data = ? WHERE id = 71')
            ->execute([json_encode([['secretkey' => 'She starts in spring', 'employee.salary' => '48213', 'employee.health' => 'A chestnut allergy']])]);

        self::assertSame($before, $found());
        // Printed, it is found: so it was the page that decided, not the search.
        $this->pdo->exec("UPDATE document_source_versions SET blocks = '[{\"type\":\"paragraph\",\"content\":[{\"type\":\"field\",\"path\":\"employee.health\"}]}]' WHERE source_id = 71");
        self::assertSame(['document' => ['71']], $this->ids('chestnut allergy', $all));
        self::assertSame([], $this->ids('spring', $all));

        // Without the version it was made from nobody can tell what it prints.
        $this->pdo->exec('UPDATE documents SET document_source_version = 9 WHERE id = 71');
        self::assertSame([], $this->ids('chestnut allergy', $all));
    }

    /** The same text in a record of another workspace, or in one the caller may not open, changes nothing. */
    public function testTextInARecordOutOfReachChangesNothing(): void
    {
        $everything = static fn (string $permission): bool => true;
        $searches = ['walnut', 'walnut cake', 'example walnut', 'exmaple walnut', 'orbit walnut'];
        $results = fn (?array $mayDo): array => array_map(fn (string $typed): array => (new SearchService(fn (): array => CoreSearchSources::all($this->pdo, new BranchAccess($this->pdo, static fn (): array => [null]), static fn (): \DateTimeZone => new \DateTimeZone('Asia/Amman'))))
            ->search(new SearchContext(self::TENANT, self::ME, $mayDo === null ? $everything : static fn (string $p): bool => in_array($p, $mayDo, true)), $typed), $searches);
        $own = [CorePermissions::DOCUMENTS_READ, CorePermissions::INVOICES_READ];
        $before = [$results(null), $results($own)];

        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, notes) VALUES (82, 2, 'Orbit Elsewhere', 'Example walnut cake')");
        $this->pdo->exec("INSERT INTO crm_activities (tenant_id, kind, contact_id, body) VALUES (2, 'note', 82, 'Example walnut cake')");
        $this->pdo->exec("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, due_date, status, currency, total_minor, notes) VALUES (94, 2, 'sale', 'INV-94', 82, '2026-12-05', '2027-01-04', 'issued', 'USD', 100, 'Example walnut cake')");
        $this->letter(75, self::OTHER, 'Orbit letter', ['secretkey' => 'Example walnut cake']);
        self::assertSame($before, [$results(null), $results($own)], 'another workspace');

        // Somebody else's document, a customer and a bill, for a person with neither permission.
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, notes) VALUES (81, 1, 'Learnco', 'Example walnut cake')");
        $this->pdo->exec("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, due_date, status, currency, total_minor, notes) VALUES (93, 1, 'purchase', 'BILL-93', 81, '2026-12-05', '2027-01-04', 'issued', 'USD', 100, 'Example walnut cake')");
        $this->letter(76, self::TENANT, 'Orbit letter', ['secretkey' => 'Example walnut cake']);
        self::assertSame($before[1], $results($own), 'no permission');
        self::assertNotSame($before[0], $results(null));
    }

    public function testABookingOpensOnTheWorkspacesOwnDay(): void
    {
        $this->pdo->exec("INSERT INTO calendar_services (id, tenant_id, name, duration_minutes) VALUES (61, 1, '{\"en\":\"Cake tasting\"}', 60)");
        foreach ([62 => 'confirmed', 63 => 'expired'] as $id => $status) {
            $this->pdo->exec("INSERT INTO calendar_bookings (id, tenant_id, service_id, profile_id, customer_name, starts_at, ends_at, blocks_from, blocks_until, status, source)
                VALUES ({$id}, 1, 61, " . self::ME . ", 'Maya', '2027-01-07 22:30:00', '2027-01-07 23:30:00', '2027-01-07 22:30:00', '2027-01-07 23:30:00', '{$status}', 'staff')");
        }

        $results = $this->search('tasting maya', [CorePermissions::CALENDAR_READ]);

        self::assertSame(['/calendar?date=2027-01-08&booking=62'], array_column($results[0]['results'], 'url'));
        self::assertSame([], $this->search('tasting maya', [CorePermissions::INVOICES_READ]));
    }

    // ---- what each caller sees ----

    public function testArabicVariantsFindEachOther(): void
    {
        $results = $this->search('مدرسه احمد', [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL]);

        self::assertSame(['document'], array_column($results, 'type'));
        self::assertSame(['مدرسة أحمد الابتدائية'], array_column($results[0]['results'], 'title'));
    }

    public function testATypeIsSearchedOnlyWithItsListPermission(): void
    {
        $everything = [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL, CorePermissions::FORMS_READ, CorePermissions::USERS_READ, CorePermissions::OUS_READ];

        self::assertEqualsCanonicalizing(['document', 'form', 'person', 'ou'], array_column($this->search('example', $everything), 'type'));
        self::assertSame(['form'], array_column($this->search('example', [CorePermissions::FORMS_READ]), 'type'));
        self::assertSame([], $this->search('example', []));
    }

    public function testWithoutReadAllOnlyDocumentsTheCallerMaySeeAreFound(): void
    {
        $titles = array_column($this->search('example', [CorePermissions::DOCUMENTS_READ])[0]['results'] ?? [], 'title');

        // Mine, and the one granted to me; not the peer's private memo.
        self::assertEqualsCanonicalizing(['Example Bakery invoice', 'Example Bakery receipt'], $titles);
    }

    /** Not by a slip, a synonym, the kind, a date or the whole list: what I may not open stays unsaid. */
    public function testNoSearchGivesAwayADocumentTheCallerMayNotOpen(): void
    {
        foreach (['private memo', 'privte', 'memo', 'document', 'today', 'example', 'example bakery private memo', 'مستند'] as $typed) {
            $found = $this->search($typed, [CorePermissions::DOCUMENTS_READ]);
            self::assertStringNotContainsStringIgnoringCase('memo', (string) json_encode(array_column($found, 'results')), $typed);
        }
        self::assertSame([], $this->search('private memo', [CorePermissions::DOCUMENTS_READ]));
        self::assertNotSame([], $this->search('private memo', [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL]));
    }

    public function testTheBestMatchComesFirstAndSaysWhy(): void
    {
        $everything = [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL];
        $results = $this->search('recipt bakery', $everything)[0]['results'];

        self::assertSame(['Example Bakery receipt', 1], [$results[0]['title'], $results[0]['rank']]);
        self::assertSame([['reason' => 'close', 'word' => 'receipt']], $results[0]['why']);
        self::assertSame(['receipt', 'bakery'], $results[0]['words']);
    }

    public function testNothingFromAnotherTenantIsFound(): void
    {
        $everything = [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL, CorePermissions::FORMS_READ, CorePermissions::USERS_READ, CorePermissions::OUS_READ];

        foreach (['elsewhere', 'elsewere', 'office', 'elsewhere person'] as $typed) {
            self::assertStringNotContainsStringIgnoringCase('elsewhere', (string) json_encode($this->search($typed, $everything)), $typed);
        }
    }

    public function testFormsMatchEitherLanguageAndPeopleMatchNameOrEmail(): void
    {
        $forms  = $this->search('طلب اجازه', [CorePermissions::FORMS_READ]);
        $people = $this->search('rana@example', [CorePermissions::USERS_READ]);

        self::assertSame('Leave request', $forms[0]['results'][0]['title']);
        self::assertSame(['Rana Example'], array_column($people[0]['results'], 'title'));
    }

    public function testShortQueriesAndWildcardsFindNothing(): void
    {
        $everything = [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL];

        self::assertSame([], $this->search('a', $everything));
        self::assertSame([], $this->search('%%', $everything));
        self::assertSame([], $this->search('__', $everything));
    }

    /** Records without a date are of no time. They are left out, not refused by the database: that would look like a search that stopped early. */
    public function testEverySourceCanBeNarrowedByATime(): void
    {
        $context = new SearchContext(1, self::ME, static fn (): bool => true);
        $sources = CoreSearchSources::all($this->pdo, new BranchAccess($this->pdo, static fn (): array => [null]), static fn (): \DateTimeZone => new \DateTimeZone('Asia/Amman'));
        self::assertNotSame([], $sources);
        foreach (SearchQuery::times() as $time) {
            foreach (['example', 'example bakery', 'ahmed 522'] as $typed) {
                $query = SearchQuery::read($typed, time: $time);
                foreach ($sources as $source) {
                    self::assertInstanceOf(RankedSearchSource::class, $source);
                    $found = [...$source->find($context, $query, 5), ...$source->findInside($context, $query, 5), ...$source->findNearly($context, $query, 5)];
                    if (in_array($source->type(), ['person', 'ou', 'item'], true)) {
                        self::assertSame([], $found, $source->type());
                    }
                }
            }
        }
    }

    public function testTheTypesFilterAndLimitApply(): void
    {
        $everything = [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL, CorePermissions::FORMS_READ];
        $service    = new SearchService(fn (): array => CoreSearchSources::all($this->pdo, new BranchAccess($this->pdo, static fn (): array => [null]), static fn (): \DateTimeZone => new \DateTimeZone('Asia/Amman')));
        $context    = $this->context($everything);

        $only = $service->search($context, 'example', ['form']);
        self::assertSame(['form'], array_column($only, 'type'));

        $one = $service->search($context, 'example', ['document'], 1);
        self::assertCount(1, $one[0]['results']);
    }

    /**
     * The search's document rule restates DocumentRepository::VISIBLE_TO_CALLER;
     * this pins that the restatement and the original still agree.
     */
    public function testTheDocumentRuleStillMirrorsTheDocumentRepository(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Core/Document/DocumentRepository.php');
        self::assertIsString($source);
        foreach (['document_route_recipients r', 'r.document_id = documents.id', 'resource_role_assignments rra', "rra.resource_type = 'document'", 'rra.resource_id = documents.id'] as $clause) {
            self::assertStringContainsString($clause, $source, "DocumentRepository no longer has `{$clause}`; update DocumentsSearchSource to match");
        }
        self::assertSame('document', (new DocumentsSearchSource($this->pdo))->type());
    }

    /**
     * @param list<string>   $permissions
     * @param list<int|null> $units where they are held, null for the whole workspace
     * @return array<string, list<string>>
     */
    private function ids(string $q, array $permissions, array $units = [null]): array
    {
        $ids = [];
        foreach ($this->search($q, $permissions, $units) as $group) {
            $ids[$group['type']] = array_column($group['results'], 'id');
        }
        ksort($ids);

        return $ids;
    }

    /**
     * @param list<string>   $permissions
     * @param list<int|null> $units
     * @return list<array<string, mixed>>
     */
    private function search(string $q, array $permissions, array $units = [null]): array
    {
        return (new SearchService(fn (): array => CoreSearchSources::all($this->pdo, new BranchAccess($this->pdo, static fn (): array => $units), static fn (): \DateTimeZone => new \DateTimeZone('Asia/Amman'))))
            ->search($this->context($permissions), $q);
    }

    /** @param list<string> $permissions */
    private function context(array $permissions): SearchContext
    {
        return new SearchContext(self::TENANT, self::ME, static fn (string $p): bool => in_array($p, $permissions, true));
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Elsewhere', 'elsewhere')");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (" . self::ROLE . ", 'member', '', 0, CURRENT_TIMESTAMP)");
        $profiles = [self::ME => 'Rana Example', self::PEER => 'Omar Example', 303 => 'Elsewhere Person'];
        foreach ($profiles as $id => $name) {
            $pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                           VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES
                    (" . self::ME . ", 'rana@example.com', true, true, CURRENT_TIMESTAMP),
                    (" . self::PEER . ", 'omar@example.com', true, true, CURRENT_TIMESTAMP),
                    (303, 'someone@elsewhere.com', true, true, CURRENT_TIMESTAMP)");
        $membership = $pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, is_primary, created_at) VALUES (?, ?, ?, 'active', true, CURRENT_TIMESTAMP)");
        $membership->execute([self::ME, self::TENANT, self::ROLE]);
        $membership->execute([self::PEER, self::TENANT, self::ROLE]);
        $membership->execute([303, self::OTHER, self::ROLE]);

        $document = $pdo->prepare('INSERT INTO documents (tenant_id, template_name, title, created_by, created_at) VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)');
        $document->execute([self::TENANT, 'Invoice', 'Example Bakery invoice', self::ME]);
        $document->execute([self::TENANT, 'Letter', 'مدرسة أحمد الابتدائية', self::PEER]);
        $document->execute([self::TENANT, 'Receipt', 'Example Bakery receipt', self::PEER]);
        $grantedTo = (int) $pdo->lastInsertId();
        $document->execute([self::TENANT, 'Memo', 'Example Bakery private memo', self::PEER]);
        $document->execute([self::OTHER, 'Invoice', 'Elsewhere invoice', 303]);
        $this->grantTo($grantedTo, self::ME);

        $forms = new FormRepository($pdo);
        $forms->create(self::TENANT, 'leave', ['en' => 'Leave request', 'ar' => 'طلب إجازة'], null, null, self::ME);
        $forms->create(self::TENANT, 'example-feedback', ['en' => 'Example feedback', 'ar' => 'ملاحظات'], null, null, self::ME);
        $forms->create(self::OTHER, 'elsewhere', ['en' => 'Elsewhere form', 'ar' => 'نموذج'], null, null, 303);

        $ou = $pdo->prepare('INSERT INTO organizational_units (tenant_id, parent_id, name, slug, created_at) VALUES (?, NULL, ?, ?, CURRENT_TIMESTAMP)');
        $ou->execute([self::TENANT, 'Example Bakery kitchen', 'kitchen']);
        $ou->execute([self::OTHER, 'Elsewhere office', 'office']);

        SchemaFromMigrations::syncSequences($pdo);
    }

    /** Grant $profileId a role on one document, as a resource role assignment. */
    /**
     * Somebody else's document whose page prints the field `secretkey` and a photo.
     *
     * @param array<string, string> $values
     */
    private function letter(int $id, int $tenantId, string $title, array $values): void
    {
        $blocks = '[{"type":"paragraph","content":[{"type":"field","path":"secretkey"},{"type":"field","path":"photo"}]}]';
        $this->pdo->prepare("INSERT INTO document_sources (id, tenant_id, kind, blocks) VALUES (?, ?, 'template', ?)")->execute([$id, $tenantId, $blocks]);
        $this->pdo->prepare("INSERT INTO document_source_versions (tenant_id, source_id, version, title, blocks) VALUES (?, ?, 1, 'Letter', ?)")->execute([$tenantId, $id, $blocks]);
        $this->pdo->prepare("INSERT INTO documents (id, tenant_id, template_name, title, created_by, created_at, document_source_id, document_source_version, variable_data) VALUES (?, ?, 'Letter', ?, ?, CURRENT_TIMESTAMP, ?, 1, ?)")
            ->execute([$id, $tenantId, $title, self::PEER, $id, json_encode([$values])]);
    }

    private function grantTo(int $documentId, int $profileId): void
    {
        $this->pdo->prepare("INSERT INTO resource_role_assignments (tenant_id, resource_type, resource_id, profile_id, role_id, created_at) VALUES (?, 'document', ?, ?, ?, CURRENT_TIMESTAMP)")
            ->execute([self::TENANT, $documentId, $profileId, self::ROLE]);
    }
}
