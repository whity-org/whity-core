<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PrintingApiHandler;
use Whity\Api\RunnerApiHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Identity\AssignableRole;
use Whity\Core\Document\Render\PageImages;
use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\PageImagesInterface;
use Whity\Core\Document\Render\RenderServiceUnavailableException;
use Whity\Core\Printing\LabelDocument;
use Whity\Core\Printing\PagesForPrinter;
use Whity\Core\Printing\PrintAccess;
use Whity\Core\Printing\PrintComputers;
use Whity\Core\Printing\PrintJobAccess;
use Whity\Core\Printing\Printers;
use Whity\Core\Printing\PrintJobs;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\Handles;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Http\RbacMiddleware;

/**
 * Printing from the browser on a real database (WHIT-2155, whity-desktop ADR
 * 0011): an admin connects a computer with a code, compares a number, turns a
 * printer on for a role, and prints; the computer takes each job once.
 *
 * Example Bakery (1): Amro (11) runs it, Awss (12) works the counter and may
 * print, Ahmad (13) may not. Example Cafe (2): Emad (14) runs it.
 */
final class PrintingRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const CAFE = 2;
    private const AMRO = 11;
    private const AWSS = 12;
    private const AHMAD = 13;
    private const EMAD = 14;
    private const COUNTER = 102;

    private PDO $pdo;
    private int $now;
    private RoleChecker $roles;
    private PrintComputers $computers;
    private Printers $printers;
    private PrintJobs $jobs;
    private PrintingApiHandler $people;
    private RunnerApiHandler $runner;
    private ?Response $paymentRefusal = null;
    /** What the render service answers with: pictures, null (too old), or a failure. */
    private PageImages|\Throwable|null $drawn = null;
    /** @var list<array{key: string, name: array{en: string, ar: string}}> the plugins on here that print */
    private array $plugins = [];
    /** @var list<array{0: string, 1: int, 2: bool}> */
    private array $drawings = [];
    /** @var list<array{action: string, options: array<string, mixed>}> */
    private array $log = [];
    /** @var list<array{topics: list<string>, data: string}> */
    private array $published = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->now = time();
        $this->seed();

        $pdo = $this->pdo;
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $this->roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        $clock = fn (): int => $this->now;
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $options = []): void {
            $this->log[] = ['action' => $action, 'options' => $options];
        });
        $hub = new RealtimeHub(str_repeat('s', 40), function (array $topics, string $data): void {
            $this->published[] = ['topics' => $topics, 'data' => $data];
        });
        $access = new PrintAccess($this->roles, static fn (int $t): bool => $settings->effective($t)['printing.enabled'] === 'true');
        $this->computers = new PrintComputers($pdo, $clock);
        $this->printers = new Printers($pdo, $clock);
        $this->jobs = new PrintJobs($pdo, $this->printers, $access, $audit, $hub->toRunner(...), $clock);
        $handles = new Handles($pdo, static fn (): string => '');
        $store = new ArraySharedStore();
        $this->people = new PrintingApiHandler(
            $this->computers,
            $this->printers,
            $this->jobs,
            $access,
            $this->roles,
            new AssignableRole($pdo),
            $settings,
            static fn (): string => 'https://whity.example.com',
            $handles->handleOf(...),
            $store,
            $audit,
            $hub->toRunner(...),
            new PagesForPrinter($this->images()),
            fn (Request $r, array $params): string|Response => in_array($params['id'], ['7', '9'], true) ? '%PDF of document ' . $params['id'] : Response::error('Document not found', 404),
            fn (int $workspace): array => $this->plugins,
        );
        $this->runner = new RunnerApiHandler(
            $this->computers,
            $this->printers,
            $this->jobs,
            $access,
            $store,
            $handles->resolve(...),
            static fn (int $t): string => $t === 1 ? 'Example Bakery' : 'Example Cafe',
            fn (Request $r, int $t, bool $w): ?Response => $this->paymentRefusal,
            $hub,
            'https://whity.example.com/.well-known/mercure',
            $audit,
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    public function testAnAdminConnectsAComputerTurnsAPrinterOnAndPrintsATestPage(): void
    {
        $start = $this->ok($this->as(self::AMRO, 'overview'));
        self::assertFalse($start['on'], 'printing starts off');
        $roles = array_column($start['roles'], 'can_print', 'name');
        self::assertSame([true, false], [$roles['Counter'], $roles['Helper']], 'the page says which roles can print');
        self::assertArrayNotHasKey('Runs the cafe', $roles);
        self::assertSame(409, $this->as(self::AMRO, 'makeCode')->getStatusCode(), 'no code while it is off');
        $this->turn(true);

        $made = $this->ok($this->as(self::AMRO, 'makeCode'), 201);
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}$/', $made['code']);
        self::assertSame('https://whity.example.com/@example-bakery', $made['address']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->now + 600), $made['expires_at']);
        self::assertStringNotContainsString(str_replace('-', '', $made['code']), $this->dump('print_pair_codes'), 'only a hash is kept');

        $paired = $this->ok($this->pair(strtolower($made['code'])), 201);
        $credential = $paired['credential'];
        self::assertSame('Example Bakery', $paired['workspace']);
        self::assertSame(PrintComputers::checkNumber($credential), $paired['check_number'], 'both sides work out the same number');
        self::assertStringNotContainsString($credential, $this->dump('print_computers'), 'only a hash is kept');

        // Until an admin approves it, it can only ask whether they did.
        self::assertFalse($this->ok($this->computer($credential, 'me'))['approved']);
        foreach (['report', 'next'] as $refused) {
            self::assertSame('not_approved', $this->code($this->computer($credential, $refused, ['printers' => []])));
        }
        $waiting = $this->ok($this->as(self::AMRO, 'overview'))['computers'][0];
        self::assertSame(['waiting', $paired['check_number']], [$waiting['status'], $waiting['check_number']]);
        $approved = $this->ok($this->as(self::AMRO, 'approve', [], ['id' => (string) $waiting['id']]));
        self::assertSame(['online', null], [$approved['status'], $approved['check_number']]);

        $this->report($credential);
        $printer = $this->ok($this->as(self::AMRO, 'overview'))['computers'][0]['printers'][0];
        self::assertSame([null, 'EPSON TM-T20', 'receipt', false], [$printer['name'], $printer['system_name'], $printer['kind'], $printer['on']], 'a printer starts off');
        self::assertSame('printer_off', $this->code($this->press($printer['id'])));
        self::assertSame([], $this->ok($this->computer($credential, 'me'))['printers']);

        // It needs a name and a role before it can be on.
        self::assertSame(422, $this->as(self::AMRO, 'savePrinter', ['on' => true, 'role_ids' => [self::COUNTER]], ['id' => (string) $printer['id']])->getStatusCode());
        self::assertSame(422, $this->as(self::AMRO, 'savePrinter', ['on' => true, 'name' => 'Counter printer'], ['id' => (string) $printer['id']])->getStatusCode());
        $this->allow($printer['id']);
        self::assertSame([['id' => $printer['id'], 'key' => 'epson', 'kind' => 'receipt']], $this->ok($this->computer($credential, 'me'))['printers']);

        $this->published = [];
        $job = $this->ok($this->press($printer['id']), 201);
        self::assertSame(['waiting', 'test', 1, 'Counter printer', 'Counter computer'], [$job['state'], $job['kind'], $job['copies'], $job['printer'], $job['computer']]);
        self::assertSame([['topics' => [RealtimeHub::runnerTopic(self::BAKERY, $waiting['id'])], 'data' => '{"runner":"look"}']], $this->published, 'the nudge says nothing about the job');

        $taken = $this->ok($this->computer($credential, 'next'));
        self::assertSame(['id' => $job['id'], 'printer_id' => $printer['id'], 'kind' => 'test', 'copies' => 1, 'document' => null], $taken);
        self::assertSame(204, $this->answered($credential, $job['id'], 'sent')->getStatusCode());
        self::assertSame(204, $this->answered($credential, $job['id'], 'sent')->getStatusCode(), 'saying it again changes nothing');
        self::assertSame('sent', $this->ok($this->as(self::AMRO, 'show', [], ['id' => (string) $job['id']]))['state']);

        $line = $this->log[count($this->log) - 1];
        self::assertSame('printing.job_sent', $line['action']);
        self::assertSame([self::AMRO, 'printer', 'Counter printer'], [$line['options']['actor_user_id'], $line['options']['target_type'], $line['options']['metadata']['name']]);
        self::assertSame(1, count(array_filter($this->log, static fn (array $l): bool => $l['action'] === 'printing.job_sent')));
    }

    public function testPressingTwiceMakesOneJob(): void
    {
        [, $printer] = $this->ready();
        $first = $this->ok($this->press($printer, 'the-same-press'), 201);
        $second = $this->ok($this->press($printer, 'the-same-press'));
        self::assertSame($first['id'], $second['id']);
        self::assertSame(1, $this->rows('print_jobs'));
        self::assertSame(422, $this->press($printer, 'short')->getStatusCode());
        // The same key for something else is a mistake, not a second print.
        $made = $this->jobs->create(self::BAKERY, self::AMRO, $this->printers->find(self::BAKERY, $printer) ?? self::fail(), 'receipt', 'the-same-press', 1, ['type' => PageImages::TYPE, 'bytes' => '%PDF']);
        self::assertSame('key_reused', $made);
    }

    public function testOnlyTheRightPeoplePrint(): void
    {
        [, $printer] = $this->ready();
        self::assertSame([$printer], array_column($this->ok($this->as(self::AWSS, 'mine')), 'id'), 'the counter role may use it');
        self::assertSame([], $this->ok($this->as(self::AMRO, 'mine')), 'running the workspace is not one of its roles');
        self::assertSame(403, $this->as(self::AHMAD, 'mine')->getStatusCode());
        foreach (['overview', 'change', 'makeCode'] as $managing) {
            self::assertSame(403, $this->as(self::AWSS, $managing, ['on' => false])->getStatusCode(), $managing);
        }
        self::assertSame(403, $this->as(self::AWSS, 'test', ['key' => 'press-of-awss'], ['id' => (string) $printer])->getStatusCode());

        self::assertSame(PrintAccess::ROLE, $this->receipt(self::AMRO, $printer, 'by-amro-1'));
        self::assertSame(PrintAccess::NO_PERMISSION, $this->receipt(self::AHMAD, $printer, 'by-ahmad'));
        self::assertIsArray($this->receipt(self::AWSS, $printer, 'by-awss-1'));
        $row = $this->printers->find(self::BAKERY, $printer) ?? self::fail();
        self::assertSame(PrintAccess::PLUGIN, $this->jobs->create(self::BAKERY, self::AWSS, $row, 'receipt', 'by-plugin', 1, ['type' => PageImages::TYPE, 'bytes' => '%PDF'], 'acme-till'));
        self::assertSame('too_many_copies', $this->jobs->create(self::BAKERY, self::AWSS, $row, 'receipt', 'by-awss-2', 11, ['type' => PageImages::TYPE, 'bytes' => '%PDF']));
        self::assertSame('bad_document', $this->jobs->create(self::BAKERY, self::AWSS, $row, 'receipt', 'by-awss-3', 1, ['type' => 'application/vnd.cups-raw', 'bytes' => 'x']));
        self::assertSame('wrong_kind', $this->jobs->create(self::BAKERY, self::AWSS, $row, 'label', 'by-awss-4', 1, ['type' => PageImages::TYPE, 'bytes' => '%PDF']));
    }

    public function testAnAdminChoosesThePluginsOfAPrinter(): void
    {
        [, $printer] = $this->ready();
        $this->plugins = [['key' => 'till', 'name' => ['en' => 'Till', 'ar' => 'الكاشير']]];
        $page = $this->ok($this->as(self::AMRO, 'overview'));
        self::assertSame([$this->plugins, []], [$page['plugins'], $page['computers'][0]['printers'][0]['plugins']], 'none may at first');
        $save = fn (mixed $plugins): Response => $this->as(self::AMRO, 'savePrinter', $plugins === null ? ['name' => 'Till printer'] : ['plugins' => $plugins], ['id' => (string) $printer]);
        foreach ([['stock'], 'till', [1], ['x' => 'till']] as $wrong) {
            self::assertSame(422, $save($wrong)->getStatusCode());
        }
        self::assertSame(['till'], $this->ok($save(['till', 'till']))['plugins']);
        self::assertSame(['till'], $this->log[count($this->log) - 1]['options']['metadata']['plugins']);
        self::assertSame(['till'], $this->ok($save(null))['plugins'], 'left out, it stays as it is');
        $this->plugins = [];
        self::assertSame(['till'], $this->ok($save(['till']))['plugins'], 'one that is off for now keeps its place');
        self::assertSame([], $this->ok($save([]))['plugins']);
    }

    public function testAnotherWorkspaceSeesAndReachesNothing(): void
    {
        [$credential, $printer, $computer] = $this->ready();
        $job = $this->ok($this->press($printer), 201)['id'];
        $this->turn(true, self::EMAD, self::CAFE);

        self::assertSame([], $this->ok($this->as(self::EMAD, 'overview', [], [], self::CAFE))['computers']);
        foreach ([['remove', $computer], ['approve', $computer], ['savePrinter', $printer], ['test', $printer], ['show', $job], ['cancel', $job]] as [$what, $id]) {
            self::assertSame(404, $this->as(self::EMAD, $what, ['key' => 'press-of-emad', 'on' => false], ['id' => (string) $id], self::CAFE)->getStatusCode(), $what);
        }

        // Its own computer gets nothing of the bakery's either.
        $theirs = $this->connect(self::EMAD, self::CAFE, 'example-cafe');
        self::assertNull($this->ok($this->computer($theirs, 'next')));
        self::assertSame(409, $this->answered($theirs, $job, 'sent')->getStatusCode());
        self::assertSame(404, $this->computer($theirs, 'document', [], ['id' => (string) $job])->getStatusCode());
        self::assertSame($job, $this->ok($this->computer($credential, 'next'))['id']);

        // A code of one workspace doesn't work in another.
        $code = $this->ok($this->as(self::AMRO, 'makeCode'), 201)['code'];
        self::assertSame('code_refused', $this->code($this->pair($code, 'example-cafe')));
        self::assertSame('code_refused', $this->code($this->pair($code, 'nobody-here')));
        self::assertSame(201, $this->pair($code)->getStatusCode());
    }

    public function testACodeWorksOnceAndNotAfterTenMinutes(): void
    {
        $this->turn(true);
        $code = $this->ok($this->as(self::AMRO, 'makeCode'), 201)['code'];
        self::assertSame(201, $this->pair($code)->getStatusCode());
        self::assertSame('code_refused', $this->code($this->pair($code)));

        $late = $this->ok($this->as(self::AMRO, 'makeCode'), 201)['code'];
        $this->now += 600;
        self::assertSame('code_refused', $this->code($this->pair($late)));

        $replaced = $this->ok($this->as(self::AMRO, 'makeCode'), 201)['code'];
        $this->as(self::AMRO, 'makeCode');
        self::assertSame('code_refused', $this->code($this->pair($replaced)));
    }

    public function testWrongCodesAreLimitedAndThenTheRightOneWaitsToo(): void
    {
        $this->turn(true);
        $code = $this->ok($this->as(self::AMRO, 'makeCode'), 201)['code'];
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(422, $this->pair('AAAAA-AAAAA')->getStatusCode());
        }
        self::assertSame(429, $this->pair($code)->getStatusCode(), 'ten from one address');
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(422, $this->pair('AAAAA-AAAAA', 'example-bakery', '203.0.113.' . $i)->getStatusCode());
        }
        self::assertSame(429, $this->pair($code, 'example-bakery', '203.0.113.99')->getStatusCode(), 'twenty for one workspace');
        self::assertSame(422, $this->pair('AAAAA-AAAAA', 'example-cafe', '203.0.113.99')->getStatusCode(), 'another workspace still answers');
        for ($i = 0; $i < 90; $i++) {
            self::assertSame(422, $this->pair('AAAAA-AAAAA', 'nobody-' . $i, '192.0.2.' . $i)->getStatusCode());
        }
        self::assertSame(422, $this->pair('AAAAA-AAAAA', 'example-cafe', '198.51.100.200')->getStatusCode(), 'a hundred wrong ones stop nobody else');
    }

    public function testAComputerNobodyApprovedIsForgotten(): void
    {
        $this->turn(true);
        $credential = $this->ok($this->pair($this->ok($this->as(self::AMRO, 'makeCode'), 201)['code']), 201)['credential'];
        $id = $this->computers->list(self::BAKERY)[0]['id'];
        $this->now += PrintComputers::PENDING_SECONDS;
        self::assertSame('not_connected', $this->code($this->computer($credential, 'me')));
        self::assertSame([], $this->ok($this->as(self::AMRO, 'overview'))['computers']);
        self::assertSame('waited_too_long', $this->code($this->as(self::AMRO, 'approve', [], ['id' => (string) $id])));
    }

    public function testRemovingAComputerEndsItsAccessAndItsJobsAtOnce(): void
    {
        [$credential, $printer, $computer] = $this->ready();
        $sending = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        self::assertSame($sending, $this->ok($this->computer($credential, 'next'))['id']);
        $waiting = $this->made($this->receipt(self::AWSS, $printer, 'receipt-2'));
        self::assertSame(2, $this->documents());

        self::assertSame(204, $this->as(self::AMRO, 'remove', [], ['id' => (string) $computer])->getStatusCode());
        self::assertSame(['unknown', 'computer_removed'], $this->state($sending), 'it may be on paper already');
        self::assertSame(['cancelled', 'computer_removed'], $this->state($waiting));
        self::assertSame(0, $this->documents(), 'no document is left');
        foreach (['me', 'next', 'live'] as $call) {
            self::assertSame('not_connected', $this->code($this->computer($credential, $call)), $call);
        }
        self::assertSame(401, $this->answered($credential, $sending, 'sent')->getStatusCode());
        self::assertSame(404, $this->press($printer)->getStatusCode());
        self::assertSame(404, $this->as(self::AMRO, 'remove', [], ['id' => (string) $computer])->getStatusCode());
    }

    public function testTurningAPrinterOrPrintingOffCancelsWhatWaits(): void
    {
        [$credential, $printer] = $this->ready();
        $first = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        $this->ok($this->as(self::AMRO, 'savePrinter', ['on' => false], ['id' => (string) $printer]));
        self::assertSame(['cancelled', 'printer_off'], $this->state($first));
        self::assertSame(0, $this->documents());

        $this->allow($printer);
        $second = $this->made($this->receipt(self::AWSS, $printer, 'receipt-2'));
        $this->turn(false);
        self::assertSame(['cancelled', 'printing_off'], $this->state($second));
        self::assertSame(0, $this->documents());
        self::assertNull($this->ok($this->computer($credential, 'next')));
        self::assertFalse($this->ok($this->computer($credential, 'me'))['printing']);
        self::assertSame(PrintAccess::OFF, $this->receipt(self::AWSS, $printer, 'receipt-3'));
    }

    public function testTurningOffAlsoClosesAJobTheComputerTook(): void
    {
        [$credential, $printer] = $this->ready();
        foreach ([fn () => $this->as(self::AMRO, 'savePrinter', ['on' => false], ['id' => (string) $printer]), fn () => $this->turn(false)] as $i => $off) {
            $job = $this->made($this->receipt(self::AWSS, $printer, 'receipt-' . $i));
            self::assertSame($job, $this->ok($this->computer($credential, 'next'))['id']);
            $off();
            self::assertSame(['unknown', ['printer_off', 'printing_off'][$i]], $this->state($job), 'it may be on paper already');
            self::assertSame(404, $this->computer($credential, 'document', [], ['id' => (string) $job])->getStatusCode());
            self::assertSame(0, $this->documents());
            self::assertSame(204, $this->answered($credential, $job, 'sent')->getStatusCode(), 'the computer still says how it went');
            self::assertSame(['sent', null], $this->state($job));
            $this->allow($printer);
        }
    }

    public function testATakenJobKeepsItsDocumentFromSomeoneWhoLostTheRight(): void
    {
        [$credential, $printer] = $this->ready();
        $job = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        $this->ok($this->computer($credential, 'next'));
        $this->pdo->exec('DELETE FROM role_permissions WHERE role_id = ' . self::COUNTER);
        RoleChecker::clearCache();
        self::assertSame(404, $this->computer($credential, 'document', [], ['id' => (string) $job])->getStatusCode());
    }

    public function testAJobMadeOrTakenWhilePrintingIsTurnedOffDoesNotStay(): void
    {
        [$credential, $printer, $computer] = $this->ready();
        $row = $this->printers->find(self::BAKERY, $printer) ?? self::fail('no such printer');
        // On at the first look, off at the second: someone turned it off in between.
        $looks = 0;
        $jobs = new PrintJobs($this->pdo, $this->printers, new PrintAccess($this->roles, static function () use (&$looks): bool {
            return ++$looks % 2 === 1;
        }), clock: fn (): int => $this->now);
        self::assertSame('printing_off', $jobs->create(self::BAKERY, self::AWSS, $row, 'receipt', 'receipt-1', 1, ['type' => PageImages::TYPE, 'bytes' => '%PDF']));
        self::assertSame(0, $this->documents());

        $job = $this->made($this->receipt(self::AWSS, $printer, 'receipt-2'));
        $looks = 0;
        self::assertNull($jobs->take(self::BAKERY, $computer));
        self::assertSame(['cancelled', 'printing_off'], $this->state($job), 'it was not handed out');
        self::assertSame(0, $this->documents());
        self::assertNull($this->ok($this->computer($credential, 'next')));
    }

    public function testAPrinterThatNowPrintsSomethingElseDoesNotGetTheOldJob(): void
    {
        [$credential, $printer] = $this->ready();
        $id = ['id' => (string) $printer];
        $job = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        $this->ok($this->as(self::AMRO, 'savePrinter', ['kind' => 'label'], $id));
        self::assertNull($this->ok($this->computer($credential, 'next')));
        self::assertSame(['cancelled', 'printer_changed'], $this->state($job));

        $this->ok($this->as(self::AMRO, 'savePrinter', ['kind' => 'receipt'], $id));
        $row = $this->printers->find(self::BAKERY, $printer) ?? self::fail('no such printer');
        $many = $this->made($this->jobs->create(self::BAKERY, self::AWSS, $row, 'receipt', 'receipt-2', 10, ['type' => PageImages::TYPE, 'bytes' => '%PDF']));
        $this->ok($this->as(self::AMRO, 'savePrinter', ['max_copies' => 2], $id));
        self::assertNull($this->ok($this->computer($credential, 'next')));
        self::assertSame(['cancelled', 'printer_changed'], $this->state($many));
    }

    public function testAPrinterNobodySetUpLeavesNoRowBehind(): void
    {
        [$credential, $printer] = $this->ready();
        for ($i = 0; $i < 3; $i++) {
            $this->computer($credential, 'report', ['printers' => [['key' => 'k' . $i, 'name' => 'New one']]]);
        }
        self::assertSame(2, $this->rows('print_printers'), 'the one with a name, and the last one seen');
        self::assertTrue(($this->printers->find(self::BAKERY, $printer)['missing_since'] ?? null) !== null);
    }

    public function testARightTakenAwayWhileAJobWaitsStopsIt(): void
    {
        [$credential, $printer] = $this->ready();
        $job = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        $this->pdo->exec('DELETE FROM role_permissions WHERE role_id = ' . self::COUNTER);
        RoleChecker::clearCache();
        self::assertNull($this->ok($this->computer($credential, 'next')));
        self::assertSame(['cancelled', 'no_permission'], $this->state($job));
        self::assertSame(0, $this->documents());
    }

    public function testAnOldJobNeverPrintsAndALostOneMayHave(): void
    {
        [$credential, $printer] = $this->ready();
        $old = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        $this->now += PrintJobs::EXPIRES_SECONDS;
        self::assertNull($this->ok($this->computer($credential, 'next')), 'a receipt of ten minutes ago does not come out now');
        self::assertSame(['expired', 'computer_offline'], $this->state($old));

        $lost = $this->made($this->receipt(self::AWSS, $printer, 'receipt-2'));
        self::assertSame($lost, $this->ok($this->computer($credential, 'next'))['id']);
        $this->now += PrintJobs::ANSWER_SECONDS;
        self::assertSame(1, $this->jobs->sweep(), 'nobody had to look');
        self::assertSame(['unknown', 'no_answer'], $this->state($lost));
        self::assertSame(0, $this->documents());
        self::assertNull($this->ok($this->computer($credential, 'next')), 'it is never sent again by itself');

        // The computer comes back and knows better.
        self::assertSame(204, $this->answered($credential, $lost, 'failed', 'printer_refused')->getStatusCode());
        self::assertSame(['failed', 'printer_refused'], $this->state($lost));
        self::assertSame(409, $this->answered($credential, $lost, 'sent')->getStatusCode(), 'an answer stands');
        self::assertSame(409, $this->answered($credential, $old, 'sent')->getStatusCode());

        $this->now += 31 * 86400;
        $this->jobs->sweep();
        self::assertSame(0, $this->rows('print_jobs'));
    }

    public function testTheDocumentIsOnlyForTheComputerWhileItPrints(): void
    {
        [$credential, $printer] = $this->ready();
        $job = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        $params = ['id' => (string) $job];
        self::assertSame(404, $this->computer($credential, 'document', [], $params)->getStatusCode(), 'not before it took the job');
        $taken = $this->ok($this->computer($credential, 'next'));
        $document = $this->computer($credential, 'document', [], $params);
        self::assertSame("%PDF \x00\xFF", $document->getBody());
        self::assertSame(['type' => PageImages::TYPE, 'sha256' => hash('sha256', $document->getBody())], $taken['document']);
        $this->answered($credential, $job, 'sent');
        self::assertSame(404, $this->computer($credential, 'document', [], $params)->getStatusCode());
        self::assertSame(0, $this->documents());
        self::assertStringNotContainsString('PDF', json_encode($this->log, JSON_THROW_ON_ERROR));
    }

    public function testAJobWhoseHandingOverWasLostIsOfferedAgain(): void
    {
        [$credential, $printer] = $this->ready();
        $first = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        $this->made($this->receipt(self::AWSS, $printer, 'receipt-2'));
        self::assertSame($first, $this->ok($this->computer($credential, 'next'))['id']);
        self::assertSame($first, $this->ok($this->computer($credential, 'next'))['id'], 'it asks again without an answer: the first one got lost');
        self::assertSame(200, $this->computer($credential, 'document', [], ['id' => (string) $first])->getStatusCode());
        $this->answered($credential, $first, 'sent');
        self::assertNotSame($first, $this->ok($this->computer($credential, 'next'))['id']);
        // Not after it is too old to print, and not to someone who lost the right.
        $this->now += PrintJobs::EXPIRES_SECONDS;
        self::assertNull($this->ok($this->computer($credential, 'next')));
        $third = $this->made($this->receipt(self::AWSS, $printer, 'receipt-3'));
        $this->ok($this->computer($credential, 'next'));
        $this->pdo->exec('DELETE FROM role_permissions WHERE role_id = ' . self::COUNTER);
        RoleChecker::clearCache();
        self::assertNull($this->ok($this->computer($credential, 'next')));
        self::assertSame(['unknown', 'no_permission'], $this->state($third));
    }

    public function testAPrintersOwnNameComesBackAsItWasSent(): void
    {
        [$credential] = $this->ready();
        $key = "\u{200F}طابعة  الاستقبال ";
        self::assertSame(204, $this->computer($credential, 'report', ['printers' => [['key' => $key, 'name' => $key, 'kind' => 'document']]])->getStatusCode());
        $row = array_values(array_filter($this->printers->all(self::BAKERY), static fn (array $p): bool => $p['missing_since'] === null))[0];
        self::assertSame([$key, 'طابعة  الاستقبال'], [$row['system_key'], $row['system_name']]);
    }

    public function testADocumentIsPrintedAsPicturesOfItsPages(): void
    {
        [$credential, $printer] = $this->ready();
        $this->drawn = new PageImages('WPG1 receipt', 1, 80);
        $print = fn (string $key, int $who = self::AWSS, array $more = [], string $document = '7'): Response
            => $this->as($who, 'document', ['key' => $key, 'printer_id' => $printer] + $more, ['id' => $document]);
        self::assertSame(403, $print('no-reading')->getStatusCode(), 'printing is not reading: documents:read is asked for too');
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT " . self::COUNTER . ", id FROM permissions WHERE name = 'documents:read'");
        RoleChecker::clearCache();

        $job = $this->ok($print('receipt-of-a-sale', more: ['copies' => 2]), 201);
        self::assertSame(['receipt', 2, 'waiting'], [$job['kind'], $job['copies'], $job['state']]);
        self::assertSame([['%PDF of document 7', 203, true]], $this->drawings);
        self::assertSame($job['id'], $this->ok($print('receipt-of-a-sale', more: ['copies' => 2]))['id']);
        self::assertCount(1, $this->drawings, 'a second press draws nothing');
        self::assertSame('key_reused', $this->code($print('receipt-of-a-sale')), 'another number of copies is another print');
        self::assertSame('key_reused', $this->code($print('receipt-of-a-sale', more: ['copies' => 2], document: '9')), 'and so is another document');
        self::assertSame([1, 1], [$this->rows('print_jobs'), count($this->drawings)]);
        $taken = $this->ok($this->computer($credential, 'next'));
        self::assertSame(['type' => 'application/vnd.whity.pages', 'sha256' => hash('sha256', 'WPG1 receipt')], $taken['document']);
        $this->answered($credential, $job['id'], 'sent');
        $logged = array_reverse($this->log)[0] ?? self::fail('nothing was logged');
        self::assertSame(['printing.job_sent', self::AWSS, 7], [$logged['action'], $logged['options']['actor_user_id'], $logged['options']['metadata']['document'] ?? null], 'an admin can see which one, and who');
        self::assertStringNotContainsString('PDF of document', json_encode($logged, JSON_THROW_ON_ERROR));

        self::assertSame(404, $print('not-theirs', document: '8')->getStatusCode());
        self::assertSame(404, $this->as(self::AWSS, 'document', ['key' => 'no-printer', 'printer_id' => 999], ['id' => '7'])->getStatusCode());
        self::assertSame(422, $print('short', more: ['copies' => 'two'])->getStatusCode());
        self::assertSame('too_many_copies', $this->code($print('eleven-times', more: ['copies' => 11])));
        self::assertSame(403, $print('by-ahmad', self::AHMAD)->getStatusCode());
        self::assertCount(1, $this->drawings, 'nothing is drawn for a print that is refused');

        foreach ([
            [new PageImages('WPG1', 1, 210), 422, 'not_a_receipt'],
            [new PageImages(str_repeat('x', PrintJobs::MAX_DOCUMENT_BYTES + 1), 1, 80), 422, 'too_long'],
            [null, 503, 'renderer_outdated'],
            [DocumentRenderRejectedException::because('x'), 422, 'bad_document'],
            [new RenderServiceUnavailableException('x'), 503, 'renderer_away'],
        ] as $i => [$drawn, $status, $code]) {
            $this->drawn = $drawn;
            $answer = $print('refused-' . $i);
            self::assertSame([$status, $code], [$answer->getStatusCode(), $this->code($answer)]);
        }
        self::assertSame(1, $this->rows('print_jobs'));
    }

    public function testAnOfficePrinterGetsSharpPagesAndALongDocumentSmallerOnes(): void
    {
        $images = $this->images();
        $printer = ['kind' => 'document'] + ($this->printers->find(self::BAKERY, $this->ready()[1]) ?? self::fail());
        $this->drawn = new PageImages('WPG1', 1, 210);
        self::assertSame(['type' => PageImages::TYPE, 'bytes' => 'WPG1'], (new PagesForPrinter($images))->make('%PDF', $printer));
        $this->drawn = new PageImages(str_repeat('x', PrintJobs::MAX_DOCUMENT_BYTES + 1), 50, 210);
        self::assertSame('too_long', (new PagesForPrinter($images))->make('%PDF', $printer));
        self::assertSame([[300, false], [300, false], [200, false]], array_map(static fn (array $d): array => [$d[1], $d[2]], $this->drawings));
        self::assertSame('wrong_kind', (new PagesForPrinter($images))->make('%PDF', ['kind' => 'label'] + $printer));
    }

    public function testLabelsGoToAPrinterSetUpForTheirSize(): void
    {
        [$credential, $printer] = $this->ready();
        $id = ['id' => (string) $printer];
        $part = ['type' => 'text', 'x' => 2, 'y' => 2, 'width' => 36, 'height' => 5, 'value' => 'خبز Bread'];
        $print = fn (string $key, array $more = [], array $label = []): Response => $this->as(self::AWSS, 'labels', $more + [
            'key' => $key, 'printer_id' => $printer, 'label' => $label + ['width' => 40, 'height' => 20, 'labels' => [[$part]]],
        ]);
        self::assertSame('wrong_kind', $this->code($print('for-the-till')));

        $set = $this->ok($this->as(self::AMRO, 'savePrinter', ['kind' => 'label'], $id));
        self::assertSame([50, 30, 'gap', 203], [$set['label']['width_mm'], $set['label']['height_mm'], $set['label']['between'], $set['label']['dpi']]);
        self::assertSame('wrong_label_size', $this->code($print('too-small-1')));
        foreach ([['width_mm' => 9], ['between' => 'x'], ['dpi' => 600], ['speed' => '3'], ['turned' => 1], ['move_down_mm' => -11], ['print_width_mm' => 19], ['command' => 'SELFTEST'], 'small'] as $bad) {
            self::assertSame(422, $this->as(self::AMRO, 'savePrinter', ['label' => $bad], $id)->getStatusCode());
        }
        $set = $this->ok($this->as(self::AMRO, 'savePrinter', ['label' => ['width_mm' => 40, 'height_mm' => 20, 'darkness' => 10]], $id));
        self::assertSame([40, 20, 10, 3], [$set['label']['width_mm'], $set['label']['height_mm'], $set['label']['darkness'], $set['label']['speed']]);
        self::assertSame($set['label'], $this->ok($this->computer($credential, 'me'))['printers'][0]['label']);

        $job = $this->ok($print('price-of-bread', ['copies' => 100]), 201);
        self::assertSame(['label', 100], [$job['kind'], $job['copies']]);
        self::assertSame($job['id'], $this->ok($print('price-of-bread', ['copies' => 100]))['id']);
        self::assertSame('key_reused', $this->code($print('price-of-bread', ['copies' => 99])));
        self::assertSame('key_reused', $this->code($print('price-of-bread', ['copies' => 100], ['labels' => [[['value' => 'Cake'] + $part]]])), 'another text is another label');
        $taken = $this->ok($this->computer($credential, 'next'));
        self::assertSame(LabelDocument::TYPE, $taken['document']['type']);
        self::assertStringContainsString('خبز Bread', $this->computer($credential, 'document', [], ['id' => (string) $job['id']])->getBody());
        // Two different labels, 51 of each, are 102.
        self::assertSame('too_many_copies', $this->code($print('too-many-1', ['copies' => 51], ['labels' => [[$part], [$part]]])));
        self::assertSame('bad_label', $this->code($print('not-a-part', [], ['labels' => [[['type' => 'raw'] + $part]]])));
        // Nothing is cut off quietly: 40 mm paper under 38 mm of print, and moved.
        $edges = static fn (array $set): array => ['label' => $set + ['print_width_mm' => 38, 'move_right_mm' => 0]];
        $this->ok($this->as(self::AMRO, 'savePrinter', $edges([]), $id));
        $this->ok($print('right-inside'), 201);
        self::assertSame('outside_print_area', $this->code($print('over-the-edge', [], ['labels' => [[['x' => 0.5] + $part]]])));
        $this->ok($this->as(self::AMRO, 'savePrinter', $edges(['move_right_mm' => 1.5]), $id));
        self::assertSame('outside_print_area', $this->code($print('moved-out-1')));
        // Pages are not for a label printer, whoever sends them.
        $found = $this->printers->find(self::BAKERY, $printer) ?? self::fail();
        self::assertSame('bad_document', $this->jobs->create(self::BAKERY, self::AWSS, $found, 'label', 'pages-as-label', 1, ['type' => PageImages::TYPE, 'bytes' => 'WPG1']));
    }

    public function testAPersonTakesBackTheirOwnWaitingJob(): void
    {
        [$credential, $printer] = $this->ready();
        $job = $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        self::assertSame(404, $this->as(self::AMRO, 'cancel', [], ['id' => (string) $job])->getStatusCode(), 'not someone else\'s');
        self::assertSame('cancelled', $this->ok($this->as(self::AWSS, 'cancel', [], ['id' => (string) $job]))['state']);
        $next = $this->made($this->receipt(self::AWSS, $printer, 'receipt-2'));
        $this->computer($credential, 'next');
        self::assertSame('already_taken', $this->code($this->as(self::AWSS, 'cancel', [], ['id' => (string) $next])));
    }

    public function testWhoOnlyManagesPrintersFollowsAndTakesBackTheirTestPageThroughTheRouter(): void
    {
        [, $printer] = $this->ready();
        $this->pdo->exec("DELETE FROM role_permissions WHERE role_id = 101 AND permission_id = (SELECT id FROM permissions WHERE name = 'printers:print')");
        RoleChecker::clearCache();
        $test = (string) $this->ok($this->press($printer, 'test-of-amro'), 201)['id'];
        self::assertSame('waiting', $this->ok($this->routed(self::AMRO, 'GET', $test))['state']);
        self::assertSame(403, $this->routed(self::AHMAD, 'GET', $test)->getStatusCode(), 'neither right');
        self::assertSame(404, $this->routed(self::AWSS, 'DELETE', $test)->getStatusCode(), 'may print, but it isn\'t theirs');
        self::assertSame(404, $this->routed(self::EMAD, 'GET', $test, self::CAFE)->getStatusCode(), 'another workspace');
        self::assertSame('cancelled', $this->ok($this->routed(self::AMRO, 'DELETE', $test))['state']);
        // Managing doesn't open someone else's, and both rights are gone at once.
        $other = (string) $this->made($this->receipt(self::AWSS, $printer, 'receipt-1'));
        self::assertSame(403, $this->routed(self::AMRO, 'GET', $other)->getStatusCode());
        self::assertSame('waiting', $this->ok($this->routed(self::AWSS, 'GET', $other))['state']);
        $this->pdo->exec('DELETE FROM role_permissions WHERE role_id = 101');
        RoleChecker::clearCache();
        self::assertSame(403, $this->routed(self::AMRO, 'GET', $test)->getStatusCode());
        // The app wires it as this test does.
        self::assertStringContainsString('PrintJobAccess::allowOn($router, $printJobs, $roleChecker);', (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php'));
    }

    public function testAPrinterThatGoesKeepsItsNameForWhenItComesBack(): void
    {
        [$credential, $printer] = $this->ready();
        $this->computer($credential, 'report', ['printers' => []]);
        $row = $this->ok($this->as(self::AMRO, 'overview'))['computers'][0]['printers'][0];
        self::assertSame([true, true, 'Counter printer'], [$row['missing'], $row['on'], $row['name']]);
        self::assertFalse($this->ok($this->as(self::AWSS, 'mine'))[0]['online']);
        $this->report($credential);
        $row = $this->ok($this->as(self::AMRO, 'overview'))['computers'][0]['printers'][0];
        self::assertSame([$printer, false, [self::COUNTER]], [$row['id'], $row['missing'], $row['role_ids']]);
        self::assertSame(422, $this->computer($credential, 'report', ['printers' => [['key' => 'x']]])->getStatusCode());
    }

    public function testTheComputerNeedsHttpsAndAPaidWorkspace(): void
    {
        [$credential] = $this->ready();
        $plain = new Request('GET', '/api/v1/runner/me', ['Authorization' => 'Bearer ' . $credential]);
        self::assertSame('https_required', $this->code($this->runner->me($plain)));
        self::assertSame('not_connected', $this->code($this->computer('wrn_' . str_repeat('A', 43), 'me')));
        $this->paymentRefusal = Response::error('Pay first', 402);
        self::assertSame(402, $this->computer($credential, 'next')->getStatusCode());
        $this->paymentRefusal = null;

        $live = $this->ok($this->computer($credential, 'live'));
        self::assertSame('https://whity.example.com/.well-known/mercure', $live['url']);
        self::assertStringContainsString('/workspaces/1/runners/', $live['topic']);
    }

    public function testCopiesARoleOfAnotherWorkspaceAndTheOfflineLight(): void
    {
        [, $printer] = $this->ready();
        $id = ['id' => (string) $printer];
        self::assertSame(422, $this->as(self::AMRO, 'savePrinter', ['max_copies' => 1001], $id)->getStatusCode());
        self::assertSame(50, $this->ok($this->as(self::AMRO, 'savePrinter', ['max_copies' => 50], $id))['max_copies']);
        self::assertSame(10, $this->ok($this->as(self::AMRO, 'savePrinter', ['max_copies' => null], $id))['max_copies']);
        self::assertSame(422, $this->as(self::AMRO, 'savePrinter', ['role_ids' => [201]], $id)->getStatusCode(), 'a role of the cafe');
        self::assertSame(422, $this->as(self::AMRO, 'savePrinter', ['role_ids' => [9999999999]], $id)->getStatusCode(), 'more than the database can hold');
        $this->now += PrintComputers::ONLINE_SECONDS;
        self::assertSame('offline', $this->ok($this->as(self::AMRO, 'overview'))['computers'][0]['status']);
        self::assertFalse($this->ok($this->as(self::AWSS, 'mine'))[0]['online']);
    }

    private function images(): PageImagesInterface
    {
        $images = $this->createStub(PageImagesInterface::class);
        $images->method('pageImages')->willReturnCallback(function (string $pdf, int $dpi, bool $roll): ?PageImages {
            $this->drawings[] = [$pdf, $dpi, $roll];

            return $this->drawn instanceof \Throwable ? throw $this->drawn : $this->drawn;
        });

        return $images;
    }

    // ── Steps ────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: int, 2: int} the computer's credential, its printer (on for the counter), its id */
    private function ready(): array
    {
        $this->turn(true);
        $credential = $this->connect(self::AMRO, self::BAKERY, 'example-bakery');
        $this->report($credential);
        $computer = $this->ok($this->as(self::AMRO, 'overview'))['computers'][0];
        $printer = $computer['printers'][0]['id'];
        $this->allow($printer);

        return [$credential, $printer, $computer['id']];
    }

    private function turn(bool $on, int $who = self::AMRO, int $workspace = self::BAKERY): void
    {
        self::assertSame($on, $this->ok($this->as($who, 'change', ['on' => $on], [], $workspace))['on']);
    }

    private function connect(int $who, int $workspace, string $handle): string
    {
        $code = $this->ok($this->as($who, 'makeCode', [], [], $workspace), 201)['code'];
        $paired = $this->ok($this->pair($code, $handle), 201);
        $this->ok($this->as($who, 'approve', [], ['id' => (string) $paired['computer_id']], $workspace));

        return $paired['credential'];
    }

    private function report(string $credential): void
    {
        $answer = $this->computer($credential, 'report', ['printers' => [['key' => 'epson', 'name' => 'EPSON TM-T20', 'kind' => 'receipt']]]);
        self::assertSame(204, $answer->getStatusCode(), $answer->getBody());
    }

    private function allow(int $printer): void
    {
        $saved = $this->ok($this->as(self::AMRO, 'savePrinter', ['name' => 'Counter printer', 'on' => true, 'role_ids' => [self::COUNTER]], ['id' => (string) $printer]));
        self::assertTrue($saved['on']);
    }

    private function press(int $printer, string $key = 'press-number-one'): Response
    {
        return $this->as(self::AMRO, 'test', ['key' => $key], ['id' => (string) $printer]);
    }

    /** @return array<string, mixed>|string */
    private function receipt(int $who, int $printer, string $key): array|string
    {
        $row = $this->printers->find(self::BAKERY, $printer) ?? self::fail('no such printer');

        return $this->jobs->create(self::BAKERY, $who, $row, 'receipt', $key, 1, ['type' => PageImages::TYPE, 'bytes' => "%PDF \x00\xFF"]);
    }

    /** @param array<string, mixed>|string $made */
    private function made(array|string $made): int
    {
        self::assertIsArray($made);

        return $made['job']['id'];
    }

    /** @param array<string, mixed> $body */
    private function pair(string $code, string $handle = 'example-bakery', string $ip = '198.51.100.7', array $body = []): Response
    {
        TenantContext::reset();
        $body += ['workspace' => $handle, 'code' => $code, 'name' => 'Counter computer', 'platform' => 'windows', 'version' => '0.1.0'];
        $request = new Request('POST', '/api/v1/runner/pair', ['X-Forwarded-Proto' => 'https'], json_encode($body, JSON_THROW_ON_ERROR));
        $request->setAttribute(ClientIp::ATTRIBUTE, $ip);
        $answer = $this->runner->pair($request);
        TenantContext::reset();

        return $answer;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $params
     */
    private function computer(string $credential, string $call, array $body = [], array $params = []): Response
    {
        TenantContext::reset();
        $request = new Request('POST', '/api/v1/runner/' . $call, ['Authorization' => 'Bearer ' . $credential, 'X-Forwarded-Proto' => 'https'], json_encode($body, JSON_THROW_ON_ERROR));
        $answer = $params === [] ? $this->runner->{$call}($request) : $this->runner->{$call}($request, $params);
        TenantContext::reset();

        return $answer;
    }

    private function answered(string $credential, int $job, string $state, ?string $reason = null): Response
    {
        return $this->computer($credential, 'result', ['state' => $state, 'reason' => $reason], ['id' => (string) $job]);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $params
     */
    private function as(int $who, string $call, array $body = [], array $params = [], int $workspace = self::BAKERY): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($workspace);
        $request = new Request('POST', '/api/v1/printing', [], json_encode($body, JSON_THROW_ON_ERROR));
        $request->user = (object) ['profile_id' => $who, 'type' => 'access'];
        $answer = $params === [] ? $this->people->{$call}($request) : $this->people->{$call}($request, $params);
        TenantContext::reset();

        return $answer;
    }

    /** A print job's route, with its gate, as the kernel runs them. */
    private function routed(int $who, string $method, string $job, int $workspace = self::BAKERY): \Whity\Sdk\Http\Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($workspace);
        $router = new Router();
        foreach (['GET' => 'show', 'DELETE' => 'cancel'] as $verb => $call) {
            $router->register($verb, '/api/printing/jobs/{id:\d+}', [$this->people, $call], null, null, CorePermissions::PRINTERS_PRINT);
        }
        PrintJobAccess::allowOn($router, $this->jobs, $this->roles);
        $request = new Request($method, '/api/v1/printing/jobs/' . $job, ['Authorization' => 'Bearer x'], '');
        $request->setAttribute(Request::ATTR_JWT_CLAIMS, ['profile_id' => $who, 'type' => 'access']);
        $match = $router->match($request) ?? self::fail('no such route');
        $access = $match['recordAccess'] ?? self::fail('no access of its own');
        $answer = (new RbacMiddleware(new JwtParser(str_repeat('s', 40)), $this->roles))->handle(
            $request,
            static fn (Request $r): Response => ($match['handler'])($r, $match['params']),
            $match['requiredRole'],
            $match['requiredPermission'],
            static fn (int $profile, int $tenant): bool => $access($profile, $tenant, $match['params']),
        );
        TenantContext::reset();

        return $answer;
    }

    private function ok(\Whity\Sdk\Http\Response $answer, int $status = 200): mixed
    {
        self::assertSame($status, $answer->getStatusCode(), $answer->getBody());

        return json_decode($answer->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'];
    }

    private function code(Response $answer): ?string
    {
        self::assertGreaterThanOrEqual(400, $answer->getStatusCode(), $answer->getBody());
        $body = json_decode($answer->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $body['code'] ?? $body['details']['code'] ?? $body['error']['code'] ?? null;
    }

    /** @return array{0: string, 1: string|null} */
    private function state(int $job): array
    {
        $row = $this->jobs->find(self::BAKERY, $job) ?? self::fail('no such job');

        return [$row['state'], $row['reason']];
    }

    private function documents(): int
    {
        return $this->rows('print_jobs WHERE document IS NOT NULL');
    }

    private function rows(string $from): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM ' . $from);

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    private function dump(string $table): string
    {
        $stmt = $this->pdo->query('SELECT * FROM ' . $table);

        return $stmt === false ? '' : json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
    }

    private function seed(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', self::AHMAD => 'Ahmad Khalil', self::EMAD => 'Emad Nasser'] as $id => $name) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
        }
        $manage = [CorePermissions::PRINTERS_MANAGE, CorePermissions::PRINTERS_PRINT];
        foreach ([[101, 1, 'Runs the bakery', $manage], [self::COUNTER, 1, 'Counter', [CorePermissions::PRINTERS_PRINT]], [103, 1, 'Helper', []], [201, 2, 'Runs the cafe', $manage]] as [$id, $workspace, $name, $permissions]) {
            $this->pdo->exec("INSERT INTO roles (id, tenant_id, name, description, created_at) VALUES ({$id}, {$workspace}, '{$name}', '', CURRENT_TIMESTAMP)");
            foreach ($permissions as $permission) {
                $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT {$id}, id, CURRENT_TIMESTAMP FROM permissions WHERE name = '{$permission}'");
            }
        }
        foreach ([[self::AMRO, 1, 101], [self::AWSS, 1, self::COUNTER], [self::AHMAD, 1, 103], [self::EMAD, 2, 201]] as [$who, $workspace, $role]) {
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$who}, {$workspace}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($this->pdo);
    }
}
