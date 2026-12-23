<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\BrandingApiHandler;
use Whity\Api\LooksApiHandler;
use Whity\Auth\JwtParser;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Look\LookAudience;
use Whity\Core\Look\LookComparisons;
use Whity\Core\Look\LookCounts;
use Whity\Core\Look\LookForPerson;
use Whity\Core\Look\LookMeasures;
use Whity\Core\Look\LookResults;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Skin\SkinLibrary;
use Whity\Core\Tenant\TenantContext;

/** WHIT-1819 (design section 55): who gets which look, the way to the other one, and how it ends. */
final class LookComparisonRealEngineTest extends TestCase
{
    private const SKINS = __DIR__ . '/../../examples/skins/';
    private const SOFT = 'sample.fernlight';
    private const BOLD = 'sample.aldermoor';
    private const LEARNER = 41;
    private const CUSTOMER = 42;

    private PDO $pdo;
    private SettingsService $settings;
    private BrandingService $branding;
    private JwtParser $tokens;
    private LooksApiHandler $api;
    private BrandingApiHandler $pages;
    private string $today = '2027-01-10';
    private int $clock = 1_800_000_000;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Northwind', 'northwind')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES
            (101, 'staff', '', 1, NULL, CURRENT_TIMESTAMP), (102, 'learner', '', 1, 'person', CURRENT_TIMESTAMP), (201, 'staff', '', 2, NULL, CURRENT_TIMESTAMP)");
        foreach ([...range(11, 20), ...range(21, 24), self::LEARNER, self::CUSTOMER] as $id) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, 'Person {$id}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            [$tenant, $role, $kind] = match (true) {
                $id === self::LEARNER => [1, 102, 'member'],
                $id === self::CUSTOMER => [1, 101, 'customer'],
                $id > 20 => [2, 201, 'member'],
                default => [1, 101, 'member'],
            };
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
        // Person 11 works in both workspaces.
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 2, 201, 'active', 'member', CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setGlobal('branding_skin', self::BOLD);
        $skins = new SkinLibrary(static fn (?int $workspace): array => [self::SKINS . 'fernlight', self::SKINS . 'aldermoor']);
        $this->branding = new BrandingService($this->settings, skins: $skins);
        $today = fn (): string => $this->today;
        $audience = new LookAudience($this->pdo, $this->settings, $this->branding);
        $person = new LookForPerson($this->pdo, $audience, $today);
        $this->tokens = new JwtParser('a-secret-for-tests-that-is-long-enough');
        $this->api = new LooksApiHandler($person, new LookComparisons($this->pdo, $skins, $this->settings, $audience, $today), new LookMeasures($this->pdo, $person, 'a-secret', $today, fn (): int => $this->clock), new LookResults($this->pdo), new AuditLogger($this->pdo));
        $this->pages = new BrandingApiHandler($this->branding, new HostResolver(new TenantHostRepository($this->pdo), 'whity.test'), null, null, null, $this->tokens, null, null, $skins, $person);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testWithoutAComparisonNobodyHasALookOfTheirOwn(): void
    {
        self::assertArrayNotHasKey('look', $this->page(11));
        self::assertSame(self::BOLD, $this->page(11)['skin']['id']);
        self::assertSame(404, $this->change(11, 'other')->getStatusCode());
    }

    public function testASmallWorkspaceIsSplitEvenlyAndEachPersonKeepsTheirLookEverywhere(): void
    {
        $this->start();
        $given = [];
        foreach (range(11, 20) as $id) {
            $given[$id] = $this->page($id)['look']['given'];
        }
        self::assertSame([5, 5], array_values(array_count_values($given)));
        foreach ($given as $id => $look) {
            self::assertSame($look, $this->page($id)['skin']['id'], 'again, from another device');
        }
        self::assertSame($given[11], $this->page(11, 2)['skin']['id'], 'in the other workspace');
        // The menu's colour goes with the look, the name with the installation.
        $tone = [self::BOLD => 'ink', self::SOFT => 'page'];
        $soft = (int) array_search(self::SOFT, $given, true);
        self::assertSame($tone[self::SOFT], $this->page($soft)['skin']['shell']['tone']);
        self::assertSame($this->branding->effective(0)->siteName, $this->page($soft)['siteName']);
        self::assertSame($this->branding->effective(0)->skin['brand'] ?? null, $this->page($soft)['skin']['brand']);
    }

    public function testLearnersCustomersAndAWorkspaceWithItsOwnLookAreLeftOut(): void
    {
        $this->settings->setTenant(2, 'branding_main_color', '#b74c05');
        $this->start();
        self::assertArrayNotHasKey('look', $this->page(self::LEARNER));
        self::assertArrayNotHasKey('look', $this->page(self::CUSTOMER));
        self::assertArrayNotHasKey('look', $this->page(21, 2));
        self::assertSame('0', $this->values('SELECT COUNT(*) FROM look_comparison_people')[0]);
    }

    /** A theme and four logos set by hand: the workspace has its own look until they are taken out. */
    public function testTheOperatorSeesWhoTakesPartAndNothingStartsWithNobodyInIt(): void
    {
        $all = $this->data($this->operator('preview'));
        self::assertSame(['workspaces' => 2, 'people' => 14, 'in_several' => 1, 'taking_part' => [['id' => 1, 'name' => 'Example Bakery', 'people' => 10], ['id' => 2, 'name' => 'Northwind', 'people' => 5]], 'left_out' => []], $all, 'person 11 is in both and counts once');

        foreach ([1, 2] as $workspace) {
            $this->settings->setTenant($workspace, 'branding_theme', self::SOFT);
            foreach (['branding_logo_wide', 'branding_logo_wide_dark', 'branding_logo_square', 'branding_logo_square_dark'] as $logo) {
                $this->settings->setTenantAsset($workspace, $logo, "tenants/{$workspace}/branding/{$logo}.svg");
            }
        }
        self::assertSame(['workspaces' => 0, 'people' => 0, 'in_several' => 0, 'taking_part' => [], 'left_out' => [
            ['id' => 1, 'name' => 'Example Bakery', 'own' => ['logo', 'theme'], 'people' => 10],
            ['id' => 2, 'name' => 'Northwind', 'own' => ['logo', 'theme'], 'people' => 5],
        ]], $this->data($this->operator('preview')));
        self::assertSame(409, $this->operator('start', [], $this->body())->getStatusCode());

        $this->pdo->exec('DELETE FROM tenant_settings WHERE tenant_id = 2');
        self::assertSame(1, $this->data($this->operator('preview'))['workspaces']);
        self::assertSame([], $this->data($this->operator('preview', [], ['tenant_ids' => [2]]))['left_out']);
        $this->start();
        self::assertArrayHasKey('look', $this->page(11, 2));
        self::assertArrayNotHasKey('look', $this->page(12));
    }

    public function testOnlyTheChosenWorkspacesTakePartAndOnlyFromTheFirstDayToTheLast(): void
    {
        $this->start(['tenant_ids' => [1], 'starts_on' => '2027-01-12']);
        self::assertArrayNotHasKey('look', $this->page(12), 'not begun');
        $this->today = '2027-01-12';
        $look = $this->page(12)['look']['given'];
        self::assertArrayNotHasKey('look', $this->page(21, 2));
        $this->today = '2027-02-20';
        self::assertSame($look, $this->page(12)['skin']['id'], 'they keep it until the operator chooses');
        self::assertArrayNotHasKey('look', $this->page(13), 'nobody new');
    }

    public function testAPersonTriesTheOtherLookAndGoesBack(): void
    {
        $this->start();
        $given = $this->page(12)['look']['given'];
        $other = $given === self::BOLD ? self::SOFT : self::BOLD;
        self::assertSame($other, $this->data($this->change(12, 'other'))['shown']);
        self::assertSame(['shown' => $other, 'given' => $given], array_diff_key($this->page(12)['look'], ['looks' => 1, 'ask' => 1]));
        self::assertSame($given, $this->data($this->change(12, 'first'))['shown']);
        self::assertSame('1', $this->values('SELECT tries FROM look_comparison_people WHERE profile_id = 12')[0]);
        self::assertSame(422, $this->change(12, 'third')->getStatusCode());
    }

    public function testThePageBeforeSignInIsTheSameForAllUnlessItSaysWhichLookItHad(): void
    {
        self::assertSame(self::BOLD, $this->read($this->pages->get(new Request('GET', '/api/branding', ['X-Whity-Look' => self::SOFT])))['skin']['id'], 'nothing is compared');
        $this->start();
        self::assertSame(self::BOLD, $this->read($this->pages->get(new Request('GET', '/api/branding')))['skin']['id']);
        $drawn = $this->pages->get(new Request('GET', '/api/branding', ['X-Whity-Look' => self::SOFT]));
        self::assertSame(self::SOFT, $this->read($drawn)['skin']['id']);
        self::assertSame('no-store', $drawn->getHeaders()['cache-control'] ?? null);
        self::assertSame(self::BOLD, $this->read($this->pages->get(new Request('GET', '/api/branding', ['X-Whity-Look' => 'sample.other'])))['skin']['id']);
    }

    public function testStoppingGivesEverybodyTheInstallationsLook(): void
    {
        $id = $this->start();
        foreach ([12, 13] as $person) {
            $this->page($person);
        }
        self::assertSame(409, $this->operator('start', [], $this->body())->getStatusCode(), 'one at a time');
        self::assertSame('stopped', $this->data($this->operator('stop', ['id' => (string) $id]))['status']);
        foreach ([12, 13] as $person) {
            self::assertSame(self::BOLD, $this->page($person)['skin']['id']);
        }
        self::assertSame(409, $this->operator('stop', ['id' => (string) $id])->getStatusCode());
        self::assertSame(201, $this->operator('start', [], $this->body())->getStatusCode());
    }

    public function testTheChosenLookBecomesTheInstallations(): void
    {
        $id = $this->start();
        self::assertSame(422, $this->operator('choose', ['id' => (string) $id], ['skin' => 'sample.other'])->getStatusCode());
        self::assertSame(self::SOFT, $this->data($this->operator('choose', ['id' => (string) $id], ['skin' => self::SOFT]))['chosen_skin']);
        self::assertSame(self::SOFT, $this->page(12)['skin']['id']);
        self::assertArrayNotHasKey('look', $this->page(12));
        self::assertSame(self::SOFT, $this->settings->getGlobal()['branding_skin']);
        self::assertSame(
            ['look_comparison.started', 'look_comparison.chosen'],
            $this->values("SELECT action FROM audit_log WHERE action LIKE 'look_comparison.%' ORDER BY id")
        );
    }

    public function testOnlyTheOperatorStartsOneAndOnlyWithSoundValues(): void
    {
        $bad = $this->operator('start', [], ['looks' => [['skin' => self::BOLD, 'share' => 60], ['skin' => self::SOFT, 'share' => 60]], 'tenant_ids' => [1, 99], 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-01']);
        self::assertSame(422, $bad->getStatusCode());
        self::assertSame(['looks', 'tenant_ids', 'starts_on', 'ends_on'], array_keys(json_decode($bad->getBody(), true)['details']['fields']));
        self::assertSame(422, $this->operator('start', [], ['looks' => [['skin' => self::BOLD, 'share' => 100]]] + $this->body())->getStatusCode());
        $this->settings->setGlobal('branding_skin', '');
        self::assertSame(409, $this->operator('start', [], $this->body())->getStatusCode());
    }

    public function testAWorkspacesOwnAdministratorSeesNothingOfIt(): void
    {
        $id = ['id' => (string) $this->start()];
        foreach (['list' => [], 'preview' => [], 'start' => $this->body(), 'result' => [], 'stop' => [], 'choose' => ['skin' => self::SOFT]] as $method => $body) {
            $answer = $this->operator($method, $id, $body, 1);
            self::assertSame(403, $answer->getStatusCode(), $method);
            self::assertStringNotContainsString('Northwind', $answer->getBody(), $method);
            self::assertArrayNotHasKey('data', json_decode($answer->getBody(), true), $method);
        }
        self::assertSame(['running'], $this->values('SELECT status FROM look_comparisons'), 'and it still runs');
    }

    public function testTheQuestionComesOnceAfterTwoWeeksAndNotNowIsAnAnswer(): void
    {
        $this->start();
        self::assertFalse($this->page(12)['look']['ask']);
        $this->page(13);
        $this->today = '2027-01-23';
        self::assertFalse($this->page(12)['look']['ask'], '13 days');
        $this->today = '2027-01-24';
        self::assertTrue($this->page(12)['look']['ask']);

        self::assertSame(422, $this->mine('answer', 12, ['ease' => 6])->getStatusCode());
        self::assertSame(200, $this->mine('answer', 12, ['ease' => 4, 'note' => " الخط أوضح\n"])->getStatusCode());
        self::assertSame(200, $this->mine('answer', 13, [])->getStatusCode());
        self::assertFalse($this->page(12)['look']['ask']);
        self::assertFalse($this->page(13)['look']['ask']);
        self::assertSame(200, $this->mine('answer', 12, ['ease' => 1])->getStatusCode());
        self::assertSame(['4|الخط أوضح', '|'], $this->values("SELECT COALESCE(CAST(ease AS TEXT), '') || '|' || COALESCE(note, '') FROM look_comparison_people WHERE profile_id IN (12, 13) ORDER BY profile_id"), 'the first answer stays');
        self::assertSame(404, $this->mine('answer', self::LEARNER, ['ease' => 3])->getStatusCode());
    }

    public function testAJobIsTimedByTheServersClockWithNobodyInIt(): void
    {
        self::assertNull($this->data($this->mine('event', 12, ['event' => 'start', 'job' => 'Learnco:write-question']))['token'], 'nothing is compared');
        $this->start();
        $look = $this->page(12)['look']['given'];
        $token = $this->data($this->mine('event', 12, ['event' => 'start', 'job' => 'Learnco:write-question']))['token'];
        $this->clock += 100;
        self::assertSame(422, $this->mine('event', 12, ['event' => 'finish', 'token' => $token . '0'])->getStatusCode(), 'a time nobody can make up');
        self::assertSame(200, $this->mine('event', 12, ['event' => 'finish', 'token' => $token])->getStatusCode());
        self::assertSame(200, $this->mine('event', 12, ['event' => 'error'])->getStatusCode());
        self::assertSame(422, $this->mine('event', 12, ['event' => 'start', 'job' => 'Reem Haddad'])->getStatusCode());
        self::assertSame(422, $this->mine('event', 12, ['event' => 'other'])->getStatusCode());
        self::assertSame(
            ["Learnco:write-question|0|1", 'Learnco:write-question|' . LookCounts::band(100) . '|1', '~days|0|1', '~errors|0|1'],
            $this->values("SELECT job || '|' || band || '|' || total FROM look_comparison_jobs WHERE look = '{$look}' ORDER BY job, band")
        );
        self::assertSame(105, LookCounts::usualSeconds([LookCounts::band(100) => 3]), 'the middle of its band');
    }

    public function testTheResultNeverShowsAGroupOfUnderFive(): void
    {
        $id = $this->start();
        foreach (range(11, 20) as $person) {
            $this->page($person);
        }
        $result = $this->shown($id);
        self::assertSame([10, 0, 'too_few', null], [$result['people'], $result['tried'], $result['verdict'], $result['more_kept']]);
        self::assertSame([[5, 0, 0, null], [5, 0, 0, null]], array_map(static fn (array $look): array => [$look['people'], $look['tried'], $look['kept'], $look['ease']], $result['looks']));

        // One person tries the other look: that must not show, not even as the rest.
        $this->change(12, 'other');
        $result = $this->shown($id);
        self::assertNull($result['tried']);
        self::assertSame([null, null], array_column($result['looks'], 'tried'));
        self::assertSame([null, null], array_column($result['looks'], 'kept'));

        // Everybody tries both and all end with the same look: ten people, still too few to name a winner.
        foreach (range(11, 20) as $person) {
            while ($this->page($person)['look']['shown'] !== self::SOFT) {
                $this->change($person, 'other');
            }
            $this->pdo->exec("UPDATE look_comparison_people SET tries = 1 WHERE profile_id = {$person}");
        }
        $result = $this->shown($id);
        self::assertSame([10, 'too_few', self::SOFT], [$result['tried'], $result['verdict'], $result['more_kept']]);
        self::assertSame([self::BOLD => 0, self::SOFT => 10], array_column($result['looks'], 'kept', 'skin'));

        // Four of five write something: nothing of it shows. With the fifth it does.
        $soft = array_values(array_filter(range(11, 20), fn (int $person): bool => $this->page($person)['look']['given'] === self::SOFT));
        foreach (array_slice($soft, 0, 4) as $person) {
            $this->mine('answer', $person, ['ease' => 5, 'note' => 'Clear']);
        }
        self::assertSame([null, null, null], $this->said($id));
        self::assertCount(5, $soft);
        $this->mine('answer', $soft[4] ?? 0, ['ease' => 4, 'note' => 'A larger font']);
        self::assertSame([5, 4.8, ['A larger font', 'Clear', 'Clear', 'Clear', 'Clear']], $this->said($id));
    }

    public function testAWinnerNeedsEnoughPeopleAndADifference(): void
    {
        $id = $this->start();
        $add = function (string $given, string $shown, int $people): void {
            static $next = 1000;
            for ($i = 0; $i < $people; $i++) {
                $next++;
                $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$next}, 'P', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
                $this->pdo->exec("INSERT INTO look_comparison_people (comparison_id, profile_id, drawn_in, given, shown, tries, given_on, last_seen_on) VALUES ((SELECT MAX(id) FROM look_comparisons), {$next}, 1, '{$given}', '{$shown}', 1, '2027-01-10', '2027-01-10')");
            }
        };
        $add(self::BOLD, self::BOLD, 16);
        $add(self::BOLD, self::SOFT, 14);
        $add(self::SOFT, self::SOFT, 15);
        $add(self::SOFT, self::BOLD, 14);
        self::assertSame('too_few', $this->shown($id)['verdict'], '29 of one look');
        $add(self::SOFT, self::BOLD, 1);
        self::assertSame('no_difference', $this->shown($id)['verdict']);
        $add(self::BOLD, self::BOLD, 25);
        self::assertSame(self::BOLD, $this->shown($id)['verdict']);
    }

    public function testThirtyDaysAfterTheEndTheTotalsStayAndThePeopleGo(): void
    {
        $id = $this->start();
        foreach (range(11, 20) as $person) {
            $this->page($person);
        }
        $before = $this->shown($id);
        $results = new LookResults($this->pdo);
        self::assertSame(0, $results->putAway(new \DateTimeImmutable('+90 days')), 'it still runs');
        $this->operator('stop', ['id' => (string) $id]);
        self::assertSame(0, $results->putAway(new \DateTimeImmutable('+29 days')));
        self::assertSame(1, $results->putAway(new \DateTimeImmutable('+31 days')));
        self::assertSame('0', $this->values('SELECT COUNT(*) FROM look_comparison_people')[0]);
        self::assertEquals($before, $this->shown($id));
        self::assertSame(0, $results->putAway(new \DateTimeImmutable('+31 days')));
    }

    public function testEveryBlockHoldsTheExactShares(): void
    {
        foreach ([['a' => 50, 'b' => 50], ['a' => 80, 'b' => 20], ['a' => 40, 'b' => 40, 'c' => 20]] as $shares) {
            $given = [];
            for ($i = 0; $i < 20; $i++) {
                $look = LookForPerson::pick($shares, $given, ($i * 7919 % 1000) / 1000);
                $given[$look] = ($given[$look] ?? 0) + 1;
            }
            ksort($given);
            self::assertSame(array_map(static fn (int $share): int => intdiv($share, 5), $shares), $given);
        }
    }

    // ── inside ───────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function body(): array
    {
        return ['looks' => [['skin' => self::BOLD, 'share' => 50], ['skin' => self::SOFT, 'share' => 50]], 'ends_on' => '2027-02-10'];
    }

    /** @return list<string> */
    private function values(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_map(strval(...), array_values($stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @param array<string, mixed> $changes */
    private function start(array $changes = []): int
    {
        $response = $this->operator('start', [], $changes + $this->body());
        self::assertSame(201, $response->getStatusCode(), $response->getBody());

        return (int) $this->data($response)['id'];
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed> $body
     */
    private function operator(string $method, array $params = [], array $body = [], int $tenant = 0): Response
    {
        return $this->as($tenant, 11, fn (Request $request): Response => $this->api->{$method}($request, $params), $body);
    }

    /** @param array<string, mixed> $body */
    private function mine(string $method, int $person, array $body): Response
    {
        return $this->as(1, $person, fn (Request $request): Response => $this->api->{$method}($request), $body);
    }

    /**
     * @return array<string, mixed>
     * @phpstan-impure
     */
    private function shown(int $id): array
    {
        return $this->data($this->operator('result', ['id' => (string) $id]));
    }

    /** @return array{mixed, mixed, mixed} what people with the soft look answered */
    private function said(int $id): array
    {
        $look = array_column($this->shown($id)['looks'], null, 'skin')[self::SOFT];

        return [$look['answers'], $look['ease'], $look['notes']];
    }

    private function change(int $person, string $to): Response
    {
        return $this->as(1, $person, fn (Request $request): Response => $this->api->change($request), ['to' => $to]);
    }

    /**
     * @param callable(Request): Response $call
     * @param array<string, mixed> $body
     */
    private function as(int $tenant, int $person, callable $call, array $body): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenant);
        $request = new Request('POST', '/', [], (string) json_encode($body));
        $request->user = (object) ['profile_id' => $person, 'active_tenant_id' => $tenant];
        try {
            return $call($request);
        } finally {
            TenantContext::reset();
        }
    }

    /**
     * What the app draws for this person: the branding their session answers.
     *
     * @return array<string, mixed>
     * @phpstan-impure
     */
    private function page(int $person, int $tenant = 1): array
    {
        $token = $this->tokens->create(['profile_id' => $person, 'active_tenant_id' => $tenant]);

        return $this->read($this->pages->get(new Request('GET', '/api/branding', ['Cookie' => 'access_token=' . $token])));
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        self::assertLessThan(300, $response->getStatusCode(), $response->getBody());

        return $this->read($response);
    }

    /** @return array<string, mixed> */
    private function read(Response $response): array
    {
        return json_decode($response->getBody(), true)['data'];
    }
}
