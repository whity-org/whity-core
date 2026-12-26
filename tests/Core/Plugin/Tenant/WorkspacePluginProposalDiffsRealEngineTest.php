<?php

declare(strict_types=1);

namespace Tests\Core\Plugin\Tenant;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Sdk\Manifest\AutomationValidatorTest;
use Tests\Sdk\Manifest\RecordTypeValidatorTest;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Plugin\Tenant\ManifestImpact;
use Whity\Core\Plugin\Tenant\ManifestTestRunner;
use Whity\Core\Plugin\Tenant\RecordWriter;
use Whity\Core\Plugin\Tenant\TenantManifestPublisher;
use Whity\Core\Plugin\Tenant\TenantPluginRepository;
use Whity\Core\Plugin\Tenant\TenantRecordRepository;
use Whity\Core\Plugin\Tenant\WorkspacePluginProposalDiffs;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Tools\ProposalDiffRegistry;

/**
 * WHIT-764: the diff a person sees on a proposal to publish or roll back a workspace plugin;
 * WHIT-1042: with its kind, name and failing tests, as TplImpactPlan reads it.
 */
final class WorkspacePluginProposalDiffsRealEngineTest extends TestCase
{
    private const A = 1;

    private PDO $pdo;
    private TenantPluginRepository $plugins;
    private TenantRecordRepository $records;
    private TenantManifestPublisher $publisher;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery')");
        $this->plugins = new TenantPluginRepository($this->pdo);
        $this->records = new TenantRecordRepository($this->pdo);
        $this->publisher = new TenantManifestPublisher($this->pdo, $this->plugins, new PluginRoleSeeder($this->pdo), []);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function diffs(): WorkspacePluginProposalDiffs
    {
        return new WorkspacePluginProposalDiffs(
            $this->plugins,
            $this->publisher,
            new ManifestImpact($this->records),
            new ManifestTestRunner($this->pdo, $this->records, new RecordWriter($this->pdo, $this->records, $this->createMock(RoleChecker::class))),
        );
    }

    public function testAPublishProposalCarriesItsImpactAndTests(): void
    {
        $v1 = RecordTypeValidatorTest::manifest();
        $first = $this->publisher->publish(self::A, $v1);
        $this->records->create(self::A, 'CakeOrders', 'order', 'draft', ['customer' => 'Example Bakery', 'paid' => true, 'pickup_on' => '2026-11-03'], null);

        $v2 = $v1;
        $v2['plugin']['version'] = '1.1.0';
        unset($v2['records']['order']['fields']['paid']);
        $diff = $this->diffs()->forPublish(['manifest' => $v2, 'confirmDestructive' => true], self::A);

        self::assertNotNull($diff);
        self::assertSame(['CakeOrders', '1.0.0', '1.1.0', 'destructive'], [$diff['plugin'], $diff['from'], $diff['to'], $diff['level']]);
        $change = array_column($diff['changes'], null, 'path')['records.order.fields.paid'];
        self::assertSame(['destructive', 1], [$change['effect'], $change['records']]);
        self::assertSame([0, 0, []], [$diff['tests']['passed'], $diff['tests']['failed'], $diff['tests']['failures']]);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $diff['tests']['ranAt']);
        // WHIT-1042: what the card needs to read it as a plan.
        self::assertSame(WorkspacePluginProposalDiffs::KIND_PUBLISH, $diff['kind']);
        self::assertSame($v2['plugin']['label'], $diff['label']);
        self::assertSame($first['version_id'], $this->plugins->liveVersionId(self::A, 'CakeOrders'), 'nothing was published');

        // Rolling back to v1 from a live v2 is the same plan the other way.
        $second = $this->publisher->publish(self::A, $v2);
        $back = $this->diffs()->forActivate(['plugin' => 'cakeorders', 'id' => $first['version_id']], self::A);
        self::assertNotNull($back);
        self::assertSame(['1.1.0', '1.0.0', 'safe'], [$back['from'], $back['to'], $back['level']]);
        self::assertSame(WorkspacePluginProposalDiffs::KIND_ROLLBACK, $back['kind']);
        self::assertSame(0, $back['tests']['failed'], 'a rollback runs the tests of the version it goes back to');
        self::assertSame($second['version_id'], $this->plugins->liveVersionId(self::A, 'CakeOrders'));
    }

    /** WHIT-2042: who may do what, rules and automations are named, and not as safe. */
    public function testChangesToWhoMayDoWhatAreNamedAndNotSafe(): void
    {
        $l = static fn (string $en, string $ar): array => ['en' => $en, 'ar' => $ar];
        $v1 = AutomationValidatorTest::manifest();
        $v1['records']['order']['rules'] = [
            ['require' => ['>' => [['field' => 'weight_kg'], 0]], 'message' => $l('Give a weight', 'أدخل الوزن')],
            ['require' => ['>' => [['field' => 'price'], 0]], 'message' => $l('Give a price', 'أدخل السعر')],
        ];
        $v1['screens'] = [[
            'id' => 'orders', 'label' => $l('Orders', 'الطلبات'), 'permission' => 'cakeorders:manage',
            'blocks' => [['type' => 'heading', 'text' => 'Orders', 'level' => 2]],
        ]];
        $this->publisher->publish(self::A, $v1);
        $this->records->create(self::A, 'CakeOrders', 'order', 'draft', ['customer' => 'Example Bakery', 'price' => 20, 'pickup_on' => '2026-11-03'], null);

        $v2 = $v1;
        $v2['plugin']['version'] = '1.1.0';
        $v2['records']['order']['permissions']['delete'] = 'cakeorders:read';
        $v2['records']['order']['lifecycle']['moves']['confirm']['permission'] = 'cakeorders:read';
        $v2['records']['order']['lifecycle']['initial'] = 'confirmed';
        $v2['records']['order']['fields']['cake_type']['required'] = true;
        $v2['records']['order']['fields']['price']['currency'] = 'USD';
        $v2['records']['order']['rules'] = [['require' => ['>' => [['field' => 'weight_kg'], 1]], 'message' => $l('Give a weight', 'أدخل الوزن')]];
        $v2['roles']['baker']['permissions'][] = 'cakeorders:manage';
        $v2['screens'][0]['permission'] = 'cakeorders:read';
        $v2['automations']['on_change']['on'] = 'order.changed';

        $diff = $this->diffs()->forPublish(['manifest' => $v2], self::A);

        self::assertNotNull($diff);
        $lines = array_map(static fn (array $c): array => [$c['change'], $c['path'], $c['effect']], $diff['changes']);
        self::assertEqualsCanonicalizing([
            ['record_access', 'records.order.permissions.delete', 'data'],
            ['field_required', 'records.order.fields.cake_type.required', 'data'],
            ['field_changed', 'records.order.fields.price.currency', 'data'],
            ['initial_state_changed', 'records.order.lifecycle.initial', 'data'],
            ['move_access', 'records.order.lifecycle.moves.confirm.permission', 'data'],
            ['rule_changed', 'records.order.rules', 'data'],
            ['rule_removed', 'records.order.rules', 'data'],
            ['role_access', 'roles.baker.permissions', 'data'],
            ['automation_changed', 'automations.on_change', 'data'],
            ['screen_access', 'screens.orders.permission', 'data'],
        ], $lines);
        self::assertSame('data', $diff['level']);
        $byPath = array_column($diff['changes'], null, 'path');
        self::assertSame(
            'Who may delete "order" records changes from "Manage cake orders" (cakeorders:manage) to "See cake orders" (cakeorders:read)',
            $byPath['records.order.permissions.delete']['message'],
        );
        self::assertSame(1, $byPath['records.order.fields.cake_type.required']['records'], 'the one order has no cake type');
        self::assertSame(
            'Automation "on_change" changes. When a "order" record changes, it makes the move "confirm"',
            $byPath['automations.on_change']['message'],
        );
        foreach ($diff['changes'] as $change) {
            self::assertMatchesRegularExpression('/\p{Arabic}/u', $change['messageAr'], $change['change']);
        }
    }

    /** WHIT-2042: a difference with no line of its own still shows in the plan. */
    public function testWhatHasNoLineOfItsOwnIsNamedByTheLastLine(): void
    {
        $v1 = AutomationValidatorTest::manifest();
        $this->publisher->publish(self::A, $v1);
        $v2 = $v1;
        $v2['plugin']['version'] = '1.1.0';
        self::assertSame([], $this->diffs()->forPublish(['manifest' => $v2], self::A)['changes'] ?? null, 'only the version differs');

        $v2['records']['order']['label']['en'] = 'Order';
        $v2['documents']['slots']['baking_sheet']['label']['en'] = 'Sheet for the bakers';
        $quiet = $this->diffs()->forPublish(['manifest' => $v2], self::A);
        self::assertSame(
            [['other_changed', 'safe', 'Also changes: names and order in record types, document templates and blocks']],
            array_map(static fn (array $c): array => [$c['change'], $c['effect'], $c['message']], $quiet['changes'] ?? []),
        );

        $v2['homeCard'] = [
            'label' => ['en' => 'Orders', 'ar' => 'الطلبات'], 'permission' => 'cakeorders:read', 'record' => 'order',
        ];
        $access = $this->diffs()->forPublish(['manifest' => $v2], self::A);
        self::assertSame([['other_access', 'data']], array_map(static fn (array $c): array => [$c['change'], $c['effect']], $access['changes'] ?? []));
    }

    /** WHIT-2042: a new plugin is listed part by part. */
    public function testANewPluginsPartsAreListed(): void
    {
        $diff = $this->diffs()->forPublish(['manifest' => AutomationValidatorTest::manifest()], self::A);

        self::assertNotNull($diff);
        self::assertSame('safe', $diff['level']);
        $byPath = array_column($diff['changes'], 'message', 'path');
        self::assertStringContainsString('delete: "Manage cake orders" (cakeorders:manage)', $byPath['records.order']);
        self::assertSame('New role "baker" may: "See cake orders" (cakeorders:read)', $byPath['roles.baker']);
        self::assertSame(
            'Automation "confirmation" is added. When a "order" record moves to "confirmed" and its condition holds, it sets confirmed_on, adds a "task" record, notifies role "baker", notifies the person in "taken_by"',
            $byPath['automations.confirmation'],
        );
        self::assertSame('It also brings: document templates and blocks', $byPath['other']);
    }

    /** WHIT-1042: failing tests are named on the card, in both languages. */
    public function testFailingTestsAreNamed(): void
    {
        $l = static fn (string $en, string $ar): array => ['en' => $en, 'ar' => $ar];
        $manifest = AutomationValidatorTest::manifest();
        $manifest['tests'] = [[
            'label' => $l('An order without a customer is kept', 'يُحفظ الطلب بلا زبون'),
            'record' => 'order',
            'create' => ['pickup_on' => '2026-11-03'],
            'expect' => ['refused' => false],
        ]];

        $diff = $this->diffs()->forPublish(['manifest' => $manifest], self::A);

        self::assertNotNull($diff);
        self::assertSame([0, 1], [$diff['tests']['passed'], $diff['tests']['failed']], (string) json_encode($diff['tests']));
        self::assertSame([$l('An order without a customer is kept', 'يُحفظ الطلب بلا زبون')], $diff['tests']['failures']);
        self::assertSame(['level' => $diff['level'], 'tests' => ['passed' => 0, 'failed' => 1]], WorkspacePluginProposalDiffs::planOf(WorkspacePluginProposalDiffs::PUBLISH, $diff));
    }

    public function testOnlyThePublishAndActivateToolsCarryAPlan(): void
    {
        $plan = ['level' => 'safe', 'changes' => []];
        self::assertNotNull(WorkspacePluginProposalDiffs::planOf(WorkspacePluginProposalDiffs::ACTIVATE, $plan));
        self::assertNull(WorkspacePluginProposalDiffs::planOf('post_api_invoices', $plan));
        self::assertNull(WorkspacePluginProposalDiffs::planOf(WorkspacePluginProposalDiffs::PUBLISH, [['label' => 'x', 'after' => 'y']]));
    }

    public function testTheRegistryGivesThePlanForThePublishTool(): void
    {
        $registry = new ProposalDiffRegistry();
        $this->diffs()->registerOn($registry);

        $diff = $registry->diffFor(WorkspacePluginProposalDiffs::PUBLISH, ['manifest' => RecordTypeValidatorTest::manifest()], self::A);
        self::assertSame(['safe', ['new_plugin', 'record_type_added', 'move_added', 'permission_added', 'permission_added']], [$diff['level'] ?? null, array_column($diff['changes'] ?? [], 'change')]);
        self::assertNull($registry->diffFor(WorkspacePluginProposalDiffs::ACTIVATE, ['plugin' => 'nothing', 'id' => 1], self::A));
    }

    public function testArgumentsThatDontMakeAPlanGiveNoDiff(): void
    {
        $diffs = $this->diffs();

        self::assertNull($diffs->forPublish(['manifest' => ['manifest' => 'nonsense']], self::A));
        self::assertNull($diffs->forPublish([], self::A));
        self::assertNull($diffs->forActivate(['plugin' => 'cakeorders', 'id' => 999], self::A));
    }
}
