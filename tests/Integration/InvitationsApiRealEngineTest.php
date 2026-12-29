<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InvitationAcceptHandler;
use Whity\Api\InvitationsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\InvitationMailer;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Http\Response;

/**
 * WHIT-417 (#797 item 3): the invitation HTTP surface on a real engine.
 *
 * Drives the REAL {@see InvitationsApiHandler} and {@see InvitationAcceptHandler}
 * with a real RoleChecker, mailer, throttle, audit logger and settings service
 * against the migration-built schema. What it is here to prove, beyond the
 * happy path:
 *
 *  - the invite response and the invitation list NEVER reveal whether an
 *    address already has an account anywhere on the platform — a tenant
 *    administrator can type any address into that form;
 *  - accepting works end to end for BOTH an unknown address (choose a password)
 *    and an address that already has a profile in another tenant (no password
 *    asked, none applied);
 *  - the accept endpoint answers ONE message for unknown / expired / revoked /
 *    already-used tokens;
 *  - the admin endpoints are tenant-scoped and permission-gated, and both ends
 *    are rate-limited.
 */
final class InvitationsApiRealEngineTest extends TestCase
{
    private const TENANT_A = 1;
    private const TENANT_B = 2;

    private const ADMIN_A = 10;
    private const ADMIN_B = 11;
    private const NOPERM_A = 12;

    private PDO $pdo;
    private InvitationService $service;
    private InvitationsApiHandler $handler;
    private InvitationAcceptHandler $acceptHandler;
    private SettingsService $settings;
    /** @var Mailer&object{sent: list<array{to: string, subject: string, body: string}>} */
    private Mailer $mailer;

    /** A profile that already exists, with a membership in Tenant B only. */
    private int $existingProfileId;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();

        $this->pdo = $this->makeSchema();
        $this->service = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo));
        $this->settings = new SettingsService(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo)
        );
        $this->settings->setGlobal(SettingsRegistry::MAIL_EVENT_INVITATION, 'true');

        $this->mailer = new class implements Mailer {
            /** @var list<array{to: string, subject: string, body: string}> */
            public array $sent = [];

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                $this->sent[] = ['to' => $toEmail, 'subject' => $subject, 'body' => $textBody];
            }
        };

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $roleChecker = new RoleChecker($this->databaseFor($this->pdo), $registry);
        $audit = new AuditLogger($this->pdo, new NullLogger());

        $this->handler = new InvitationsApiHandler(
            $this->pdo,
            $this->service,
            $roleChecker,
            $audit,
            new DatabaseSharedStore($this->pdo),
            $this->settings,
            new InvitationMailer(new \Whity\Core\Mail\BrandedEmailSender($this->mailer, new EmailLayout(), $this->settings), 'https://app.test/accept-invitation', $this->pdo, $this->settings)
        );
        $this->acceptHandler = new InvitationAcceptHandler(
            $this->service,
            new DatabaseSharedStore($this->pdo),
            $audit
        );
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        unset($_GET['token']);
    }

    // ==================== create ====================

    /**
     * #2235: `users:write` lets a person invite, not make admins. The invitation
     * hands its role out on accept, so the inviter must hold every permission
     * the role carries; a role they do hold still goes through.
     */
    public function testInviterCanOnlyGiveARoleTheyHold(): void
    {
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (150, 'hr', '', " . self::TENANT_A . ", datetime('now'))");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at)
            SELECT 150, id, datetime('now') FROM permissions WHERE name IN ('users:read', 'users:write')");
        $this->pdo->exec('UPDATE memberships SET role_id = 150 WHERE profile_id = ' . self::NOPERM_A);
        RoleChecker::clearCache();

        $refused = $this->create(self::TENANT_A, self::NOPERM_A, ['email' => 'mallory@example.test', 'role' => 'admin']);
        self::assertSame(403, $refused->getStatusCode(), $refused->getBody());
        self::assertSame('exceeds_your_access', $this->decode($refused)['details']['reason'] ?? null);
        $sent = $this->pdo->prepare('SELECT COUNT(*) FROM invitations WHERE email = ?');
        $sent->execute(['mallory@example.test']);
        self::assertSame(0, (int) $sent->fetchColumn());

        $allowed = $this->create(self::TENANT_A, self::NOPERM_A, ['email' => 'colleague@example.test', 'role' => 'hr']);
        self::assertSame(201, $allowed->getStatusCode(), $allowed->getBody());
    }


    public function testAdminCanInviteAndTheLinkIsMailed(): void
    {
        $res = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test', 'role' => 'user']);

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        $row = $this->decode($res)['data'];
        self::assertSame('new@example.test', $row['email']);
        self::assertSame('pending', $row['status']);
        self::assertSame('user', $row['role_name']);

        self::assertCount(1, $this->mailer->sent);
        self::assertSame('new@example.test', $this->mailer->sent[0]['to']);
        self::assertStringContainsString('https://app.test/accept-invitation?token=', $this->mailer->sent[0]['body']);
    }

    /** A working mail server: the answer says so and never carries the link. */
    public function testASentInvitationSaysSoAndKeepsTheLinkOutOfTheAnswer(): void
    {
        $res = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test', 'role' => 'user']);
        $row = $this->decode($res)['data'];
        self::assertSame('sent', $row['delivery']);
        self::assertArrayNotHasKey('link', $row);
        self::assertStringNotContainsString($this->tokenFromMail(0), $res->getBody());

        $again = $this->resend(self::TENANT_A, self::ADMIN_A, $row['id']);
        self::assertSame('sent', $this->decode($again)['data']['delivery']);
        self::assertStringNotContainsString($this->tokenFromMail(1), $again->getBody());
    }

    /** Email off, by transport or by the operator's switch: a link that works, and never in the list. */
    public function testWithEmailOffTheAnswerCarriesAWorkingLink(): void
    {
        $handler = $this->handlerWith(new \Whity\Core\Mail\LazyMailer(static fn (): Mailer => new \Whity\Core\Mail\NullMailer()));
        $row = $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test', 'role' => 'user'], $handler))['data'];
        self::assertSame('off', $row['delivery']);
        $first = $this->tokenFromLink($row['link']);
        self::assertSame(200, $this->preview($first)->getStatusCode());

        $this->settings->setGlobal(SettingsRegistry::MAIL_EVENT_INVITATION, 'false');
        $again = $this->decode($this->resend(self::TENANT_A, self::ADMIN_A, $row['id']))['data'];
        self::assertSame('off', $again['delivery']);
        self::assertCount(0, $this->mailer->sent);
        self::assertSame(404, $this->preview($first)->getStatusCode());
        self::assertSame(200, $this->preview($this->tokenFromLink($again['link']))->getStatusCode());

        foreach ($this->service->listForTenant(self::TENANT_A) as $listed) {
            self::assertArrayNotHasKey('link', $listed);
        }
    }

    /** A refusing mail server: saved, reported, and no link. */
    public function testAFailedSendIsReportedWithoutTheLink(): void
    {
        $handler = $this->handlerWith(new class implements Mailer {
            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                throw new \RuntimeException('535 refused');
            }
        });
        $res = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test', 'role' => 'user'], $handler);
        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        $row = $this->decode($res)['data'];
        self::assertSame('failed', $row['delivery']);
        self::assertSame('pending', $row['status']);
        self::assertArrayNotHasKey('link', $row);
    }

    private function tokenFromLink(string $link): string
    {
        self::assertStringStartsWith('https://app.test/accept-invitation?token=', $link);

        return urldecode(substr($link, strlen('https://app.test/accept-invitation?token=')));
    }

    private function handlerWith(Mailer $mailer): InvitationsApiHandler
    {
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();

        return new InvitationsApiHandler(
            $this->pdo,
            $this->service,
            new RoleChecker($this->databaseFor($this->pdo), $registry),
            new AuditLogger($this->pdo, new NullLogger()),
            new DatabaseSharedStore($this->pdo),
            $this->settings,
            new InvitationMailer(new \Whity\Core\Mail\BrandedEmailSender($mailer, new EmailLayout(), $this->settings), 'https://app.test/accept-invitation', $this->pdo, $this->settings)
        );
    }

    /** WHIT-1156: at the plan's staff limit, `block` refuses with a plain way forward, `warn` sends and says so. */
    public function testThePlansStaffLimitIsAskedBeforeInviting(): void
    {
        $entitlements = new \Whity\Core\Entitlement\EntitlementService(new \Whity\Core\Entitlement\TenantEntitlementRepository($this->pdo));
        $entitlements->set(self::TENANT_A, 'members.max', '1');
        $this->handler->useSeats(new \Whity\Core\Seat\SeatService($this->pdo, $entitlements, $this->settings));

        $this->settings->setGlobal(SettingsRegistry::SEATS_ENFORCEMENT, 'warn');
        $warned = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'second@example.test', 'role' => 'user']);
        self::assertSame(201, $warned->getStatusCode(), $warned->getBody());
        self::assertStringContainsString('larger plan on Billing', (string) ($this->decode($warned)['data']['seats']['message'] ?? ''));

        $this->settings->setGlobal(SettingsRegistry::SEATS_ENFORCEMENT, 'block');
        $blocked = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'third@example.test', 'role' => 'user']);
        self::assertSame(409, $blocked->getStatusCode());
        self::assertStringContainsString('move the workspace to a larger plan on Billing', $blocked->getBody());
        self::assertStringContainsString('seat_limit', $blocked->getBody());
    }

    /** WHIT-2018: `$max` places on the plan, and no more than that. */
    private function onlyPlacesFor(int $max): void
    {
        $entitlements = new \Whity\Core\Entitlement\EntitlementService(new \Whity\Core\Entitlement\TenantEntitlementRepository($this->pdo));
        $entitlements->set(self::TENANT_A, 'members.max', (string) $max);
        $this->handler->useSeats(new \Whity\Core\Seat\SeatService($this->pdo, $entitlements, $this->settings));
        $this->settings->setGlobal(SettingsRegistry::SEATS_ENFORCEMENT, 'block');
    }

    private function memberAddress(): string
    {
        $this->pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())'
        )->execute([self::ADMIN_A, 'here@example.test']);

        return 'here@example.test';
    }

    private function placesUsed(): int
    {
        return (int) $this->decode($this->list(self::TENANT_A, self::ADMIN_A))['places']['used'];
    }

    private function runOut(int $id): void
    {
        $this->pdo->prepare("UPDATE invitations SET expires_at = '2020-01-01 00:00:00' WHERE id = ?")->execute([$id]);
    }

    public function testTheListSaysHowManyPlacesAreUsed(): void
    {
        self::assertNull($this->decode($this->list(self::TENANT_A, self::ADMIN_A))['places'], 'nothing is limited here');
        $this->onlyPlacesFor(9);
        $before = $this->placesUsed();
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'one@example.test', 'role' => 'user']);
        self::assertSame(['limit' => 9, 'used' => $before + 1], $this->decode($this->list(self::TENANT_A, self::ADMIN_A))['places']);
    }

    public function testInvitingAgainSomebodyWhoHoldsAPlaceIsAllowedAtTheLimit(): void
    {
        $this->onlyPlacesFor(99);
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'sara@example.test', 'role' => 'user']);
        $this->onlyPlacesFor($this->placesUsed());

        self::assertSame(409, $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test', 'role' => 'user'])->getStatusCode());
        $again = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'Sara@example.test', 'role' => 'user']);
        self::assertSame(201, $again->getStatusCode(), $again->getBody());
        $member = $this->memberAddress();
        $here = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => $member, 'role' => 'user']);
        self::assertSame('already_member', $this->decode($here)['details']['code'] ?? null, 'the true reason, not the limit');
    }

    public function testAnExpiredInvitationIsSentAgainOnlyWhenThereIsAPlace(): void
    {
        $this->onlyPlacesFor(99);
        $id = (int) $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'late@example.test', 'role' => 'user']))['data']['id'];
        $this->onlyPlacesFor($this->placesUsed());
        self::assertSame(200, $this->resend(self::TENANT_A, self::ADMIN_A, $id)->getStatusCode(), 'a waiting one holds its place');

        $this->runOut($id);
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'took-it@example.test', 'role' => 'user']);
        $sent = count($this->mailer->sent);
        $full = $this->resend(self::TENANT_A, self::ADMIN_A, $id);
        self::assertSame([409, 'seat_limit'], [$full->getStatusCode(), $this->decode($full)['details']['code'] ?? null]);
        self::assertCount($sent, $this->mailer->sent);

        $this->onlyPlacesFor(99);
        $again = $this->resend(self::TENANT_A, self::ADMIN_A, $id);
        self::assertSame([200, 'pending'], [$again->getStatusCode(), $this->decode($again)['data']['status']]);
    }

    public function testAWrongAddressIsCorrectedWithTheRoleAndTheNameKept(): void
    {
        $this->onlyPlacesFor(99);
        $wrong = $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'sara@gmial.example', 'name' => 'Sara', 'role' => 'admin', 'note' => 'Read three exams']))['data'];
        $this->onlyPlacesFor($this->placesUsed());

        $right = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'sara@gmail.example', 'replaces' => $wrong['id']]);
        self::assertSame(201, $right->getStatusCode(), $right->getBody());
        self::assertSame($wrong['role_id'], $this->decode($right)['data']['role_id']);
        $status = $this->ask('SELECT email, status FROM invitations ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(['sara@gmial.example' => 'revoked', 'sara@gmail.example' => 'pending'], $status);
        $kept = (string) $this->ask("SELECT annotations FROM invitations WHERE email = 'sara@gmail.example'")->fetchColumn();
        self::assertStringContainsString('Sara', $kept);
        self::assertStringContainsString('Read three exams', $kept);

        $oldLink = $this->preview($this->tokenFromMail(0));
        self::assertSame([404, 'invitation_withdrawn'], [$oldLink->getStatusCode(), $this->decode($oldLink)['details']['code'] ?? null]);
        self::assertStringNotContainsString('gmail', $oldLink->getBody(), 'the right address is nobody else\'s to see');

        $gone = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'x@example.test', 'replaces' => $wrong['id']]);
        self::assertSame([409, 'invitation_gone'], [$gone->getStatusCode(), $this->decode($gone)['details']['code'] ?? null]);
    }

    public function testANoteIsPlainWordsOrIsRefused(): void
    {
        foreach (['See example.com', str_repeat('a', 301), ['x']] as $note) {
            $refused = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'note@example.test', 'role' => 'user', 'note' => $note]);
            self::assertSame([422, 'note'], [$refused->getStatusCode(), $this->decode($refused)['details']['field'] ?? null]);
        }
        self::assertSame([], $this->mailer->sent);
        self::assertSame(201, $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'note@example.test', 'role' => 'user', 'note' => '  '])->getStatusCode());
    }

    public function testARefusedCorrectionLeavesTheOldInvitationAsItWas(): void
    {
        $id = (int) $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'sara@gmial.example', 'role' => 'user']))['data']['id'];
        $member = $this->memberAddress();
        self::assertSame(409, $this->create(self::TENANT_A, self::ADMIN_A, ['email' => $member, 'replaces' => $id])->getStatusCode());
        self::assertSame('pending', $this->ask('SELECT status FROM invitations WHERE id = ' . $id)->fetchColumn());

        $elsewhere = $this->create(self::TENANT_B, self::ADMIN_B, ['email' => 'x@example.test', 'replaces' => $id]);
        self::assertSame(409, $elsewhere->getStatusCode(), 'another workspace cannot touch it');
        self::assertSame('pending', $this->ask('SELECT status FROM invitations WHERE id = ' . $id)->fetchColumn());
    }

    /** WHIT-2019: what is known HERE about each address, before anything is sent. */
    private function check(int $tenantId, int $actorId, mixed $emails): Response
    {
        return $this->handler->check($this->req($tenantId, $actorId, 'POST', '/api/invitations/check', ['emails' => $emails]));
    }

    public function testAListIsCheckedBeforeAnythingIsSent(): void
    {
        $this->onlyPlacesFor(9);
        $here = $this->memberAddress();
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'waits@example.test', 'role' => 'user']);
        $ranOut = (int) $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'late@example.test', 'role' => 'user']))['data']['id'];
        $this->runOut($ranOut);
        $sent = count($this->mailer->sent);

        $answer = $this->check(self::TENANT_A, self::ADMIN_A, ['Waits@example.test', $here, 'late@example.test', 'bob@elsewhere.example', 'ghost@example.test']);
        self::assertSame(200, $answer->getStatusCode(), $answer->getBody());
        $data = $this->decode($answer)['data'];
        self::assertSame(
            ['waits@example.test' => 'invited', $here => 'member', 'late@example.test' => 'new', 'bob@elsewhere.example' => 'new', 'ghost@example.test' => 'new'],
            array_column($data['people'], 'state', 'email'),
            'an account in another workspace looks like nobody'
        );
        self::assertSame([9, true], [$data['places']['limit'], $data['places']['blocks']]);
        self::assertCount($sent, $this->mailer->sent);
    }

    public function testAListEmailsNobodyTwice(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'sara@example.test', 'role' => 'user', 'only_new' => true]);
        $sent = count($this->mailer->sent);
        foreach (['sara@example.test', ' SARA@Example.test '] as $again) {
            $answer = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => $again, 'role' => 'user', 'only_new' => true]);
            self::assertSame([409, 'already_invited'], [$answer->getStatusCode(), $this->decode($answer)['details']['code'] ?? null]);
            self::assertSame('invited', $this->decode($this->check(self::TENANT_A, self::ADMIN_A, [$again]))['data']['people'][0]['state']);
        }
        self::assertCount($sent, $this->mailer->sent);
        self::assertNotSame(404, $this->preview($this->tokenFromMail($sent - 1))->getStatusCode(), 'the first link still works');
    }

    public function testCheckingListsHasALimitAndKeepsNoAddress(): void
    {
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(200, $this->check(self::TENANT_A, self::ADMIN_A, ['secret-person@example.test'])->getStatusCode());
        }
        self::assertSame(429, $this->check(self::TENANT_A, self::ADMIN_A, ['secret-person@example.test'])->getStatusCode());
        $kept = json_encode([
            $this->ask('SELECT * FROM shared_store')->fetchAll(PDO::FETCH_ASSOC),
            $this->ask('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC),
            $this->ask('SELECT * FROM invitations')->fetchAll(PDO::FETCH_ASSOC),
        ]);
        self::assertStringNotContainsString('secret-person', (string) $kept);
    }

    public function testAListIsAtMostFiftyAddresses(): void
    {
        $many = array_map(static fn (int $n): string => "p{$n}@example.test", range(1, 51));
        self::assertSame(422, $this->check(self::TENANT_A, self::ADMIN_A, $many)->getStatusCode());
        self::assertSame(200, $this->check(self::TENANT_A, self::ADMIN_A, array_slice($many, 1))->getStatusCode());
        foreach (['x@example.test', [], [['a']], null] as $bad) {
            self::assertSame(422, $this->check(self::TENANT_A, self::ADMIN_A, $bad)->getStatusCode());
        }
        self::assertSame(403, $this->check(self::TENANT_A, self::NOPERM_A, ['x@example.test'])->getStatusCode());
    }

    public function testTheInviteResponseIsIdenticalForAKnownAndAnUnknownAddress(): void
    {
        $known = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);
        $unknown = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'ghost@example.test']);

        self::assertSame($known->getStatusCode(), $unknown->getStatusCode());
        self::assertSame(
            array_keys($this->decode($known)['data']),
            array_keys($this->decode($unknown)['data']),
            'The response shape must not tell an administrator which addresses already have accounts.'
        );
        foreach ([$known, $unknown] as $res) {
            self::assertStringNotContainsString('profile_id', $res->getBody());
            self::assertStringNotContainsString('requires_password', $res->getBody());
        }
    }

    public function testTheMailIsIdenticalForAKnownAndAnUnknownAddressExceptForTheLink(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'ghost@example.test']);

        self::assertCount(2, $this->mailer->sent);
        self::assertSame($this->mailer->sent[0]['subject'], $this->mailer->sent[1]['subject']);
        self::assertSame(
            $this->stripToken($this->mailer->sent[0]['body']),
            $this->stripToken($this->mailer->sent[1]['body']),
            'A forwarded invitation must not disclose whether its recipient already had an account.'
        );
    }

    /** WHIT-1786: the person's own language when they chose one here, else the workspace's, with its name in that language. */
    public function testTheMailIsInTheReadersLanguage(): void
    {
        $this->pdo->exec("UPDATE tenants SET name = 'Learnco', name_language = 'en' WHERE id = " . self::TENANT_A);
        (new \Whity\Core\i18n\LocalizedTexts($this->pdo))->replace(self::TENANT_A, 'tenant', self::TENANT_A, ['ar' => 'ليرنكو']);

        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = (SELECT profile_id FROM profile_emails WHERE email = 'bob@elsewhere.example')");
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'ghost@example.test']);
        $this->settings->setTenant(self::TENANT_A, \Whity\Core\Settings\SettingsRegistry::LOCALE, 'ar');
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'other@example.test']);

        self::assertSame(
            ['admin-a invited you to Learnco', 'دعوة من admin-a إلى ليرنكو', 'admin-a invited you to Learnco', 'دعوة من admin-a إلى ليرنكو'],
            array_column($this->mailer->sent, 'subject'),
        );
        self::assertStringContainsString('&lang=ar', $this->mailer->sent[1]['body']);
        self::assertStringContainsString('&lang=en', $this->mailer->sent[2]['body']);
    }

    /** WHIT-2025: who invites, as what, for what and until when, in the workspace's own time. */
    public function testTheMailSaysWhoInvitesAndWhyAndUntilWhen(): void
    {
        $this->pdo->exec("UPDATE profiles SET display_name = 'Lina Example.com' WHERE id = " . self::ADMIN_A);
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (150, 'Reviewer', 'For administrators only', " . self::TENANT_A . ", datetime('now'))");
        $this->settings->setTenant(self::TENANT_A, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $made = $this->service->invite(self::TENANT_A, 'new@example.test', 150, null, self::ADMIN_A, note: 'Give your opinion on two applications.');
        $this->pdo->exec("UPDATE invitations SET expires_at = '2099-12-31 07:24:00' WHERE email = 'new@example.test'");

        $this->mailerFor()->sendInvitation('new@example.test', self::TENANT_A, $made['token'], 7);

        $mail = $this->mailer->sent[0];
        self::assertSame('Lina Example. com invited you to tenant-a', $mail['subject'], 'A name never becomes a link.');
        foreach (['Reviewer', 'Give your opinion on two applications.', '31 December 2099, 10:24', 'choose a new password', '&lang=ar'] as $part) {
            self::assertStringContainsString($part, $mail['body']);
        }
        self::assertStringNotContainsString('For administrators only', $mail['body']);
    }

    /** WHIT-2025: a server where nobody signs in with a password doesn't promise one. */
    public function testTheMailPromisesNoPasswordWhereNobodyUsesOne(): void
    {
        $this->settings->setGlobal(SettingsRegistry::PASSWORD_SIGN_IN, 'false');

        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']);

        self::assertStringNotContainsString('choose a new password', $this->mailer->sent[0]['body']);
        self::assertStringContainsString('You need no new password', $this->mailer->sent[0]['body']);
    }

    /** WHIT-2102: said before they start, and only where everybody here needs it. */
    public function testTheMailNamesTheCodeAppWhereTheWorkspaceAsksForOne(): void
    {
        $this->pdo->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days) VALUES
            (" . self::TENANT_A . ", 'ou', 10, 0), (" . self::TENANT_B . ", 'tenant', NULL, 0)");
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'first@example.test']);
        self::assertStringNotContainsString('code app', $this->mailer->sent[0]['body'], "One unit's rule, or another workspace's, is not theirs.");

        $this->pdo->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days) VALUES (" . self::TENANT_A . ", 'tenant', NULL, 7)");
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'second@example.test']);
        self::assertStringContainsString('you also need a code app on your phone', $this->mailer->sent[1]['body']);

        $this->settings->setTenant(self::TENANT_A, SettingsRegistry::LOCALE, 'ar');
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'third@example.test']);
        self::assertStringContainsString('تطبيق مصادقة على هاتفك', $this->mailer->sent[2]['body']);
    }

    /** WHIT-2102: the rule passes over customers where they sign in with emailed codes, so their email doesn't ask for an app; nor does any while none can be set up. */
    public function testWhoeverIsNotAskedForACodeAppIsNotToldToInstallOne(): void
    {
        $this->pdo->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days) VALUES (" . self::TENANT_A . ", 'tenant', NULL, 0)");
        $mailer = new InvitationMailer(new \Whity\Core\Mail\BrandedEmailSender($this->mailer, new EmailLayout(), $this->settings), 'https://app.test/accept-invitation', $this->pdo, $this->settings);
        $sent = [];
        foreach ([
            [InvitationService::KIND_CUSTOMER, 'true', 'true'],
            [InvitationService::KIND_CUSTOMER, 'false', 'true'],
            [InvitationService::KIND_MEMBER, 'true', 'true'],
            [InvitationService::KIND_MEMBER, 'true', 'false'],
        ] as $i => [$kind, $codes, $passwords]) {
            $this->settings->setGlobal(SettingsRegistry::PASSWORD_SIGN_IN, $passwords);
            $this->settings->setGlobal(SettingsRegistry::EMAIL_CODE_SIGN_IN, $codes);
            $token = $this->service->invite(self::TENANT_A, "person{$i}@example.test", 1)['token'];
            $this->pdo->prepare('UPDATE invitations SET kind = ? WHERE token_hash = ?')->execute([$kind, hash('sha256', $token)]);
            $mailer->sendInvitation("person{$i}@example.test", self::TENANT_A, $token, 7);
            $sent[] = str_contains($this->mailer->sent[$i]['body'], 'code app');
        }
        self::assertSame([false, true, true, false], $sent);
    }

    /** WHIT-2025: sent, then opened when the page says so (the first time counts), and a new link starts over. */
    public function testTheListSaysWhatBecameOfTheEmail(): void
    {
        $id = $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']))['data']['id'];
        $row = fn (): array => $this->decode($this->list(self::TENANT_A, self::ADMIN_A))['data'][0];

        self::assertSame('sent', $row()['email_result']);
        self::assertNotNull($row()['emailed_at']);
        self::assertNull($row()['opened_at']);

        $this->preview($this->tokenFromMail(0));
        self::assertNull($row()['opened_at'], 'A mail filter that only asks for the link is not an opening.');
        self::assertSame(204, $this->opened($this->tokenFromMail(0))->getStatusCode());
        self::assertNotNull($row()['opened_at']);
        $this->pdo->exec("UPDATE invitations SET opened_at = '2026-01-02 03:04:05'");
        $this->opened($this->tokenFromMail(0));
        self::assertStringStartsWith('2026-01-02 03:04:05', $row()['opened_at']);

        $this->resend(self::TENANT_A, self::ADMIN_A, $id);
        self::assertSame('sent', $row()['email_result']);
        self::assertNull($row()['opened_at']);

        $this->settings->setGlobal(SettingsRegistry::MAIL_EVENT_INVITATION, 'false');
        $this->resend(self::TENANT_A, self::ADMIN_A, $id);
        self::assertSame('off', $row()['email_result']);
        self::assertNull($row()['emailed_at']);
    }

    /** WHIT-2025: a used, withdrawn, expired, unknown or empty token gets the answer of a real one, and nothing is written. */
    public function testOnlyAWaitingInvitationNotesThatItWasOpened(): void
    {
        $ids = [];
        foreach (['used', 'withdrawn', 'expired', 'waiting'] as $who) {
            $ids[] = (int) $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => $who . '@example.test']))['data']['id'];
        }
        self::assertSame(200, $this->accept($this->tokenFromMail(0), 'a-long-enough-password')->getStatusCode());
        self::assertSame(200, $this->revoke(self::TENANT_A, self::ADMIN_A, $ids[1])->getStatusCode());
        $this->pdo->exec("UPDATE invitations SET expires_at = '2026-01-02 03:04:05' WHERE email = 'expired@example.test'");
        $rows = fn (): array => $this->ask('SELECT * FROM invitations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $before = $rows();

        $answers = [];
        foreach ([$this->tokenFromMail(0), $this->tokenFromMail(1), $this->tokenFromMail(2), bin2hex(random_bytes(32)), ''] as $token) {
            $answer = $this->opened($token);
            $answers[] = [$answer->getStatusCode(), $answer->getHeaders(), $answer->getBody()];
        }
        self::assertSame($before, $rows());

        $real = $this->opened($this->tokenFromMail(3));
        self::assertNotSame($before, $rows());
        foreach ($answers as $answer) {
            self::assertSame([204, $real->getHeaders(), $real->getBody()], $answer);
        }
    }

    private function opened(string $token): Response
    {
        TenantContext::reset();

        return $this->acceptHandler->opened(new Request('POST', '/api/invitations/opened', [ClientIp::HEADER => '203.0.113.7'], (string) json_encode(['token' => $token])));
    }

    /** WHIT-2025: an email the mail server refused is listed as failed. */
    public function testTheListSaysWhenTheEmailFailed(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test'], $this->handlerWith(new class implements Mailer {
            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                throw new \RuntimeException('refused');
            }
        }));

        $row = $this->decode($this->list(self::TENANT_A, self::ADMIN_A))['data'][0];
        self::assertSame('failed', $row['email_result']);
        self::assertNull($row['emailed_at']);
    }

    private function mailerFor(): InvitationMailer
    {
        return new InvitationMailer(new \Whity\Core\Mail\BrandedEmailSender($this->mailer, new EmailLayout(), $this->settings), 'https://app.test/accept-invitation', $this->pdo, $this->settings);
    }

    public function testInvitingAnActiveMemberIs409(): void
    {
        $this->pdo->exec(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ('
            . $this->existingProfileId . ', ' . self::TENANT_A . ", 2, 'active', NOW())"
        );

        $res = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);

        self::assertSame(409, $res->getStatusCode());
        self::assertSame([], $this->mailer->sent, 'A refused invitation must send nothing.');
    }

    public function testMalformedEmailAndUnknownRoleAndForeignOuAreAllRejected(): void
    {
        self::assertSame(422, $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'not-an-email'])->getStatusCode());
        self::assertSame(422, $this->create(self::TENANT_A, self::ADMIN_A, ['email' => ''])->getStatusCode());
        self::assertSame(
            422,
            $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'a@b.test', 'role' => 'no-such-role'])->getStatusCode()
        );
        // OU 20 belongs to Tenant B.
        self::assertSame(
            422,
            $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'a@b.test', 'ou_id' => 20])->getStatusCode()
        );
    }

    public function testCreateRejectsACallerWithoutUsersWrite(): void
    {
        $res = $this->create(self::TENANT_A, self::NOPERM_A, ['email' => 'new@example.test']);

        self::assertSame(403, $res->getStatusCode());
        self::assertSame([], $this->mailer->sent);
    }

    public function testInvitingIsRateLimitedPerActor(): void
    {
        for ($i = 0; $i < 50; $i++) {
            self::assertSame(
                201,
                $this->create(self::TENANT_A, self::ADMIN_A, ['email' => "flood{$i}@example.test"])->getStatusCode(),
                "invite {$i}"
            );
        }

        $throttled = $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'one-too-many@example.test']);

        self::assertSame(429, $throttled->getStatusCode());
        self::assertArrayHasKey('retry-after', array_change_key_case($throttled->getHeaders()));
    }

    // ==================== list / revoke / resend ====================

    public function testListIsTenantScopedAndCarriesNoAccountExistenceSignal(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);
        $this->create(self::TENANT_B, self::ADMIN_B, ['email' => 'other@example.test']);

        $res = $this->list(self::TENANT_A, self::ADMIN_A);

        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        $rows = $this->decode($res)['data'];
        self::assertCount(1, $rows);
        self::assertSame('bob@elsewhere.example', $rows[0]['email']);
        self::assertArrayNotHasKey('profile_id', $rows[0]);
        self::assertStringNotContainsString('token', $res->getBody());
    }

    public function testListRejectsACallerWithoutUsersRead(): void
    {
        self::assertSame(403, $this->list(self::TENANT_A, self::NOPERM_A)->getStatusCode());
    }

    public function testRevokeIsTenantScoped(): void
    {
        $id = $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']))['data']['id'];

        self::assertSame(404, $this->revoke(self::TENANT_B, self::ADMIN_B, $id)->getStatusCode());
        self::assertSame(200, $this->revoke(self::TENANT_A, self::ADMIN_A, $id)->getStatusCode());
        // Already revoked — the second attempt finds nothing pending.
        self::assertSame(404, $this->revoke(self::TENANT_A, self::ADMIN_A, $id)->getStatusCode());
    }

    public function testResendMailsAFreshLinkAndKillsTheOldOne(): void
    {
        $id = $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']))['data']['id'];
        $firstToken = $this->tokenFromMail(0);

        self::assertSame(200, $this->resend(self::TENANT_A, self::ADMIN_A, $id)->getStatusCode());

        self::assertCount(2, $this->mailer->sent);
        self::assertNotSame($firstToken, $this->tokenFromMail(1));
        self::assertSame(404, $this->preview($firstToken)->getStatusCode());
        self::assertSame(200, $this->preview($this->tokenFromMail(1))->getStatusCode());
    }

    public function testResendIsTenantScoped(): void
    {
        $id = $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']))['data']['id'];

        self::assertSame(404, $this->resend(self::TENANT_B, self::ADMIN_B, $id)->getStatusCode());
    }

    // ==================== preview ====================

    public function testPreviewTellsANewAddressToChooseAPasswordAndAnExistingOneNotTo(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']);
        $newPreview = $this->decode($this->preview($this->tokenFromMail(0)))['data'];

        self::assertTrue($newPreview['requires_password']);
        self::assertSame('tenant-a', $newPreview['tenant_name']);

        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);
        $existingPreview = $this->decode($this->preview($this->tokenFromMail(1)))['data'];

        self::assertFalse($existingPreview['requires_password']);
    }

    public function testPreviewWithoutAValidTokenIs404(): void
    {
        self::assertSame(404, $this->preview('')->getStatusCode());
        self::assertSame(404, $this->preview(bin2hex(random_bytes(32)))->getStatusCode());
    }

    // ==================== accept ====================

    public function testANewAddressAcceptsByChoosingAPassword(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']);

        $res = $this->accept($this->tokenFromMail(0), 'a-long-enough-password');

        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame('joined', $this->decode($res)['data']['status']);
        self::assertSame(
            '1',
            $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = 'new@example.test'")
        );
    }

    /** WHIT-1840: what the server words for them (a card on their Home) is then in Arabic from the first visit. */
    public function testANewAccountStartsInTheLanguageOfTheInvitation(): void
    {
        $this->pdo->exec("DELETE FROM languages WHERE code IN ('ar', 'fr')");
        $this->pdo->exec("INSERT INTO languages (code, name, direction, enabled) VALUES ('ar', 'العربية', 'rtl', true), ('fr', 'Français', 'ltr', false)");
        $languageOf = function (string $email): mixed {
            $stmt = $this->pdo->prepare('SELECT p.language_code FROM profiles p JOIN profile_emails e ON e.profile_id = p.id WHERE e.email = ?');
            $stmt->execute([$email]);

            return $stmt->fetchColumn();
        };
        $join = function (string $email, mixed $language): void {
            $this->create(self::TENANT_A, self::ADMIN_A, ['email' => $email]);
            $res = $this->accept($this->tokenFromMail(count($this->mailer->sent) - 1), 'a-long-enough-password', $language);
            self::assertSame(200, $res->getStatusCode(), $res->getBody());
        };

        $join('arabic@example.test', 'ar');
        self::assertSame('ar', $languageOf('arabic@example.test'));

        // Not on offer, unknown, not a word, or not said: they follow the default.
        foreach (['off@example.test' => 'fr', 'unknown@example.test' => 'xx', 'odd@example.test' => ['ar'], 'none@example.test' => null] as $email => $language) {
            $join($email, $language);
            self::assertNull($languageOf($email), $email);
        }

        // Somebody who had an account keeps what they had, a default included.
        $join('bob@elsewhere.example', 'ar');
        self::assertNull($languageOf('bob@elsewhere.example'));
    }

    public function testANewAddressAcceptingWithNoPasswordIs422AndTheLinkStillWorks(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']);
        $token = $this->tokenFromMail(0);

        self::assertSame(422, $this->accept($token, null)->getStatusCode());
        self::assertSame(200, $this->preview($token)->getStatusCode(), 'The invitation must survive a missing password.');
        self::assertSame(200, $this->accept($token, 'a-long-enough-password')->getStatusCode());
    }

    public function testAnExistingProfileAcceptsWithoutAPasswordAndGainsAMembership(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);

        $res = $this->accept($this->tokenFromMail(0), null);

        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame('joined', $this->decode($res)['data']['status']);
        self::assertSame(
            '2',
            $this->scalar('SELECT COUNT(*) FROM memberships WHERE profile_id = ' . $this->existingProfileId),
            'The person is now in both tenants — one identity, two memberships.'
        );
        self::assertSame(
            '1',
            $this->scalar("SELECT COUNT(*) FROM profiles WHERE display_name = 'Bob'"),
            'Accepting must never mint a second identity for an address that already had one.'
        );
    }

    public function testALinkThatDoesNotWorkSaysWhy(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'used@example.test']);
        $used = $this->tokenFromMail(0);
        $this->accept($used, 'a-long-enough-password');

        $id = $this->decode($this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'revoked@example.test']))['data']['id'];
        $revoked = $this->tokenFromMail(1);
        $this->revoke(self::TENANT_A, self::ADMIN_A, $id);

        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'expired@example.test']);
        $expired = $this->tokenFromMail(2);
        $this->pdo->prepare('UPDATE invitations SET expires_at = :past WHERE token_hash = :hash')
            ->execute([':past' => gmdate('Y-m-d H:i:s', time() - 60), ':hash' => hash('sha256', $expired)]);

        $unknown = bin2hex(random_bytes(32));

        // Only somebody holding a real token learns more than "unknown" (WHIT-1749).
        $links = ['invitation_used' => $used, 'invitation_withdrawn' => $revoked, 'invitation_expired' => $expired, 'invitation_unknown' => $unknown];
        foreach ($links as $code => $token) {
            $accept = $this->accept($token, 'a-long-enough-password');
            self::assertSame([400, $code], [$accept->getStatusCode(), $this->decode($accept)['details']['code'] ?? null]);
            $preview = $this->preview($token);
            self::assertSame([404, $code], [$preview->getStatusCode(), $this->decode($preview)['details']['code'] ?? null]);
        }
    }

    public function testAcceptingIsRateLimitedPerIp(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->accept(bin2hex(random_bytes(32)), 'a-long-enough-password');
        }

        $throttled = $this->accept(bin2hex(random_bytes(32)), 'a-long-enough-password');

        self::assertSame(429, $throttled->getStatusCode());
    }

    public function testAcceptingWithAWeakPasswordIs422AndCreatesNothing(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']);

        $res = $this->accept($this->tokenFromMail(0), 'short');

        self::assertSame(422, $res->getStatusCode());
        self::assertSame(
            '0',
            $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = 'new@example.test'")
        );
    }

    public function testASuspendedInviteeIsRefusedRatherThanReinstated(): void
    {
        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'bob@elsewhere.example']);
        $this->pdo->exec(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ('
            . $this->existingProfileId . ', ' . self::TENANT_A . ", 2, 'suspended', NOW())"
        );

        self::assertSame(409, $this->accept($this->tokenFromMail(0), null)->getStatusCode());
        self::assertSame(
            'suspended',
            $this->scalar(
                'SELECT status FROM memberships WHERE tenant_id = ' . self::TENANT_A
                . ' AND profile_id = ' . $this->existingProfileId
            )
        );
    }

    // ==================== per-tenant TTL ====================

    public function testTheInvitationLifetimeFollowsTheTenantsOwnSetting(): void
    {
        $this->settings->setTenant(self::TENANT_A, SettingsRegistry::INVITATION_TTL_DAYS, '1');

        $this->create(self::TENANT_A, self::ADMIN_A, ['email' => 'new@example.test']);

        $expiresAt = $this->scalar('SELECT expires_at FROM invitations WHERE tenant_id = ' . self::TENANT_A);
        $days = (strtotime($expiresAt) - time()) / 86400;

        self::assertGreaterThan(0.9, $days);
        self::assertLessThan(1.1, $days, 'The tenant override must win over the 7-day default.');
        self::assertStringContainsString('until: ' . gmdate('j F Y, H:i', (int) strtotime($expiresAt)), $this->mailer->sent[0]['body']);
    }

    // ==================== helpers ====================

    /** @param array<string, mixed> $body */
    private function create(int $tenantId, int $actorId, array $body, ?InvitationsApiHandler $handler = null): Response
    {
        return ($handler ?? $this->handler)->create($this->req($tenantId, $actorId, 'POST', '/api/invitations', $body));
    }

    private function list(int $tenantId, int $actorId): Response
    {
        return $this->handler->list($this->req($tenantId, $actorId, 'GET', '/api/invitations'));
    }

    private function revoke(int $tenantId, int $actorId, int $id): Response
    {
        return $this->handler->revoke(
            $this->req($tenantId, $actorId, 'DELETE', '/api/invitations/' . $id),
            ['id' => $id]
        );
    }

    private function resend(int $tenantId, int $actorId, int $id): Response
    {
        return $this->handler->resend(
            $this->req($tenantId, $actorId, 'POST', '/api/invitations/' . $id . '/resend'),
            ['id' => $id]
        );
    }

    private function ask(string $sql): \PDOStatement
    {
        $rows = $this->pdo->query($sql);
        self::assertNotFalse($rows);

        return $rows;
    }

    private function preview(string $token): Response
    {
        TenantContext::reset();
        $request = new Request(
            'GET',
            '/api/invitations/accept?token=' . urlencode($token),
            [ClientIp::HEADER => '203.0.113.7'],
            ''
        );

        return $this->acceptHandler->preview($request);
    }

    private function accept(string $token, ?string $password, mixed $language = null): Response
    {
        TenantContext::reset();
        $body = ['token' => $token];
        if ($password !== null) {
            $body['password'] = $password;
        }
        if ($language !== null) {
            $body['language'] = $language;
        }
        $request = new Request(
            'POST',
            '/api/invitations/accept',
            ['Content-Type' => 'application/json', ClientIp::HEADER => '203.0.113.7'],
            (string) json_encode($body)
        );

        return $this->acceptHandler->accept($request);
    }

    /** @param array<string, mixed>|null $body */
    private function req(int $tenantId, int $actorId, string $method, string $path, ?array $body = null): Request
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);

        $request = new Request(
            $method,
            $path,
            ['Content-Type' => 'application/json'],
            $body !== null ? (string) json_encode($body) : ''
        );
        $request->user = (object) ['profile_id' => $actorId, 'active_tenant_id' => $tenantId];

        return $request;
    }

    /** The raw token out of the nth sent mail — the only place it ever exists. */
    private function tokenFromMail(int $index): string
    {
        self::assertArrayHasKey($index, $this->mailer->sent);
        $matches = [];
        self::assertSame(1, preg_match('/token=([0-9a-f]{64})/', $this->mailer->sent[$index]['body'], $matches));

        return (string) ($matches[1] ?? '');
    }

    /**
     * A single scalar, with the PDO::query() false branch closed off — level-8
     * static analysis will not take `query()->fetchColumn()` on trust.
     */
    private function scalar(string $sql): string
    {
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            self::fail('query failed: ' . $sql);
        }

        return (string) $stmt->fetchColumn();
    }

    private function stripToken(string $body): string
    {
        // Its own address and the minute the link ends are the other things that differ.
        return (string) preg_replace(['/[0-9a-f]{64}/', '/\S+@\S+/', '/\d\d:\d\d/'], ['TOKEN', 'ADDRESS', 'TIME'], $body);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded, $response->getBody());

        return $decoded;
    }

    private function databaseFor(PDO $pdo): Database
    {
        $db = Database::withFactory(static fn (): PDO => $pdo, 86400, 86400);
        $db->forceConnect();

        return $db;
    }

    /**
     * Two tenants, each with an admin-role member (users:read + users:write via
     * the seeded `admin` role) and, in Tenant A, a member holding neither.
     * Bob already exists with a membership in Tenant B ONLY — he is the
     * "someone who already has an account" this feature exists for.
     */
    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make(true);

        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::TENANT_A . ", 'tenant-a', 'tenant-a')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::TENANT_B . ", 'tenant-b', 'tenant-b')");

        $pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (1, 'admin', '', NULL, datetime('now'))");
        $pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (2, 'user', '', NULL, datetime('now'))");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (101, 'no-perm', '', 0, datetime('now'))");

        $pdo->exec("
            INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, description, created_at) VALUES
                (10, " . self::TENANT_A . ", NULL, 'A-Eng', 'a-eng', '', datetime('now')),
                (20, " . self::TENANT_B . ", NULL, 'B-Sales', 'b-sales', '', datetime('now'))
        ");

        $pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
                (" . self::ADMIN_A . ", 'admin-a', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (" . self::ADMIN_B . ", 'admin-b', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (" . self::NOPERM_A . ", 'noperm-a', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ");

        $pdo->exec("
            INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES
                (" . self::ADMIN_A . ", " . self::TENANT_A . ", 1,   'active', datetime('now')),
                (" . self::ADMIN_B . ", " . self::TENANT_B . ", 1,   'active', datetime('now')),
                (" . self::NOPERM_A . ", " . self::TENANT_A . ", 101, 'active', datetime('now'))
        ");

        $pdo->exec(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled,
                two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('Bob', '\$2y\$10\$original', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->existingProfileId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at)
             VALUES (?, ?, true, true, \'link\', NOW())'
        )->execute([$this->existingProfileId, 'bob@elsewhere.example']);
        $pdo->exec(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ('
            . $this->existingProfileId . ', ' . self::TENANT_B . ", 2, 'active', NOW())"
        );

        SchemaFromMigrations::syncSequences($pdo);

        return $pdo;
    }
}
