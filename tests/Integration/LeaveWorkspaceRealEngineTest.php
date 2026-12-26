<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\LeaveWorkspaceApiHandler;
use Whity\Api\WorkspaceFromPath;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\LeavingSession;
use Whity\Auth\RoleChecker;
use Whity\Auth\SessionService;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\Signing\SigningChallengeRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Security\IdentityCheck;
use Whity\Core\Tenant\LeavingNotifier;
use Whity\Core\Tenant\OwnershipException;
use Whity\Core\Tenant\WorkspaceLeaving;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Sdk\Http\Response;

/**
 * Leaving a workspace (WHIT-1366), on the real schema.
 *
 * Sara owns Northwind and works at Orbit; Omar owns Orbit; Lina works at both.
 */
final class LeaveWorkspaceRealEngineTest extends TestCase
{
    public const GOOD_CODE = '246810';
    private const SECRET = 'test_jwt_secret_min_32_chars_for_hs256_zz';

    private PDO $pdo;
    private JwtParser $jwt;
    private AuthHandler $auth;
    private WorkspaceOwnership $ownership;
    private WorkspaceLeaving $leaving;
    private LeaveWorkspaceApiHandler $api;
    private int $northwind;
    private int $orbit;
    private int $sara;
    private int $omar;
    private int $lina;
    /** @var list<int> Who was let onto the "no workspace yet" page. */
    private array $welcomed = [];

    protected function setUp(): void
    {
        $_COOKIE = [];
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->northwind = $this->tenant('Northwind');
        $this->orbit = $this->tenant('Orbit');
        $this->sara = $this->profile('Sara Haddad', 'sara@northwind.example');
        $this->omar = $this->profile('Omar Nasser', 'omar@orbit.example');
        $this->lina = $this->profile('Lina Odeh', 'lina@example.test');
        $this->join($this->sara, $this->northwind, 'admin');
        $this->join($this->sara, $this->orbit, 'user');
        $this->join($this->omar, $this->orbit, 'admin');
        $this->join($this->lina, $this->northwind, 'user');
        $this->join($this->lina, $this->orbit, 'user');
        $owners = new WorkspaceOwners($this->pdo);
        $owners->add($this->northwind, $this->sara, $this->sara);
        $owners->add($this->orbit, $this->omar, $this->omar);

        $audit = new AuditLogger($this->pdo, new NullLogger());
        $hooks = new HookManager();
        $this->jwt = new JwtParser(self::SECRET);
        $this->auth = new AuthHandler($this->pdo, $this->jwt, new TokenValidator($this->jwt, $this->pdo));
        $this->ownership = new WorkspaceOwnership($this->pdo, $audit, $hooks);
        $this->leaving = new WorkspaceLeaving(
            $this->pdo,
            $this->ownership,
            $audit,
            $hooks,
            new AgentAssignmentRepository($this->pdo),
            new LeavingNotifier($this->pdo, new NotificationDispatcher(new NotificationRepository($this->pdo), CoreTransports::make(), new QueueService(new JobRepository($this->pdo))), new FrontendUrls(['FRONTEND_URL' => 'https://app.example.test'])),
        );
        $identity = new class ($this->pdo) extends IdentityCheck {
            public function __construct(PDO $pdo)
            {
                parent::__construct($pdo, new SigningChallengeRepository($pdo));
            }

            /** @return array{method: string, email_hint: ?string} */
            public function start(int $tenantId, int $profileId, string $purpose, string $what): array
            {
                return ['method' => self::TOTP, 'email_hint' => null];
            }

            public function verify(int $tenantId, int $profileId, string $purpose, ?string $code): ?string
            {
                return $code === LeaveWorkspaceRealEngineTest::GOOD_CODE ? self::TOTP : null;
            }
        };
        $this->api = new LeaveWorkspaceApiHandler(
            new WorkspaceFromPath($this->pdo),
            $this->leaving,
            new SessionService($this->pdo),
            $this->auth->sessionWhenLeaving(...),
            new GatedApproval($identity),
            function (int $profileId): bool {
                $this->welcomed[] = $profileId;

                return true;
            },
        );
    }

    protected function tearDown(): void
    {
        $_COOKIE = [];
        RoleChecker::clearCache();
    }

    public function testLeavingLetsGoOfEverythingThereAndNothingElsewhere(): void
    {
        $held = [];
        foreach ([$this->northwind, $this->orbit] as $tenantId) {
            $held[$tenantId] = $this->giveWork($tenantId, $this->lina);
        }

        $preview = $this->data($this->api->preview($this->as($this->lina, 'GET'), $this->in($this->northwind)));
        self::assertSame(['is_owner' => false, 'blocked' => null, 'conversations' => 1, 'bookings' => 1, 'agents' => 1], $preview);

        $left = $this->data($this->api->leave($this->as($this->lina), $this->in($this->northwind)));
        self::assertSame(['moved_to' => null, 'signed_out' => false, 'welcome' => false], $left);

        self::assertSame(0, $this->rowsOfLina('memberships', $this->northwind));
        self::assertNull($this->value('SELECT assigned_profile_id FROM conversations WHERE id = ?', $held[$this->northwind]['open']));
        // Closed work keeps who did it.
        self::assertSame($this->lina, (int) $this->value('SELECT assigned_profile_id FROM conversations WHERE id = ?', $held[$this->northwind]['closed']));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM chat_members WHERE removed_at IS NULL AND tenant_id = ?', $this->northwind));
        // Coming back isn't barred: nobody took them out.
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM chat_members WHERE removed_by_profile_id IS NOT NULL AND tenant_id = ?', $this->northwind));
        self::assertSame(0, $this->rowsOfLina('calendar_service_staff', $this->northwind));
        self::assertNull($this->value('SELECT feed_token_hash FROM calendar_staff WHERE tenant_id = ?', $this->northwind));
        // The customer's booking is untouched.
        self::assertSame('confirmed', $this->value("SELECT status FROM calendar_bookings WHERE starts_at > '2090-01-01 00:00:00' AND tenant_id = ?", $this->northwind));
        self::assertNotNull($this->value('SELECT revoked_at FROM agent_assignments WHERE tenant_id = ?', $this->northwind));

        // Orbit is as it was.
        self::assertSame(1, $this->rowsOfLina('memberships', $this->orbit));
        self::assertSame(1, $this->rowsOfLina('calendar_service_staff', $this->orbit));
        self::assertSame($this->lina, (int) $this->value('SELECT assigned_profile_id FROM conversations WHERE id = ?', $held[$this->orbit]['open']));
        self::assertSame(2, (int) $this->value('SELECT COUNT(*) FROM chat_members WHERE removed_at IS NULL AND tenant_id = ?', $this->orbit));
        self::assertNull($this->value('SELECT revoked_at FROM agent_assignments WHERE tenant_id = ?', $this->orbit));

        self::assertSame(0, $this->stillOpen($this->northwind)['invitations'], 'no waiting invitation brings them back');
        self::assertSame(1, $this->stillOpen($this->orbit)['invitations']);

        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM audit_log WHERE action = 'workspace.left' AND tenant_id = ?", $this->northwind));
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM audit_log WHERE action = 'workspace.left' AND tenant_id = ?", $this->orbit));
    }

    public function testSomebodyRemovedLetsGoOfTheSame(): void
    {
        $held = $this->giveWork($this->northwind, $this->lina);
        $this->giveWork($this->orbit, $this->lina);
        \Whity\Core\Tenant\TenantContext::setTenantId($this->northwind);
        $gone = (new \Whity\Api\UsersApiHandler($this->pdo, new HookManager()))
            ->delete($this->as($this->sara, 'DELETE'), ['id' => (string) $this->lina]);
        \Whity\Core\Tenant\TenantContext::reset();

        self::assertSame(200, $gone->getStatusCode(), $gone->getBody());
        self::assertSame(0, $this->rowsOfLina('memberships', $this->northwind));
        self::assertNull($this->value('SELECT assigned_profile_id FROM conversations WHERE id = ?', $held['open']));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM chat_members WHERE removed_at IS NULL AND tenant_id = ?', $this->northwind));
        self::assertNull($this->value('SELECT feed_token_hash FROM calendar_staff WHERE tenant_id = ?', $this->northwind));
        self::assertNotNull($this->value('SELECT revoked_at FROM agent_assignments WHERE tenant_id = ?', $this->northwind));
        self::assertSame(1, $this->rowsOfLina('memberships', $this->orbit));
        self::assertSame(2, (int) $this->value('SELECT COUNT(*) FROM chat_members WHERE removed_at IS NULL AND tenant_id = ?', $this->orbit));
        self::assertSame(['api_keys' => 0, 'feed_keys' => 0, 'mcp_connected_apps' => 0, 'permission_delegations' => 0, 'mcp_tokens' => 0, 'resource_role_assignments' => 0, 'invitations' => 0], $this->stillOpen($this->northwind));
        self::assertSame(['api_keys' => 1, 'feed_keys' => 1, 'mcp_connected_apps' => 1, 'permission_delegations' => 2, 'mcp_tokens' => 1, 'resource_role_assignments' => 1, 'invitations' => 1], $this->stillOpen($this->orbit));
    }

    /** @return array<string, int> what would work again if Lina were added back */
    private function stillOpen(int $tenantId): array
    {
        $out = [];
        foreach (['api_keys', 'feed_keys', 'mcp_connected_apps', 'permission_delegations'] as $table) {
            $out[$table] = (int) $this->value("SELECT COUNT(*) FROM {$table} WHERE revoked_at IS NULL AND tenant_id = ?", $tenantId);
        }
        $out['mcp_tokens'] = (int) $this->value('SELECT COUNT(*) FROM mcp_tokens WHERE jti NOT IN (SELECT jti FROM revoked_tokens) AND tenant_id = ?', $tenantId);
        $out['resource_role_assignments'] = (int) $this->value('SELECT COUNT(*) FROM resource_role_assignments WHERE tenant_id = ?', $tenantId);

        $out['invitations'] = (int) $this->value("SELECT COUNT(*) FROM invitations WHERE status IN ('pending', 'not_sent') AND tenant_id = ?", $tenantId);

        return $out;
    }

    /**
     * Whoever takes somebody out, and through whatever: the link sent before is no way back.
     *
     * @param \Closure(\Closure(): Response, PDO): Response $through
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('waysToRemoveSomebody')]
    public function testAnInvitationSentBeforeIsNoWayBack(\Closure $through): void
    {
        $role = (int) $this->value('SELECT role_id FROM memberships WHERE profile_id = ? LIMIT 1', $this->lina);
        $invitations = new \Whity\Core\Identity\InvitationService($this->pdo, new \Whity\Core\Identity\ProfileProvisioner($this->pdo));
        $token = 'sent-before';
        $this->insert(
            "INSERT INTO invitations (tenant_id, email, role_id, token_hash, status, expires_at, created_at, updated_at) VALUES (?, 'Lina@example.test', ?, ?, 'pending', '2090-01-01 00:00:00', NOW(), NOW())",
            [$this->northwind, $role, hash('sha256', $token)]
        );
        self::assertSame('pending', $this->value('SELECT status FROM invitations WHERE tenant_id = ?', $this->northwind));

        \Whity\Core\Tenant\TenantContext::setTenantId($this->northwind);
        $users = new \Whity\Api\UsersApiHandler($this->pdo, new HookManager());
        $gone = $through(fn (): Response => $users->delete($this->as($this->sara, 'DELETE'), ['id' => (string) $this->lina]), $this->pdo);
        \Whity\Core\Tenant\TenantContext::reset();

        self::assertSame(200, $gone->getStatusCode(), $gone->getBody());
        self::assertSame(\Whity\Core\Identity\InvitationService::ACCEPT_INVALID, $invitations->accept($token, null)['result']);
        self::assertSame(0, $this->rowsOfLina('memberships', $this->northwind));
    }

    /** @return array<string, array{\Closure(\Closure(): Response, PDO): Response}> */
    public static function waysToRemoveSomebody(): array
    {
        return [
            'an administrator, or their API key: the same request' => [static fn (\Closure $remove, PDO $pdo): Response => $remove()],
            'a connected AI app' => [static fn (\Closure $remove, PDO $pdo): Response => \Whity\Mcp\Auth\McpCallerScope::runAs((object) ['profile_id' => 1], $remove)],
            'inside a change that saves more at once' => [static function (\Closure $remove, PDO $pdo): Response {
                $pdo->beginTransaction();
                $answer = $remove();
                $pdo->commit();

                return $answer;
            }],
        ];
    }

    /** What is said to one person about their own place reaches them also when they aren't in the workspace (any more). */
    public function testSomebodyWhoLeftIsStillToldWhatBecameOfTheirOffer(): void
    {
        $mailer = new class () implements \Whity\Core\Mail\Mailer {
            /** @var list<string> */
            public array $to = [];

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                $this->to[] = $toEmail;
            }
        };
        $settings = new \Whity\Core\Settings\SettingsService(new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo), new \Whity\Core\Settings\TenantSettingsRepository($this->pdo));
        $notifier = new \Whity\Core\Tenant\OwnershipNotifier(
            new NotificationDispatcher(new NotificationRepository($this->pdo), CoreTransports::make(), new QueueService(new JobRepository($this->pdo)), emailGate: new \Whity\Core\Mail\EmailGate($settings, $this->pdo)),
            new \Whity\Core\Mail\BrandedEmailSender($mailer, new \Whity\Core\Mail\EmailLayout(), $settings),
            new \Whity\Core\Identity\ProfileEmailRepository($this->pdo),
            new FrontendUrls(['FRONTEND_URL' => 'https://app.example.test']),
        );
        $notifier->accepted([
            'id' => 1, 'kind' => WorkspaceOwnership::KIND_TRANSFER, 'tenant_id' => $this->northwind, 'tenant_name' => 'Northwind',
            'from_profile_id' => $this->omar, 'from_name' => 'Omar Nasser', 'to_profile_id' => $this->sara, 'to_name' => 'Sara Haddad',
        ], true);

        self::assertSame(['sara@northwind.example', 'omar@orbit.example'], $mailer->to, 'Omar is not in Northwind');
    }

    public function testTheAdminsAreToldWhatNeedsSomebody(): void
    {
        $this->giveWork($this->northwind, $this->lina);
        $this->data($this->api->leave($this->as($this->lina), $this->in($this->northwind)));

        $stmt = $this->pdo->prepare('SELECT recipient_profile_id, subject, body FROM notifications WHERE type = ?');
        $stmt->execute([LeavingNotifier::TYPE]);
        $told = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $told);
        self::assertSame($this->sara, (int) $told[0]['recipient_profile_id']);
        self::assertSame('Lina Odeh left Northwind', $told[0]['subject']);
        self::assertStringContainsString('Upcoming bookings still under their name: 1', (string) $told[0]['body']);
    }

    public function testACustomerLeavesQuietly(): void
    {
        $customer = $this->profile('Huda Salem', 'huda@example.test');
        $this->join($customer, $this->northwind, 'user', 'customer');

        $this->data($this->api->leave($this->as($customer), $this->in($this->northwind)));

        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM memberships WHERE profile_id = ?', $customer));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM notifications WHERE type = ?', LeavingNotifier::TYPE));
    }

    public function testTheLastOwnerStays(): void
    {
        self::assertSame('last_owner', $this->data($this->api->preview($this->as($this->sara, 'GET'), $this->in($this->northwind)))['blocked']);
        $this->assertRefused(409, 'last_owner', $this->api->identityCheck($this->as($this->sara), $this->in($this->northwind)));
        $this->assertRefused(409, 'last_owner', $this->api->leave($this->as($this->sara, body: ['code' => self::GOOD_CODE]), $this->in($this->northwind)));

        // Even past the page's own check: the service looks again under the lock.
        try {
            $this->leaving->leave($this->northwind, $this->sara);
            self::fail('The last owner left.');
        } catch (OwnershipException $e) {
            self::assertSame(OwnershipException::LAST_OWNER, $e->reason);
        }
        self::assertTrue($this->ownership->owners()->isOwner($this->northwind, $this->sara));
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM memberships WHERE tenant_id = ' . $this->northwind . ' AND profile_id = ?', $this->sara));
        // Where she only works, she may go.
        $this->data($this->api->leave($this->as($this->sara), $this->in($this->orbit)));
    }

    public function testACoOwnerConfirmsAndStepsDownFirst(): void
    {
        $this->ownership->owners()->add($this->northwind, $this->lina, $this->sara);
        $offer = $this->ownership->offer($this->northwind, $this->lina, $this->joined('Rami Issa', $this->northwind), WorkspaceOwnership::KIND_CO_OWNER);

        self::assertSame(200, $this->api->identityCheck($this->as($this->lina), $this->in($this->northwind))->getStatusCode());
        foreach ([[], ['code' => '000000']] as $body) {
            self::assertSame(403, $this->api->leave($this->as($this->lina, body: $body), $this->in($this->northwind))->getStatusCode());
            self::assertTrue($this->ownership->owners()->isOwner($this->northwind, $this->lina));
        }

        $this->data($this->api->leave($this->as($this->lina, body: ['code' => self::GOOD_CODE]), $this->in($this->northwind)));

        self::assertFalse($this->ownership->owners()->isOwner($this->northwind, $this->lina));
        self::assertSame('void', $this->value('SELECT status FROM workspace_ownership_offers WHERE id = ?', (int) $offer['id']));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM audit_log WHERE action = 'workspace.owner_removed' AND tenant_id = ?", $this->northwind));
    }

    public function testTheOnlyAdminOfAWorkspaceNobodyOwnsStays(): void
    {
        $sunrise = $this->tenant('Sunrise');
        $this->join($this->omar, $sunrise, 'admin');
        $this->join($this->lina, $sunrise, 'user');

        $this->assertRefused(409, 'last_admin', $this->api->leave($this->as($this->omar), $this->in($sunrise)));
        $this->data($this->api->leave($this->as($this->lina), $this->in($sunrise)));
        $this->join($this->sara, $sunrise, 'admin');
        $this->data($this->api->leave($this->as($this->omar), $this->in($sunrise)));
    }

    public function testAWorkspaceThatIsNotYoursLooksLikeNoneAtAll(): void
    {
        $suspended = $this->profile('Nour Aziz', 'nour@example.test');
        $this->join($suspended, $this->northwind, 'user', status: 'suspended');

        foreach ([[$this->omar, $this->northwind], [$suspended, $this->northwind], [$this->omar, 999999]] as [$who, $where]) {
            foreach (['preview', 'identityCheck', 'leave'] as $action) {
                $this->assertRefused(404, 'not_found', $this->api->{$action}($this->as($who), $this->in($where)));
            }
        }
        self::assertSame('suspended', $this->value('SELECT status FROM memberships WHERE profile_id = ?', $suspended));
    }

    public function testLeavingTheWorkspaceYouAreInMovesTheBrowserOn(): void
    {
        $this->signIn($this->lina, $this->northwind, 'here');
        $this->session($this->lina, $this->northwind, 'phone');
        $this->session($this->lina, $this->orbit, 'other');

        $left = $this->data($this->api->leave($this->as($this->lina), $this->in($this->northwind)));

        self::assertSame(['moved_to' => $this->orbit, 'signed_out' => false, 'welcome' => false], $left);
        // The browser's session is Orbit's now; the phone's ended; Orbit's own is untouched.
        $live = $this->pdo->prepare('SELECT tenant_id FROM sessions WHERE profile_id = ? AND revoked_at IS NULL');
        $live->execute([$this->lina]);
        self::assertSame([$this->orbit, $this->orbit], array_map('intval', $live->fetchAll(PDO::FETCH_COLUMN)));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM revoked_tokens WHERE jti = ?", 'refresh-phone'));
        self::assertSame([], $this->welcomed);
    }

    public function testLeavingTheOnlyWorkspaceSignsOut(): void
    {
        $rami = $this->joined('Rami Issa', $this->northwind);
        $this->signIn($rami, $this->northwind, 'here');

        $left = $this->data($this->api->leave($this->as($rami), $this->in($this->northwind)));

        self::assertSame(['moved_to' => null, 'signed_out' => true, 'welcome' => true], $left);
        self::assertSame([$rami], $this->welcomed);
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM sessions WHERE revoked_at IS NULL AND profile_id = ?', $rami));
    }

    public function testAnAppWithItsOwnTokensSwitchesFirst(): void
    {
        $token = $this->token($this->lina, $this->northwind);
        $request = $this->as($this->lina, headers: ['Authorization' => 'Bearer ' . $token]);

        $this->assertRefused(409, 'switch_first', $this->api->leave($request, $this->in($this->northwind)));
        self::assertSame(1, $this->rowsOfLina('memberships', $this->northwind));
        // From another workspace nothing needs to move.
        self::assertFalse($this->auth->sessionWhenLeaving($request, $this->orbit)->isHere);
        self::assertNull((new LeavingSession())->moveOn());
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /**
     * Something of everything they can hold: an open and a closed conversation,
     * a chat with an agent working for them, a booking to come, one past.
     *
     * @return array{open: int, closed: int}
     */
    private function giveWork(int $tenantId, int $profileId): array
    {
        $open = $this->conversation($tenantId, 'open', $profileId);
        $closed = $this->conversation($tenantId, 'closed', $profileId);

        $agent = $this->insert("INSERT INTO agents (tenant_id, slug, name) VALUES (?, 'helper', 'Helper')", [$tenantId]);
        $this->insert('INSERT INTO agent_assignments (tenant_id, agent_id, profile_id) VALUES (?, ?, ?)', [$tenantId, $agent, $profileId]);
        $chat = $this->conversation($tenantId, 'open', null, 'team');
        $this->insert('INSERT INTO chat_members (tenant_id, conversation_id, profile_id, joined_at) VALUES (?, ?, ?, NOW())', [$tenantId, $chat, $profileId]);
        $this->insert(
            "INSERT INTO chat_members (tenant_id, conversation_id, agent_id, works_for_profile_id, reads, joined_at) VALUES (?, ?, ?, ?, 'now', NOW())",
            [$tenantId, $chat, $agent, $profileId]
        );

        $this->insert('INSERT INTO calendar_staff (tenant_id, profile_id, feed_token_hash) VALUES (?, ?, ?)', [$tenantId, $profileId, hash('sha256', 'feed-' . $tenantId)]);
        $service = $this->insert("INSERT INTO calendar_services (tenant_id, name, duration_minutes) VALUES (?, '{\"en\":\"Cut\"}', 30)", [$tenantId]);
        $this->insert('INSERT INTO calendar_service_staff (tenant_id, service_id, profile_id) VALUES (?, ?, ?)', [$tenantId, $service, $profileId]);
        foreach (['2090-05-01', '2020-05-01'] as $day) {
            $this->insert(
                "INSERT INTO calendar_bookings (tenant_id, service_id, profile_id, customer_name, starts_at, ends_at, blocks_from, blocks_until, status, source)
                 VALUES (?, ?, ?, 'Huda', ?, ?, ?, ?, 'confirmed', 'public')",
                [$tenantId, $service, $profileId, "$day 09:00:00", "$day 09:30:00", "$day 09:00:00", "$day 09:30:00"]
            );
        }

        $this->insert("INSERT INTO api_keys (tenant_id, profile_id, name, key_hash, prefix, scopes) VALUES (?, ?, 'Key', ?, 'wk', '*')", [$tenantId, $profileId, hash('sha256', 'api-' . $tenantId)]);
        $this->insert("INSERT INTO feed_keys (tenant_id, profile_id, name, key_hash, prefix) VALUES (?, ?, 'Feed', ?, 'wf')", [$tenantId, $profileId, hash('sha256', 'key-' . $tenantId)]);
        $this->insert("INSERT INTO mcp_connected_apps (tenant_id, profile_id, app_key, name, kind) VALUES (?, ?, 'helper', 'Helper', 'oauth')", [$tenantId, $profileId]);
        $this->insert("INSERT INTO mcp_tokens (jti, profile_id, tenant_id, name, expires_at) VALUES (?, ?, ?, 'Token', '2090-01-01 00:00:00')", ['token-' . $tenantId, $profileId, $tenantId]);
        foreach ([[$this->omar, $profileId], [$profileId, $this->omar]] as [$from, $to]) {
            $this->insert("INSERT INTO permission_delegations (tenant_id, grantor_profile_id, grantee_type, grantee_id, permission) VALUES (?, ?, 'profile', ?, 'contacts:read')", [$tenantId, $from, $to]);
        }
        $role = (int) $this->value('SELECT role_id FROM memberships WHERE tenant_id = ? LIMIT 1', $tenantId);
        $this->insert("INSERT INTO resource_role_assignments (tenant_id, resource_type, resource_id, role_id, profile_id) VALUES (?, 'document', 1, ?, ?)", [$tenantId, $role, $profileId]);

        $this->insert(
            "INSERT INTO invitations (tenant_id, email, role_id, token_hash, status, expires_at, created_at, updated_at)
             SELECT ?, email, ?, ?, 'pending', '2090-01-01 00:00:00', NOW(), NOW() FROM profile_emails WHERE profile_id = ?",
            [$tenantId, $role, hash('sha256', 'invited-' . $tenantId), $profileId]
        );

        return ['open' => $open, 'closed' => $closed];
    }

    private function conversation(int $tenantId, string $status, ?int $assigned, string $kind = 'customer'): int
    {
        return $this->insert(
            "INSERT INTO conversations (tenant_id, kind, channel, contact_address, status, assigned_profile_id, last_message_at, created_at, updated_at)
             VALUES (?, ?, 'webchat', ?, ?, ?, NOW(), NOW(), NOW())",
            [$tenantId, $kind, uniqid('c', true), $status, $assigned]
        );
    }

    /** @param list<mixed> $values */
    private function insert(string $sql, array $values): int
    {
        $this->pdo->prepare($sql)->execute($values);

        return (int) $this->pdo->lastInsertId();
    }

    /** How many rows of Lina's a table holds in a workspace. */
    private function rowsOfLina(string $table, int $tenantId): int
    {
        return (int) $this->value("SELECT COUNT(*) FROM {$table} WHERE profile_id = {$this->lina} AND tenant_id = ?", $tenantId);
    }

    private function value(string $sql, int|string $param): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$param]);

        return $stmt->fetchColumn();
    }

    private function token(int $profileId, int $tenantId): string
    {
        return $this->jwt->create([
            'profile_id' => $profileId,
            'active_tenant_id' => $tenantId,
            'email' => 'someone@example.test',
            'role' => 'user',
            'token_epoch' => 0,
        ], 900, 'access');
    }

    /** This browser: a cookie, and the session it belongs to. */
    private function signIn(int $profileId, int $tenantId, string $name): void
    {
        $token = $this->token($profileId, $tenantId);
        $_COOKIE['access_token'] = $token;
        $claims = $this->jwt->parse($token);
        self::assertIsArray($claims);
        $this->session($profileId, $tenantId, $name, (string) $claims['jti']);
    }

    private function session(int $profileId, int $tenantId, string $name, ?string $accessJti = null): void
    {
        (new SessionService($this->pdo))->start(
            $profileId,
            $tenantId,
            $accessJti ?? 'access-' . $name,
            'refresh-' . $name,
            date('Y-m-d H:i:s', time() + 86400),
            'Test',
            null,
            'family-' . $name,
            0
        );
    }

    /** @return array<string, string> */
    private function in(int $tenantId): array
    {
        return [WorkspaceFromPath::PARAM => (string) $tenantId];
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function as(int $profileId, string $method = 'POST', array $body = [], array $headers = []): Request
    {
        $request = new Request($method, '/api/v1/me/workspaces', $headers + ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertIsArray($body['data'] ?? null);

        return $body['data'];
    }

    private function assertRefused(int $status, string $code, Response $response): void
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame($code, $body['details']['code'] ?? null);
    }

    private function tenant(string $name): int
    {
        return $this->insert('INSERT INTO tenants (name, slug) VALUES (?, ?)', [$name, strtolower($name)]);
    }

    private function joined(string $name, int $tenantId): int
    {
        $id = $this->profile($name, strtolower(str_replace(' ', '.', $name)) . '@example.test');
        $this->join($id, $tenantId, 'user');

        return $id;
    }

    private function join(int $profileId, int $tenantId, string $role, string $kind = 'member', string $status = 'active'): void
    {
        $roleId = (int) $this->value('SELECT id FROM roles WHERE tenant_id IS NULL AND name = ?', $role);
        $this->pdo->prepare(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, kind, created_at)
             VALUES (?, ?, ?, NULL, true, ?, ?, NOW())'
        )->execute([$profileId, $tenantId, $roleId, $status, $kind]);
        RoleChecker::clearCache();
    }

    private function profile(string $name, string $email): int
    {
        $id = $this->insert(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES (?, '', false, NULL, 0, 0, 'active', NOW(), NOW())",
            [$name]
        );
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())')
            ->execute([$id, $email]);

        return $id;
    }
}
