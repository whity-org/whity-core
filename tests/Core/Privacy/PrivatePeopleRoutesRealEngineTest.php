<?php

declare(strict_types=1);

namespace Tests\Core\Privacy;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AwayApiHandler;
use Whity\Api\ExternalBillingApiHandler;
use Whity\Api\MyAgentsApiHandler;
use Whity\Api\WorkspaceOwnersApiHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentRepository;
use Whity\Core\Billing\External\AccessRecorder;
use Whity\Core\Billing\External\EventLedger;
use Whity\Core\Billing\External\NullBillingPortal;
use Whity\Core\Billing\External\WebhookVerifier;
use Whity\Core\Billing\WorkspacePause;
use Whity\Core\Billing\WorkspaceTrial;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Plan\PlanRepository;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Mcp\Auth\McpTokenService;
use Whity\Sdk\Http\Response;

/**
 * Routes every member may use that are not for private people (WHIT-1751,
 * "closed" in open-routes.txt). Each is asked as a member of staff, who gets
 * what they always got, and as a learner. Calendar time off is in
 * MultiServiceBookingRealEngineTest.
 */
final class PrivatePeopleRoutesRealEngineTest extends TestCase
{
    private const SCHOOL = 1;
    private const TALA = 10;     // owns Learnco
    private const SAMI = 11;     // works there
    private const LEARNER = 12;

    private PDO $pdo;
    private int $agent = 0;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES (100, 'teacher', '', 1, NULL, CURRENT_TIMESTAMP), (101, 'learner', '', 1, 'admin', CURRENT_TIMESTAMP)");
        foreach ([self::TALA => ['Tala Teacher', 100], self::SAMI => ['Sami Staff', 100], self::LEARNER => ['Lina Learner', 101]] as $id => [$name, $role]) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($this->pdo);
        (new WorkspaceOwners($this->pdo))->add(self::SCHOOL, self::TALA, self::TALA);
        $this->agent = (new AgentRepository($this->pdo))->create(self::SCHOOL, [
            'slug' => 'clerk', 'name' => 'Clerk', 'toolsets' => ['core.documents'], 'grant' => [],
        ], self::TALA);
        TenantContext::setTenantId(self::SCHOOL);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheOwnersList(): void
    {
        $api = new WorkspaceOwnersApiHandler(new WorkspaceOwnership($this->pdo), new TokenValidator($this->jwt(), $this->pdo), null);

        self::assertSame(['Tala Teacher'], array_column(self::data($api->list($this->as(self::SAMI)))['owners'], 'name'));
        $refused = $api->list($this->as(self::LEARNER));
        self::assertSame(403, $refused->getStatusCode());
        self::assertStringNotContainsString('Tala', $refused->getBody());
    }

    public function testNamingAStandIn(): void
    {
        $api = new AwayApiHandler(new AwayService($this->pdo));
        $away = ['delegateProfileId' => self::TALA, 'startsOn' => gmdate('Y-m-d'), 'backOn' => gmdate('Y-m-d', time() + 5 * 86400), 'covers' => ['flows']];

        self::assertSame('Tala Teacher', self::data($api->set($this->as(self::SAMI, $away)))['delegate']['name']);
        $refused = $api->set($this->as(self::LEARNER, $away));
        self::assertSame(403, $refused->getStatusCode());
        self::assertStringNotContainsString('Tala', $refused->getBody());
        self::assertNull(self::data($api->show($this->as(self::LEARNER))));
    }

    public function testTheWorkspacesAgents(): void
    {
        $roles = $this->createStub(RoleChecker::class);
        $assignments = new AgentAssignmentRepository($this->pdo);
        $api = new MyAgentsApiHandler(new AgentRepository($this->pdo), $assignments, new McpTokenService($this->pdo, $this->jwt()), $roles, static fn (): array => []);
        $id = ['id' => (string) $this->agent];

        self::assertSame(['Clerk'], array_column(self::data($api->list($this->as(self::SAMI))), 'name'));
        self::assertSame([], self::data($api->list($this->as(self::LEARNER))), 'an empty list, not an error');
        self::assertSame(201, $api->assign($this->as(self::SAMI), $id)->getStatusCode());
        self::assertSame(404, $api->assign($this->as(self::LEARNER), $id)->getStatusCode());

        // Somebody who used it before the role was private can only stop.
        $assignments->assign($this->agent, self::LEARNER, self::SCHOOL, []);
        self::assertSame(404, $api->grant($this->as(self::LEARNER), $id)->getStatusCode());
        self::assertSame(404, $api->updateGrant($this->as(self::LEARNER), $id)->getStatusCode());
        self::assertSame(404, $api->credential($this->as(self::LEARNER), $id)->getStatusCode());
        self::assertLessThan(300, $api->unassign($this->as(self::LEARNER), $id)->getStatusCode());
    }

    public function testThePlan(): void
    {
        $this->pdo->exec("INSERT INTO plans (id, plan_key, name, is_active, is_addon, created_at, updated_at) VALUES (5001, 'team', 'Team', true, false, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $subscriptions = new SubscriptionService(new SubscriptionRepository($this->pdo), $settings);
        $api = new ExternalBillingApiHandler(
            new NullBillingPortal(),
            new AccessRecorder($subscriptions, new PlanRepository($this->pdo), new NullLogger()),
            new EventLedger(new ArraySharedStore()),
            new WebhookVerifier(''),
            $settings,
            $this->createStub(RoleChecker::class),
            $this->pdo,
            'https://app.example.test',
        );
        $api->useWorkspaceTrial(new WorkspaceTrial($this->pdo, $subscriptions, $settings));
        $api->useWorkspacePause(new WorkspacePause($subscriptions, new WorkspaceOwners($this->pdo)));

        $subscriptions->setSubscription(self::SCHOOL, ['status' => 'trialing', 'plan_id' => 5001]);
        $this->pdo->exec("UPDATE tenant_plan SET plan_id = 5001 WHERE tenant_id = 1");
        self::assertSame('Team', self::data($api->trial($this->as(self::SAMI)))['plan_name']);
        self::assertNull(self::data($api->trial($this->as(self::LEARNER))));

        self::assertNull(self::data($api->pause($this->as(self::LEARNER))));
        $subscriptions->setSubscription(self::SCHOOL, ['status' => SubscriptionService::STATUS_EXPIRED, 'enforcement_mode' => SubscriptionService::MODE_BLOCK_ALL]);
        self::assertSame([['profile_id' => self::TALA, 'name' => 'Tala Teacher']], self::data($api->pause($this->as(self::SAMI)))['owners']);
        self::assertSame([], self::data($api->pause($this->as(self::LEARNER)))['owners'], 'told that it is paused, not who owns it');
    }

    private function jwt(): JwtParser
    {
        return new JwtParser('test_jwt_secret_min_32_chars_for_hs256_zz');
    }

    /** @param array<string, mixed> $body */
    private function as(int $person, array $body = []): Request
    {
        $request = new Request('POST', '/x', ['Content-Type' => 'application/json'], (string) json_encode($body));
        $request->user = (object) ['profile_id' => $person, 'tenant_id' => self::SCHOOL];

        return $request;
    }

    private static function data(Response $response): mixed
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }
}
