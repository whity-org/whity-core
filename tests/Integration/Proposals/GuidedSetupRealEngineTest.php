<?php

declare(strict_types=1);

namespace Tests\Integration\Proposals;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ProposalSetupsApiHandler;
use Whity\Api\PublicProposalsApiHandler;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Proposals\Calibration;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Proposals\ProposalAnswers;
use Whity\Core\Proposals\ProposalDelivery;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsInboxSource;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\Rates;
use Whity\Core\Proposals\SetupLinks;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Core\Security\PublicToken;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeLog;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Hooks\Events;

/**
 * A template's questions (WHIT-1488, design section 44 §12 P6), against the
 * real schema: what an answer adds and takes out, answers kept as they were
 * worded, and the link a customer answers from once, making a draft for the
 * person who sent it.
 *
 * The Whity team builds an ordering app for Example Bakery.
 */
final class GuidedSetupRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private InventoryDb $db;
    private Catalog $catalog;
    private Proposals $proposals;
    private SetupLinks $setups;
    private ProposalsInboxSource $inbox;
    private ProposalSetupsApiHandler $staff;
    private PublicProposalsApiHandler $public;
    private \DateTimeImmutable $now;
    private int $catalogId;
    private int $templateId;
    /** @var array<string, int> option key => id */
    private array $options = [];
    /** @var list<array<string, mixed>> */
    private array $answered = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, kind, company_id, is_customer, is_supplier) VALUES
             (41, 1, 'Example Bakery', 'company', NULL, true, false), (42, 1, 'Ibrahim Mansour', 'person', 41, true, false)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->db = new InventoryDb($this->pdo);
        $this->now = new \DateTimeImmutable('2026-12-03 09:00:00', new \DateTimeZone('UTC'));
        $clock = fn (): \DateTimeImmutable => $this->now;
        $jod = static fn (int $t): string => 'JOD';
        $hooks = new HookManager();
        $hooks->listen(Events::PROPOSALS_SETUP_ANSWERED, function (array $data): array {
            $this->answered[] = $data;

            return $data;
        });
        $sequences = new SequenceCounters($this->pdo);
        $workspace = new InventoryWorkspace($this->db);
        $units = new UnitCatalog($this->db, $workspace);
        $quotes = new Quotes($this->db, $workspace, new ItemService($this->db, $workspace, $units, $jod, null, $hooks), $units, $sequences, new QuoteConversions(), static fn (int $t): array => [], $jod, $hooks, null, $clock);
        $this->catalog = new Catalog($this->db, $jod, $hooks, $clock);
        $rates = new Rates($this->db, $hooks, $clock);
        $this->proposals = new Proposals(
            $this->db, $this->catalog, new PriceBook($this->db, $hooks, $clock), $rates, $quotes, new Deals($this->db, new Pipelines($this->db), $sequences, $jod, $hooks, $clock),
            $sequences, static fn (int $t, string $category, string $date): int => 1600, $hooks, $clock
        );
        $this->setups = new SetupLinks($this->db, $this->catalog, $this->proposals, $hooks, $clock);
        $this->inbox = new ProposalsInboxSource($this->db, new Calibration($this->db, $this->catalog, new TimeLog($this->db), $clock), static fn (int $profile, string $permission, int $tenant): bool => $permission === 'proposals:write');
        $delivery = new ProposalDelivery($this->proposals, 'https://app.example.com/');
        $this->staff = new ProposalSetupsApiHandler($this->setups, $delivery, static fn (int $t, ?int $p): DealViewer => DealViewer::everyone());
        $this->public = new PublicProposalsApiHandler(new ProposalAnswers($this->proposals, $this->db, 'pepper'), new ArraySharedStore(), null, static fn (int $t): string => 'Whity team', $this->setups);

        $this->catalogId = $this->catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات']], self::AMRO)['id'];
        $group = $this->catalog->createGroup(1, $this->catalogId, ['key' => 'launch', 'name' => ['en' => 'First launch', 'ar' => 'الإطلاق الأول'], 'is_phase' => true])['id'];
        foreach ([['order', 'Online ordering', 'الطلب'], ['menu', 'Menu page', 'القائمة'], ['pickup', 'Pickup', 'الاستلام'], ['driver', 'Driver app', 'تطبيق السائق'], ['map', 'Live map', 'الخريطة']] as [$key, $en, $ar]) {
            $needs = $key === 'map' ? ['requires' => [$this->options['driver']]] : [];
            $option = $this->catalog->createOption(1, $this->catalogId, ['key' => $key, 'group_id' => $group, 'name' => ['en' => $en, 'ar' => $ar], 'default_minutes' => 600] + $needs, self::AMRO);
            $this->options[$key] = $option['id'];
            $this->catalog->publish(1, $option['id'], 'First version', self::AMRO);
        }
        $rates->approve(1, $this->catalogId, ['rate_minor' => 30000], self::AMRO);
        $this->templateId = $this->catalog->createTemplate(1, $this->catalogId, [
            'name' => ['en' => 'Bakery app', 'ar' => 'تطبيق مخبز'], 'picks' => [['key' => 'order'], ['key' => 'pickup', 'minutes' => 300]], 'questions' => self::questions(),
        ], self::AMRO)['id'];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testQuestionsAreCheckedAndKeepTheirKeys(): void
    {
        $template = $this->catalog->template(1, $this->templateId);
        self::assertSame(['q1', 'extras'], array_column($template['questions'], 'key'));
        self::assertSame(['a1', 'a2'], array_column($template['questions'][0]['answers'], 'key'));
        self::assertSame(['menu'], $template['questions'][1]['answers'][0]['add']);
        self::assertNull($template['questions'][0]['animation']);

        // Other changes leave them, and a question moved keeps its key.
        self::assertSame($template['questions'], $this->catalog->updateTemplate(1, $this->templateId, ['valid_days' => 20])['questions']);
        $moved = $this->catalog->updateTemplate(1, $this->templateId, ['questions' => [['text' => 'How many branches?', 'answers' => [['text' => 'One']]], $template['questions'][0]]])['questions'];
        self::assertSame(['q2', 'q1'], array_column($moved, 'key'));
        self::assertSame([], $this->catalog->updateTemplate(1, $this->templateId, ['questions' => []])['questions']);

        foreach ([
            [['text' => 'Which?', 'answers' => []]],
            [['text' => 'Which?', 'answers' => [['text' => 'This', 'add' => ['nothing_like_it']]]]],
            [['text' => 'Which?', 'answers' => [['text' => 'This', 'add' => ['menu'], 'remove' => ['menu']]]]],
            [['text' => 'Which?', 'kind' => 'many', 'answers' => [['text' => 'This']]]],
            [['text' => '', 'answers' => [['text' => 'This']]]],
            [['key' => 'q1', 'text' => 'A', 'answers' => [['text' => 'This']]], ['key' => 'q1', 'text' => 'B', 'answers' => [['text' => 'This']]]],
            ['not a question'],
            array_fill(0, 21, ['text' => 'Which?', 'answers' => [['text' => 'This']]]),
        ] as $bad) {
            $this->refused(422, fn () => $this->catalog->updateTemplate(1, $this->templateId, ['questions' => $bad]));
        }
    }

    public function testAnswersAddAndTakeOutOptionsAndAreKeptAsTheyWereWorded(): void
    {
        $made = $this->proposals->create(1, self::AMRO, ['template_id' => $this->templateId, 'contact_id' => 41, 'answers' => ['q1' => ['a2'], 'extras' => ['menu_page', 'live_map']]]);
        $p = $made['proposal'];
        $items = array_column($p['items'], null, 'key');
        self::assertEqualsCanonicalizing(['order', 'driver', 'menu', 'map'], array_keys($items), 'pickup went out, the rest came in');
        self::assertSame([], $made['skipped']);
        self::assertNull($p['setup']['answered_by']);
        self::assertSame('How do customers get their order?', $p['setup']['questions'][0]['text']['en']);
        self::assertSame('We deliver it', $p['setup']['questions'][0]['answers'][0]['text']['en']);

        // The question changes later; the proposal still says what was asked.
        $this->catalog->updateTemplate(1, $this->templateId, ['questions' => []]);
        self::assertSame($p['setup'], $this->proposals->get(1, $p['id'])['setup']);

        // Without answers the template's own options are used, with their hours.
        $plain = $this->proposals->create(1, self::AMRO, ['template_id' => $this->templateId, 'contact_id' => 41])['proposal'];
        self::assertNull($plain['setup']);
        self::assertSame(300, array_column($plain['items'], null, 'key')['pickup']['minutes']);
    }

    public function testWhatAnotherOptionNeedsComesBackAndWhatCantBeAddedIsNamed(): void
    {
        $this->catalog->updateTemplate(1, $this->templateId, ['picks' => [['key' => 'order'], ['key' => 'map']], 'questions' => [
            ['text' => 'Who delivers?', 'answers' => [['text' => 'Nobody', 'remove' => ['driver']], ['text' => 'A company', 'add' => ['menu']]]],
        ]]);
        $this->catalog->updateOption(1, $this->options['menu'], ['archived' => true]);
        $p = $this->proposals->create(1, self::AMRO, ['template_id' => $this->templateId, 'contact_id' => 41, 'answers' => ['q1' => ['a1']]])['proposal'];
        self::assertContains('driver', array_column($p['items'], 'key'), 'the live map needs it');
        $other = $this->proposals->create(1, self::AMRO, ['template_id' => $this->templateId, 'contact_id' => 41, 'answers' => ['q1' => ['a2']]]);
        self::assertSame(['Menu page'], $other['skipped']);
        self::assertSame(['Menu page'], $other['proposal']['setup']['skipped']);
    }

    public function testAnswersAreCheckedAgainstTheQuestions(): void
    {
        $start = fn (mixed $answers, array $from = []) => fn () => $this->proposals->create(1, self::AMRO, $from + ['template_id' => $this->templateId, 'contact_id' => 41, 'answers' => $answers]);
        self::assertSame('answers.q1', $this->refused(422, $start([]))->extra['field'], 'the first question needs an answer');
        $this->refused(422, $start(['q1' => ['a1', 'a2']]));
        $this->refused(422, $start(['q1' => 'a1']));
        $this->refused(409, $start(['q1' => ['a9']]));
        $this->refused(409, $start(['q1' => ['a1'], 'gone' => ['a1']]));
        self::assertSame('answers', $this->refused(422, fn () => $this->proposals->create(1, self::AMRO, ['catalog_id' => $this->catalogId, 'contact_id' => 41, 'answers' => ['q1' => ['a1']]]))->extra['field']);
    }

    public function testACustomerAnswersFromALinkOnceAndADraftWaitsForThePersonWhoSentIt(): void
    {
        $sent = $this->sendQuestions();
        self::assertMatchesRegularExpression('#^https://app\.example\.com/proposal-questions/[a-f0-9]{64}$#', $sent['link']);
        $token = substr($sent['link'], -64);
        self::assertSame(['waiting', 'Example Bakery', 'Amro Saleh', '2026-12-17 09:00:00'], [$sent['data']['status'], $sent['data']['contact_name'], $sent['data']['created_by_name'], $sent['data']['expires_at']]);
        $stored = $this->db->one('SELECT token_hash FROM prop_setup_links WHERE tenant_id = 1');
        self::assertSame(PublicToken::hash($token), $stored['token_hash'] ?? null);
        self::assertCount(1, $this->setups->open(1));
        self::assertSame([], $this->setups->open(2), 'another workspace has its own');

        // What the customer sees: the questions, never what an answer adds.
        $page = $this->visit('GET', $token);
        self::assertSame(200, $page['status']);
        self::assertSame('Whity team', $page['data']['workspace']['name']);
        self::assertCount(2, $page['data']['questions']);
        self::assertSame(['key', 'text', 'hint'], array_keys($page['data']['questions'][0]['answers'][0]));
        self::assertStringNotContainsString('minor', (string) json_encode($page['data']));

        $body = ['version' => $page['data']['version'], 'answers' => ['q1' => ['a2']], 'name' => 'Ibrahim Mansour', 'note' => 'We open in March.'];
        self::assertSame(422, $this->visit('POST', $token, ['name' => ''] + $body)['status']);
        self::assertSame(422, $this->visit('POST', $token, ['answers' => []] + $body)['status']);
        self::assertSame([409, 'questions_changed'], $this->codeOf($this->visit('POST', $token, ['version' => 'old'] + $body)));
        self::assertSame([], $this->answered);

        $done = $this->visit('POST', $token, $body);
        self::assertSame([200, 'answered', []], [$done['status'], $done['data']['status'], $done['data']['questions']]);
        self::assertArrayNotHasKey('proposal_id', $done['data']);
        self::assertSame([409, 'answered'], $this->codeOf($this->visit('POST', $token, $body)));
        self::assertSame('answered', $this->visit('GET', $token)['data']['status'], 'the link still says so');

        self::assertCount(1, $this->answered);
        $p = $this->proposals->get(1, (int) ($this->db->one('SELECT proposal_id FROM prop_setup_links WHERE tenant_id = 1')['proposal_id'] ?? 0));
        self::assertSame(['draft', 'Ordering app', 'Amro Saleh', 'ar'], [$p['status'], $p['title'], $p['created_by_name'], $p['language']]);
        self::assertSame(['Ibrahim Mansour', 'We open in March.'], [$p['setup']['answered_by'], $p['setup']['note']]);
        self::assertEqualsCanonicalizing(['order', 'driver'], array_column($p['items'], 'key'));
        self::assertSame([$p['id']], array_column($this->answered, 'proposal_id'));
        self::assertSame([], $this->setups->open(1));

        // It waits for the person who sent it, until the draft is sent or withdrawn.
        self::assertSame(['Example Bakery answered your questions'], array_map(static fn ($i): string => $i->title, $this->inbox->list(1, self::AMRO, true, 10, 0)));
        self::assertSame(0, $this->inbox->count(1, 12, true));
        $this->proposals->cancel(1, $p['id'], self::AMRO);
        self::assertSame(0, $this->inbox->count(1, self::AMRO, true));
    }

    public function testALinkExpiresIsReplacedAndIsWithdrawn(): void
    {
        $sent = $this->sendQuestions();
        $first = substr($sent['link'], -64);
        $id = $sent['data']['id'];
        $this->now = $this->now->modify('+14 days');
        self::assertSame(404, $this->visit('GET', $first)['status']);
        self::assertSame('expired', $this->setups->open(1)[0]['status'], 'it stays in the list for a new link');

        $again = $this->json($this->staff->link($this->request('POST', '/api/proposals/setups/' . $id . '/link', []), ['id' => (string) $id]));
        $second = substr($again['link'], -64);
        self::assertSame('waiting', $again['data']['status']);
        self::assertSame(404, $this->visit('GET', $first)['status'], 'the old link stays closed');
        self::assertSame(200, $this->visit('GET', $second)['status']);

        self::assertSame('withdrawn', $this->json($this->staff->withdraw($this->request('POST', '/api/proposals/setups/' . $id . '/withdraw', []), ['id' => (string) $id]))['data']['status']);
        self::assertSame(404, $this->visit('GET', $second)['status']);
        self::assertSame([], $this->setups->open(1));
        self::assertSame(409, $this->staff->link($this->request('POST', '/api/proposals/setups/' . $id . '/link', []), ['id' => (string) $id])->getStatusCode());
        self::assertSame(404, $this->visit('GET', str_repeat('a', 64))['status']);
        $this->refused(404, fn () => $this->setups->newLink(2, $id));
    }

    public function testWhatTheBusinessChangedSinceClosesTheLink(): void
    {
        $token = substr($this->sendQuestions()['link'], -64);
        $page = $this->visit('GET', $token)['data'];
        $this->pdo->exec('UPDATE contacts SET archived_at = CURRENT_TIMESTAMP WHERE id = 41');
        self::assertSame(404, $this->visit('POST', $token, ['version' => $page['version'], 'answers' => ['q1' => ['a1']], 'name' => 'Ibrahim Mansour'])['status']);
        self::assertSame('waiting', $this->setups->open(1)[0]['status'], 'nothing was kept');
        $this->catalog->updateTemplate(1, $this->templateId, ['archived' => true]);
        self::assertSame(404, $this->visit('GET', $token)['status']);

        $bare = $this->catalog->createTemplate(1, $this->catalogId, ['name' => 'Plain'], self::AMRO)['id'];
        self::assertSame('template_id', $this->refused(422, fn () => $this->setups->create(1, self::AMRO, ['template_id' => $bare, 'contact_id' => 42]))->extra['field']);
        $this->refused(404, fn () => $this->setups->create(2, self::AMRO, ['template_id' => $this->templateId, 'contact_id' => 42]));
    }

    /** @return list<array<string, mixed>> */
    private static function questions(): array
    {
        return [
            ['text' => ['en' => 'How do customers get their order?', 'ar' => 'كيف يحصل العملاء على طلباتهم؟'], 'required' => true, 'answers' => [
                ['text' => ['en' => 'They pick it up', 'ar' => 'يستلمونه بأنفسهم']],
                ['text' => ['en' => 'We deliver it', 'ar' => 'نوصله'], 'add' => ['driver'], 'remove' => ['pickup']],
            ]],
            ['key' => 'extras', 'text' => ['en' => 'What else do you need?', 'ar' => 'ماذا تحتاج أيضًا؟'], 'kind' => 'several', 'answers' => [
                ['key' => 'menu_page', 'text' => ['en' => 'A menu page', 'ar' => 'صفحة للقائمة'], 'add' => ['menu']],
                ['key' => 'live_map', 'text' => ['en' => 'A live map', 'ar' => 'خريطة مباشرة'], 'add' => ['map']],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function sendQuestions(): array
    {
        $response = $this->staff->create($this->request('POST', '/api/proposals/setups', ['template_id' => $this->templateId, 'contact_id' => 41, 'title' => 'Ordering app', 'language' => 'ar']));
        self::assertSame(201, $response->getStatusCode());

        return $this->json($response);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function visit(string $method, string $token, ?array $body = null): array
    {
        TenantContext::reset();
        $request = new Request($method, '/api/public/proposal-questions/' . $token, ['Content-Type' => 'application/json'], (string) json_encode($body ?? []));
        $response = $method === 'GET' ? $this->public->questions($request, ['token' => $token]) : $this->public->answerQuestions($request, ['token' => $token]);

        return ['status' => $response->getStatusCode()] + $this->json($response);
    }

    /**
     * @param array<string, mixed> $answer
     * @return array{0: int, 1: mixed}
     */
    private function codeOf(array $answer): array
    {
        return [$answer['status'], $answer['details']['code'] ?? null];
    }

    /** @param array<string, mixed> $body */
    private function request(string $method, string $path, array $body): Request
    {
        TenantContext::reset();
        TenantContext::setTenantId(1);
        $request = new Request($method, $path, ['Content-Type' => 'application/json'], (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::AMRO];

        return $request;
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function refused(int $status, callable $work): ProposalsRejectedException
    {
        try {
            $work();
        } catch (ProposalsRejectedException $e) {
            self::assertSame($status, $e->status, $e->clientMessage);

            return $e;
        }
        self::fail('It was not refused');
    }
}
