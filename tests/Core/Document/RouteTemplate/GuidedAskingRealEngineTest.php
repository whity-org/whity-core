<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\NullLogger;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\TwoConnections;
use Whity\Api\GuidedAskingApiHandler;
use Whity\Api\InvitationsApiHandler;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\Opinion\OpinionNotifier;
use Whity\Core\Document\RouteTemplate\GuidedAsking;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Identity\InvitationMailer;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-1863: whom a coordinator can ask, the email that is read before it is
 * sent, and one reminder a day for somebody invited to be asked.
 * On SQLite, and on PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class GuidedAskingRealEngineTest extends TestCase
{
    use TwoConnections;

    private Flow $flow;
    private int $template;
    private GuidedAsking $asking;
    private Mailer $mailer;
    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->template = $this->flow->template([], 'Guided');
        $this->flow->formId = $this->flow->form($this->template, 'guided_form');
        $this->turn(true);

        foreach ([Flow::REVIEWER => 'omar@example.test', Flow::REVIEWER_TWO => 'dana@example.test'] as $id => $address) {
            $this->flow->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES ({$id}, '{$address}', true, true)");
        }
        $this->mailer = new class (function (array $mail): void {
            $this->sent[] = $mail;
        }) implements Mailer {
            /** @param \Closure(array{to: string, subject: string, body: string}): void $sink */
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->sink)(['to' => $toEmail, 'subject' => $subject, 'body' => $textBody]);
            }
        };
        $this->flow->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app,email');
        $this->flow->settings->setGlobal(SettingsRegistry::MAIL_EVENT_INVITATION, 'true');
        $this->flow->opinions->notifyWith(new OpinionNotifier($this->flow->dispatcher(), $this->flow->settings, $this->sender(), new ProfileEmailRepository($this->flow->pdo), 'https://app.example.test'));
        $this->asking = $this->askingOn($this->flow->pdo);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testWhatIsReadBeforeAskingIsWhatIsSent(): void
    {
        [, $route] = $this->flow->send();
        [, $busy] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $busy['id'], [Flow::REVIEWER], null, null);
        $this->sent = [];

        $page = $this->page($route, Flow::COORDINATOR, 3);
        self::assertSame([
            ['profile_id' => Flow::REVIEWER_TWO, 'name' => 'Reviewer Dana', 'asked' => false, 'reading' => 0, 'emailed' => true],
            ['profile_id' => Flow::REVIEWER, 'name' => 'Reviewer Omar', 'asked' => false, 'reading' => 1, 'emailed' => true],
        ], $page['people']);
        self::assertSame([3, 7, '2026-12-24 09:00:00'], [$page['days'], $page['default_days'], $page['due_at']]);
        self::assertCount(0, $this->mails(), 'Reading it asks nobody.');

        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER_TWO], 3, 'Is the budget right?');
        self::assertSame(['dana@example.test'], array_column($this->mails(), 'to'));
        [$mail] = $this->mails();
        self::assertSame($page['email']['subject'], $mail['subject']);
        foreach ([$page['email']['body'], $page['email']['button'], 'Is the budget right?'] as $words) {
            self::assertStringContainsString($words, $mail['body']);
        }
        // The reviewer isn't told who applied.
        self::assertStringNotContainsString('Applicant Huda', $mail['body']);
        self::assertTrue($this->page($route, Flow::COORDINATOR)['people'][0]['asked']);
    }

    public function testItIsWrittenInTheWorkspacesLanguageAndSaysWhoGetsNone(): void
    {
        $this->flow->settings->setGlobal(SettingsRegistry::LOCALE, 'ar');
        (new NotificationPreferenceRepository($this->flow->pdo))->set(Flow::TENANT, Flow::REVIEWER, OpinionNotifier::REQUESTED, 'email', false);
        [, $route] = $this->flow->send();
        $page = $this->page($route, Flow::COORDINATOR);
        self::assertSame('ar', $page['email']['language']);
        self::assertStringStartsWith('مطلوب رأيك', $page['email']['subject']);
        self::assertSame([true, false], array_column($page['people'], 'emailed'));

        $this->flow->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app');
        $page = $this->page($route, Flow::COORDINATOR);
        self::assertNull($page['email']);
        self::assertSame([false, false], array_column($page['people'], 'emailed'));
    }

    public function testOnlyWhoeverMayAskReadsIt(): void
    {
        [, $route] = $this->flow->send();
        $invited = $this->invite('sara.k@example.test');
        $refusedAll = function () use ($route, $invited): void {
            foreach ([Flow::APPLICANT, Flow::REVIEWER, Flow::HEAD, Flow::MEMBER, Flow::STRANGER] as $other) {
                self::assertSame(404, $this->get($route, $other)->getStatusCode());
                self::assertSame(404, $this->remind($route, $other, $invited));
            }
        };
        $refusedAll();
        self::assertSame(422, $this->get($route, Flow::COORDINATOR, '0')->getStatusCode());
        self::assertSame(422, $this->get($route, Flow::COORDINATOR, 'x')->getStatusCode());

        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->get($route, Flow::COORDINATOR)->getStatusCode());
        self::assertSame(404, $this->remind($route, Flow::COORDINATOR, $invited));
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);

        $this->turn(false);
        self::assertSame(404, $this->get($route, Flow::COORDINATOR)->getStatusCode());
        self::assertSame(404, $this->remind($route, Flow::COORDINATOR, $invited));
        $this->turn(true);
        // Once it was passed on, there is nobody to ask any more.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, 'Fine.');
        $refusedAll();
        self::assertSame(404, $this->remind($route, Flow::COORDINATOR, $invited));
        self::assertSame([], $this->sent);
    }

    public function testAnInvitedPersonIsRemindedOnceADay(): void
    {
        [, $route] = $this->flow->send();
        $old = $this->invite('sara.k@example.test');
        $today = $this->invite('new@example.test', sentAt: '2026-12-21 08:00:00');
        // None of these is an invitation to the role this stage asks.
        $others = [
            $this->invite('head@example.test', role: Flow::ROLE_HEAD),
            $this->invite('left@example.test', status: 'revoked'),
            $this->invite('client@example.test', kind: 'customer'),
            $this->invite('other@example.test', tenant: Flow::OTHER),
        ];

        // Somebody who can't read invitations sees only whose it is.
        self::assertSame([
            ['id' => $today, 'address' => 'n•••@example.test', 'sent_at' => '2026-12-21 08:00:00', 'can_remind' => false],
            ['id' => $old, 'address' => 'sa•••@example.test', 'sent_at' => '2026-12-18 09:00:00', 'can_remind' => true],
        ], $this->page($route, Flow::COORDINATOR)['invited']);
        self::assertSame(['new@example.test', 'sara.k@example.test'], array_column($this->page($route, Flow::COORDINATOR, null, true)['invited'], 'address'));

        self::assertSame(200, $this->remind($route, Flow::COORDINATOR, $old));
        self::assertSame(['sara.k@example.test'], array_column($this->sent, 'to'));
        self::assertSame(409, $this->remind($route, Flow::COORDINATOR_TWO, $old));
        self::assertSame(409, $this->remind($route, Flow::COORDINATOR, $today));
        foreach ($others as $id) {
            self::assertSame(404, $this->remind($route, Flow::COORDINATOR, $id));
        }
        self::assertCount(1, $this->sent);
        self::assertSame(1, $this->flow->count("SELECT COUNT(*) FROM audit_log WHERE action = 'tenant.invitation.resent'"));
    }

    public function testNothingChangesWhereNoInvitationIsEmailed(): void
    {
        [, $route] = $this->flow->send();
        $old = $this->invite('sara.k@example.test');
        $this->flow->settings->setGlobal(SettingsRegistry::MAIL_EVENT_INVITATION, 'false');
        self::assertSame(409, $this->remind($route, Flow::COORDINATOR, $old));
        self::assertSame(1, $this->flow->count("SELECT COUNT(*) FROM invitations WHERE id = {$old} AND token_hash = 'h{$old}x'"), 'The link they have still works.');
        self::assertTrue($this->page($route, Flow::COORDINATOR)['invited'][0]['can_remind']);
    }

    public function testOfTwoRemindersAtTheSameInstantOneIsSent(): void
    {
        if ($this->flow->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $id = $this->invite('sara.k@example.test');
        $theirs = $this->secondConnection($this->flow->pdo);
        $other = $this->askingOn($theirs);
        $this->flow->pdo->beginTransaction();
        self::assertTrue($this->asking->claimReminder(Flow::TENANT, $id));
        $this->waits($theirs, static fn () => $other->claimReminder(Flow::TENANT, $id));
        $this->flow->pdo->commit();
        self::assertFalse($other->claimReminder(Flow::TENANT, $id));
    }

    /** @return list<array{to: string, subject: string, body: string}> */
    private function mails(): array
    {
        return $this->sent;
    }

    private function sender(): BrandedEmailSender
    {
        $sender = new BrandedEmailSender($this->mailer, new EmailLayout(), $this->flow->settings);
        $sender->useGate(new EmailGate($this->flow->settings, $this->flow->pdo));

        return $sender;
    }

    private function askingOn(\PDO $pdo): GuidedAsking
    {
        return new GuidedAsking($pdo, new GuidedReview($this->flow->templates), $this->flow->opinions, $this->flow->routes, $this->flow->steps, new RouteEdgeRepository($pdo), fn (): DateTimeImmutable => $this->flow->now->setTimezone(new DateTimeZone('UTC')));
    }

    private function api(bool $seesInvitations = false): GuidedAskingApiHandler
    {
        $f = $this->flow;
        $roles = Flow::roles($seesInvitations);

        return new GuidedAskingApiHandler($this->asking, new InvitationsApiHandler(
            $f->pdo,
            new InvitationService($f->pdo, new ProfileProvisioner($f->pdo)),
            $roles,
            new AuditLogger($f->pdo, new NullLogger()),
            new DatabaseSharedStore($f->pdo),
            $f->settings,
            new InvitationMailer($this->sender(), 'https://app.example.test/accept-invitation', $f->pdo),
        ), $roles);
    }

    /** @param array<string, mixed> $route */
    private function get(array $route, int $by, ?string $days = null, bool $seesInvitations = false): \Whity\Core\Response
    {
        return $this->api($seesInvitations)->page(Flow::request('GET', '/x' . ($days === null ? '' : "?days={$days}"), $by), ['routeId' => (string) $route['id']]);
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function page(array $route, int $by, ?int $days = null, bool $seesInvitations = false): array
    {
        $response = $this->get($route, $by, $days === null ? null : (string) $days, $seesInvitations);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return Flow::body($response)['data'];
    }

    /** @param array<string, mixed> $route */
    private function remind(array $route, int $by, int $invitation): int
    {
        return $this->api()->remind(Flow::request('POST', '/x', $by), ['routeId' => (string) $route['id'], 'id' => (string) $invitation])->getStatusCode();
    }

    private function invite(string $email, int $role = Flow::ROLE_REVIEWER, string $status = 'pending', string $kind = 'member', int $tenant = Flow::TENANT, string $sentAt = '2026-12-18 09:00:00'): int
    {
        $this->flow->pdo->prepare(
            "INSERT INTO invitations (tenant_id, email, role_id, token_hash, status, kind, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, '2027-01-01 00:00:00', ?, ?)"
        )->execute([$tenant, $email, $role, 'new' . $email, $status, $kind, $sentAt, $sentAt]);
        $id = (int) $this->flow->pdo->lastInsertId();
        $this->flow->pdo->exec("UPDATE invitations SET token_hash = 'h{$id}x' WHERE id = {$id}");

        return $id;
    }

    private function turn(bool $on): void
    {
        $this->flow->templates->update($this->template, Flow::TENANT, 'Guided', null, $on);
    }
}
