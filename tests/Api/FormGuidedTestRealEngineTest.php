<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\FormGuidedTestApiHandler;
use Whity\Api\FormsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Cli\Commands\FormsGuidedCommand;
use Whity\Core\Form\FormDraftRepository;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\GuidedMode;
use Whity\Core\Form\GuidedRuns;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Form\PublicFormLink;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;

/**
 * A form testing the guided way (WHIT-1707): who gets which version and keeps it, what
 * is measured, and what the results say. Example Bakery, invented.
 */
final class FormGuidedTestRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const OTHER_TENANT = 2;
    private const STAFF = 10;
    private const OUTSIDER = 13;
    /** People who may only fill forms in: 100 to 159. */
    private const PEOPLE = 100;

    private PDO $pdo;
    private FormRepository $forms;
    private FormFieldRepository $fields;
    private SettingsService $settings;
    private FormGuidedTestApiHandler $api;
    private FormsApiHandler $manage;
    private GuidedRuns $runs;
    private int $formId;
    private int $clock = 1_800_000_000;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Northwind Mill', 'northwind-mill')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (100, 'baker', '', 1, NOW())");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (200, 'baker', '', 2, NOW())");
        foreach ([self::STAFF, ...range(self::PEOPLE, self::PEOPLE + 59)] as $id) {
            $this->person($id, self::TENANT, 100);
        }
        $this->person(self::OUTSIDER, self::OTHER_TENANT, 200);

        $this->forms = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->runs = new GuidedRuns($this->pdo, fn (): int => $this->clock);

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(
            static fn (int $profile, string $permission, int $tenant): bool => $tenant === self::TENANT
                && ($permission === CorePermissions::FORMS_SUBMIT ? $profile !== self::OUTSIDER : $profile === self::STAFF)
        );
        $this->api = new FormGuidedTestApiHandler($this->pdo, $this->forms, $this->fields, $this->runs, $roles, $this->settings);
        $this->manage = new FormsApiHandler(
            $this->forms,
            $this->fields,
            new FormRenderer($this->fields, new PrefillResolver($this->pdo), $this->settings),
            new FormSubmissionRepository($this->pdo),
            new PublicFormLink('https://records.example.test'),
        );

        $this->formId = $this->forms->create(self::TENANT, 'supplier_request', ['en' => 'Supplier request'], null, null, null);
        foreach (['about', 'goods', 'papers'] as $position => $section) {
            $this->fields->create(self::TENANT, $this->formId, $section . '_q', 'text', ['en' => $section], null, false, [], [], null, $section, $position + 1);
        }
        $this->forms->update(self::TENANT, $this->formId, ['sections' => [
            ['key' => 'about', 'title' => ['en' => 'About']],
            ['key' => 'goods', 'title' => ['en' => 'Goods']],
            ['key' => 'papers', 'title' => ['en' => 'Papers']],
        ]]);
        $this->forms->transition(self::TENANT, $this->formId, 'draft', 'published');
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function person(int $id, int $tenant, int $role): void
    {
        $this->pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled,
                                  two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES ({$id}, 'Person {$id}', 'x', false, 0, 0, NOW(), NOW())");
        $this->pdo->exec("
            INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, created_at)
            VALUES ({$id}, {$tenant}, {$role}, NULL, true, 'active', NOW())");
    }

    private function startTest(int $share = 50): void
    {
        $this->forms->update(self::TENANT, $this->formId, ['guided_fill' => 'test', 'guided_share' => $share]);
    }

    /** @param array<string, mixed> $body */
    private function call(int $profileId, array $body = [], int $tenantId = self::TENANT): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
        $request = new Request('POST', '/x', [], json_encode((object) $body, JSON_THROW_ON_ERROR));
        $request->user = (object) ['profile_id' => $profileId];

        return $this->api->report($request, ['id' => (string) $this->formId]);
    }

    /** @param array<string, mixed> $body */
    private function version(int $profileId, array $body = []): ?string
    {
        $response = $this->call($profileId, $body);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return self::data($response)['version'];
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        /** @var array{data: array<string, mixed>} $decoded */
        $decoded = json_decode((string) $response->getBody(), true);

        return $decoded['data'];
    }

    /**
     * @phpstan-impure
     * @return array<string, mixed>
     */
    private function row(int $profileId): array
    {
        return $this->runs->find(self::TENANT, $this->formId, $profileId, null) ?? [];
    }

    /** @return array<string, mixed> */
    private function results(): array
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);

        return self::data($this->api->results(new Request('GET', '/x'), ['id' => (string) $this->formId]));
    }

    private function runCount(): int
    {
        return $this->number('SELECT COUNT(*) FROM form_guided_runs');
    }

    private function number(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    public function testNothingChangesUntilAFormAsksForIt(): void
    {
        $form = $this->forms->find(self::TENANT, $this->formId) ?? [];

        self::assertNull($form['guided_fill']);
        self::assertSame(50, $form['guided_share']);
        self::assertSame(['guided_mode' => false, 'guided_test' => false], GuidedMode::forPage($this->settings, $form));
        self::assertNull($this->version(self::PEOPLE));
        self::assertSame(0, $this->runCount());

        // The workspace's own setting still offers it, and a form can opt out.
        $this->settings->setTenant(self::TENANT, SettingsRegistry::FORMS_GUIDED_MODE, 'true');
        self::assertSame(['guided_mode' => true, 'guided_test' => false], GuidedMode::forPage($this->settings, $form));
        self::assertFalse(GuidedMode::forPage($this->settings, ['guided_fill' => 'off'] + $form)['guided_mode']);
    }

    public function testHalfGetEachVersionAndEverybodyKeepsTheirs(): void
    {
        $this->startTest();
        $given = [];
        foreach (range(self::PEOPLE, self::PEOPLE + 19) as $person) {
            $given[$person] = $this->version($person);
        }
        self::assertSame(['guided' => 10, 'normal' => 10], [
            'guided' => count(array_keys($given, 'guided', true)),
            'normal' => count(array_keys($given, 'normal', true)),
        ]);

        // Coming back, on another device, or after the share changed.
        $this->startTest(99);
        $this->clock += 5 * 86400;
        foreach ($given as $person => $version) {
            self::assertSame($version, $this->version($person));
        }
        self::assertSame(20, $this->runCount());
    }

    public function testSomebodyWithADraftKeepsTheNormalFormAndIsNotCounted(): void
    {
        (new FormDraftRepository($this->pdo))->save(self::TENANT, self::PEOPLE, $this->formId, ['about_q' => 'x'], null, [], 'guided-test-page', null);
        $this->startTest(99);

        self::assertSame('normal', $this->version(self::PEOPLE));
        self::assertSame('draft', $this->row(self::PEOPLE)['excluded']);

        $results = $this->results();
        self::assertSame(0, $results['normal']['opened']);
        self::assertSame(['already_started' => 1, 'staff' => 0], $results['not_counted']);
    }

    public function testStaffAndPeopleChangingSomethingSentAreNotCounted(): void
    {
        $this->startTest();
        $this->version(self::STAFF, ['started' => true]);
        self::assertSame('normal', $this->version(self::PEOPLE, ['editing' => true]));

        $results = $this->results();
        self::assertSame(0, $results['normal']['opened'] + $results['guided']['opened']);
        self::assertSame(['already_started' => 1, 'staff' => 1], $results['not_counted']);
    }

    public function testSwitchingIsRememberedButComparedByTheVersionGiven(): void
    {
        $this->startTest(99);
        // At 99 of 100, skip the one who starts in the normal form.
        $person = $this->version(self::PEOPLE) === 'guided' ? self::PEOPLE : self::PEOPLE + 1;
        self::assertSame('guided', $this->version($person));

        self::assertSame('normal', $this->version($person, ['version' => 'normal', 'section' => 'goods', 'started' => true]));
        self::assertSame('normal', $this->version($person));

        $this->clock += 60;
        $this->version($person, ['section' => 'papers', 'active_seconds' => 50]);
        $this->runs->submitted(self::TENANT, $this->formId, $person, null);

        $row = $this->row($person);
        self::assertSame('guided', $row['assigned']);
        self::assertSame('normal', $row['submitted_in']);
        self::assertSame(1, (int) $row['switched_step']);
        self::assertSame(2, (int) $row['furthest_step']);

        $guided = $this->results()['guided'];
        self::assertSame(1, $guided['switched']);
        self::assertSame(1, $guided['finished']);
        self::assertSame(1, $guided['finished_in_other']);
        self::assertSame(50, $guided['median_active_seconds']);
        self::assertSame(60, $guided['median_elapsed_seconds']);
    }

    public function testTheBrowserCannotClaimMoreTimeThanHasPassed(): void
    {
        $this->startTest();
        $this->version(self::PEOPLE);
        $this->clock += 30;
        $this->version(self::PEOPLE, ['active_seconds' => 999_999]);
        self::assertSame(35, (int) $this->row(self::PEOPLE)['active_seconds']);

        // Nor gather the few seconds of slack by asking again and again.
        for ($i = 0; $i < 20; $i++) {
            $this->version(self::PEOPLE, ['active_seconds' => 5]);
        }
        self::assertSame(35, (int) $this->row(self::PEOPLE)['active_seconds']);
        self::assertSame(422, $this->call(self::PEOPLE, ['active_seconds' => -5])->getStatusCode());
        self::assertSame(422, $this->call(self::PEOPLE, ['version' => 'best'])->getStatusCode());
    }

    public function testNothingAfterSendingCounts(): void
    {
        $this->startTest();
        $given = $this->version(self::PEOPLE);
        $this->clock += 100;
        $this->version(self::PEOPLE, ['active_seconds' => 90, 'started' => true]);
        $this->runs->submitted(self::TENANT, $this->formId, self::PEOPLE, null);
        $before = $this->row(self::PEOPLE);

        $this->clock += 1000;
        $other = $given === 'guided' ? 'normal' : 'guided';
        self::assertSame($other, $this->version(self::PEOPLE, ['version' => $other, 'active_seconds' => 900]));
        $this->runs->submitted(self::TENANT, $this->formId, self::PEOPLE, null);

        self::assertSame(['shown' => $other] + $before, ['shown' => $other] + $this->row(self::PEOPLE));
        self::assertSame($other, $this->version(self::PEOPLE));
    }

    public function testResultsShowWherePeopleStoppedAndNameNoWinnerYet(): void
    {
        $this->startTest();
        foreach (range(self::PEOPLE, self::PEOPLE + 3) as $person) {
            $this->version($person);
            $this->version($person, ['section' => 'goods', 'started' => true]);
        }
        // Partway is not stopped.
        self::assertSame(0, $this->results()['normal']['stopped']);

        $this->clock += 86400;
        $results = $this->results();
        self::assertSame('too_few', $results['conclusion']);
        self::assertSame(2, $results['normal']['started']);
        self::assertEquals(0, $results['normal']['finished_share']);
        self::assertNull($results['normal']['median_active_seconds']);
        self::assertSame(
            ['step' => 2, 'review' => false, 'title' => ['en' => 'Goods'], 'people' => 2],
            $results['normal']['stopped_most_at'],
        );
    }

    public function testWithEnoughPeopleAClearDifferenceIsNamed(): void
    {
        $this->startTest();
        foreach (range(self::PEOPLE, self::PEOPLE + 43) as $person) {
            $version = $this->version($person, ['started' => true]);
            $this->clock += 900;
            $this->version($person, ['active_seconds' => ($version === 'guided' ? 300 : 600) + $person % 7]);
            $this->runs->submitted(self::TENANT, $this->formId, $person, null);
        }

        self::assertSame('guided_faster', $this->results()['conclusion']);
    }

    public function testOnlySomebodyWhoMayFillItInIsGivenAVersion(): void
    {
        $this->startTest();

        self::assertSame(404, $this->call(self::OUTSIDER)->getStatusCode());
        self::assertSame(404, $this->call(self::OUTSIDER, [], self::OTHER_TENANT)->getStatusCode());
        self::assertSame(0, $this->runCount());

        TenantContext::reset();
        TenantContext::setTenantId(self::OTHER_TENANT);
        self::assertSame(404, $this->api->results(new Request('GET', '/x'), ['id' => (string) $this->formId])->getStatusCode());
    }

    public function testARunGoesWithThePersonAndKeepsNoAnswer(): void
    {
        $this->startTest();
        $this->version(self::PEOPLE, ['data' => ['about_q' => 'a private answer'], 'section' => 'a private answer']);
        self::assertStringNotContainsString('private', json_encode($this->row(self::PEOPLE), JSON_THROW_ON_ERROR));

        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
        $this->pdo->exec('DELETE FROM profiles WHERE id = ' . self::PEOPLE);

        self::assertSame(0, $this->runCount());
    }

    /** @param array<string, mixed> $body */
    private function patch(array $body): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        $request = new Request('PATCH', '/x', [], json_encode($body, JSON_THROW_ON_ERROR));
        $request->user = (object) ['profile_id' => self::STAFF];

        return $this->manage->update($request, ['id' => (string) $this->formId]);
    }

    public function testAFormIsSetOverTheApi(): void
    {
        $saved = self::data($this->patch(['guided_fill' => 'test', 'guided_share' => 30]));
        self::assertSame('test', $saved['guided_fill']);
        self::assertSame(30, $saved['guided_share']);
        self::assertNull(self::data($this->patch(['guided_fill' => null]))['guided_fill']);

        foreach ([['guided_fill' => 'on'], ['guided_share' => 0], ['guided_share' => 100], ['guided_share' => '50']] as $wrong) {
            self::assertSame(422, $this->patch($wrong)->getStatusCode());
        }
    }

    public function testAnOperatorSetsItFromTheCommandLine(): void
    {
        $run = function (string ...$argv): array {
            ob_start();
            $code = (new FormsGuidedCommand())->run(array_values($argv), fn (): PDO => $this->pdo);

            return [$code, (string) ob_get_clean()];
        };
        $id = (string) $this->formId;

        [$code, $shown] = $run($id);
        self::assertSame(0, $code);
        self::assertStringContainsString('Guided way: off (follows the workspace)', $shown);

        [$code, $shown] = $run($id, '--mode=test', '--share=50');
        self::assertSame(0, $code);
        self::assertStringContainsString('Supplier request', $shown);
        self::assertStringContainsString('Guided way: test', $shown);
        self::assertStringContainsString('50% of people', $shown);
        self::assertSame('test', ($this->forms->find(self::TENANT, $this->formId) ?? [])['guided_fill']);
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM audit_log WHERE action = 'form.guided_changed' AND tenant_id = 1"));

        self::assertSame(1, $run('999999', '--mode=test')[0]);
        self::assertSame(2, $run()[0]);
        self::assertSame(2, $run($id, '--mode=on')[0]);
        self::assertSame(2, $run($id, '--share=100')[0]);
    }
}
