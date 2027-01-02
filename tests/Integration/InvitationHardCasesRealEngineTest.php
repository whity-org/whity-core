<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InvitationAcceptHandler;
use Whity\Api\InvitationsApiHandler;
use Whity\Api\RolesApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\InvitationMailer;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Seat\SeatService;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Http\Response;

/**
 * What goes wrong between inviting somebody and their being in (WHIT-2025):
 * every way ends in an answer the page has its own words for, and nothing is
 * half done.
 */
final class InvitationHardCasesRealEngineTest extends TestCase
{
    private const HERE = 1;
    private const OWNER = 10;
    private const SECOND = 11;
    private const NURSE = 200;
    private const PASSWORD = 'a-long-enough-password';

    private PDO $pdo;
    private InvitationService $service;
    private InvitationsApiHandler $invitations;
    private InvitationAcceptHandler $page;
    private SettingsService $settings;
    /** @var Mailer&object{sent: list<array{to: string, body: string}>} */
    private Mailer $mailer;
    private bool $mailRefused = false;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (200, 'nurse', '', 1, NOW())");
        foreach ([self::OWNER => 'Owner', self::SECOND => 'Second'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$id}, '{$name}', 'x', false, 0, 0, NOW(), NOW())");
            $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at) VALUES ({$id}, '" . strtolower($name) . "@example.test', true, true, 'link', NOW())");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$id}, 1, 1, 'active', NOW())");
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $database = Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400);
        $database->forceConnect();
        $roles = new RoleChecker($database, $registry);
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setGlobal(SettingsRegistry::MAIL_EVENT_INVITATION, 'true');
        $this->mailer = new class (fn (): bool => $this->mailRefused) implements Mailer {
            /** @var list<array{to: string, body: string}> */
            public array $sent = [];

            /** @param \Closure(): bool $refused */
            public function __construct(private readonly \Closure $refused) {}

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                if (($this->refused)()) {
                    throw new \RuntimeException('550 no such mailbox');
                }
                $this->sent[] = ['to' => $toEmail, 'body' => $textBody];
            }
        };
        $audit = new AuditLogger($this->pdo, new NullLogger());
        $this->service = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo));
        $this->service->useRoles($roles);
        $this->invitations = new InvitationsApiHandler(
            $this->pdo,
            $this->service,
            $roles,
            $audit,
            new ArraySharedStore(),
            $this->settings,
            new InvitationMailer(new BrandedEmailSender($this->mailer, new EmailLayout(), $this->settings), 'https://app.test/accept-invitation', $this->pdo, $this->settings)
        );
        $this->page = new InvitationAcceptHandler($this->service, new ArraySharedStore(), $audit);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    // ── the same person twice ────────────────────────────────────────────────

    public function testInvitedAgainInCapitalsIsTheSamePersonAndTheOldLinkSaysWhereToLook(): void
    {
        $this->invited('sara@example.test');
        $first = $this->link();
        $this->invited('  SARA@Example.TEST ');

        self::assertSame([404, 'invitation_replaced'], $this->answer($this->open($first)));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM invitations WHERE status = 'pending'"));
        self::assertSame(200, $this->accept($this->link())->getStatusCode());
        self::assertSame([400, 'invitation_replaced'], $this->answer($this->accept($first)));
        self::assertSame([409, 'already_member'], $this->answer($this->invite('Sara@EXAMPLE.test')));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM profile_emails WHERE LOWER(email) = 'sara@example.test'"));
    }

    /** WHIT-2341: a customer is made staff, not invited, and the answer names that step with the role. */
    public function testACustomerHereIsToldApartWithTheStepThatMakesThemStaff(): void
    {
        $id = $this->customer('sara@example.test');
        $next = ['operation' => 'post_api_users_id_make_staff', 'arguments' => ['id' => $id, 'role_id' => self::NURSE]];

        foreach ([$this->invite('Sara@Example.test', self::NURSE), $this->askedFirst('Sara@Example.test', self::NURSE)] as $answer) {
            self::assertNotNull($answer);
            self::assertSame([409, 'already_customer'], $this->answer($answer));
            self::assertSame(['customer', $next], [$this->answer($answer, 'kind')[1], $this->answer($answer, 'next')[1]]);
        }
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM invitations'));
        self::assertSame([], $this->mailer->sent);
    }

    /** Who is a customer here is told to nobody who may not see the people here. */
    public function testWhoMayNotSeePeopleHearsTheSameForACustomerAsForStaff(): void
    {
        $this->customer('sara@example.test');
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (201, 'inviter', '', 1, NOW())");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT 201, id FROM permissions WHERE name = 'users:write'");
        $this->pdo->exec('UPDATE memberships SET role_id = 201 WHERE profile_id = ' . self::SECOND);
        RoleChecker::clearCache();

        $customer = $this->invite('sara@example.test', self::NURSE, self::SECOND);
        $staff = $this->invite('owner@example.test', self::NURSE, self::SECOND);

        self::assertSame([409, 'already_member'], $this->answer($customer));
        self::assertSame($staff->getBody(), $customer->getBody());
    }

    /** WHIT-2341: what sending would refuse is known before anybody is asked, and knowing it writes nothing. */
    public function testTheCheckBeforeAskingAnswersAsSendingWouldAndWritesNothing(): void
    {
        self::assertNull($this->askedFirst('new@example.test', self::NURSE));
        self::assertSame([0, []], [$this->number('SELECT COUNT(*) FROM invitations'), $this->mailer->sent]);

        $this->invited('waits@example.test');
        self::assertNull($this->askedFirst('waits@example.test'), 'inviting again replaces the one that waits');
        $sent = $this->askedFirst('waits@example.test', null, ['only_new' => true]);
        self::assertNotNull($sent);
        self::assertSame([409, 'already_invited'], $this->answer($sent));

        $staff = $this->askedFirst('owner@example.test');
        $wrong = $this->askedFirst('not an address');
        $role = $this->askedFirst('new@example.test', 9999);
        self::assertNotNull($staff);
        self::assertNotNull($wrong);
        self::assertNotNull($role);
        self::assertSame([409, 'already_member'], $this->answer($staff));
        self::assertSame([422, 'email'], $this->answer($wrong, 'field'));
        self::assertSame([422, 'role_id'], $this->answer($role, 'field'));
    }

    /** A list of 50 an assistant asks about fits, and there is still an end to looking addresses up. */
    public function testAWholeListCanBeAskedAboutButNotWithoutEnd(): void
    {
        for ($i = 0; $i < 150; $i++) {
            self::assertNull($this->askedFirst("person{$i}@example.test"), "address {$i}");
        }
        self::assertSame(429, $this->askedFirst('one-more@example.test')?->getStatusCode());
    }

    /** At most mail services a dot makes another mailbox, so nobody is let in on a guess. */
    public function testADotMakesItSomebodyElse(): void
    {
        $this->invited('sara.h@example.test');
        $dotted = $this->link();
        $this->invited('sarah@example.test');

        self::assertSame(200, $this->open($dotted)->getStatusCode(), 'the other address leaves this one alone');
        self::assertSame(2, $this->number("SELECT COUNT(*) FROM invitations WHERE status = 'pending'"));
        self::assertSame(200, $this->accept($dotted)->getStatusCode());
        self::assertSame(200, $this->accept($this->link())->getStatusCode());
        self::assertSame(4, $this->number('SELECT COUNT(*) FROM memberships WHERE tenant_id = 1'));
    }

    /** Added by hand while the invitation waited: the link still ends well, and changes nothing. */
    public function testSomebodyWhoCameInMeanwhileKeepsTheirRole(): void
    {
        $sara = $this->person('sara@example.test');
        $id = $this->invited('sara@example.test');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$sara}, 1, 200, 'active', NOW())");

        $answer = $this->accept($this->link(), null);
        self::assertSame([200, 'already_member'], [$answer->getStatusCode(), $this->body($answer)['data']['status']]);
        self::assertSame(200, $this->number("SELECT role_id FROM memberships WHERE profile_id = {$sara}"));
        self::assertSame([404, 'invitation_gone'], $this->answer($this->resend($id)));
    }

    // ── a link that ended ────────────────────────────────────────────────────

    public function testUsedTwiceMakesOnePersonAndSaysItWasAccepted(): void
    {
        $id = $this->invited('sara@example.test');
        self::assertSame(200, $this->accept($this->link())->getStatusCode());

        self::assertSame([400, 'invitation_used'], $this->answer($this->accept($this->link(), 'another-long-password')));
        self::assertSame([404, 'invitation_used'], $this->answer($this->open($this->link())));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM memberships m JOIN profile_emails e ON e.profile_id = m.profile_id WHERE e.email = 'sara@example.test'"));
        self::assertTrue(password_verify(self::PASSWORD, $this->text("SELECT password_hash FROM profiles p JOIN profile_emails e ON e.profile_id = p.id WHERE e.email = 'sara@example.test'")), 'the second try changes no password');
        self::assertSame([404, 'invitation_gone'], $this->answer($this->revoke($id)), 'too late to take back');
    }

    public function testTakenBackWhileThePageWasOpen(): void
    {
        $id = $this->invited('sara@example.test');
        self::assertSame(200, $this->open($this->link())->getStatusCode());
        self::assertSame(200, $this->revoke($id)->getStatusCode());

        self::assertSame([400, 'invitation_withdrawn'], $this->answer($this->accept($this->link())));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM profile_emails WHERE email = 'sara@example.test'"), 'no account is left behind');
        self::assertSame([404, 'invitation_gone'], $this->answer($this->revoke($id)));
        self::assertSame([404, 'invitation_gone'], $this->answer($this->resend($id)));
    }

    public function testEndedAndSentAgain(): void
    {
        $id = $this->invited('sara@example.test');
        $old = $this->link();
        $this->pdo->exec("UPDATE invitations SET expires_at = '2020-01-01 00:00:00' WHERE id = {$id}");
        self::assertSame([400, 'invitation_expired'], $this->answer($this->accept($old)));

        self::assertSame(200, $this->resend($id)->getStatusCode());
        self::assertSame(200, $this->accept($this->link())->getStatusCode());
    }

    // ── the role ─────────────────────────────────────────────────────────────

    /** It took the invitation with it, and the person read "this isn't a link we know". */
    public function testARoleSomebodyIsInvitedToIsNotDeletedUnderThem(): void
    {
        $id = $this->invited('sara@example.test', self::NURSE);

        self::assertSame([409, 'role_invited'], $this->answer($this->deleteRole()));
        self::assertSame(200, $this->open($this->link())->getStatusCode());
        self::assertSame(200, $this->accept($this->link())->getStatusCode());
        self::assertSame([409, 'role_in_use'], $this->answer($this->deleteRole()));

        $this->pdo->exec('DELETE FROM memberships WHERE role_id = 200');
        self::assertSame(200, $this->deleteRole()->getStatusCode(), 'an answered invitation is in nobody\'s way');
        self::assertSame([422, 'role_id'], $this->answer($this->invite('omar@example.test', self::NURSE), 'field'));
        self::assertGreaterThan(0, $id);
    }

    public function testARoleIsDeletedOnceTheInvitationIsTakenBackOrOver(): void
    {
        $id = $this->invited('sara@example.test', self::NURSE);
        $this->pdo->exec("UPDATE invitations SET expires_at = '2020-01-01 00:00:00' WHERE id = {$id}");
        self::assertSame(200, $this->deleteRole()->getStatusCode());
    }

    public function testARoleRenamedMeanwhileIsReadAsItIsNow(): void
    {
        $this->invited('sara@example.test', self::NURSE);
        $this->pdo->exec("UPDATE roles SET name = 'head nurse' WHERE id = 200");

        self::assertSame('head nurse', $this->body($this->open($this->link()))['data']['role_name']);
        self::assertSame(200, $this->accept($this->link())->getStatusCode());
        self::assertSame(200, $this->number("SELECT m.role_id FROM memberships m JOIN profile_emails e ON e.profile_id = m.profile_id WHERE e.email = 'sara@example.test'"));
    }

    /** A role that came to open visit records: the inviter never held that, so nobody gets it by an old link. */
    public function testARoleThatGainedWhatTheInviterMayNotGiveClosesTheLinkForBoth(): void
    {
        $id = $this->invited('sara@example.test', self::NURSE);
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT 200, id FROM permissions WHERE name = 'calendar:visit_notes'");
        RoleChecker::clearCache();
        $mails = count($this->mailer->sent);

        self::assertSame([404, 'invitation_closed'], $this->answer($this->open($this->link())));
        self::assertSame([400, 'invitation_closed'], $this->answer($this->accept($this->link())));
        self::assertSame([409, 'invitation_closed'], $this->answer($this->resend($id)), 'the owner is not told that a dead link was sent');
        self::assertSame(409, $this->invitations->remind(self::HERE, self::OWNER, $id)->getStatusCode());
        self::assertCount($mails, $this->mailer->sent);
    }

    // ── the inviter ──────────────────────────────────────────────────────────

    /** It was the workspace that invited, not the person: an ordinary role still stands. */
    public function testTheInviterLeftAndTheInvitationStillStands(): void
    {
        $id = $this->invited('sara@example.test', self::NURSE, self::SECOND);
        $this->pdo->exec('DELETE FROM memberships WHERE profile_id = ' . self::SECOND);
        RoleChecker::clearCache();

        self::assertSame(200, $this->open($this->link())->getStatusCode());
        self::assertSame(200, $this->resend($id)->getStatusCode(), 'whoever stayed can send it again');
        self::assertSame(200, $this->accept($this->link())->getStatusCode());
    }

    // ── no place, and no way in ──────────────────────────────────────────────

    public function testAFullWorkspaceKeepsTheLinkForWhenThereIsAPlace(): void
    {
        $this->invited('sara@example.test');
        $places = $this->places(2);

        self::assertSame([409, 'seat_limit'], $this->answer($this->accept($this->link())));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM profile_emails WHERE email = 'sara@example.test'"), 'no account is left behind');
        self::assertSame(200, $this->open($this->link())->getStatusCode());

        $places(3);
        self::assertSame(200, $this->accept($this->link())->getStatusCode(), 'the same link, once there is room');
    }

    /** A smaller plan after inviting two: each was refused because the other was still invited. */
    public function testOneFreePlaceLetsOneOfTwoInvitedPeopleIn(): void
    {
        $this->invited('sara@example.test');
        $sara = $this->link();
        $this->invited('omar@example.test');
        $this->places(3);

        self::assertSame(200, $this->accept($sara)->getStatusCode());
        self::assertSame([409, 'seat_limit'], $this->answer($this->accept($this->link())));
    }

    /** Somebody added by an administrator holds a place, and nothing asks again when they come in. */
    public function testSomebodyAddedWhoHasNotComeInYetHoldsTheLastPlace(): void
    {
        $this->invited('sara@example.test');
        $omar = $this->person('omar@example.test');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$omar}, 1, 200, 'invited', NOW())");
        $places = $this->places(3);

        self::assertSame([409, 'seat_limit'], $this->answer($this->accept($this->link())));
        $this->settings->setGlobal(SettingsRegistry::SEATS_COUNT_INVITED, 'false');
        $places(3);
        self::assertSame(200, $this->accept($this->link())->getStatusCode(), 'where they hold none, it is free');
    }

    /** The email went out, and the person was refused at the door. */
    public function testNobodyWhoseAccessWasStoppedIsInvited(): void
    {
        $sara = $this->person('sara@example.test');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$sara}, 1, 200, 'suspended', NOW())");

        self::assertSame([409, 'suspended'], $this->answer($this->invite('Sara@example.test')));
        self::assertSame([], $this->mailer->sent);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM invitations'));
    }

    public function testARegistrationThatWasTurnedDownIsNotCalledSuspended(): void
    {
        $sara = $this->person('sara@example.test');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, rejected_at, created_at) VALUES ({$sara}, 1, 200, 'suspended', NOW(), NOW())");

        self::assertSame([409, 'turned_down'], $this->answer($this->invite('sara@example.test')));
        self::assertSame([], $this->mailer->sent);
    }

    public function testAccessStoppedAfterTheInvitationIsSaidAndTheLinkIsKept(): void
    {
        $sara = $this->person('sara@example.test');
        $this->invited('sara@example.test');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$sara}, 1, 200, 'suspended', NOW())");
        self::assertSame([409, 'suspended'], $this->answer($this->accept($this->link(), null)));

        $this->pdo->exec("DELETE FROM memberships WHERE profile_id = {$sara}");
        self::assertSame(200, $this->accept($this->link(), null)->getStatusCode());
    }

    // ── the email ────────────────────────────────────────────────────────────

    public function testARefusedEmailIsCorrectedAndOnlyTheRightPersonGetsIn(): void
    {
        $this->mailRefused = true;
        $answer = $this->invite('sara@exmaple.test', self::NURSE);
        self::assertSame([201, 'failed'], [$answer->getStatusCode(), $this->body($answer)['data']['delivery']]);
        $id = (int) $this->body($answer)['data']['id'];
        self::assertSame('failed', $this->text("SELECT email_result FROM invitations WHERE id = {$id}"));

        $this->mailRefused = false;
        $request = $this->request('POST', '/api/invitations', ['email' => 'sara@example.test', 'replaces' => $id]);
        self::assertSame(201, $this->invitations->create($request)->getStatusCode());
        self::assertSame('sara@example.test', $this->mailer->sent[0]['to']);
        self::assertSame([404, 'invitation_gone'], $this->answer($this->resend($id)));
        self::assertSame(200, $this->accept($this->link())->getStatusCode());
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM memberships WHERE role_id = 200"));

        $again = $this->request('POST', '/api/invitations', ['email' => 'else@example.test', 'replaces' => $id]);
        self::assertSame([409, 'invitation_gone'], $this->answer($this->invitations->create($again)), 'corrected once, not twice');
    }

    // ── what they type ───────────────────────────────────────────────────────

    /** The page says these in the reader's language, so it needs more than our English sentence. */
    public function testAPasswordOrNameThatIsRefusedHasACode(): void
    {
        $this->invited('sara@example.test');
        self::assertSame([422, 'password_short'], $this->answer($this->accept($this->link(), 'short')));
        self::assertSame([422, 'password_long'], $this->answer($this->accept($this->link(), str_repeat('س', 40))));
        self::assertSame([422, 'name'], $this->answer($this->accept($this->link(), self::PASSWORD, '…'), 'field'));
        self::assertSame(200, $this->accept($this->link())->getStatusCode());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function invite(string $email, ?int $role = null, int $by = self::OWNER): Response
    {
        return $this->invitations->create($this->request('POST', '/api/invitations', ['email' => $email] + ($role === null ? [] : ['role_id' => $role]), $by));
    }

    /** @param array<string, mixed> $more */
    private function askedFirst(string $email, ?int $role = null, array $more = []): ?Response
    {
        return $this->invitations->refusal($this->request('POST', '/api/invitations', ['email' => $email] + ($role === null ? [] : ['role_id' => $role]) + $more));
    }

    /** Somebody who joined by themselves through the workspace's own page. */
    private function customer(string $email): int
    {
        $id = $this->person($email);
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, 2, 'active', 'customer', NOW())");

        return $id;
    }

    private function invited(string $email, ?int $role = null, int $by = self::OWNER): int
    {
        $answer = $this->invite($email, $role, $by);
        self::assertSame(201, $answer->getStatusCode(), $answer->getBody());

        return (int) $this->body($answer)['data']['id'];
    }

    private function resend(int $id): Response
    {
        return $this->invitations->resend($this->request('POST', "/api/invitations/{$id}/resend"), ['id' => $id]);
    }

    private function revoke(int $id): Response
    {
        return $this->invitations->revoke($this->request('DELETE', "/api/invitations/{$id}"), ['id' => $id]);
    }

    private function deleteRole(): Response
    {
        return (new RolesApiHandler($this->pdo, new HookManager()))->delete($this->request('DELETE', '/api/roles/200'), ['id' => '200']);
    }

    /** @return \Closure(int): void to change how many there are */
    private function places(int $max): \Closure
    {
        $entitlements = new \Whity\Core\Entitlement\EntitlementService(new \Whity\Core\Entitlement\TenantEntitlementRepository($this->pdo));
        $this->settings->setGlobal(SettingsRegistry::SEATS_ENFORCEMENT, 'block');
        $set = function (int $max) use ($entitlements): void {
            $entitlements->set(self::HERE, 'members.max', (string) $max);
            $this->service->useSeats(new SeatService($this->pdo, $entitlements, $this->settings));
        };
        $set($max);

        return $set;
    }

    private function person(string $email): int
    {
        return (new ProfileProvisioner($this->pdo))->findOrCreate($email, 'x', null, null, ProfileProvisioner::SHOWN_BY_LINK);
    }

    /** The link in the newest email. */
    private function link(): string
    {
        $last = $this->mailer->sent[count($this->mailer->sent) - 1] ?? null;
        self::assertNotNull($last);
        self::assertSame(1, preg_match('/token=([0-9a-f]{64})/', $last['body'], $found));

        return (string) ($found[1] ?? '');
    }

    private function open(string $token): Response
    {
        TenantContext::reset();

        return $this->page->preview(new Request('GET', '/api/invitations/accept?token=' . $token, [ClientIp::HEADER => '203.0.113.7'], ''));
    }

    private function accept(string $token, ?string $password = self::PASSWORD, ?string $name = null): Response
    {
        TenantContext::reset();
        $body = ['token' => $token] + ($password === null ? [] : ['password' => $password]) + ($name === null ? [] : ['name' => $name]);

        return $this->page->accept(new Request('POST', '/api/invitations/accept', ['Content-Type' => 'application/json', ClientIp::HEADER => '203.0.113.7'], (string) json_encode($body)));
    }

    /** @param array<string, mixed> $body */
    private function request(string $method, string $path, array $body = [], int $by = self::OWNER): Request
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::HERE);
        $request = new Request($method, $path, ['Content-Type' => 'application/json'], (string) json_encode($body));
        $request->user = (object) ['profile_id' => $by, 'active_tenant_id' => self::HERE];

        return $request;
    }

    /** @return array{int, mixed} the status, and what the page picks its words by */
    private function answer(Response $response, string $by = 'code'): array
    {
        return [$response->getStatusCode(), $this->body($response)['details'][$by] ?? null];
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body, $response->getBody());

        return $body;
    }

    private function text(string $sql): string
    {
        $rows = $this->pdo->query($sql);
        self::assertNotFalse($rows);

        return (string) $rows->fetchColumn();
    }

    private function number(string $sql): int
    {
        return (int) $this->text($sql);
    }
}
