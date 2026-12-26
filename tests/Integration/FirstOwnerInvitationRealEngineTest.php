<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InvitationAcceptHandler;
use Whity\Auth\RoleChecker;
use Whity\Cli\Commands\FirstOwnerInvitation;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Identity\InvitationMailer;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\OwnershipNotifier;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Database\Database;
use Whity\Sdk\Hooks\Events;

/**
 * Handing a new workspace to its first owner (WHIT-2100): only from the setup
 * command, only while nobody owns it, once, for seven days, and the link never
 * leaves the email.
 */
final class FirstOwnerInvitationRealEngineTest extends TestCase
{
    private const T = 40;
    private const OTHER = 41;

    private PDO $pdo;
    /** @var \ArrayObject<int, array{to: string, text: string}> */
    private \ArrayObject $sent;
    private bool $mailBroken = false;
    /** @var list<array{string, array<string, mixed>}> */
    private array $events = [];
    private InvitationService $service;
    private FirstOwnerInvitation $command;

    protected function setUp(): void
    {
        AuditContext::reset();
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (40, 'Example Bakery', 'example-bakery'), (41, 'Example Cafe', 'example-cafe')");
        $this->sent = new \ArrayObject();
        $hooks = new HookManager();
        foreach ([Events::WORKSPACE_OWNER_ADDED, 'user.membership.added'] as $event) {
            $hooks->listen($event, function (array $payload) use ($event): array {
                $this->events[] = [$event, $payload];

                return $payload;
            });
        }
        // What the accept page's route uses.
        $this->service = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo), $hooks);
        $this->service->useOwnership(new WorkspaceOwnership($this->pdo, new AuditLogger($this->pdo), $hooks, $this->notifier()));
        $this->command = new FirstOwnerInvitation($this->pdo, $this->mailer());
    }

    protected function tearDown(): void
    {
        AuditContext::reset();
    }

    public function testANewPersonAcceptsWithTheirOwnPasswordAndOwnsTheWorkspace(): void
    {
        [$code, $said] = $this->invite('example-bakery', 'Sara@Example.com');
        self::assertSame(0, $code, $said);
        self::assertStringContainsString('Waiting: sara@example.com', $said);
        $token = $this->tokenInMail();
        self::assertStringNotContainsString($token, $said);
        self::assertSame('sara@example.com', $this->sent[0]['to'] ?? null);

        $preview = $this->service->preview($token);
        self::assertNotNull($preview);
        self::assertTrue($preview['makes_owner']);
        self::assertTrue($preview['requires_password']);
        self::assertNull($preview['inviter_name'], 'nobody in the workspace invited them');

        $done = $this->service->accept($token, password_hash('a long enough one', PASSWORD_BCRYPT), 'en', 'Sara Example');
        self::assertSame(InvitationService::ACCEPT_JOINED, $done['result']);
        $owners = (new WorkspaceOwners($this->pdo))->list(self::T);
        self::assertSame([['Sara Example', 'sara@example.com', null]], array_map(static fn (array $o): array => [$o['display_name'], $o['email'], $o['added_by_profile_id']], $owners));
        self::assertSame([['admin', 'member', 'active']], $this->places((int) $done['profile_id'], self::T));
        self::assertSame([
            [Events::WORKSPACE_OWNER_ADDED, ['tenant_id' => self::T, 'profile_id' => $done['profile_id'], 'added_by' => null, 'offer_id' => null]],
        ], array_values(array_filter($this->events, static fn (array $e): bool => $e[0] === Events::WORKSPACE_OWNER_ADDED)));

        [, $status] = $this->asked('40');
        self::assertStringStartsWith('Accepted on ', $status);
        self::assertStringContainsString('sara@example.com', $status);
    }

    public function testSomebodyWithAnAccountKeepsTheirPassword(): void
    {
        $sara = $this->person('Sara Example', 'sara@example.com');
        $this->invite('40', 'sara@example.com');
        $token = $this->tokenInMail();
        self::assertFalse($this->service->preview($token)['requires_password'] ?? null);

        $done = $this->service->accept($token, 'ignored');
        self::assertSame($sara, $done['profile_id']);
        self::assertTrue((new WorkspaceOwners($this->pdo))->isOwner(self::T, $sara));
        self::assertSame('kept', $this->one('SELECT password_hash FROM profiles WHERE id = ' . $sara));
    }

    /** @return iterable<string, array{string, string}> */
    public static function placesHeldBefore(): iterable
    {
        yield 'a member' => ['member', 'active'];
        yield 'a customer' => ['customer', 'active'];
        yield 'a place kept for them' => ['member', 'invited'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('placesHeldBefore')]
    public function testSomebodyAlreadyHereBecomesOwnerAndAdministrator(string $kind, string $status): void
    {
        $sara = $this->person('Sara Example', 'sara@example.com');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at)
            VALUES ({$sara}, 40, (SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL), '{$status}', '{$kind}', NOW())");
        self::assertSame(0, $this->invite('40', 'sara@example.com')[0]);

        $this->service->accept($this->tokenInMail(), null);
        self::assertTrue((new WorkspaceOwners($this->pdo))->isOwner(self::T, $sara));
        self::assertSame([['admin', 'member', 'active']], $this->places($sara, self::T));
    }

    /** What they saw as a customer is their own, and stays that; the rest comes with the owner's place alone. */
    public function testACustomerWhoBecomesTheOwnerHoldsNoPlaceAsOneAnyMore(): void
    {
        $sara = $this->person('Sara Example', 'sara@example.com');
        $this->place($sara, 'user', 'customer');
        $this->place($sara, 'user', 'customer', primary: false);
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, email, profile_id, created_at, updated_at) VALUES
            (40, 'Sara at home', 'sara@example.com', {$sara}, NOW(), NOW()), (40, 'Sara at work', 'sara@example.com', NULL, NOW(), NOW())");
        $roles = new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), new PermissionRegistry());
        self::assertFalse($roles->hasPermissionForProfile($sara, 'users:read', self::T));
        RoleChecker::clearCache();

        $this->invite('40', 'sara@example.com');
        $this->service->accept($this->tokenInMail(), null);

        $places = $this->places($sara, self::T);
        self::assertSame(['member'], array_values(array_unique(array_column($places, 1))), 'no place as a customer is left beside it');
        self::assertContains('admin', array_column($places, 0));
        self::assertTrue($roles->hasPermissionForProfile($sara, 'users:read', self::T), 'no longer held to what a customer may do');
        self::assertSame((string) $sara, $this->one("SELECT profile_id FROM contacts WHERE name = 'Sara at home'"), 'the link they had stays');
        self::assertSame('', $this->one("SELECT profile_id FROM contacts WHERE name = 'Sara at work'"), 'and their address links nothing more');
    }

    public function testThoseWhoRunItAreToldWhoTheOwnerIsNow(): void
    {
        $omar = $this->person('Omar Example', 'omar@example.com');
        $lina = $this->person('Lina Example', 'lina@example.com');
        $gone = $this->person('Gone Example', 'gone@example.com');
        $user = $this->person('User Example', 'user@example.com');
        $client = $this->person('Client Example', 'client@example.com');
        $elsewhere = $this->person('Else Example', 'else@example.com');
        $this->place($omar, 'admin');
        $this->place($lina, 'admin');
        $this->place($gone, 'admin', status: 'suspended');
        $this->place($user, 'user');
        $this->place($client, 'admin', 'customer');
        $this->place($elsewhere, 'admin', tenant: self::OTHER);
        $this->invite('40', 'sara@example.com');
        $token = $this->tokenInMail();
        self::assertSame('0', $this->one('SELECT COUNT(*) FROM notifications'));
        $this->sent->exchangeArray([]);

        $this->service->accept($token, 'hash', 'en', 'Sara Example');

        $stmt = $this->pdo->query('SELECT recipient_profile_id, subject, body FROM notifications WHERE tenant_id = 40 ORDER BY recipient_profile_id');
        self::assertNotFalse($stmt);
        $told = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([$omar, $lina], array_map('intval', array_column($told, 'recipient_profile_id')));
        self::assertSame('Sara Example now owns Example Bakery', $told[0]['subject']);
        self::assertStringContainsString('Example Bakery had no owner. Whoever runs this Whity invited Sara Example', (string) $told[0]['body']);
        self::assertSame(['lina@example.com', 'omar@example.com'], self::sorted(array_column($this->sent->getArrayCopy(), 'to')));
        self::assertStringNotContainsString($token, json_encode([$told, $this->sent->getArrayCopy()], JSON_THROW_ON_ERROR));
    }

    /** A notice that fails takes nothing back. */
    public function testTheOwnerStaysTheOwnerWhenNobodyCouldBeTold(): void
    {
        $this->place($this->person('Omar Example', 'omar@example.com'), 'admin');
        $this->invite('40', 'sara@example.com');
        $token = $this->tokenInMail();
        $this->mailBroken = true;
        self::assertSame(InvitationService::ACCEPT_JOINED, $this->service->accept($token, 'hash')['result']);
        self::assertTrue((new WorkspaceOwners($this->pdo))->hasOwners(self::T));
    }

    public function testSomebodySuspendedIsNotLetInByIt(): void
    {
        $sara = $this->person('Sara Example', 'sara@example.com');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
            VALUES ({$sara}, 40, (SELECT id FROM roles WHERE name = 'admin' AND tenant_id IS NULL), 'suspended', NOW())");
        $this->invite('40', 'sara@example.com');

        self::assertSame(InvitationService::ACCEPT_SUSPENDED, $this->service->accept($this->tokenInMail(), null)['result']);
        self::assertFalse((new WorkspaceOwners($this->pdo))->hasOwners(self::T));
    }

    /** Nobody could sign in as such an owner, and no other could be invited. */
    public function testAnAccountThatIsSwitchedOffDoesNotBecomeTheOwner(): void
    {
        $sara = $this->person('Sara Example', 'sara@example.com');
        $this->invite('40', 'sara@example.com');
        $token = $this->tokenInMail();
        self::assertNotNull($this->service->preview($token));
        self::assertNull($this->service->accountOff($token));

        $this->pdo->exec("UPDATE profiles SET status = 'inactive' WHERE id = {$sara}");
        self::assertSame(InvitationService::ACCEPT_ACCOUNT_OFF, $this->service->accept($token, 'hash')['result']);
        self::assertFalse((new WorkspaceOwners($this->pdo))->hasOwners(self::T));
        self::assertSame([], $this->places($sara, self::T));
        self::assertSame('pending', $this->one('SELECT status FROM invitations WHERE ownership IS NOT NULL'));

        // Opening the link and accepting say the same, and both are in the workspace's log.
        $handler = new InvitationAcceptHandler($this->service, new ArraySharedStore(), new AuditLogger($this->pdo));
        foreach ([
            $handler->preview(new Request('GET', '/api/v1/invitations/accept?token=' . $token)),
            $handler->accept(new Request('POST', '/api/v1/invitations/accept', [], json_encode(['token' => $token], JSON_THROW_ON_ERROR))),
        ] as $answer) {
            self::assertSame(409, $answer->getStatusCode());
            self::assertStringContainsString('account_off', $answer->getBody());
            self::assertStringContainsString('switch it on, then open the same link again', $answer->getBody());
        }
        self::assertSame('2', $this->one("SELECT COUNT(*) FROM audit_log WHERE tenant_id = 40 AND target_id = {$sara} AND action = '" . WorkspaceOwnership::AUDIT_FIRST_REFUSED . "'"));

        self::assertStringContainsString('switched off', $this->asked('40')[1]);
        self::assertTrue(json_decode($this->asked('40', '--json')[1], true)['account_off']);

        $this->pdo->exec("UPDATE profiles SET status = 'active' WHERE id = {$sara}");
        self::assertStringNotContainsString('switched off', $this->asked('40')[1]);
        self::assertSame(InvitationService::ACCEPT_JOINED, $this->service->accept($token, null)['result']);
        self::assertTrue((new WorkspaceOwners($this->pdo))->isOwner(self::T, $sara));
    }

    public function testItWorksOnceAndForSevenDays(): void
    {
        $this->invite('40', 'sara@example.com');
        $token = $this->tokenInMail();
        $until = strtotime($this->one('SELECT expires_at FROM invitations WHERE ownership IS NOT NULL') . ' UTC');
        self::assertEqualsWithDelta(time() + 7 * 86400, $until, 60);

        $this->pdo->exec("UPDATE invitations SET expires_at = '2020-01-01 00:00:00'");
        self::assertNull($this->service->preview($token));
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->service->accept($token, 'hash')['result']);
        self::assertStringContainsString('Ended: it was not accepted in time.', $this->asked('40')[1]);

        $this->invite('40', 'sara@example.com');
        $again = $this->tokenInMail();
        self::assertSame(InvitationService::ACCEPT_JOINED, $this->service->accept($again, 'hash')['result']);
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->service->accept($again, 'hash')['result']);
        self::assertSame(InvitationService::LINK_USED, $this->service->whyNot($again));
    }

    public function testANewOneEndsTheOldOneWhoeverItWentTo(): void
    {
        $this->invite('40', 'sara@example.com');
        $first = $this->tokenInMail();
        [, $said] = $this->invite('40', 'omar@example.com');
        self::assertStringContainsString('The earlier invitation no longer works.', $said);
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->service->accept($first, 'hash')['result']);
        self::assertSame(InvitationService::LINK_REPLACED, $this->service->whyNot($first));
        self::assertSame(InvitationService::ACCEPT_JOINED, $this->service->accept($this->tokenInMail(), 'hash')['result']);
        self::assertSame('omar@example.com', (new WorkspaceOwners($this->pdo))->list(self::T)[0]['email']);
    }

    public function testNoneForAWorkspaceThatHasAnOwner(): void
    {
        (new WorkspaceOwners($this->pdo))->add(self::T, $this->person('Omar Example', 'omar@example.com'), null);
        [$code, $said] = $this->invite('40', 'sara@example.com');
        self::assertSame(1, $code);
        self::assertStringContainsString('already has an owner', $said);
        self::assertCount(0, $this->sent);
        self::assertSame('0', $this->one('SELECT COUNT(*) FROM invitations'));
    }

    public function testTheLinkEndsWhenSomebodyElseBecameOwnerMeanwhile(): void
    {
        $this->invite('40', 'sara@example.com');
        $token = $this->tokenInMail();
        (new WorkspaceOwners($this->pdo))->add(self::T, $this->person('Omar Example', 'omar@example.com'), null);

        self::assertNull($this->service->preview($token));
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->service->accept($token, 'hash')['result']);
        self::assertSame(InvitationService::LINK_CLOSED, $this->service->whyNot($token));
        self::assertSame('0', $this->one("SELECT COUNT(*) FROM profile_emails WHERE email = 'sara@example.com'"), 'and no account is made for it');
        self::assertStringContainsString('something newer took its place', $this->asked('40')[1]);
    }

    public function testTheWebCanCancelItButNeverSendsItAgain(): void
    {
        $this->invite('40', 'sara@example.com');
        $row = $this->service->listForTenant(self::T)[0];
        self::assertTrue($row['makes_owner']);
        self::assertNull($this->service->resend($row['id'], self::T), 'a resend may show the link to whoever asked for it');
        self::assertNull($this->service->openStaffInvitation($row['id'], self::T), 'nor may its address be changed there');
        self::assertSame([], $this->service->waitingFor($this->person('Sara Example', 'sara@example.com')), 'only the emailed link makes an owner');
        self::assertTrue($this->service->revoke($row['id'], self::T));
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->service->accept($this->tokenInMail(), 'hash')['result']);
        self::assertStringContainsString('Ended: it was cancelled', $this->asked('40')[1]);
    }

    public function testAnOrdinaryInvitationNeverMakesAnOwner(): void
    {
        $admin = (int) $this->one("SELECT id FROM roles WHERE name = 'admin' AND tenant_id IS NULL");
        $made = $this->service->invite(self::T, 'omar@example.com', $admin);
        self::assertSame(InvitationService::ACCEPT_JOINED, $this->service->accept($made['token'], 'hash')['result']);
        self::assertFalse((new WorkspaceOwners($this->pdo))->hasOwners(self::T));
    }

    public function testOneToHandOverIsRefusedUntilThatIsBuilt(): void
    {
        $this->invite('40', 'sara@example.com');
        $this->pdo->exec("UPDATE invitations SET ownership = 'transfer'");
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->service->accept($this->tokenInMail(), 'hash')['result']);
    }

    public function testWithoutItsServiceTheInvitationIsRefusedAndNotTurnedIntoAnOrdinaryOne(): void
    {
        $this->invite('40', 'sara@example.com');
        $plain = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo));
        self::assertSame(InvitationService::ACCEPT_INVALID, $plain->accept($this->tokenInMail(), 'hash')['result']);
        self::assertSame('0', $this->one('SELECT COUNT(*) FROM memberships WHERE tenant_id = 40'));
    }

    public function testAnEmailThatFailsLeavesNoOpenLinkAndSaysNothingOfIt(): void
    {
        $this->mailBroken = true;
        [$code, $said] = $this->invite('40', 'sara@example.com', '--json');
        self::assertSame(1, $code);
        $answer = json_decode($said, true);
        self::assertSame('mail_failed', $answer['error']);
        self::assertStringNotContainsString('token', $said);
        self::assertSame('revoked', $this->one('SELECT status FROM invitations'));
    }

    public function testNothingStartsWhenTheEmailCouldNotGoAtAll(): void
    {
        $this->invite('40', 'sara@example.com');
        $token = $this->tokenInMail();
        $this->command = new FirstOwnerInvitation($this->pdo, null);
        [$code, $said] = $this->invite('40', 'omar@example.com');
        self::assertSame(1, $code);
        self::assertStringContainsString('Nothing sent.', $said);
        self::assertNotNull($this->service->preview($token), 'the earlier one still works');
    }

    public function testBothStepsAreInTheWorkspacesOwnActivityLogWithoutLinkOrAddress(): void
    {
        $this->invite('40', 'sara@example.com');
        $token = $this->tokenInMail();
        $done = $this->service->accept($token, 'hash');
        $rows = $this->pdo->query("SELECT action, tenant_id, actor_user_id, target_id, metadata FROM audit_log WHERE action LIKE 'workspace.owner%' ORDER BY id");
        self::assertNotFalse($rows);
        $rows = $rows->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([WorkspaceOwnership::AUDIT_FIRST_INVITED, WorkspaceOwnership::AUDIT_OWNER_ADDED], array_column($rows, 'action'));
        self::assertSame([self::T, self::T], array_map('intval', array_column($rows, 'tenant_id')));
        self::assertNull($rows[0]['actor_user_id'], 'a shell names no person');
        self::assertSame($done['profile_id'], (int) $rows[1]['actor_user_id']);
        $all = json_encode($rows, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($token, $all);
        self::assertStringNotContainsString('sara@', $all);
    }

    public function testTheCommandSaysWhatIsWrong(): void
    {
        self::assertStringContainsString('Usage:', $this->invite('40')[1]);
        self::assertStringContainsString('no such workspace', $this->invite('nowhere', 'sara@example.com')[1]);
        self::assertStringContainsString('no such workspace', $this->invite('0', 'sara@example.com')[1], 'never the System workspace');
        self::assertStringContainsString('not an email address', $this->invite('40', 'sara')[1]);
        self::assertStringContainsString('Nobody was invited yet', $this->asked('example-cafe')[1]);
        $this->pdo->exec("UPDATE tenants SET lifecycle = 'closing', deletion_purge_at = '2099-01-01 00:00:00' WHERE id = 40");
        self::assertStringContainsString('not open', $this->invite('40', 'sara@example.com')[1]);
        self::assertCount(0, $this->sent);
    }

    public function testTheOneWaitingIsTheWorkspacesOwn(): void
    {
        $this->invite('40', 'sara@example.com');
        $this->invite('41', 'sara@example.com');
        self::assertSame('waiting', json_decode($this->asked('40', '--json')[1], true)['state']);
        self::assertSame('waiting', json_decode($this->asked('41', '--json')[1], true)['state']);
        $this->service->accept($this->tokenInMail(), 'hash');
        self::assertFalse((new WorkspaceOwners($this->pdo))->hasOwners(self::T));
        self::assertTrue((new WorkspaceOwners($this->pdo))->hasOwners(self::OTHER));
    }

    public function testTheMigrationGoesBackWithoutLeavingAnAdministratorsLinkBehind(): void
    {
        require_once dirname(__DIR__, 2) . '/database/migrations/510_add_invitation_ownership.php';
        $this->invite('40', 'sara@example.com');
        $db = \Whity\Database\Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400);
        $db->forceConnect();
        \Database\Migrations\AddInvitationOwnership::down($db);
        self::assertSame('revoked', $this->one('SELECT status FROM invitations'));
        \Database\Migrations\AddInvitationOwnership::up($db);
        \Database\Migrations\AddInvitationOwnership::up($db);
        self::assertSame(0, $this->invite('40', 'sara@example.com')[0]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function mailer(): InvitationMailer
    {
        return new InvitationMailer($this->sender(), 'https://bakery.example/accept-invitation', $this->pdo);
    }

    private function sender(): BrandedEmailSender
    {
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $transport = new class ($this->sent, fn (): bool => $this->mailBroken) implements Mailer {
            /** @param \ArrayObject<int, array{to: string, text: string}> $sent */
            public function __construct(private readonly \ArrayObject $sent, private readonly \Closure $broken)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                if (($this->broken)()) {
                    throw new \RuntimeException('refused: ' . $textBody);
                }
                $this->sent->append(['to' => $toEmail, 'text' => $textBody]);
            }
        };

        return new BrandedEmailSender($transport, new EmailLayout(), $settings);
    }

    private function tokenInMail(): string
    {
        $last = $this->sent[count($this->sent) - 1] ?? null;
        self::assertNotNull($last);
        self::assertSame(1, preg_match('/token=([A-Za-z0-9_-]+)/', $last['text'], $m));

        return $m[1] ?? '';
    }

    /** @return array{int, string} */
    private function invite(string ...$argv): array
    {
        return $this->captured(fn (): int => $this->command->invite(array_values($argv)));
    }

    /** @return array{int, string} */
    private function asked(string ...$argv): array
    {
        return $this->captured(fn (): int => $this->command->status(array_values($argv)));
    }

    /** @return array{int, string} */
    private function captured(\Closure $do): array
    {
        ob_start();
        try {
            $code = $do();
        } finally {
            $out = (string) ob_get_clean();
        }

        return [$code, $out];
    }

    /**
     * @param list<string> $all
     * @return list<string>
     */
    private static function sorted(array $all): array
    {
        sort($all);

        return $all;
    }

    private function notifier(): OwnershipNotifier
    {
        return new OwnershipNotifier(
            new NotificationDispatcher(new NotificationRepository($this->pdo), CoreTransports::make(), new QueueService(new JobRepository($this->pdo))),
            $this->sender(),
            new ProfileEmailRepository($this->pdo),
            new FrontendUrls(['FRONTEND_URL' => 'https://app.example.test']),
        );
    }

    private function place(int $profileId, string $role, string $kind = 'member', string $status = 'active', int $tenant = self::T, bool $primary = true): void
    {
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, is_primary, created_at)
            VALUES (?, ?, (SELECT id FROM roles WHERE name = ? AND tenant_id IS NULL), ?, ?, ?, NOW())")->execute([$profileId, $tenant, $role, $status, $kind, $primary ? 1 : 0]);
    }

    private function person(string $name, string $email): int
    {
        $this->pdo->prepare("INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (?, 'kept', false, 0, 0, NOW(), NOW())")->execute([$name]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at) VALUES (?, ?, true, true, 'link', NOW())")->execute([$id, $email]);

        return $id;
    }

    /** @return list<array{string, string, string}> */
    private function places(int $profileId, int $tenantId): array
    {
        $stmt = $this->pdo->prepare('SELECT r.name, m.kind, m.status FROM memberships m JOIN roles r ON r.id = m.role_id WHERE m.profile_id = ? AND m.tenant_id = ?');
        $stmt->execute([$profileId, $tenantId]);

        return array_values(array_map(
            static fn (array $row): array => [(string) $row['name'], (string) $row['kind'], (string) $row['status']],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    private function one(string $sql): string
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (string) $stmt->fetchColumn();
    }
}
