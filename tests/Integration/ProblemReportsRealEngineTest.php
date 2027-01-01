<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\MemoryStorage;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ProblemReportsApiHandler;
use Whity\Api\PublicProblemReportsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Http\HttpFetcher;
use Whity\Core\Identity\AccountEventsHandler;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\ProblemReports\ProblemReportNotices;
use Whity\Core\ProblemReports\ProblemReports;
use Whity\Core\ProblemReports\PublicPageWorkspace;
use Whity\Core\ProblemReports\ReportFacts;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Scheduler\DatedJobs;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceData;
use Whity\Core\Tenant\WorkspaceExportColumns;
use Whity\Database\Database;
use Whity\Mcp\McpExposure;
use Whity\OpenAPI\ProblemReportsApiSchemas;

/**
 * "Report a problem" on a real database (WHIT-2180).
 *
 * Example Bakery (1): Amro (11) runs it; Awss (12) and Ahmad (13) work there.
 * Example Cafe (2): Emad (14) runs it. Ibrahim (15) runs the platform (0).
 */
final class ProblemReportsRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const CAFE = 2;
    private const AMRO = 11;
    private const AWSS = 12;
    private const AHMAD = 13;
    private const EMAD = 14;
    private const IBRAHIM = 15;
    private const WORDS = 'The Send button does nothing';

    private PDO $pdo;
    private \DateTimeImmutable $now;
    private MemoryStorage $storage;
    private ProblemReports $reports;
    private ProblemReportsApiHandler $api;
    private PublicProblemReportsApiHandler $public;
    private GlobalSettingsRepository $globals;
    /** @var \ArrayObject<int, array{to: string, subject: string, text: string, html: string}> */
    private \ArrayObject $mail;
    /** @var list<array{action: string, options: array<string, mixed>}> */
    private array $log = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
        $this->now = new \DateTimeImmutable('2026-12-30 08:00:00', new \DateTimeZone('UTC'));
        $this->pdo = $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Cafe', 'cafe')");
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', self::AHMAD => 'Ahmad Khalil', self::EMAD => 'Emad Nasser', self::IBRAHIM => 'Ibrahim Mansour'] as $id => $name) {
            $pdo->prepare("INSERT INTO profiles (id, display_name, password_hash) VALUES (?, ?, 'x')")->execute([$id, $name]);
            $pdo->prepare("INSERT INTO profile_emails (profile_id, email, is_primary) VALUES (?, ?, TRUE)")->execute([$id, 'person' . $id . '@example.com']);
        }
        // The roles as the migrations leave them: Amro's and Emad's holds settings:write.
        $admin = (int) $this->value("SELECT id FROM roles WHERE name = 'admin' AND tenant_id IS NULL ORDER BY id LIMIT 1");
        $user = (int) $this->value("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL ORDER BY id LIMIT 1");
        foreach ([[self::AMRO, 1, $admin], [self::AWSS, 1, $user], [self::AHMAD, 1, $user], [self::EMAD, 2, $admin], [self::IBRAHIM, 0, $admin]] as [$person, $workspace, $role]) {
            $pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind) VALUES (?, ?, ?, 'active', 'member')")->execute([$person, $workspace, $role]);
        }
        SchemaFromMigrations::syncSequences($pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        $this->globals = new GlobalSettingsRepository($pdo);
        $this->globals->set(BotCheck::SETTING_ALLOW_NONE, '1');
        $settings = new SettingsService($this->globals, new TenantSettingsRepository($pdo));
        $this->mail = $mail = new \ArrayObject();
        $sender = new BrandedEmailSender(new class ($mail) implements Mailer {
            /** @param \ArrayObject<int, array{to: string, subject: string, text: string, html: string}> $mail */
            public function __construct(private readonly \ArrayObject $mail)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                $this->mail->append(['to' => $toEmail, 'subject' => $subject, 'text' => $textBody, 'html' => (string) $htmlBody]);
            }
        }, new EmailLayout(), $settings);
        $sender->useGate(new EmailGate($settings, $pdo));
        $this->storage = new MemoryStorage();
        $this->reports = new ProblemReports($pdo, $this->storage, fn (): \DateTimeImmutable => $this->now);
        $facts = new ReportFacts(static fn (string $domain, string $key): bool => in_array($domain . ':' . $key, ['forms:form.send', 'forms:form.sending'], true));
        $notices = new ProblemReportNotices(
            $pdo,
            new NotificationDispatcher(new NotificationRepository($pdo), CoreTransports::make(), new QueueService(new JobRepository($pdo))),
            new WorkspaceRecipients($pdo, $roles),
            $sender,
        );
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $options = []): void {
            $this->log[] = ['action' => $action, 'options' => $options];
        });
        $this->api = new ProblemReportsApiHandler($pdo, $this->reports, $facts, $notices, $roles, new ArraySharedStore(), $audit);
        $this->public = new PublicProblemReportsApiHandler(
            new PublicPageWorkspace(
                ['form' => static fn (string $key): ?int => ['order-form' => self::BAKERY, 'cafe-form' => self::CAFE, 'system-form' => 0][$key] ?? null],
                ['booking' => static fn (int $tenantId): bool => $tenantId === self::BAKERY],
                static fn (string $handle): ?int => ['bakery' => self::BAKERY, 'cafe' => self::CAFE][$handle] ?? null,
                static fn (string $host): ?int => ['bakery.example.com' => self::BAKERY, 'cafe.example.com' => self::CAFE][$host] ?? null,
            ),
            $this->reports,
            $facts,
            $notices,
            new BotCheck($this->globals, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
            new ArraySharedStore(),
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    // ── Who sees what ────────────────────────────────────────────────────

    public function testTheMigrationGivesTheWorkspacesAdminsThePermissionAndNobodyElse(): void
    {
        $holding = $this->pdo->query(
            "SELECT r.id FROM roles r WHERE EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = r.id AND p.name = 'problem_reports:manage') ORDER BY r.id"
        );
        $running = $this->pdo->query(
            "SELECT r.id FROM roles r WHERE r.private_set_by IS NULL AND EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = r.id AND p.name = 'settings:write') ORDER BY r.id"
        );
        self::assertNotFalse($holding);
        self::assertNotFalse($running);
        $ids = $holding->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotSame([], $ids);
        self::assertSame($running->fetchAll(PDO::FETCH_COLUMN), $ids);

        self::assertSame(200, $this->as(self::AMRO, self::BAKERY, 'list')->getStatusCode(), 'the admin really holds it');
    }

    public function testOnlyTheWorkspacesOwnAdminsSeeItsReports(): void
    {
        $number = $this->report();
        $params = ['number' => (string) $number];

        $seen = $this->data($this->as(self::AMRO, self::BAKERY, 'show', $params));
        self::assertSame(self::WORDS, $seen['words']);
        self::assertSame(['kind' => 'member', 'profile_id' => self::AWSS, 'name' => 'Awss Haddad', 'email' => 'person12@example.com'], $seen['reporter']);
        self::assertSame('P-' . $number, $seen['label']);

        foreach (['show', 'showPicture', 'change', 'answer', 'previewPassingOn', 'passOn'] as $do) {
            $elsewhere = $this->as(self::EMAD, self::CAFE, $do, $params, ['status' => 'closed', 'body' => 'Hello', 'picture' => true]);
            $never = $this->as(self::EMAD, self::CAFE, $do, ['number' => '999999'], ['status' => 'closed', 'body' => 'Hello', 'picture' => true]);
            self::assertSame(404, $elsewhere->getStatusCode(), $do);
            self::assertSame($never->getBody(), $elsewhere->getBody(), $do . ' says the same as for one that never was');
            self::assertSame(403, $this->as(self::AHMAD, self::BAKERY, $do, $params, ['status' => 'closed', 'body' => 'Hello', 'picture' => true])->getStatusCode(), $do . ' is not for a member');
        }
        self::assertSame([], $this->data($this->as(self::EMAD, self::CAFE, 'list')));
        self::assertSame(403, $this->as(self::AHMAD, self::BAKERY, 'list')->getStatusCode());
        self::assertSame(403, $this->as(self::AHMAD, self::BAKERY, 'count')->getStatusCode());
        // The platform administrators get no way in of their own.
        self::assertSame(404, $this->as(self::IBRAHIM, 0, 'show', $params)->getStatusCode());
        self::assertSame('new', $this->value('SELECT status FROM problem_reports'));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM problem_report_answers'));
    }

    public function testAPersonHasTheirOwnReportAndNobodyElses(): void
    {
        $number = $this->report(picture: self::png());
        $params = ['number' => (string) $number];

        $mine = $this->data($this->as(self::AWSS, self::BAKERY, 'mine', $params));
        self::assertSame([self::WORDS, 'new', true], [$mine['words'], $mine['status'], $mine['picture']]);
        self::assertSame(200, $this->as(self::AWSS, self::BAKERY, 'myPicture', $params)->getStatusCode());
        foreach (['mine', 'myPicture', 'writeBack', 'worksNow', 'delete'] as $do) {
            self::assertSame(404, $this->as(self::AHMAD, self::BAKERY, $do, $params, ['body' => 'Hello'])->getStatusCode(), $do);
            self::assertSame(404, $this->as(self::AMRO, self::BAKERY, $do, $params, ['body' => 'Hello'])->getStatusCode(), $do . ' is not the admin\'s either');
        }

        $closed = $this->data($this->as(self::AWSS, self::BAKERY, 'worksNow', $params));
        self::assertSame(['closed', '2026-12-30T08:00:00Z', '2027-03-30T08:00:00Z'], [$closed['status'], $closed['closed_at'], $closed['goes_at']]);
        $again = $this->data($this->as(self::AWSS, self::BAKERY, 'writeBack', $params, ['body' => 'It is back']));
        self::assertSame(['new', null], [$again['status'], $again['closed_at']], 'somebody has to look again');
        self::assertSame([false, 'It is back'], [$again['answers'][0]['from_team'], $again['answers'][0]['body']]);

        self::assertSame(204, $this->as(self::AWSS, self::BAKERY, 'delete', $params)->getStatusCode());
        $this->assertNothingLeft();
        self::assertSame(404, $this->as(self::AMRO, self::BAKERY, 'show', $params)->getStatusCode());
    }

    public function testACustomerDoesNotGetTheNamesOfTheTeam(): void
    {
        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = 12");
        $params = ['number' => (string) $this->report()];
        $this->as(self::AMRO, self::BAKERY, 'answer', $params, ['body' => 'Try again']);

        $mine = $this->data($this->as(self::AWSS, self::BAKERY, 'mine', $params));
        self::assertNull($mine['answers'][0]['by']);
        self::assertStringNotContainsString('Amro', (string) json_encode($mine));
        self::assertSame('customer', $this->data($this->as(self::AMRO, self::BAKERY, 'show', $params))['reporter']['kind']);
    }

    public function testNoAgentOrAppGetsThrough(): void
    {
        $routes = ProblemReportsApiSchemas::routes();
        self::assertCount(19, $routes);
        foreach ($routes as $route) {
            self::assertFalse(McpExposure::exposes($route), $route['method'] . ' ' . $route['path']);
        }
        $this->report();
        foreach (['send', 'list', 'listPassedOn'] as $do) {
            $this->enter(self::BAKERY);
            $request = new Request('GET', '/api/problem-reports');
            $request->user = (object) ['profile_id' => self::AMRO, 'type' => 'mcp'];
            $answer = $this->api->{$do}($request);
            self::assertSame([403, 'people_only'], [$answer->getStatusCode(), $this->code($answer)]);
        }
    }

    public function testNumbersCountWithinTheWorkspace(): void
    {
        self::assertSame([1001, 1002], [$this->report(), $this->report()]);
        self::assertSame(1001, $this->report(self::EMAD, self::CAFE));
    }

    public function testTheListCountsAndPages(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->now = $this->now->modify('+1 minute');
            $this->report(words: 'Problem ' . $i);
        }
        $this->as(self::AMRO, self::BAKERY, 'change', ['number' => '1001'], ['status' => 'looking']);
        $this->as(self::AMRO, self::BAKERY, 'change', ['number' => '1002'], ['status' => 'closed']);

        $open = $this->body($this->as(self::AMRO, self::BAKERY, 'list', [], [], '/api/problem-reports?per_page=1'));
        self::assertSame(['new' => 1, 'open' => 2, 'closed' => 1], $open['counts']);
        self::assertSame([2, 1003], [$open['total'], $open['data'][0]['number']], 'newest first');
        self::assertSame([1001], array_column($this->body($this->as(self::AMRO, self::BAKERY, 'list', [], [], '/api/problem-reports?per_page=1&page=2'))['data'], 'number'));
        self::assertSame([1002], array_column($this->body($this->as(self::AMRO, self::BAKERY, 'list', [], [], '/api/problem-reports?status=closed'))['data'], 'number'));
        self::assertSame(1, $this->data($this->as(self::AMRO, self::BAKERY, 'count'))['new'], 'the number beside the menu');

        $wrong = $this->as(self::AMRO, self::BAKERY, 'change', ['number' => '1001'], ['status' => 'done']);
        self::assertSame([422, 'status_unknown'], [$wrong->getStatusCode(), $this->code($wrong)]);
    }

    // ── What is kept ─────────────────────────────────────────────────────

    public function testNothingButTheKnownFactsIsKept(): void
    {
        $steps = [
            ['at' => '2026-12-30T07:58:00Z', 'kind' => 'opened', 'label' => 'forms:form.send', 'text' => 'SECRET-A'],
            ['at' => '2026-12-30T07:58:10Z', 'kind' => 'opened', 'label' => '/documents/[id]'],
            ['at' => '2026-12-30T07:58:20Z', 'kind' => 'opened', 'label' => '/documents/4821'],
            ['at' => '2026-12-30T07:58:30Z', 'kind' => 'pressed', 'label' => '/documents/[id]'],
            ['at' => '2026-12-30T07:59:00.123Z', 'kind' => 'pressed', 'label' => 'Pay SECRET-B now', 'count' => 3],
            ['at' => '2026-12-30T07:59:30Z', 'kind' => 'failed', 'label' => 'forms:form.sending', 'status' => 500, 'reference' => '7f3a-91c2', 'message' => 'SECRET-C'],
            ['at' => '2026-12-30T07:59:40Z', 'kind' => 'failed', 'status' => 99999, 'reference' => 'SECRET-D at line 3'],
            ['at' => '2026-12-30T07:59:50Z', 'kind' => 'typed', 'label' => 'forms:form.send'],
            ['at' => 'SECRET-E', 'kind' => 'opened'],
            'SECRET-F',
        ];
        $number = $this->report(extra: [
            'page' => '/forms/[id]', 'doing' => 'forms:form.sending', 'steps' => $steps, 'language' => 'ar', 'version' => '0.2.43',
            'screen' => ['width' => 390, 'height' => 844, 'x' => 'SECRET-G'], 'tenant_id' => self::CAFE, 'status' => 'closed', 'email' => 'SECRET-H@example.com', 'cookies' => 'SECRET-I',
        ]);
        $seen = $this->data($this->as(self::AMRO, self::BAKERY, 'show', ['number' => (string) $number]));

        self::assertSame(['/forms/[id]', 'forms:form.sending', 'ar', 'Safari 26', 'iPhone', '0.2.43', 'new'], [$seen['page'], $seen['doing'], $seen['language'], $seen['browser'], $seen['device'], $seen['version'], $seen['status']]);
        self::assertSame(['width' => 390, 'height' => 844], $seen['screen']);
        self::assertSame([
            ['at' => '2026-12-30T07:58:00Z', 'kind' => 'opened', 'label' => 'forms:form.send', 'count' => 1, 'status' => null, 'reference' => null],
            ['at' => '2026-12-30T07:58:10Z', 'kind' => 'opened', 'label' => '/documents/[id]', 'count' => 1, 'status' => null, 'reference' => null],
            ['at' => '2026-12-30T07:58:20Z', 'kind' => 'opened', 'label' => null, 'count' => 1, 'status' => null, 'reference' => null],
            ['at' => '2026-12-30T07:58:30Z', 'kind' => 'pressed', 'label' => null, 'count' => 1, 'status' => null, 'reference' => null],
            ['at' => '2026-12-30T07:59:00Z', 'kind' => 'pressed', 'label' => null, 'count' => 3, 'status' => null, 'reference' => null],
            ['at' => '2026-12-30T07:59:30Z', 'kind' => 'failed', 'label' => 'forms:form.sending', 'count' => 1, 'status' => 500, 'reference' => '7f3a-91c2'],
            ['at' => '2026-12-30T07:59:40Z', 'kind' => 'failed', 'label' => null, 'count' => 1, 'status' => null, 'reference' => null],
        ], $seen['steps']);
        self::assertStringNotContainsString('SECRET', $this->everythingStored());
    }

    public function testAPageIsARouteAndNeverAnAddress(): void
    {
        foreach ([
            '/forms/[id]?token=abc', '/forms/[id]#part', 'https://bakery.example.com/forms', '//evil.example.com', '/documents/4821', '/verify/482913',
            '/verify/' . str_repeat('a1b2', 16), '/verify/' . str_repeat('abcd', 16), '/F/Abc', '/a/../b', "/forms\n", 'forms:unknown.key', '/' . str_repeat('a/', 150), 42, ['/forms'],
        ] as $page) {
            self::assertNull($this->pageOf($page), (string) json_encode($page));
        }
        foreach (['/', '/forms', '/admin/problem-reports/[number]', 'forms:form.send'] as $page) {
            self::assertSame($page, $this->pageOf($page));
        }
    }

    public function testOnlyTheLastThirtyStepsAreKept(): void
    {
        $steps = [];
        for ($i = 0; $i < 45; $i++) {
            $steps[] = ['at' => sprintf('2026-12-30T07:%02d:00Z', $i), 'kind' => 'opened'];
        }
        $seen = $this->data($this->as(self::AMRO, self::BAKERY, 'show', ['number' => (string) $this->report(extra: ['steps' => $steps])]));

        self::assertCount(30, $seen['steps']);
        self::assertSame('2026-12-30T07:44:00Z', $seen['steps'][29]['at']);
    }

    public function testWordsMayBeEmptyButNotEndless(): void
    {
        self::assertSame(201, $this->send(self::AWSS, self::BAKERY, [])->getStatusCode());
        $long = $this->send(self::AWSS, self::BAKERY, ['words' => str_repeat('ب', 4001)]);
        self::assertSame([422, 'words_too_long', 4000], [$long->getStatusCode(), $this->code($long), $this->body($long)['details']['max']]);
        self::assertSame(201, $this->send(self::AWSS, self::BAKERY, ['words' => str_repeat('ب', 4000)])->getStatusCode());
        $empty = $this->as(self::AMRO, self::BAKERY, 'answer', ['number' => '1001'], ['body' => "  \n "]);
        self::assertSame([422, 'words_empty'], [$empty->getStatusCode(), $this->code($empty)]);
    }

    // ── Pictures ─────────────────────────────────────────────────────────

    public function testAPictureIsDrawnAgainWithoutWhatTheCameraAdded(): void
    {
        $exif = "Exif\0\0II\x2A\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x06\0\0\0\0\0\0\0GPS 31.95 N 35.93 E";
        $jpeg = self::jpeg(40, 20);
        $tagged = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2) . 'PK-HIDDEN-BEHIND';
        $params = ['number' => (string) $this->report(picture: $tagged)];

        $shown = $this->as(self::AMRO, self::BAKERY, 'showPicture', $params);
        self::assertSame(200, $shown->getStatusCode());
        $size = getimagesizefromstring($shown->getBody());
        self::assertNotFalse($size);
        self::assertSame([20, 40, IMAGETYPE_JPEG], [$size[0], $size[1], $size[2]], 'turned the way the camera held it');
        foreach ($this->storage->list('') as $key) {
            self::assertStringNotContainsString('GPS', $this->storage->get($key));
            self::assertStringNotContainsString('Exif', $this->storage->get($key));
            self::assertStringNotContainsString('HIDDEN', $this->storage->get($key));
        }
        $headers = array_change_key_case($shown->getHeaders());
        self::assertSame(['image/jpeg', 'nosniff', 'private, no-store'], [$headers['content-type'], $headers['x-content-type-options'], $headers['cache-control']]);
        self::assertStringContainsString("default-src 'none'", $headers['content-security-policy']);
    }

    public function testWhatIsNotAPictureIsRefused(): void
    {
        $bomb = self::png();
        $header = 'IHDR' . pack('NN', 60000, 60000) . substr($bomb, 24, 5);
        $bomb = substr($bomb, 0, 12) . $header . pack('N', crc32($header)) . substr($bomb, 33);
        foreach ([
            'picture_wrong_type' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'picture_unreadable' => substr(self::png(), 0, 40),
            'picture_too_many_pixels' => $bomb,
            'picture_too_large' => self::png() . str_repeat('x', 5 * 1024 * 1024),
        ] as $code => $bytes) {
            $answer = $this->send(self::AWSS, self::BAKERY, ['words' => self::WORDS], $bytes);
            self::assertSame([422, $code], [$answer->getStatusCode(), $this->code($answer)]);
        }
        $gif = $this->send(self::AWSS, self::BAKERY, [], "GIF89a\x01\0\x01\0\0\0\0;");
        self::assertSame('picture_wrong_type', $this->code($gif));
        $this->assertNothingLeft();
    }

    // ── Without signing in ───────────────────────────────────────────────

    public function testThePageDecidesTheWorkspaceAndNeverTheBody(): void
    {
        $answer = $this->visit(['words' => self::WORDS, 'tenant_id' => self::CAFE, 'workspace' => 'cafe', 'page' => '/f/[slug]']);
        self::assertSame(201, $answer->getStatusCode(), $answer->getBody());
        self::assertSame(['number' => 1001, 'label' => 'P-1001', 'answer_by_email' => false], $this->data($answer));
        self::assertSame(self::BAKERY, (int) $this->value('SELECT tenant_id FROM problem_reports'));
        $seen = $this->data($this->as(self::AMRO, self::BAKERY, 'show', ['number' => '1001']));
        self::assertSame(['kind' => 'visitor', 'profile_id' => null, 'name' => null, 'email' => null], $seen['reporter']);

        self::assertSame(201, $this->visit([], ['page' => 'booking', 'key' => 'bakery'], 'bakery.example.com')->getStatusCode());
        self::assertSame(201, $this->visit([], [], 'cafe.example.com')->getStatusCode());
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM problem_reports WHERE tenant_id = 2'));
    }

    public function testAPageOfNoWorkspaceIsRefused(): void
    {
        foreach ([
            [[], 'whity.example.com'],
            [['page' => 'form', 'key' => 'unknown'], ''],
            [['page' => 'form', 'key' => 'system-form'], ''],
            [['page' => 'booking', 'key' => 'cafe'], ''],
            [['page' => 'booking', 'key' => 'bakery'], 'cafe.example.com'],
            [['page' => 'pricing', 'key' => 'bakery'], ''],
        ] as $i => [$params, $host]) {
            $answer = $this->visit(['tenant_id' => 1, 'workspace' => 'bakery'], $params, $host, '203.0.113.' . $i);
            self::assertSame([422, 'no_workspace'], [$answer->getStatusCode(), $this->code($answer)]);
        }
        $this->assertNothingLeft();
    }

    public function testTenAnHourFromOneAddress(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(201, $this->visit([])->getStatusCode());
        }
        $over = $this->visit([]);
        self::assertSame([429, 'rate_limited'], [$over->getStatusCode(), $this->code($over)]);
        self::assertSame(201, $this->visit([], ip: '198.51.100.7')->getStatusCode(), 'another address');
        self::assertSame(11, (int) $this->value('SELECT COUNT(*) FROM problem_reports'));
    }

    public function testTwoHundredADayForOneWorkspace(): void
    {
        for ($i = 0; $i < 200; $i++) {
            self::assertSame(201, $this->visit([], ip: '198.51.' . intdiv($i, 10) . '.1')->getStatusCode());
        }
        self::assertSame(429, $this->visit([], ip: '192.0.2.1')->getStatusCode());
        self::assertSame(201, $this->visit([], ['page' => 'form', 'key' => 'cafe-form'], ip: '192.0.2.1')->getStatusCode(), 'another workspace');
    }

    public function testAHiddenFieldAndAMissingBotCheckKeepNothing(): void
    {
        self::assertSame(201, $this->visit(['website' => 'https://spam.example.com'])->getStatusCode());
        $this->globals->set(BotCheck::SETTING_ALLOW_NONE, '0');
        $away = $this->visit([]);
        self::assertSame([503, 'bot_check_unavailable'], [$away->getStatusCode(), $this->code($away)]);
        $this->assertNothingLeft();
    }

    public function testAVisitorHearsOnlyWhenAnAdminAnswersAndOnlyAtTheAddressTheyGave(): void
    {
        $wrong = $this->visit(['email' => 'not an address']);
        self::assertSame([422, 'email_invalid'], [$wrong->getStatusCode(), $this->code($wrong)]);
        self::assertTrue($this->data($this->visit(['words' => self::WORDS, 'email' => 'guest@example.com', 'language' => 'ar']))['answer_by_email']);
        $this->visit(['words' => 'No address']);
        self::assertCount(0, $this->mail, 'nothing goes to a typed address');
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM jobs WHERE CAST(payload AS TEXT) LIKE '%guest@example.com%'"));

        $answer = $this->as(self::AMRO, self::BAKERY, 'answer', ['number' => '1001'], ['body' => 'جرّب الآن <b>من فضلك</b>']);
        self::assertSame([201, true], [$answer->getStatusCode(), $this->body($answer)['emailed']]);
        self::assertCount(1, $this->mail);
        $mail = $this->mail[0];
        self::assertNotNull($mail);
        self::assertSame('guest@example.com', $mail['to']);
        self::assertStringContainsString('P-1001', $mail['subject']);
        self::assertStringContainsString('رد على المشكلة', $mail['subject'], 'in the language they used');
        self::assertStringContainsString('&lt;b&gt;', $mail['html']);
        self::assertStringNotContainsString('<b>من', $mail['html']);

        $nobody = $this->as(self::AMRO, self::BAKERY, 'answer', ['number' => '1002'], ['body' => 'Hello']);
        self::assertSame([409, 'no_way_to_answer'], [$nobody->getStatusCode(), $this->code($nobody)]);
        self::assertCount(1, $this->mail);
    }

    // ── Who hears ────────────────────────────────────────────────────────

    public function testNoticesNameTheReportAndNeverItsWords(): void
    {
        $number = $this->report();
        self::assertSame([[self::AMRO, 'problem_report.received']], $this->notices(), 'the admins of this workspace, nobody else');
        $this->as(self::AMRO, self::BAKERY, 'answer', ['number' => (string) $number], ['body' => 'ANSWER-WORDS']);
        $this->as(self::AWSS, self::BAKERY, 'writeBack', ['number' => (string) $number], ['body' => 'BACK-WORDS']);

        self::assertSame([[self::AMRO, 'problem_report.received'], [self::AWSS, 'problem_report.answered'], [self::AMRO, 'problem_report.written_back']], $this->notices());
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM notification_deliveries WHERE channel = 'email'"), 'the answer goes by email too');
        $sent = json_encode([$this->rows('SELECT * FROM notifications'), $this->rows('SELECT payload FROM jobs')], JSON_UNESCAPED_UNICODE);
        foreach ([self::WORDS, 'ANSWER-WORDS', 'BACK-WORDS'] as $words) {
            self::assertStringNotContainsString($words, (string) $sent);
        }
        self::assertStringContainsString('بلاغك', (string) $sent, 'in Arabic too');
    }

    public function testWhatAnAdminDoesIsInTheAuditLogWithoutTheWords(): void
    {
        $params = ['number' => (string) $this->report()];
        $this->as(self::AMRO, self::BAKERY, 'answer', $params, ['body' => 'ANSWER-WORDS']);
        $this->as(self::AMRO, self::BAKERY, 'change', $params, ['status' => 'looking']);
        $this->as(self::AMRO, self::BAKERY, 'change', $params, ['status' => 'looking']);
        $this->as(self::AMRO, self::BAKERY, 'passOn', $params, ['picture' => false]);

        self::assertSame(['problem_report.answered', 'problem_report.status_changed', 'problem_report.passed_on'], array_column($this->log, 'action'));
        self::assertSame(['name' => 'P-1001', 'from' => 'new', 'to' => 'looking'], $this->log[1]['options']['metadata']);
        foreach ($this->log as $entry) {
            self::assertSame([self::BAKERY, self::AMRO], [$entry['options']['tenant_id'], $entry['options']['actor_user_id']]);
        }
        $log = (string) json_encode($this->log);
        self::assertStringNotContainsString('ANSWER-WORDS', $log);
        self::assertStringNotContainsString(self::WORDS, $log);
    }

    // ── Passing on ───────────────────────────────────────────────────────

    public function testThePlatformAdministratorsReadExactlyWhatThePreviewShowed(): void
    {
        $number = $this->report(picture: self::png(), extra: [
            'page' => '/forms/[id]', 'steps' => [['at' => '2026-12-30T07:59:30Z', 'kind' => 'failed', 'status' => 500, 'reference' => '7f3a-91c2']],
        ]);
        $params = ['number' => (string) $number];
        $this->as(self::AMRO, self::BAKERY, 'answer', $params, ['body' => 'ANSWER-WORDS']);
        $id = (string) $this->value('SELECT id FROM problem_reports');
        self::assertSame(404, $this->as(self::IBRAHIM, 0, 'showPassedOn', ['id' => $id])->getStatusCode(), 'nothing is passed on by itself');
        self::assertSame(404, $this->as(self::IBRAHIM, 0, 'showPassedOnPicture', ['id' => $id])->getStatusCode());
        self::assertSame([], $this->data($this->as(self::IBRAHIM, 0, 'listPassedOn')));

        $preview = $this->data($this->as(self::AMRO, self::BAKERY, 'previewPassingOn', $params));
        self::assertNull($this->value('SELECT passed_on_at FROM problem_reports'), 'looking passes nothing on');
        $full = $this->data($this->as(self::AMRO, self::BAKERY, 'passOn', $params, ['picture' => true]));
        self::assertSame(['by' => ['profile_id' => self::AMRO, 'name' => 'Amro Saleh'], 'at' => '2026-12-30T08:00:00Z', 'picture' => true], $full['passed_on']);

        $read = $this->data($this->as(self::IBRAHIM, 0, 'showPassedOn', ['id' => $id]));
        self::assertSame(['id' => (int) $id] + $preview, $read);
        self::assertSame([$read], $this->data($this->as(self::IBRAHIM, 0, 'listPassedOn')));
        self::assertSame($preview, $this->data($this->as(self::AMRO, self::BAKERY, 'previewPassingOn', $params)));
        self::assertSame(self::WORDS, $read['words']);
        self::assertSame('7f3a-91c2', $read['steps'][0]['reference']);
        self::assertSame(['workspace' => 'Example Bakery', 'by' => 'Amro Saleh', 'at' => '2026-12-30T08:00:00Z'], $read['passed_on']);
        foreach (['Awss', 'person12', 'ANSWER-WORDS', 'profile', 'reporter', 'email'] as $private) {
            self::assertStringNotContainsString($private, (string) json_encode($read), $private);
        }
        self::assertSame(200, $this->as(self::IBRAHIM, 0, 'showPassedOnPicture', ['id' => $id])->getStatusCode());
        self::assertSame('2026-12-30T08:00:00Z', $this->data($this->as(self::AWSS, self::BAKERY, 'mine', $params))['passed_on_at'], 'the person sees it');
    }

    public function testAPictureLeftOutStaysInTheWorkspace(): void
    {
        $params = ['number' => (string) $this->report(picture: self::png())];
        $preview = $this->data($this->as(self::AMRO, self::BAKERY, 'previewPassingOn', $params, [], '/api/problem-reports/1001/passing-on?picture=false'));
        self::assertFalse($preview['picture']);
        $missing = $this->as(self::AMRO, self::BAKERY, 'passOn', $params);
        self::assertSame([422, 'picture_choice_missing'], [$missing->getStatusCode(), $this->code($missing)]);
        $this->as(self::AMRO, self::BAKERY, 'passOn', $params, ['picture' => false]);

        $id = (string) $this->value('SELECT id FROM problem_reports');
        self::assertSame(['id' => (int) $id] + $preview, $this->data($this->as(self::IBRAHIM, 0, 'showPassedOn', ['id' => $id])));
        self::assertSame(404, $this->as(self::IBRAHIM, 0, 'showPassedOnPicture', ['id' => $id])->getStatusCode());
    }

    public function testASecondTimeChangesNothing(): void
    {
        $params = ['number' => (string) $this->report(picture: self::png())];
        $first = $this->data($this->as(self::AMRO, self::BAKERY, 'passOn', $params, ['picture' => false]));
        $this->now = $this->now->modify('+1 day');

        self::assertSame($first['passed_on'], $this->data($this->as(self::AMRO, self::BAKERY, 'passOn', $params, ['picture' => true]))['passed_on']);
        self::assertCount(1, $this->log);
        $told = $this->rows("SELECT * FROM notifications WHERE type = 'problem_report.passed_on'");
        self::assertSame([0], array_values(array_unique(array_map(intval(...), array_column($told, 'tenant_id')))), 'only in the system workspace');
        $people = array_map(intval(...), array_column($told, 'recipient_profile_id'));
        self::assertContains(self::IBRAHIM, $people);
        self::assertSame(array_values(array_unique($people)), $people, 'each of them once');
        self::assertStringNotContainsString(self::WORDS, (string) json_encode($told));
    }

    public function testPassedOnReportsAreForThePlatformAdministratorsOnly(): void
    {
        $this->as(self::AMRO, self::BAKERY, 'passOn', ['number' => (string) $this->report(picture: self::png())], ['picture' => true]);
        $id = ['id' => (string) $this->value('SELECT id FROM problem_reports')];
        foreach ([[self::AMRO, self::BAKERY], [self::EMAD, self::CAFE], [self::AHMAD, self::BAKERY], [self::AWSS, 0]] as [$person, $workspace]) {
            foreach (['listPassedOn', 'showPassedOn', 'showPassedOnPicture'] as $do) {
                self::assertSame(403, $this->as($person, $workspace, $do, $id)->getStatusCode(), "{$do} as {$person} in {$workspace}");
            }
        }
    }

    public function testDeletingAReportTakesItFromThePlatformAdministratorsToo(): void
    {
        $params = ['number' => (string) $this->report(picture: self::png())];
        $this->as(self::AMRO, self::BAKERY, 'passOn', $params, ['picture' => true]);
        $id = ['id' => (string) $this->value('SELECT id FROM problem_reports')];
        $this->as(self::AWSS, self::BAKERY, 'delete', $params);

        self::assertSame(404, $this->as(self::IBRAHIM, 0, 'showPassedOn', $id)->getStatusCode());
        self::assertSame(404, $this->as(self::IBRAHIM, 0, 'showPassedOnPicture', $id)->getStatusCode());
        $this->assertNothingLeft();
    }

    // ── Deleting ─────────────────────────────────────────────────────────

    public function testAClosedReportGoesAfterNinetyDaysAndAnyAfterAYear(): void
    {
        $closed = ['number' => (string) $this->report(picture: self::png())];
        $this->as(self::AMRO, self::BAKERY, 'passOn', $closed, ['picture' => true]);
        $id = ['id' => (string) $this->value('SELECT id FROM problem_reports')];
        $this->as(self::AMRO, self::BAKERY, 'answer', $closed, ['body' => 'Done']);
        $this->as(self::AWSS, self::BAKERY, 'worksNow', $closed);
        $open = ['number' => (string) $this->report(self::EMAD, self::CAFE, picture: self::png())];
        $sent = $this->now;

        $this->now = $sent->modify('+90 days -1 second');
        self::assertSame(['reports' => 0, 'pictures' => 0, 'failed' => 0], $this->reports->cleanUp());
        $this->now = $sent->modify('+90 days');
        self::assertSame(['reports' => 1, 'pictures' => 1, 'failed' => 0], $this->reports->cleanUp());
        self::assertSame(404, $this->as(self::AWSS, self::BAKERY, 'mine', $closed)->getStatusCode());
        self::assertSame(404, $this->as(self::IBRAHIM, 0, 'showPassedOn', $id)->getStatusCode());
        self::assertSame(200, $this->as(self::EMAD, self::CAFE, 'showPicture', $open)->getStatusCode(), 'the other workspace\'s stays');

        $this->now = $sent->modify('+365 days -1 second');
        self::assertSame(0, $this->reports->cleanUp()['reports']);
        $this->now = $sent->modify('+365 days');
        self::assertSame(1, $this->reports->cleanUp()['reports'], 'though nobody closed it');
        $this->assertNothingLeft();
    }

    public function testTheSchedulerQueuesTheCleanUp(): void
    {
        $jobs = (new \ReflectionClassConstant(DatedJobs::class, 'JOBS'))->getValue();
        self::assertIsArray($jobs);
        self::assertArrayHasKey(\Whity\Core\ProblemReports\ProblemReportsCleanupJob::NAME, $jobs);
    }

    public function testADeletedAccountTakesItsReportsFromEveryWorkspace(): void
    {
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind) SELECT 12, 2, role_id, 'active', 'member' FROM memberships WHERE profile_id = 12");
        $this->report(picture: self::png());
        $this->report(self::AWSS, self::CAFE);
        $this->report(self::AHMAD, self::BAKERY, 'Mine stays');

        ProblemReports::forgetPerson($this->pdo, self::AWSS);

        self::assertSame([['words' => 'Mine stays']], $this->rows('SELECT words FROM problem_reports'));
        self::assertSame(1, $this->reports->cleanUp()['pictures']);
        self::assertSame([], $this->storage->list(''));
        $anonymise = new \ReflectionMethod(AccountEventsHandler::class, 'anonymise');
        $lines = file((string) $anonymise->getFileName());
        self::assertNotFalse($lines);
        self::assertStringContainsString('ProblemReports::forgetPerson(', implode('', array_slice($lines, (int) $anonymise->getStartLine(), (int) $anonymise->getEndLine() - (int) $anonymise->getStartLine())));
    }

    public function testAWorkspacesExportAndDeletionCoverTheTables(): void
    {
        foreach (['problem_reports', 'problem_report_answers'] as $table) {
            self::assertContains($table, WorkspaceExportColumns::tables(), $table . ' is exported');
            self::assertSame([], WorkspaceExportColumns::withheld($table), 'all of it');
            self::assertNotContains($table, array_keys(WorkspaceData::kept()), $table . ' is emptied');
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $extra */
    private function report(int $person = self::AWSS, int $workspace = self::BAKERY, string $words = self::WORDS, ?string $picture = null, array $extra = []): int
    {
        $answer = $this->send($person, $workspace, ['words' => $words] + $extra, $picture);
        self::assertSame(201, $answer->getStatusCode(), $answer->getBody());

        return (int) $this->data($answer)['number'];
    }

    /** @param array<string, mixed> $report */
    private function send(int $person, int $workspace, array $report, ?string $picture = null): Response
    {
        $this->enter($workspace);
        $request = self::request('/api/me/problem-reports', $report, $picture);
        $request->user = (object) ['profile_id' => $person];

        return $this->api->send($request);
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed>  $body
     */
    private function as(int $person, int $workspace, string $do, array $params = [], array $body = [], string $path = '/api/problem-reports'): Response
    {
        $this->enter($workspace);
        $request = new Request('POST', $path, ['Content-Type' => 'application/json'], (string) json_encode($body));
        $request->user = (object) ['profile_id' => $person];

        return $this->api->{$do}($request, $params);
    }

    /**
     * @param array<string, mixed>  $report
     * @param array<string, string> $params
     */
    private function visit(array $report, array $params = ['page' => 'form', 'key' => 'order-form'], string $host = '', string $ip = '203.0.113.200'): Response
    {
        TenantContext::reset();
        $request = self::request('/api/public/problem-reports', $report, null, $host === '' ? [] : ['Host' => $host]);
        $request->setAttribute(ClientIp::ATTRIBUTE, $ip);

        return $this->public->send($request, $params);
    }

    /**
     * @param array<string, mixed>  $report
     * @param array<string, string> $headers
     */
    private static function request(string $path, array $report, ?string $picture, array $headers = []): Request
    {
        $headers += ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1'];
        $json = (string) json_encode($report === [] ? new \stdClass() : $report);
        if ($picture === null) {
            return new Request('POST', $path, $headers + ['Content-Type' => 'application/json'], $json);
        }
        $body = "--edge\r\nContent-Disposition: form-data; name=\"report\"\r\n\r\n{$json}\r\n"
            . "--edge\r\nContent-Disposition: form-data; name=\"picture\"; filename=\"../../screen.png\"\r\nContent-Type: image/png\r\n\r\n{$picture}\r\n--edge--\r\n";

        return new Request('POST', $path, $headers + ['Content-Type' => 'multipart/form-data; boundary=edge'], $body);
    }

    private function enter(int $workspace): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($workspace);
    }

    private function pageOf(mixed $page): ?string
    {
        $facts = new ReportFacts(static fn (string $domain, string $key): bool => $domain . ':' . $key === 'forms:form.send');

        return $facts->from(['page' => $page], null, 'en')['page'];
    }

    private static function png(): string
    {
        return self::drawn(static fn (\GdImage $image): bool => imagepng($image), 8, 6);
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private static function jpeg(int $width, int $height): string
    {
        return self::drawn(static fn (\GdImage $image): bool => imagejpeg($image), $width, $height);
    }

    /**
     * @param \Closure(\GdImage): bool $as
     * @param positive-int $width
     * @param positive-int $height
     */
    private static function drawn(\Closure $as, int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        ob_start();
        $as($image);

        return (string) ob_get_clean();
    }

    private function assertNothingLeft(): void
    {
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM problem_reports'));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM problem_report_answers'));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM stored_files'));
        self::assertSame([], $this->storage->list(''));
    }

    private function everythingStored(): string
    {
        return (string) json_encode([$this->rows('SELECT * FROM problem_reports'), $this->rows('SELECT * FROM notifications'), $this->log]);
    }

    /** @return list<array{0: int, 1: string}> */
    private function notices(): array
    {
        return array_map(static fn (array $n): array => [(int) $n['recipient_profile_id'], (string) $n['type']], $this->rows('SELECT recipient_profile_id, type FROM notifications ORDER BY id'));
    }

    private function code(Response $response): ?string
    {
        return $this->body($response)['details']['code'] ?? null;
    }

    private function data(Response $response): mixed
    {
        $body = $this->body($response);
        self::assertArrayHasKey('data', $body, $response->getBody());

        return $body['data'];
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);

        return $body;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function value(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);
        $value = $stmt->fetchColumn();

        return $value === false ? null : $value;
    }
}
