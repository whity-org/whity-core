<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SplashesApiHandler;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Splash\OperatorNews;
use Whity\Core\Splash\Splashes;
use Whity\Core\Splash\SplashForPerson;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Splash\Splash;
use Whity\Storage\StorageDriverInterface;

/**
 * WHIT-1802 (design section 52): splash screens after sign-in, from the draft to
 * what each person sees, on real tables.
 */
final class SplashesRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AWSS = 12;
    private const LEARNER = 13;
    private const CUSTOMER = 14;
    private const ELSEWHERE = 21;
    private const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89";

    private PDO $pdo;
    private SplashesApiHandler $api;
    private EntitlementService $entitlements;
    private string $today = '2027-01-10';
    private int $tenant = 1;
    private int $me = self::AMRO;
    /** @var array<string, string> */
    private array $files = [];
    /** @var list<array{plugin: string, splash: Splash}> */
    private array $ready = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Northwind', 'northwind')");
        foreach ([11 => 'Amro Saleh', 12 => 'Awss Haddad', 13 => 'Ahmad Khalil', 14 => 'Ibrahim Mansour', 21 => 'Emad Nasser'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES
            (101, 'runs', '', 1, NULL, CURRENT_TIMESTAMP), (102, 'staff', '', 1, NULL, CURRENT_TIMESTAMP),
            (103, 'learner', '', 1, 'person', CURRENT_TIMESTAMP), (201, 'staff', '', 2, NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES
            (11, 1, 101, 'active', 'member', CURRENT_TIMESTAMP), (12, 1, 102, 'active', 'member', CURRENT_TIMESTAMP),
            (13, 1, 103, 'active', 'member', CURRENT_TIMESTAMP), (14, 1, 102, 'active', 'customer', CURRENT_TIMESTAMP),
            (21, 2, 201, 'active', 'member', CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->entitlements = new EntitlementService(new TenantEntitlementRepository($this->pdo));
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $news = new OperatorNews($this->entitlements, $settings);
        $today = fn (int $tenantId): string => $this->today;
        $storage = $this->createStub(StorageDriverInterface::class);
        $storage->method('put')->willReturnCallback(function (string $key, string $contents): void {
            $this->files[$key] = $contents;
        });
        $storage->method('delete')->willReturnCallback(function (string $key): void {
            unset($this->files[$key]);
        });
        $this->api = new SplashesApiHandler(
            new Splashes($this->pdo, $today),
            new SplashForPerson($this->pdo, $today, static fn (int $tenantId, int $profileId): bool => $profileId === self::AMRO, $news),
            $news,
            $storage,
            new AuditLogger($this->pdo),
            fn (int $tenantId): array => $tenantId === 1 ? $this->ready : [],
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testADraftIsSeenByNobodyAndCanOnlyBePublishedComplete(): void
    {
        $id = $this->data($this->call('create', [], ['texts' => ['en' => ['heading' => 'Spring courses']]]), 201)['id'];
        self::assertNull($this->waiting(self::AWSS));

        $refused = $this->call('publish', ['id' => (string) $id]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(
            ['texts.en.body', 'texts.en.button', 'texts.en.alt', 'picture', 'link'],
            array_keys($this->json($refused)['details']['fields'])
        );
    }

    public function testStaffSeeItAndAPrivatePersonACustomerAndAnotherWorkspaceDoNot(): void
    {
        $id = $this->published();

        self::assertSame($id, $this->waiting(self::AWSS)['id'] ?? null);
        self::assertSame(['en'], array_keys($this->waiting(self::AWSS)['texts'] ?? []));
        self::assertNull($this->waiting(self::LEARNER));
        self::assertNull($this->waiting(self::CUSTOMER));
        self::assertNull($this->waiting(self::ELSEWHERE, 2));
        // Nor can they answer it, or can the other workspace open it.
        self::assertSame(404, $this->answer($id, 'shown', self::LEARNER)->getStatusCode());
        self::assertSame(404, $this->answer($id, 'dismissed', self::ELSEWHERE, 2)->getStatusCode());
        $this->tenant = 2;
        $this->me = self::ELSEWHERE;
        foreach (['get', 'change', 'publish', 'end', 'copy', 'delete'] as $what) {
            self::assertSame(404, $this->call($what, ['id' => (string) $id], [])->getStatusCode(), $what);
        }
        self::assertSame([], $this->data($this->call('list')));
    }

    public function testLaterKeepsItAndDismissedAndOpenedEndItForThatPerson(): void
    {
        $id = $this->published();

        $this->answer($id, 'shown', self::AWSS);
        $this->answer($id, 'later', self::AWSS);
        self::assertNotNull($this->waiting(self::AWSS));
        $this->answer($id, 'dismissed', self::AWSS);
        self::assertNull($this->waiting(self::AWSS));
        // "Later" from another device doesn't bring it back.
        self::assertSame(204, $this->answer($id, 'later', self::AWSS)->getStatusCode());
        self::assertNull($this->waiting(self::AWSS));

        $this->answer($id, 'opened', self::AMRO);
        self::assertNull($this->waiting(self::AMRO));
        self::assertSame(['shown' => 2, 'opened' => 1, 'dismissed' => 1, 'later' => 0], $this->data($this->call('get', ['id' => (string) $id]))['numbers']);
        self::assertStringNotContainsString('Awss', (string) $this->call('get', ['id' => (string) $id])->getBody());
    }

    public function testInEasyModeTheSecondNotNowDismisses(): void
    {
        $id = $this->published();
        $this->answer($id, 'not_now', self::AWSS);
        self::assertNotNull($this->waiting(self::AWSS));
        $this->answer($id, 'not_now', self::AWSS);
        self::assertNull($this->waiting(self::AWSS));
    }

    public function testRolesDaysAndThePlaceDecideWhichOne(): void
    {
        $forRunners = $this->published(['reach' => 'roles', 'role_ids' => [101]]);
        self::assertSame($forRunners, $this->waiting(self::AMRO)['id'] ?? null);
        self::assertNull($this->waiting(self::AWSS));

        $dated = $this->published(['starts_on' => '2027-01-12', 'ends_on' => '2027-01-13']);
        self::assertNull($this->waiting(self::AWSS));
        $this->today = '2027-01-13';
        self::assertSame($dated, $this->waiting(self::AWSS)['id'] ?? null);
        $this->today = '2027-01-14';
        self::assertNull($this->waiting(self::AWSS));
        self::assertSame('ended', $this->data($this->call('get', ['id' => (string) $dated]))['status']);

        $newest = $this->published();
        self::assertSame($newest, $this->waiting(self::AMRO)['id'] ?? null);
        $this->answer($newest, 'shown', self::AMRO);
        self::assertSame($forRunners, $this->waiting(self::AMRO)['id'] ?? null, 'One not seen yet goes first');
        $first = $this->published(['place' => 'first']);
        $this->published();
        self::assertSame($first, $this->waiting(self::AMRO)['id'] ?? null);

        $private = $this->call('create', [], ['reach' => 'roles', 'role_ids' => [103]]);
        self::assertSame(['role_ids'], array_keys($this->json($private)['details']['fields']));
        self::assertSame(422, $this->call('create', [], ['reach' => 'roles', 'role_ids' => [201]])->getStatusCode());
    }

    public function testTheOperatorsReachEveryWorkspaceAndItsNewsCanBeTurnedOff(): void
    {
        $this->tenant = 0;
        $news = $this->published();
        $service = $this->published(['kind' => 'service', 'reach' => 'admins', 'place' => 'last']);
        $this->tenant = 1;

        $first = $this->waiting(self::AWSS);
        self::assertSame([$news, 'operator'], [$first['id'] ?? null, $first['from'] ?? null]);
        self::assertSame($news, $this->waiting(self::ELSEWHERE, 2)['id'] ?? null);
        $own = $this->published();
        self::assertSame($own, $this->waiting(self::AWSS)['id'] ?? null, 'The workspace\'s own goes first');
        $this->call('end', ['id' => (string) $own]);

        $settings = $this->data($this->call('changeSettings', [], ['news_hidden' => true]));
        self::assertSame([true, true], [$settings['news_hidden'], $settings['may_hide_news']]);
        self::assertContains(['id' => 102, 'name' => 'staff'], $settings['roles']);
        self::assertNotContains(103, array_column($settings['roles'], 'id'), 'Never a private role');
        self::assertNull($this->waiting(self::AWSS));
        self::assertSame($service, $this->waiting(self::AMRO)['id'] ?? null, 'What people need to know stays');
        self::assertSame($news, $this->waiting(self::ELSEWHERE, 2)['id'] ?? null);

        $this->entitlements->set(1, EntitlementRegistry::SPLASH_HIDE_NEWS, 'false');
        $settings = $this->data($this->call('settings'));
        self::assertSame([false, false], [$settings['news_hidden'], $settings['may_hide_news']]);
        self::assertSame($news, $this->waiting(self::AWSS)['id'] ?? null);
        self::assertSame(403, $this->call('changeSettings', [], ['news_hidden' => true])->getStatusCode());

        // The operator reads one total for all workspaces.
        $this->answer($news, 'dismissed', self::AWSS);
        $this->answer($news, 'opened', self::ELSEWHERE, 2);
        $this->tenant = 0;
        self::assertSame(['shown' => 2, 'opened' => 1, 'dismissed' => 1, 'later' => 0], $this->data($this->call('get', ['id' => (string) $news]))['numbers']);
    }

    public function testWhatAnAuthorMayWrite(): void
    {
        foreach (['http://example.com', 'javascript:alert(1)', '//example.com', '/\\example.com', 'https://', 'https://me@example.com', 'courses'] as $link) {
            self::assertSame(422, $this->call('create', [], ['link' => $link])->getStatusCode(), $link);
        }
        foreach (['/', '/calendar?view=week#today', 'https://example.com', 'https://example.com/a?b=c'] as $link) {
            self::assertSame(201, $this->call('create', [], ['link' => $link])->getStatusCode(), $link);
        }
        foreach ([['texts' => ['en' => ['heading' => str_repeat('a', 61)]]], ['texts' => ['fr' => ['heading' => 'x']]], ['texts' => ['en' => ['html' => 'x']]],
            ['kind' => 'service'], ['reach' => 'admins'], ['audience' => 'customers'], ['place' => 'now'], ['starts_on' => '2027-02-30'],
            ['starts_on' => '2027-02-02', 'ends_on' => '2027-02-01']] as $body) {
            self::assertSame(422, $this->call('create', [], $body)->getStatusCode(), (string) json_encode($body));
        }
    }

    public function testChangingEndingCopyingAndDeleting(): void
    {
        $id = $this->published();
        self::assertSame(422, $this->call('change', ['id' => (string) $id], ['texts' => ['en' => ['alt' => '']]])->getStatusCode(), 'A published one stays complete');
        $changed = $this->data($this->call('change', ['id' => (string) $id], ['texts' => ['en' => ['heading' => 'Summer courses']]]));
        self::assertSame(['Summer courses', 'Look'], [$changed['texts']['en']['heading'], $changed['texts']['en']['button']]);
        $this->answer($id, 'dismissed', self::AWSS);
        self::assertSame(409, $this->call('delete', ['id' => (string) $id])->getStatusCode());
        self::assertSame(409, $this->call('publish', ['id' => (string) $id])->getStatusCode());
        self::assertSame('ended', $this->data($this->call('end', ['id' => (string) $id]))['status']);
        self::assertSame(409, $this->call('change', ['id' => (string) $id], ['place' => 'first'])->getStatusCode());

        $copy = $this->data($this->call('copy', ['id' => (string) $id]), 201);
        self::assertSame(['draft', 'Summer courses', 0], [$copy['status'], $copy['texts']['en']['heading'], $copy['numbers']['shown']]);
        $this->data($this->call('publish', ['id' => (string) $copy['id']]));
        self::assertSame($copy['id'], $this->waiting(self::AWSS)['id'] ?? null, 'People who dismissed the first see the copy');

        $this->data($this->call('delete', ['id' => (string) $id]));
        self::assertCount(1, $this->files, 'The copy still shows the picture');
        $this->call('end', ['id' => (string) $copy['id']]);
        $this->data($this->call('delete', ['id' => (string) $copy['id']]));
        self::assertSame([], $this->files);

        $audited = $this->pdo->query("SELECT action FROM audit_log WHERE tenant_id = 1 AND action LIKE 'splash.%' ORDER BY id");
        self::assertNotFalse($audited);
        self::assertSame(
            ['splash.created', 'splash.changed', 'splash.published', 'splash.changed', 'splash.ended', 'splash.created', 'splash.published', 'splash.deleted', 'splash.ended', 'splash.deleted'],
            $audited->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    public function testAReadyMadeOneBecomesADraftOfTheWorkspaceWithItsPicture(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'splash');
        file_put_contents($file, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true));
        $both = static fn (string $en, string $ar): array => ['en' => $en, 'ar' => $ar];
        $this->ready = [['plugin' => 'Exams', 'splash' => new Splash('are-here', $both('Exams are here', 'الاختبارات وصلت'), $both('Make one.', 'أنشئ واحدًا.'), $both('Start', 'ابدأ'), $both('A desk', 'مكتب'), '/admin/x/exams', $file)]];

        self::assertSame(
            [['id' => 'Exams/are-here', 'plugin' => 'Exams', 'heading' => $both('Exams are here', 'الاختبارات وصلت')]],
            $this->data($this->call('settings'))['ready']
        );
        $made = $this->data($this->call('create', [], ['start_from' => 'Exams/are-here', 'link' => '/calendar']), 201);
        self::assertSame(['draft', 'Exams are here', '/calendar'], [$made['status'], $made['texts']['en']['heading'], $made['link']]);
        self::assertStringEndsWith('.png', (string) $made['picture_url']);
        self::assertNull($this->waiting(self::AWSS), 'Nobody sees it until a person publishes it');
        unlink($file);
        self::assertSame('published', $this->data($this->call('publish', ['id' => (string) $made['id']]))['status']);

        self::assertSame(['start_from'], array_keys($this->json($this->call('create', [], ['start_from' => 'Exams/other']))['details']['fields']));
        self::assertCount(1, $this->data($this->call('list')), 'A refused one leaves no draft behind');
    }

    /** @param array<string, mixed> $more */
    private function published(array $more = []): int
    {
        $id = $this->data($this->call('create', [], $more + [
            'texts' => ['en' => ['heading' => 'Spring courses', 'body' => 'Four new courses.', 'button' => 'Look', 'alt' => 'A baker at work']],
            'link' => '/calendar',
        ]), 201)['id'];
        $picture = $this->data($this->upload($id, self::PNG));
        self::assertStringStartsWith('/api/v1/branding/asset/' . $this->tenant . '/splash-', $picture['picture_url']);
        self::assertSame('published', $this->data($this->call('publish', ['id' => (string) $id]))['status']);

        return $id;
    }

    /**
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    private function waiting(int $who, int $tenant = 1): ?array
    {
        return $this->as($who, $tenant, fn (): ?array => $this->json($this->call('waiting'))['data']);
    }

    private function answer(int $id, string $answer, int $who, int $tenant = 1): Response
    {
        return $this->as($who, $tenant, fn (): Response => $this->call('answer', ['id' => (string) $id], ['answer' => $answer]));
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function as(int $who, int $tenant, callable $work): mixed
    {
        [$me, $was] = [$this->me, $this->tenant];
        [$this->me, $this->tenant] = [$who, $tenant];
        try {
            return $work();
        } finally {
            [$this->me, $this->tenant] = [$me, $was];
        }
    }

    private function upload(int $id, string $bytes): Response
    {
        $body = "--x\r\nContent-Disposition: form-data; name=\"file\"; filename=\"p.png\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n--x--\r\n";

        return $this->send('picture', ['id' => (string) $id], new Request('POST', '/api/splashes', ['Content-Type' => 'multipart/form-data; boundary=x'], $body));
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed>|null $body
     */
    private function call(string $what, array $params = [], ?array $body = null): Response
    {
        return $this->send($what, $params, new Request('POST', '/api/splashes', [], $body === null ? '' : (string) json_encode($body)));
    }

    /** @param array<string, string> $params */
    private function send(string $what, array $params, Request $request): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($this->tenant);
        $request->user = (object) ['profile_id' => $this->me, 'tenant_id' => $this->tenant];

        return $this->api->{$what}($request, $params);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<array-key, mixed> */
    private function data(Response $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['data'];
    }
}
