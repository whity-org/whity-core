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
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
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
            ['profile_id' => Flow::REVIEWER_TWO, 'name' => 'Reviewer Dana', 'asked' => false, 'reading' => 0, 'emailed' => true, 'language' => 'en'],
            ['profile_id' => Flow::REVIEWER, 'name' => 'Reviewer Omar', 'asked' => false, 'reading' => 1, 'emailed' => true, 'language' => 'en'],
        ], $page['people']);
        self::assertSame([3, 7, '2026-12-24 09:00:00'], [$page['days'], $page['default_days'], $page['due_at']]);
        self::assertCount(0, $this->mails(), 'Reading it asks nobody.');

        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER_TWO], 3, 'Is the budget right?');
        self::assertSame(['dana@example.test'], array_column($this->mails(), 'to'));
        [$mail] = $this->mails();
        self::assertCount(1, $page['emails'], 'Both read English.');
        self::assertSame($page['emails'][0]['subject'], $mail['subject']);
        foreach ([$page['emails'][0]['body'], $page['emails'][0]['button'], 'Coordinator Rana', 'Grant request', '24 December 2026', 'https://app.example.test/admin/routes/form_submission/' . $route['subject_id']] as $words) {
            self::assertStringContainsString($words, $mail['body']);
        }
        // Nobody else, nothing that was answered, and what the asker wrote waits on the page.
        foreach (['Applicant Huda', 'Omar', 'Orbit study', 'Is the budget right?'] as $kept) {
            self::assertStringNotContainsString($kept, $mail['subject'] . $mail['body']);
        }
        self::assertTrue($this->page($route, Flow::COORDINATOR)['people'][0]['asked']);
    }

    public function testEachReadsTheirOwnLanguageAndSomebodyWhoWantsNoneGetsNone(): void
    {
        $pdo = $this->flow->pdo;
        $pdo->prepare('UPDATE forms SET name = :name')->execute([':name' => '{"en":"Grant request","ar":"طلب منحة"}']);
        // On its own: the general switch for emails about routes is for the other notices.
        $this->flow->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app');
        $this->flow->settings->setGlobal(SettingsRegistry::LOCALE, 'ar-JO');
        $pdo->exec("UPDATE profiles SET language_code = 'en' WHERE id = " . Flow::REVIEWER_TWO);
        [, $route] = $this->flow->send();
        $page = $this->page($route, Flow::COORDINATOR, 3);
        self::assertSame(['en', 'ar'], array_column($page['people'], 'language'));
        self::assertSame(['en', 'ar'], array_column($page['emails'], 'language'));

        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER, Flow::REVIEWER_TWO], 3, null);
        $mails = array_column($this->mails(), null, 'to');
        self::assertCount(2, $this->mails());
        self::assertSame('مطلوب رأيك: طلب منحة', $mails['omar@example.test']['subject']);
        self::assertStringContainsString('24 كانون الأول 2026', $mails['omar@example.test']['body']);
        self::assertSame('Your opinion is asked for: Grant request', $mails['dana@example.test']['subject']);

        (new NotificationPreferenceRepository($pdo))->set(Flow::TENANT, Flow::REVIEWER, OpinionNotifier::REQUESTED, 'email', false);
        [, $next] = $this->flow->send();
        $page = $this->page($next, Flow::COORDINATOR);
        self::assertSame([true, false], array_column($page['people'], 'emailed'));
        self::assertSame(['en'], array_column($page['emails'], 'language'));
        $this->sent = [];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $next['id'], [Flow::REVIEWER], null, null);
        self::assertSame([], $this->mails());
    }

    /** An email with one day left, and one to each side once it is late, whatever the routing channels say. */
    public function testAnEmailWithOneDayLeftAndOneToEachSideOnceItIsLate(): void
    {
        $this->flow->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app');
        $this->flow->pdo->exec('INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES (' . Flow::COORDINATOR . ", 'rana@example.test', true, true)");
        [, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], 3, null);
        $this->sent = [];
        $this->flow->now = $this->flow->now->modify('+47 hours');
        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep(), 'More than a day is left.');
        $this->flow->now = $this->flow->now->modify('+1 hour');
        self::assertSame(['reminded' => 1, 'late' => 0], $this->flow->opinions->sweep());
        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep());
        self::assertSame([['omar@example.test', 'Reminder, your opinion is needed: Grant request']], array_map(static fn (array $mail): array => [$mail['to'], $mail['subject']], $this->mails()));
        self::assertStringContainsString('The last day is 24 December 2026.', $this->mails()[0]['body']);
        self::assertStringNotContainsString('Orbit study', $this->mails()[0]['body']);
        $this->sent = [];

        $this->flow->now = $this->flow->now->modify('+2 days');
        self::assertSame(['reminded' => 0, 'late' => 1], $this->flow->opinions->sweep());
        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep());
        $mails = array_values(array_filter($this->mails(), static fn (array $mail): bool => $mail['to'] === 'omar@example.test'));
        self::assertSame(['Your opinion is still needed: Grant request'], array_column($mails, 'subject'));
        self::assertStringContainsString('The last day was 24 December 2026.', $mails[0]['body']);
        self::assertStringNotContainsString('Orbit study', $mails[0]['subject'] . $mails[0]['body']);
        $toAsker = array_values(array_filter($this->mails(), static fn (array $mail): bool => $mail['to'] === 'rana@example.test'));
        self::assertCount(1, $toAsker);
        self::assertStringStartsWith('An opinion is late: ', $toAsker[0]['subject']);
        self::assertStringContainsString('Reviewer Omar has not sent an opinion', $toAsker[0]['body']);

        // Answered or taken back before the day: no reminder.
        [, $next] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $next['id'], [Flow::REVIEWER], 3, null);
        $this->flow->opinions->cancel(Flow::TENANT, Flow::COORDINATOR, (int) $this->flow->opinionRows->listForRoute((int) $next['id'], Flow::TENANT)[0]['id']);
        $this->sent = [];
        $this->flow->now = $this->flow->now->modify('+9 days');
        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep());
        self::assertSame([], $this->mails());
    }

    public function testAMailServerThatRefusesUndoesNothing(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->opinions->notifyWith(new OpinionNotifier($this->flow->dispatcher(), $this->flow->settings, new BrandedEmailSender(new class implements Mailer {
            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                throw new \RuntimeException('refused');
            }
        }, new EmailLayout(), $this->flow->settings), new ProfileEmailRepository($this->flow->pdo), 'https://app.example.test'));
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], 3, null);
        $this->flow->now = $this->flow->now->modify('+4 days');
        self::assertSame(['reminded' => 0, 'late' => 1], $this->flow->opinions->sweep());
    }

    public function testARequestThatEndedSaysSo(): void
    {
        [$submission, $route] = $this->flow->send();
        $read = fn (int $by, bool $readsForms = false): \Whity\Core\Response => $this->flow->routesApi($readsForms)->bySubject(Flow::request('GET', "/x?subject_type=form_submission&subject_id={$submission}", $by));
        self::assertSame(404, $read(Flow::REVIEWER)->getStatusCode(), 'Never asked.');
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER, Flow::REVIEWER_TWO], 3, null);
        self::assertSame(200, $read(Flow::REVIEWER)->getStatusCode());
        $this->flow->opinions->cancel(Flow::TENANT, Flow::COORDINATOR, (int) $this->flow->opinionRows->listForRoute((int) $route['id'], Flow::TENANT)[0]['id']);

        $gone = $read(Flow::REVIEWER);
        self::assertSame(410, $gone->getStatusCode());
        self::assertSame(['error' => 'Your opinion is no longer needed.', 'opinion_ended' => 'cancelled'], Flow::body($gone), 'Nothing about the application.');
        // Somebody who reads every response anyway is told on the page itself.
        self::assertSame('cancelled', Flow::body($read(Flow::REVIEWER, true))['data']['opinion_ended']);
        self::assertNull(Flow::body($read(Flow::COORDINATOR))['data']['opinion_ended']);

        // Asked again, it opens; with easy review off, it is as it always was.
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], 3, null);
        self::assertSame(200, $read(Flow::REVIEWER)->getStatusCode());
        $rows = $this->flow->opinionRows->listForRoute((int) $route['id'], Flow::TENANT);
        $this->flow->opinions->cancel(Flow::TENANT, Flow::COORDINATOR, (int) $rows[count($rows) - 1]['id']);
        $this->turn(false);
        self::assertSame(404, $read(Flow::REVIEWER)->getStatusCode());
    }

    public function testARouteWithoutEasyReviewSendsWhatItAlwaysDid(): void
    {
        $this->turn(false);
        [, $route] = $this->flow->send();
        $this->flow->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app');
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], 3, null);
        $this->flow->now = $this->flow->now->modify('+4 days');
        self::assertSame(['reminded' => 0, 'late' => 1], $this->flow->opinions->sweep());
        self::assertSame([], $this->mails());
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
        ), $roles, new GuidedReviewList($f->pdo, $f->steps, new RouteEdgeRepository($f->pdo), $f->recipients, $f->fields), $f->opinions);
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
