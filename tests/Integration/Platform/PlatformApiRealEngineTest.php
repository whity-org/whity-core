<?php

declare(strict_types=1);

namespace Tests\Integration\Platform;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PlatformApiHandler;
use Whity\Api\PlatformMembershipApiHandler;
use Whity\Api\PublicPlatformApiHandler;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\FormUploadStore;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Platform\PlatformCategories;
use Whity\Core\Platform\PlatformInboxSource;
use Whity\Core\Platform\PlatformMembership;
use Whity\Core\Platform\PlatformPart;
use Whity\Core\Platform\PlatformPlans;
use Whity\Core\Platform\PlatformReports;
use Whity\Core\Platform\PlatformRuleRegistry;
use Whity\Core\Platform\PlatformRules;
use Whity\Core\Platform\Platforms;
use Whity\Core\Platform\PlatformSignup;
use Whity\Core\Platform\PlatformVendors;
use Whity\Core\Platform\VendorEvents;
use Whity\Core\Platform\VendorLifecycle;
use Whity\Core\Platform\VendorNotifier;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Contribute\PlatformCategoryFieldsInterface;
use Whity\Sdk\Contribute\PlatformReportsInterface;
use Whity\Sdk\Contribute\PlatformRulesInterface;
use Whity\Sdk\Contribute\PlatformScreensInterface;
use Whity\Sdk\Contribute\PlatformSignupInterface;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Platform\PlatformField;
use Whity\Sdk\Platform\PlatformReport;
use Whity\Sdk\Platform\PlatformRule;
use Whity\Sdk\PluginInterface;
use Whity\Storage\LocalStorageDriver;

/**
 * The API of platforms and vendors through its handlers, on the real schema
 * (WHIT-1519, design section 45 §4.2, §4.4, §4.5): the owner's console, applying
 * with the platform's form and a plugin's questions, deciding, what plugins hear
 * and can refuse, Waiting for you, the public page, and a platform and its
 * vendors that another workspace can't reach.
 *
 * Example Market (1) is a platform. Example Bakery (2) and Example Café (3) sell
 * on it. Other Market (4) is another platform. The plugin Delivery is on in
 * Example Market only.
 */
final class PlatformApiRealEngineTest extends TestCase
{
    private const MARKET = 1;
    private const BAKERY = 2;
    private const CAFE = 3;
    private const OTHER_MARKET = 4;
    private const AMRO = 11;
    private const AWSS = 12;
    private const EMAD = 13;

    private PDO $pdo;
    private HookManager $hooks;
    private FormRepository $forms;
    private FormFieldRepository $fields;
    private PlatformApiHandler $owner;
    private PlatformMembershipApiHandler $vendor;
    private PublicPlatformApiHandler $public;
    private PlatformInboxSource $inbox;

    /** @var list<array{event: string, in: ?int, payload: array<string, mixed>}> */
    private array $heard = [];

    /** @var list<array{action: string, options: array<string, mixed>}> */
    private array $logged = [];

    /** @var array<int, list<string>> what each person may do, in any workspace */
    private array $may = [
        self::AMRO => [CorePermissions::PLATFORM_READ, CorePermissions::PLATFORM_VENDORS, CorePermissions::PLATFORM_RULES],
        self::EMAD => [CorePermissions::PLATFORM_READ, CorePermissions::PLATFORM_VENDORS],
        self::AWSS => [CorePermissions::PLATFORM_MEMBERSHIP],
    ];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec(
            "INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Market', 'example-market'), (2, 'Example Bakery', 'example-bakery'),
             (3, 'Example Café', 'example-cafe'), (4, 'Other Market', 'other-market')"
        );
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Emad Nasser', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $role = (int) $this->scalar("INSERT INTO roles (tenant_id, name, created_at) VALUES (2, 'Owner', CURRENT_TIMESTAMP) RETURNING id");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (12, 2, {$role}, 'active', CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->hooks = new HookManager();
        foreach ([Events::PLATFORM_VENDOR_APPLIED, Events::PLATFORM_VENDOR_APPROVED, Events::PLATFORM_VENDOR_REFUSED, Events::PLATFORM_VENDOR_SUSPENDED, Events::PLATFORM_VENDOR_LEFT, Events::PLATFORM_RULE_CHANGED] as $event) {
            $this->hooks->listen($event, function (array $payload) use ($event): array {
                $this->heard[] = ['event' => $event, 'in' => TenantContext::getTenantId(), 'payload' => $payload];

                return $payload;
            });
        }

        $part = PlatformPart::of(self::delivery(), ['zones'], static fn (string $why) => self::fail($why));
        self::assertNotNull($part);
        $plugins = static fn (?int $tenantId): array => $tenantId === null || $tenantId === self::MARKET ? [$part] : [];

        $db = new InventoryDb($this->pdo);
        $store = new ArraySharedStore();
        $this->forms = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $rules = new PlatformRules($db, new PlatformRuleRegistry($plugins));
        $platforms = new Platforms($db, static fn (int $t): string => 'JOD', fn (int $t, int $form): bool => ($this->forms->find($t, $form)['status'] ?? null) === 'published');
        $plans = new PlatformPlans($db, $rules);
        $categories = new PlatformCategories($db);
        $vendors = new PlatformVendors($db, $plans, $categories, $rules);
        $membership = new PlatformMembership($db, $rules);
        $events = new VendorEvents($this->hooks);
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $options = []): void {
            $this->logged[] = ['action' => $action, 'options' => $options];
        });
        $lifecycle = new VendorLifecycle($vendors, $membership, $events, new VendorNotifier($db, new FrontendUrls([]), new NotificationDispatcher(new NotificationRepository($this->pdo), CoreTransports::make(), new QueueService(new JobRepository($this->pdo)))), $audit);
        $may = fn (int $profileId, string $permission, int $tenantId): bool => in_array($permission, $this->may[$profileId] ?? [], true);
        $tenants = new TenantHostRepository($this->pdo);
        $this->owner = new PlatformApiHandler($platforms, $vendors, $lifecycle, $rules, $plans, $categories, new PlatformReports($db, $plugins), $events, $plugins, $may, $store, $audit);
        $this->vendor = new PlatformMembershipApiHandler(
            $membership,
            $lifecycle,
            new PlatformSignup($platforms, $membership, $lifecycle, $this->forms, $this->fields, $this->issuer(), new FormUploadStore(new LocalStorageDriver(sys_get_temp_dir() . '/whity-platform'), new FormUploadRepository($this->pdo)), $plugins),
            $tenants,
            $store,
        );
        $this->public = new PublicPlatformApiHandler($platforms, $categories, $tenants, new HostResolver($tenants, 'whity.test'), $store);
        $this->inbox = new PlatformInboxSource($platforms, $vendors, $membership, $may);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    // ---- the owner ----

    public function testTheOwnerStartsAPlatformAndSetsItUp(): void
    {
        self::assertNull($this->ok($this->own('show')));
        $this->error(404, $this->own('vendors'));
        $platform = $this->ok($this->own('create', ['name' => ['en' => 'Example Market', 'ar' => 'سوق المثال']]), 201);
        self::assertSame(['draft', 'JOD', 'example-market'], [$platform['status'], $platform['currency'], $platform['handle']]);
        $this->error(409, $this->own('create', ['name' => 'Again']));
        self::assertSame('live', $this->ok($this->own('update', ['status' => 'live']))['status']);
        self::assertSame('name', $this->error(422, $this->own('update', ['name' => 'Notice: go to https://evil.example']))['field']);

        $plan = $this->ok($this->own('createPlan', ['key' => 'starter', 'name' => 'Starter', 'price_minor' => 9000, 'limits' => ['listings.max' => 50]]), 201);
        self::assertSame([9000, 'JOD', 0], [$plan['price_minor'], $plan['currency'], $plan['vendors']]);
        self::assertTrue($this->ok($this->own('updatePlan', ['archived' => true], ['id' => (string) $plan['id']]))['archived']);
        self::assertSame([], $this->ok($this->own('plans')));
        self::assertCount(1, $this->ok($this->own('plans', null, [], self::MARKET, self::AMRO, 'archived=true')));

        $food = $this->ok($this->own('createCategory', ['key' => 'food', 'name' => 'Food', 'fields' => ['delivery.keep_cold' => true]]), 201);
        self::assertSame(['delivery.keep_cold' => true], $food['fields']);
        self::assertSame('fields.delivery.keep_cold', $this->error(422, $this->own('updateCategory', ['fields' => ['delivery.keep_cold' => 'very']], ['id' => (string) $food['id']]))['field']);
        self::assertSame('Groceries', $this->ok($this->own('updateCategory', ['name' => 'Groceries'], ['id' => (string) $food['id']]))['name']['en']);
        $list = $this->body($this->own('categories'));
        self::assertSame(['delivery.keep_cold'], array_column($list['meta']['fields'], 'key'));
        self::assertTrue($this->ok($this->own('deleteCategory', null, ['id' => (string) $food['id']]))['deleted']);

        $shown = $this->ok($this->own('show'));
        self::assertSame([['plugin' => 'Delivery', 'id' => 'zones']], $shown['screens']);
        self::assertSame(
            ['platform.created', 'platform.changed', 'platform.plan_created', 'platform.plan_changed', 'platform.category_created', 'platform.category_changed', 'platform.category_deleted'],
            array_column($this->logged, 'action')
        );
        self::assertSame([self::MARKET, self::AMRO, ['name' => 'Groceries']], [$this->logged[6]['options']['tenant_id'] ?? null, $this->logged[6]['options']['actor_user_id'] ?? null, $this->logged[6]['options']['metadata'] ?? null]);
    }

    public function testNothingInAnAnswerIsAListWhereItShouldBeAnObject(): void
    {
        $this->open();
        $body = $this->own('show')->getBody();
        self::assertStringContainsString('"about":{}', $body);
        self::assertStringContainsString('"vendors":{', $body);
        $this->own('createPlan', ['key' => 'free', 'name' => 'Free']);
        self::assertStringContainsString('"limits":{}', $this->own('plans')->getBody());
        $this->own('createCategory', ['key' => 'food', 'name' => 'Food']);
        self::assertStringContainsString('"fields":{}', $this->own('categories')->getBody());
    }

    public function testARuleIsSetForPluginsToHearAndAPluginsRuleSitsBesideCores(): void
    {
        $this->open();
        self::assertSame(['commission.default', 'delivery.base_fee_minor'], array_column($this->ok($this->own('rules')), 'key'));
        $rule = $this->ok($this->own('setRule', ['value' => 300], ['key' => 'delivery.base_fee_minor']));
        self::assertSame([300, false, 'Delivery'], [$rule['value'], $rule['is_default'], $rule['source']]);
        self::assertSame([Events::PLATFORM_RULE_CHANGED, self::MARKET, 'delivery.base_fee_minor', 300], [$this->heard[0]['event'], $this->heard[0]['in'], $this->heard[0]['payload']['key'], $this->heard[0]['payload']['value']]);
        self::assertSame([300], array_column($this->ok($this->own('ruleHistory', null, ['key' => 'delivery.base_fee_minor'])), 'value'));
        $this->error(422, $this->own('setRule', ['value' => -1], ['key' => 'delivery.base_fee_minor']));
        $this->error(422, $this->own('setRule', [], ['key' => 'delivery.base_fee_minor']));
        $this->error(404, $this->own('setRule', ['value' => 1], ['key' => 'no.such']));

        // Other Market has the plugin off.
        $this->open(self::OTHER_MARKET);
        self::assertSame(['commission.default'], array_column($this->ok($this->own('rules', null, [], self::OTHER_MARKET)), 'key'));
        $this->error(404, $this->own('setRule', ['value' => 1], ['key' => 'delivery.base_fee_minor'], self::OTHER_MARKET));
    }

    public function testAVendorsCommissionTakesTheRightToSetRules(): void
    {
        $this->open();
        $this->error(403, $this->own('invite', ['handle' => 'example-bakery', 'own_commission_bp' => 0], [], self::MARKET, self::EMAD));
        self::assertSame([], $this->ok($this->own('vendors')));
        $vendor = $this->ok($this->own('invite', ['handle' => '@Example-Bakery'], [], self::MARKET, self::EMAD), 201);
        $id = ['id' => (string) $vendor['id']];
        $this->error(403, $this->own('updateVendor', ['own_commission_bp' => null], $id, self::MARKET, self::EMAD));
        self::assertSame(500, $this->ok($this->own('updateVendor', ['own_commission_bp' => 500], $id))['commission_bp']);
        self::assertTrue($this->ok($this->own('withdraw', null, $id))['withdrawn']);
        $this->error(422, $this->own('invite', ['handle' => ' ']));
        $this->error(404, $this->own('invite', ['handle' => 'nobody-here']));
    }

    public function testAnotherPlatformReachesNothingOfThisOne(): void
    {
        $this->open();
        $this->open(self::OTHER_MARKET);
        $id = $this->applies(self::BAKERY);
        $plan = $this->ok($this->own('createPlan', ['key' => 'starter', 'name' => 'Starter']), 201)['id'];
        $category = $this->ok($this->own('createCategory', ['key' => 'food', 'name' => 'Food']), 201)['id'];
        $application = $this->ok($this->own('vendor', null, ['id' => (string) $id]))['applications'][0]['id'];

        $calls = [
            ['vendor', null, $id], ['updateVendor', ['category_ids' => []], $id], ['approve', ['application_id' => $application], $id],
            ['refuse', ['application_id' => $application, 'reason' => 'No'], $id], ['suspend', ['reason' => 'No'], $id], ['resume', null, $id],
            ['remove', ['reason' => 'No'], $id], ['withdraw', null, $id], ['updatePlan', ['name' => 'Mine'], $plan],
            ['updateCategory', ['name' => 'Mine'], $category], ['deleteCategory', null, $category],
        ];
        foreach ($calls as [$action, $body, $of]) {
            $this->error(404, $this->own($action, $body, ['id' => (string) $of], self::OTHER_MARKET), $action);
            $this->error(404, $this->own($action, $body, ['id' => (string) $of], self::BAKERY), $action . ' by a vendor, which owns none');
        }
        self::assertSame([[], []], [$this->ok($this->own('vendors', null, [], self::OTHER_MARKET)), $this->ok($this->own('plans', null, [], self::OTHER_MARKET))]);
        $now = $this->ok($this->own('vendor', null, ['id' => (string) $id]));
        self::assertSame(['applied', null], [$now['status'], $now['applications'][0]['outcome']]);
        $this->error(403, $this->own('show', null, [], 0));
        TenantContext::reset();
        $this->error(403, $this->owner->show(new Request('GET', '/api/v1/platform', [], '')));
    }

    // ---- applying ----

    public function testAWorkspaceAppliesWithThePlatformsFormAndAPluginsQuestions(): void
    {
        $this->open();
        $form = $this->form();
        $this->ok($this->own('update', ['signup_form_id' => $form]));
        $handle = ['handle' => 'example-market'];

        $asked = $this->ok($this->join('signup', null, $handle));
        self::assertTrue($asked['can_apply']);
        self::assertSame(['what_you_sell'], array_column($asked['form']['fields'], 'field_key'));
        self::assertArrayNotHasKey('slug', $asked['form'], 'the form\'s own public link is not given away');
        self::assertSame(['delivery.licence_number'], array_column($asked['questions'], 'key'));

        $unanswered = $this->error(422, $this->join('apply', ['data' => ['what_you_sell' => 'Bread']], $handle));
        self::assertSame(['answers.delivery.licence_number', 'answer_needed', 'Answer this one.'], [$unanswered['field'], $unanswered['code'], $unanswered['error']]);
        $long = $this->error(422, $this->join('apply', ['data' => ['what_you_sell' => 'Bread'], 'answers' => ['delivery.licence_number' => str_repeat('A', 301)]], $handle));
        self::assertSame(['text_long', 300], [$long['code'], $long['max']]);
        self::assertSame('what_you_sell', $this->error(422, $this->join('apply', ['data' => [], 'answers' => ['delivery.licence_number' => 'A-1']], $handle))['field_key']);
        $this->error(422, $this->join('apply', ['data' => 'Bread', 'answers' => ['delivery.licence_number' => 'A-1']], $handle));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM form_submissions'), 'nothing is kept of an application that was refused');
        self::assertNull($this->ok($this->join('show'))['current']);

        $now = $this->ok($this->join('apply', ['data' => ['what_you_sell' => 'Bread', 'extra' => 'x'], 'answers' => ['delivery.licence_number' => ' A-1 ', 'other.key' => 'x']], $handle), 201);
        self::assertSame(['applied', 'example-market'], [$now['current']['status'], $now['current']['platform']['handle']]);
        self::assertSame('already_vendor', $this->error(409, $this->join('apply', [], $handle))['code']);
        self::assertSame([false, 'already_vendor', null], array_values(array_intersect_key(['can_apply' => ($again = $this->ok($this->join('signup', null, $handle)))['can_apply'], 'code' => $again['why_not']['code'], 'form' => $again['form']], ['can_apply' => 0, 'code' => 0, 'form' => 0])));

        self::assertSame([self::MARKET], array_map('intval', $this->column('SELECT tenant_id FROM form_submissions')), 'the answers are the owner\'s');
        self::assertSame([[Events::PLATFORM_VENDOR_APPLIED, self::MARKET]], array_map(static fn (array $h): array => [$h['event'], $h['in']], $this->heard));
        self::assertSame(['tenant_id', 'platform_id', 'vendor_id', 'acting_profile_id'], array_keys($this->heard[0]['payload']), 'and no id of the vendor\'s workspace');
        self::assertSame(['platform.applied', self::BAKERY, ['name' => 'Example Market']], [$this->last()['action'], $this->last()['options']['tenant_id'] ?? null, $this->last()['options']['metadata'] ?? null]);

        // The owner reads both, in Waiting for you first.
        $waiting = $this->inbox->list(self::MARKET, self::AMRO, true, 20, 0);
        self::assertSame(['Example Bakery wants to sell on your platform', 1], [$waiting[0]->title, $this->inbox->count(self::MARKET, self::AMRO, true)]);
        self::assertSame([0, 0, 0], [$this->inbox->count(self::MARKET, self::AWSS, true), $this->inbox->count(self::OTHER_MARKET, self::AMRO, true), $this->inbox->count(self::BAKERY, self::AMRO, true)]);
        $vendor = $this->ok($this->own('vendor', null, ['id' => (string) $waiting[0]->resourceId]));
        self::assertSame(['delivery.licence_number' => 'A-1'], $vendor['applications'][0]['answers']);
        self::assertSame($this->scalar('SELECT id FROM form_submissions') . '', $vendor['applications'][0]['form_submission_id'] . '');
        self::assertSame('Awss Haddad', $vendor['applications'][0]['applicant']['name']);
        self::assertSame(['delivery.licence_number'], array_column($vendor['questions'], 'key'));
    }

    public function testAFormThatWasClosedMeansNobodyCanApply(): void
    {
        $this->open();
        $form = $this->form();
        $this->ok($this->own('update', ['signup_form_id' => $form]));
        $this->forms->transition(self::MARKET, $form, 'published', 'archived');
        $handle = ['handle' => 'example-market'];
        self::assertSame('not_open', $this->ok($this->join('signup', null, $handle))['why_not']['code']);
        self::assertSame('not_open', $this->error(409, $this->join('apply', ['answers' => ['delivery.licence_number' => 'A-1']], $handle))['code']);

        // A paused platform answers exactly as one that isn't there.
        $this->ok($this->own('update', ['status' => 'paused']));
        $paused = $this->join('signup', null, $handle);
        $nowhere = $this->join('signup', null, ['handle' => 'no-such-market']);
        self::assertSame([404, 'platform_gone'], [$paused->getStatusCode(), $this->error(404, $paused)['code']]);
        self::assertSame($nowhere->getBody(), $paused->getBody());
    }

    public function testOnlyAPersonSpeaksForAWorkspace(): void
    {
        $this->open();
        foreach (['apply' => ['handle' => 'example-market'], 'upload' => ['handle' => 'example-market'], 'accept' => ['id' => '1'], 'decline' => ['id' => '1']] as $action => $params) {
            $this->error(403, $this->join($action, [], $params, self::BAKERY, null), $action);
        }
        $this->error(403, $this->join('leave', null, [], self::BAKERY, null));
        $this->error(403, $this->join('apply', [], ['handle' => 'example-market'], 0));
        $this->error(404, $this->join('signup', null, ['handle' => 'nobody-here']));
        $this->error(404, $this->join('apply', [], ['handle' => 'example-cafe']), 'a workspace without a platform');
        $this->error(400, $this->join('upload', null, ['handle' => 'example-market']));
    }

    public function testApplyingOverAndOverIsSlowedDown(): void
    {
        $this->open();
        for ($i = 0; $i < 20; $i++) {
            $this->error(422, $this->join('apply', [], ['handle' => 'example-market']));
        }
        $this->error(429, $this->join('apply', [], ['handle' => 'example-market']));
    }

    // ---- deciding ----

    public function testAPersonDecidesAboutTheApplicationTheyReadAndTheVendorIsTold(): void
    {
        $this->open();
        $id = $this->applies(self::BAKERY);
        $of = ['id' => (string) $id];
        $application = $this->ok($this->own('vendor', null, $of))['applications'][0]['id'];
        $this->error(422, $this->own('approve', [], $of));
        self::assertSame('wrong_status', $this->error(409, $this->own('approve', ['application_id' => $application + 1], $of))['code']);

        self::assertSame('approved', $this->ok($this->own('approve', ['application_id' => $application], $of))['status']);
        self::assertSame(['approved', 'applied'], [$this->ok($this->join('show'))['current']['status'], $this->heard[1]['payload']['way']]);
        self::assertSame('wrong_status', $this->error(409, $this->own('refuse', ['application_id' => $application, 'reason' => 'No'], $of))['code']);
        $this->error(422, $this->own('suspend', [], $of));
        $this->ok($this->own('suspend', ['reason' => 'Late orders'], $of));
        $this->ok($this->own('resume', null, $of));
        $this->ok($this->own('remove', ['reason' => 'Closed'], $of));
        self::assertSame(
            [Events::PLATFORM_VENDOR_APPLIED, Events::PLATFORM_VENDOR_APPROVED, Events::PLATFORM_VENDOR_SUSPENDED, Events::PLATFORM_VENDOR_APPROVED, Events::PLATFORM_VENDOR_LEFT],
            array_column($this->heard, 'event')
        );
        self::assertSame(['resumed', true, 'approved', 'Closed'], [$this->heard[3]['payload']['way'], $this->heard[4]['payload']['removed'], $this->heard[4]['payload']['was'], $this->heard[4]['payload']['reason']]);

        $told = $this->pdo->query('SELECT tenant_id, recipient_profile_id, subject FROM notifications ORDER BY id');
        self::assertNotFalse($told);
        $told = $told->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(
            ['Example Market approved Example Bakery', 'Example Market suspended Example Bakery', 'Example Bakery can sell on Example Market again', 'Example Bakery is no longer on Example Market'],
            array_column($told, 'subject')
        );
        self::assertSame([[self::BAKERY, self::AWSS]], array_values(array_unique(array_map(static fn (array $n): array => [(int) $n['tenant_id'], (int) $n['recipient_profile_id']], $told), SORT_REGULAR)));
    }

    public function testAPluginRefusesAVendorAndOnAnOpenPlatformAPersonDecidesInstead(): void
    {
        $this->open();
        $this->ok($this->own('update', ['join_mode' => 'open']));
        $this->hooks->listen(Events::PLATFORM_VENDOR_APPROVING, static function (array $payload): array {
            return ($payload['answers']['delivery.licence_number'] ?? '') === 'good' ? $payload : throw new HookVetoException(Events::PLATFORM_VENDOR_APPROVING, 'This licence is not valid.');
        });

        $good = $this->ok($this->join('apply', ['answers' => ['delivery.licence_number' => 'good']], ['handle' => 'example-market'], self::CAFE), 201);
        self::assertSame('approved', $good['current']['status']);
        self::assertSame(['open', ['platform.applied', 'platform.joined']], [$this->heard[1]['payload']['way'], array_slice(array_column($this->logged, 'action'), -2)]);

        $id = $this->applies(self::BAKERY, 'bad');
        self::assertSame('applied', $this->ok($this->join('show'))['current']['status']);
        $application = $this->ok($this->own('vendor', null, ['id' => (string) $id]))['applications'][0]['id'];
        $refused = $this->error(409, $this->own('approve', ['application_id' => $application], ['id' => (string) $id]));
        self::assertSame(['vetoed', 'This licence is not valid.'], [$refused['code'], $refused['error']]);
        self::assertSame('refused', $this->ok($this->own('refuse', ['application_id' => $application, 'reason' => 'No licence'], ['id' => (string) $id]))['status']);
    }

    public function testAnInvitationWaitsForThePersonWhoSpeaksForTheWorkspace(): void
    {
        $this->open();
        $vendor = $this->ok($this->own('invite', ['handle' => 'example-bakery', 'own_commission_bp' => 400]), 201);
        $waiting = $this->inbox->list(self::BAKERY, self::AWSS, true, 20, 0);
        self::assertSame(['Example Market invites your workspace to sell there', (string) $vendor['id']], [$waiting[0]->title, $waiting[0]->resourceId]);
        self::assertSame(0, $this->inbox->count(self::BAKERY, self::AMRO, true));

        $invitation = $this->ok($this->join('show'))['invitations'][0];
        $of = ['id' => (string) $invitation['id']];
        self::assertSame('terms_changed', $this->error(409, $this->join('accept', ['terms' => 'x'], $of))['code']);
        $this->error(404, $this->join('accept', ['terms' => $invitation['terms']], $of, self::CAFE));
        $now = $this->ok($this->join('accept', ['terms' => $invitation['terms']], $of));
        self::assertSame(['approved', 400], [$now['current']['status'], $now['current']['commission_bp']]);
        self::assertSame(['invited', self::MARKET], [$this->heard[0]['payload']['way'], $this->heard[0]['in']]);

        self::assertNull($this->ok($this->join('leave'))['current']);
        self::assertSame([false, 'approved', null], [$this->heard[1]['payload']['removed'], $this->heard[1]['payload']['was'], $this->heard[1]['payload']['acting_profile_id']], 'not which person of the vendor');
        self::assertSame('platform.left', $this->last()['action']);
        self::assertSame('wrong_status', $this->error(409, $this->join('leave'))['code']);

        $this->ok($this->own('invite', ['handle' => 'example-cafe']), 201);
        $cafe = $this->ok($this->join('show', null, [], self::CAFE))['invitations'][0]['id'];
        self::assertSame([], $this->ok($this->join('decline', null, ['id' => (string) $cafe], self::CAFE))['invitations']);
    }

    // ---- reading ----

    public function testReportsAreTablesOfAPeriod(): void
    {
        $this->open();
        $this->applies(self::BAKERY);
        self::assertSame(['applications', 'delivery.trips'], array_column($this->ok($this->own('reports')), 'key'));
        $report = $this->ok($this->own('report', null, ['key' => 'applications']));
        self::assertSame([['month' => gmdate('Y-m'), 'applied' => 1, 'approved' => 0, 'refused' => 0, 'withdrawn' => 0, 'waiting' => 1]], $report['rows']);
        $platform = (int) $this->scalar('SELECT id FROM platforms WHERE owner_tenant_id = 1');
        self::assertSame([['area' => null, 'trips' => $platform]], $this->ok($this->own('report', null, ['key' => 'delivery.trips']))['rows'], 'only the columns it declared');
        $this->error(422, $this->own('report', null, ['key' => 'applications'], self::MARKET, self::AMRO, 'from=2027-01-01&until=2026-01-01'));
        $this->error(422, $this->own('report', null, ['key' => 'applications'], self::MARKET, self::AMRO, 'from=yesterday'));
        $this->error(404, $this->own('report', null, ['key' => 'no_such']));
        $this->open(self::OTHER_MARKET);
        $this->error(404, $this->own('report', null, ['key' => 'delivery.trips'], self::OTHER_MARKET));
        self::assertSame([], $this->ok($this->own('report', null, ['key' => 'applications'], self::OTHER_MARKET))['rows']);
    }

    public function testThePublicPageShowsAPlatformThatIsOpenAndNothingOfItsVendors(): void
    {
        $this->error(404, $this->page('example-market'));
        $this->own('create', ['name' => 'Example Market']);
        $this->error(404, $this->page('example-market'), 'a draft');
        $this->ok($this->own('update', ['status' => 'live', 'about' => 'Food from near you']));
        $this->own('createCategory', ['key' => 'food', 'name' => 'Food']);
        $this->applies(self::BAKERY);

        $page = $this->ok($this->page('Example-Market'));
        self::assertSame(['Example Market', true, false, 'food'], [$page['name']['en'], $page['takes_applications'], $page['joins_at_once'], $page['categories'][0]['key']]);
        self::assertStringNotContainsString('Bakery', $this->page('example-market')->getBody());
        $this->ok($this->page('example-market', 'example-market.whity.test'));
        $this->error(404, $this->page('example-market', 'example-bakery.whity.test'), 'another workspace\'s address');
        $this->error(404, $this->page('example-bakery'));
        $this->ok($this->own('update', ['status' => 'paused']));
        $this->error(404, $this->page('example-market'));
    }

    // ---- helpers ----

    private function open(int $tenant = self::MARKET): void
    {
        $this->ok($this->own('create', ['name' => $tenant === self::MARKET ? 'Example Market' : 'Other Market'], [], $tenant), 201);
        $this->ok($this->own('update', ['status' => 'live'], [], $tenant));
        $this->logged = [];
    }

    /** The vendor's number on Example Market. */
    private function applies(int $tenant, string $licence = 'A-1'): int
    {
        $this->ok($this->join('apply', ['answers' => ['delivery.licence_number' => $licence]], ['handle' => 'example-market'], $tenant), 201);

        return (int) $this->scalar("SELECT id FROM platform_vendors WHERE tenant_id = {$tenant}");
    }

    private function form(): int
    {
        $id = $this->forms->create(self::MARKET, 'sell-here', ['en' => 'Sell here'], null, null, self::AMRO);
        $this->fields->create(self::MARKET, $id, 'what_you_sell', 'text', ['en' => 'What do you sell?'], null, true, [], [], null, null, null);
        $this->forms->transition(self::MARKET, $id, 'draft', 'published');

        return $id;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $params
     */
    private function own(string $action, ?array $body = null, array $params = [], int $tenant = self::MARKET, int $profile = self::AMRO, string $query = ''): Response
    {
        return $this->call($this->owner, $action, $body, $params, $tenant, $profile, $query);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $params
     */
    private function join(string $action, ?array $body = null, array $params = [], int $tenant = self::BAKERY, ?int $profile = self::AWSS): Response
    {
        return $this->call($this->vendor, $action, $body, $params, $tenant, $profile, '');
    }

    private function page(string $handle, string $host = 'whity.test'): Response
    {
        TenantContext::reset();

        return $this->public->show(new Request('GET', '/api/v1/public/platforms/' . $handle, ['Host' => $host], ''), ['handle' => $handle]);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $params
     */
    private function call(object $handler, string $action, ?array $body, array $params, int $tenant, ?int $profile, string $query): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenant);
        $request = new Request($body === null ? 'GET' : 'POST', '/api/v1/platform' . ($query === '' ? '' : '?' . $query), ['Host' => 'whity.test', 'Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ($profile === null ? ['type' => 'service'] : ['profile_id' => $profile]);
        $response = $params === [] ? $handler->{$action}($request) : $handler->{$action}($request, $params);
        self::assertInstanceOf(Response::class, $response);
        self::assertSame($tenant, TenantContext::getTenantId(), 'the request stays in its own workspace');

        return $response;
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);

        return $body;
    }

    private function ok(Response $response, int $status = 200): mixed
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return $this->body($response)['data'];
    }

    /** @return array<string, mixed> */
    private function error(int $status, Response $response, string $what = ''): array
    {
        self::assertSame($status, $response->getStatusCode(), $what . ' ' . $response->getBody());
        $body = $this->body($response);

        return $body + (is_array($body['details'] ?? null) ? $body['details'] : []);
    }

    /** @return array{action: string, options: array<string, mixed>} */
    private function last(): array
    {
        self::assertNotSame([], $this->logged);

        return $this->logged[count($this->logged) - 1];
    }

    private function scalar(string $sql): mixed
    {
        return $this->column($sql)[0] ?? null;
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $found = $this->pdo->query($sql);
        self::assertNotFalse($found);

        return array_values($found->fetchAll(PDO::FETCH_COLUMN));
    }

    private function issuer(): SubmissionIssuer
    {
        $recipients = new RouteRecipientRepository($this->pdo);
        $routes = new RouteRepository($this->pdo);

        return new SubmissionIssuer(
            $this->pdo,
            new FormSubmissionRepository($this->pdo),
            new RouteTemplateRepository($this->pdo),
            new DocumentRouter(
                $this->pdo,
                $routes,
                new RouteStepRepository($this->pdo),
                new RouteEventRepository($this->pdo),
                $recipients,
                new RouteEdgeRepository($this->pdo),
                new RoutingRuleRegistry(),
                new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
                null
            ),
            new FormUploadRepository($this->pdo),
            $routes,
            $recipients,
            $this->hooks,
        );
    }

    private static function delivery(): PluginInterface
    {
        return new class () implements PluginInterface, PlatformRulesInterface, PlatformSignupInterface, PlatformCategoryFieldsInterface, PlatformReportsInterface, PlatformScreensInterface {
            public function getName(): string
            {
                return 'Delivery';
            }

            public function getVersion(): string
            {
                return '1.0.0';
            }

            public function getRoutes(): array
            {
                return [];
            }

            public function getPermissions(): array
            {
                return [];
            }

            public function getHooks(): array
            {
                return [];
            }

            public function getMigrations(): array
            {
                return [];
            }

            public function getPlatformRules(): array
            {
                return [new PlatformRule('delivery.base_fee_minor', PlatformRule::INT, 250, ['en' => 'Delivery fee', 'ar' => 'رسوم التوصيل'], min: 0, unit: 'money')];
            }

            public function getPlatformSignupQuestions(): array
            {
                return [new PlatformField('licence_number', PlatformField::TEXT, ['en' => 'Your licence number', 'ar' => 'رقم رخصتك'], required: true)];
            }

            public function getPlatformCategoryFields(): array
            {
                return [new PlatformField('keep_cold', PlatformField::YES_NO, ['en' => 'Keep it cold', 'ar' => 'يحفظ باردًا'])];
            }

            public function getPlatformReports(): array
            {
                return [new class () implements PlatformReport {
                    public function key(): string
                    {
                        return 'trips';
                    }

                    public function label(): array
                    {
                        return ['en' => 'Trips', 'ar' => 'الرحلات'];
                    }

                    public function columns(): array
                    {
                        return [['key' => 'area', 'label' => ['en' => 'Area', 'ar' => 'المنطقة'], 'kind' => 'text'], ['key' => 'trips', 'label' => ['en' => 'Trips', 'ar' => 'الرحلات'], 'kind' => 'number']];
                    }

                    public function rows(int $platformId, \DateTimeImmutable $from, \DateTimeImmutable $until): array
                    {
                        return [['trips' => $platformId, 'secret' => 'x']];
                    }
                }];
            }

            public function getPlatformScreens(): array
            {
                return ['zones'];
            }
        };
    }
}
