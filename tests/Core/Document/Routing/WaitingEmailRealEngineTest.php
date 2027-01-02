<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Document\Routing\Jobs\WaitingEmailJob;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteSubjectProviderInterface;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\QuietHours;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-1874: one email on work days to each person with something waiting, where the
 * workspace turned it on. On SQLite, and on PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class WaitingEmailRealEngineTest extends TestCase
{
    private Flow $flow;
    private ArraySharedStore $store;
    private ?RouteSubjectRegistry $subjects = null;
    /** A Wednesday. */
    private string $clock = '2026-12-23 10:00:00';
    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->flow = new Flow();
        $this->store = new ArraySharedStore();
        TenantContext::setTenantId(Flow::TENANT);
        foreach ([Flow::COORDINATOR => 'rana', Flow::COORDINATOR_TWO => 'sami', Flow::HEAD => 'lina', Flow::MEMBER => 'zaid', Flow::REVIEWER => 'omar'] as $id => $name) {
            $this->flow->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
                VALUES ({$id}, '{$name}@example.test', TRUE, TRUE, CURRENT_TIMESTAMP)");
        }
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private bool $mailIsDown = false;

    public function testOffUntilAnAdminTurnsItOn(): void
    {
        $this->send('2026-12-14 08:00:00');
        self::assertSame(0, $this->hour());

        $this->on();
        self::assertSame(2, $this->hour());
    }

    public function testItSaysHowManyAndForHowLongAndNothingElse(): void
    {
        $this->on();
        $this->send('2026-12-14 08:00:00');
        $this->send('2026-12-21 08:00:00');
        $this->hour();

        $mine = $this->to('rana');
        self::assertCount(1, $mine);
        self::assertSame('2 requests wait for you', $mine[0]['subject']);
        self::assertStringContainsString('The oldest has waited 9 days.', $mine[0]['body']);
        self::assertStringContainsString('https://app.example.test/admin/inbox', $mine[0]['body']);
        self::assertStringNotContainsString('Orbit', $mine[0]['body']);
        self::assertStringNotContainsString('Huda', $mine[0]['body']);
        self::assertSame([], $this->to('lina'), 'nothing waits for the head yet');
    }

    public function testOneOpensItself(): void
    {
        $this->on();
        [$submission] = $this->send('2026-12-22 08:00:00');
        $this->hour();

        self::assertSame('1 request waits for you', $this->to('rana')[0]['subject']);
        self::assertStringContainsString("/admin/routes/form_submission/{$submission}", $this->to('rana')[0]['body']);
        self::assertStringContainsString('It came to you 1 day ago.', $this->to('rana')[0]['body']);
    }

    public function testOnceADayAndOnlyInTheDaytimeOfAWorkDay(): void
    {
        $this->on();
        $this->send('2026-12-14 08:00:00');
        foreach (['2026-12-23 08:59:00' => 0, '2026-12-23 09:00:00' => 2, '2026-12-23 10:00:00' => 0, '2026-12-23 18:00:00' => 0,
            // Friday, the weekend unless the workspace says otherwise; then Sunday.
            '2026-12-25 10:00:00' => 0, '2026-12-27 10:00:00' => 2] as $at => $expected) {
            $this->clock = $at;
            self::assertSame($expected, $this->hour(), $at);
        }
    }

    /** WHIT-2199 */
    public function testOneThatCouldNotBeSentIsTriedAgainThreeTimesAtMost(): void
    {
        $this->on();
        $this->send('2026-12-14 08:00:00');
        $this->mailIsDown = true;
        $this->clock = '2026-12-23 09:00:00';
        self::assertSame(0, $this->hour());
        $this->mailIsDown = false;
        $this->clock = '2026-12-23 10:00:00';
        self::assertSame(2, $this->hour());

        $this->mailIsDown = true;
        foreach (['09', '10', '11'] as $hour) {
            $this->clock = "2026-12-24 {$hour}:00:00";
            self::assertSame(0, $this->hour());
        }
        $this->mailIsDown = false;
        $this->clock = '2026-12-24 12:00:00';
        self::assertSame(0, $this->hour());
    }

    public function testNotWhatCameTodayNorWhatWasDealtWithOrWithdrawn(): void
    {
        $this->on();
        $this->send('2026-12-23 07:00:00');
        [, $passed] = $this->send('2026-12-14 08:00:00');
        [$withdrawn] = $this->send('2026-12-14 08:00:00');
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $passed, RouteAction::FORWARDED, null);
        $this->flow->pdo->exec("UPDATE form_submissions SET withdrawn_at = CURRENT_TIMESTAMP WHERE id = {$withdrawn}");
        $this->flow->pdo->exec("UPDATE document_route_recipients SET created_at = '2026-12-20 08:00:00' WHERE profile_id = " . Flow::HEAD);
        $this->hour();

        self::assertSame([], [...$this->to('rana'), ...$this->to('sami')]);
        self::assertSame('1 request waits for you', $this->to('lina')[0]['subject'], 'it waits for the head now');
    }

    public function testWhatWaitsForAnOpinionCountsOnceTheDayHasPassed(): void
    {
        $this->on();
        [, $route] = $this->send('2026-12-14 08:00:00');
        $step = $this->flow->count('SELECT step_id FROM document_route_recipients WHERE route_id = ' . (int) $route['id'] . ' AND profile_id = ' . Flow::COORDINATOR);
        $this->flow->pdo->exec('INSERT INTO route_opinions (tenant_id, route_id, step_id, reviewer_profile_id, requested_by, requested_at, due_at)
            VALUES (' . Flow::TENANT . ", {$route['id']}, {$step}, " . Flow::REVIEWER . ', ' . Flow::COORDINATOR . ", '2026-12-20 08:00:00', '2026-12-24 08:00:00')");
        self::assertSame(0, $this->hour());

        $this->clock = '2026-12-27 10:00:00';
        self::assertSame(3, $this->hour(), 'both coordinators, and the reviewer whose day has passed');
    }

    /** WHIT-2355: one reviewer who is late brings it back, also while another still has time. */
    public function testOneLateReviewerIsEnough(): void
    {
        $this->on();
        [, $route] = $this->send('2026-12-14 08:00:00');
        $step = $this->flow->count('SELECT step_id FROM document_route_recipients WHERE route_id = ' . (int) $route['id'] . ' AND profile_id = ' . Flow::COORDINATOR);
        foreach ([[Flow::REVIEWER, '2026-12-30 08:00:00'], [Flow::REVIEWER_TWO, '2026-12-22 08:00:00']] as [$who, $due]) {
            $this->flow->pdo->exec('INSERT INTO route_opinions (tenant_id, route_id, step_id, reviewer_profile_id, requested_by, requested_at, due_at)
                VALUES (' . Flow::TENANT . ", {$route['id']}, {$step}, {$who}, " . Flow::COORDINATOR . ", '2026-12-20 08:00:00', '{$due}')");
        }
        $this->hour();
        self::assertCount(1, $this->to('rana'));
        self::assertCount(1, $this->to('sami'));
    }

    /** WHIT-2302: whoever was asked for an opinion has something waiting too. */
    public function testWhoeverWasAskedForAnOpinionHearsOfIt(): void
    {
        $this->on();
        $first = $this->ask('2026-12-14 08:00:00', '2026-12-30 08:00:00');
        self::assertSame(1, $this->hour());
        [$mail] = $this->to('omar');
        self::assertSame('1 request waits for you', $mail['subject']);
        self::assertStringContainsString('It came to you 9 days ago.', $mail['body']);
        self::assertStringContainsString("/admin/routes/form_submission/{$first}", $mail['body']);
        self::assertStringNotContainsString('Huda', $mail['body']);

        // Asked today: that has its own email. Given: nothing waits any more.
        $this->clock = '2026-12-24 10:00:00';
        $this->ask('2026-12-24 07:00:00', '2026-12-30 08:00:00');
        self::assertSame(1, $this->hour());
        self::assertSame('1 request waits for you', $this->to('omar')[1]['subject']);
        $this->clock = '2026-12-27 10:00:00';
        $this->flow->pdo->exec("UPDATE route_opinions SET closed_at = '2026-12-26 08:00:00'");
        $this->hour();
        self::assertCount(2, $this->to('omar'));
    }

    /** WHIT-2302: no second email on the day an opinion's own reminder or late notice goes. */
    public function testNotOnTheDayOfTheOpinionsOwnReminder(): void
    {
        $this->on();
        // Due the next day: reminded today, earlier or later.
        $this->ask('2026-12-20 08:00:00', '2026-12-24 15:00:00');
        self::assertSame(0, $this->hour());
        $this->flow->pdo->exec("UPDATE route_opinions SET reminded_at = '2026-12-23 08:00:00'");
        self::assertSame(0, $this->hour());

        // Something else waits as well: one email, and it counts both.
        $this->ask('2026-12-20 08:00:00', '2026-12-30 08:00:00');
        self::assertSame(1, $this->hour());
        self::assertSame('2 requests wait for you', $this->to('omar')[0]['subject']);

        // Told that the first is late on the 24th; the first work day after that counts both again.
        $this->flow->pdo->exec("DELETE FROM route_opinions WHERE due_at = '2026-12-30 08:00:00'");
        $this->clock = '2026-12-24 10:00:00';
        $this->hour();
        self::assertCount(1, $this->to('omar'));
        $this->flow->pdo->exec("UPDATE route_opinions SET late_told_at = '2026-12-24 15:00:00'");
        $this->clock = '2026-12-27 10:00:00';
        $this->hour();
        self::assertCount(2, $this->to('omar'));
    }

    /** WHIT-2302: nobody can give an opinion for somebody else, so nobody is told while they are away. */
    public function testAnOpinionOfSomebodyAwayWaitsUntilTheyAreBack(): void
    {
        $this->on();
        $this->ask('2026-12-14 08:00:00', '2026-12-30 08:00:00');
        self::assertIsArray((new AwayService($this->flow->pdo))->start(
            Flow::TENANT, Flow::REVIEWER, Flow::MEMBER, '2026-12-22', '2026-12-24', [AwayService::FLOWS], null, '2026-12-22'
        ));
        self::assertSame(0, $this->hour());

        $this->clock = '2026-12-24 10:00:00';
        self::assertSame(1, $this->hour());
        self::assertCount(1, $this->to('omar'));
    }

    /** WHIT-2302: a day the calendar marks as closed is no work day. */
    public function testNotOnADayTheWorkspaceIsClosed(): void
    {
        $this->on();
        $this->send('2026-12-14 08:00:00');
        $this->flow->pdo->exec("INSERT INTO calendar_shared_categories (tenant_id, names, closes) VALUES (" . Flow::TENANT . ", '{\"en\":\"Holidays\"}', TRUE)");
        $category = $this->flow->count('SELECT MAX(id) FROM calendar_shared_categories');
        $this->flow->pdo->exec("INSERT INTO calendar_shared_events (tenant_id, category_id, titles, start_date, end_date)
            VALUES (" . Flow::TENANT . ", {$category}, '{\"en\":\"Holiday\"}', '2026-12-23', '2026-12-23')");
        self::assertSame(0, $this->hour());

        $this->clock = '2026-12-24 10:00:00';
        self::assertSame(2, $this->hour());
    }

    public function testThePersonsOwnSwitchesHold(): void
    {
        $this->on();
        $this->send('2026-12-14 08:00:00');
        (new NotificationPreferenceRepository($this->flow->pdo))->set(Flow::TENANT, Flow::COORDINATOR, RoutingNotifications::TYPE_AWAITING, 'email', false);
        (new QuietHours($this->flow->pdo))->save(Flow::COORDINATOR_TWO, ['on' => true, 'from' => '08:00', 'to' => '12:00', 'time_zone' => 'UTC', 'days_off' => []]);
        self::assertSame(0, $this->hour());

        $this->clock = '2026-12-23 13:00:00';
        self::assertSame(1, $this->hour());
        self::assertCount(1, $this->to('sami'));
    }

    public function testWhoeverDecidesForSomebodyAwayIsToldInstead(): void
    {
        $this->on();
        $this->send('2026-12-14 08:00:00');
        self::assertIsArray((new AwayService($this->flow->pdo))->start(
            Flow::TENANT, Flow::COORDINATOR, Flow::MEMBER, '2026-12-22', '2026-12-30', [AwayService::FLOWS], null, '2026-12-22'
        ));
        $this->hour();

        self::assertSame([], $this->to('rana'));
        self::assertSame('1 request waits for you', $this->to('zaid')[0]['subject']);
    }

    public function testAStandInIsNotToldOfTheirOwnRequest(): void
    {
        $this->on();
        $this->send('2026-12-14 08:00:00');
        self::assertIsArray((new AwayService($this->flow->pdo))->start(
            Flow::TENANT, Flow::COORDINATOR, Flow::APPLICANT, '2026-12-22', '2026-12-30', [AwayService::FLOWS], null, '2026-12-22'
        ));
        $this->hour();

        self::assertSame('1 request waits for you', $this->to('rana')[0]['subject'], 'it still waits for whoever is away');
        self::assertCount(2, $this->sent, 'the two coordinators and nobody else');
    }

    /** An invoice somebody else put on its way: only its own kind of request knows whose it is. */
    public function testAStandInIsNotToldOfARequestThatIsOnlyFromThem(): void
    {
        $this->on();
        [, $route] = $this->send('2026-12-14 08:00:00');
        $this->flow->pdo->exec("UPDATE document_routes SET subject_type = 'accounting.invoice', subject_id = 55, created_by = " . Flow::MEMBER . ' WHERE id = ' . (int) $route['id']);
        $invoices = $this->createStub(RouteSubjectProviderInterface::class);
        $invoices->method('type')->willReturn('accounting.invoice');
        $invoices->method('author')->willReturnCallback(static fn (int $tenantId, int $id): ?int => [$tenantId, $id] === [Flow::TENANT, 55] ? Flow::APPLICANT : null);
        $this->subjects = new RouteSubjectRegistry();
        $this->subjects->register($invoices);
        self::assertIsArray((new AwayService($this->flow->pdo))->start(
            Flow::TENANT, Flow::COORDINATOR, Flow::APPLICANT, '2026-12-22', '2026-12-30', [AwayService::FLOWS], null, '2026-12-22'
        ));
        $this->hour();

        self::assertCount(1, $this->to('rana'), 'it still waits for whoever is away');
        self::assertCount(2, $this->sent, 'the two coordinators and nobody else');
    }

    /** WHIT-2103: approved and not signed yet is somebody's work too, until they say it is ready. */
    public function testACertificateStillToBeSignedWaitsForWhoeverApprovedIt(): void
    {
        $this->on();
        $flow = $this->flow;
        $template = $flow->template([], 'Guided');
        $flow->templates->update($template, Flow::TENANT, 'Guided', null, true, true);
        $flow->formId = $flow->form($template, 'guided_form');
        [$submission, $route] = $this->send('2026-12-14 08:00:00');
        $id = (int) $route['id'];
        $flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $approved = fn (string $at) => $flow->pdo->exec("UPDATE document_route_events SET occurred_at = '{$at}' WHERE route_id = {$id} AND verdict IS NOT NULL");

        $approved('2026-12-23 07:00:00');
        self::assertSame(0, $this->hour(), 'Approved today: they have just seen it.');

        $approved('2026-12-20 08:00:00');
        self::assertSame(1, $this->hour());
        [$mail] = $this->to('lina');
        self::assertSame('A certificate waits for your signature', $mail['subject']);
        self::assertStringContainsString('It was approved 3 days ago.', $mail['body']);
        self::assertStringContainsString("/admin/routes/form_submission/{$submission}?at=paper", $mail['body']);

        // Away the next day: whoever covers for them is told instead.
        $this->clock = '2026-12-24 10:00:00';
        self::assertIsArray((new AwayService($flow->pdo))->start(
            Flow::TENANT, Flow::HEAD, Flow::MEMBER, '2026-12-24', '2026-12-30', [AwayService::FLOWS], null, '2026-12-24'
        ));
        self::assertSame(1, $this->hour());
        self::assertCount(1, $this->to('zaid'));

        $this->clock = '2026-12-28 10:00:00';
        $flow->pdo->exec("UPDATE route_certificates SET told_at = CURRENT_TIMESTAMP, place = 'The office' WHERE route_id = {$id}");
        self::assertSame(0, $this->hour());
    }

    /** Whoever sent the form covers for its approver: its certificate is not on their list, so the approver hears of it. */
    public function testAStandInIsNotToldOfTheirOwnCertificate(): void
    {
        $this->on();
        $flow = $this->flow;
        $template = $flow->template([], 'Guided');
        $flow->templates->update($template, Flow::TENANT, 'Guided', null, true, true);
        $flow->formId = $flow->form($template, 'guided_form');
        [, $route] = $this->send('2026-12-14 08:00:00');
        $flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, null);
        $flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $flow->pdo->exec("UPDATE document_route_events SET occurred_at = '2026-12-20 08:00:00' WHERE verdict IS NOT NULL AND route_id = " . (int) $route['id']);
        self::assertIsArray((new AwayService($flow->pdo))->start(
            Flow::TENANT, Flow::HEAD, Flow::APPLICANT, '2026-12-22', '2026-12-30', [AwayService::FLOWS], null, '2026-12-22'
        ));

        self::assertSame(1, $this->hour());
        self::assertSame('A certificate waits for your signature', $this->to('lina')[0]['subject']);
    }

    public function testArabicCountsAsArabicDoes(): void
    {
        $this->on();
        $this->flow->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = " . Flow::COORDINATOR);
        foreach ([1 => 'طلب واحد', 2 => 'طلبان', 3 => '3 طلبات', 11 => '11 طلبًا'] as $count => $words) {
            while ($this->flow->count('SELECT COUNT(*) FROM form_submissions') < $count) {
                $this->send('2026-12-21 08:00:00');
            }
            $this->store = new ArraySharedStore();
            $this->sent = [];
            $this->hour();
            self::assertSame('بانتظارك: ' . $words, $this->to('rana')[0]['subject']);
            self::assertStringContainsString('منذ يومين', $this->to('rana')[0]['body']);
        }
    }

    public function testAnotherWorkspacesSwitchIsItsOwn(): void
    {
        $this->flow->settings->setTenant(Flow::OTHER, SettingsRegistry::DOCUMENTS_WAITING_EMAIL, 'true');
        $this->send('2026-12-14 08:00:00');

        self::assertSame(0, $this->hour());
    }

    private function on(): void
    {
        $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::DOCUMENTS_WAITING_EMAIL, 'true');
        $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::TIMEZONE, 'UTC');
    }

    /** @return array{0: int, 1: array<string, mixed>} a request both coordinators have since then */
    private function send(string $since): array
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE document_route_recipients SET created_at = '{$since}' WHERE route_id = " . (int) $route['id']);

        return [$submission, $route];
    }

    /** The coordinator asks the reviewer about a new request, and waits for them. Returns the request. */
    private function ask(string $at, string $due): int
    {
        [$submission, $route] = $this->send($at);
        $step = $this->flow->count('SELECT step_id FROM document_route_recipients WHERE route_id = ' . (int) $route['id'] . ' AND profile_id = ' . Flow::COORDINATOR);
        // The coordinators are not what this is about.
        $this->flow->pdo->exec("UPDATE document_route_recipients SET created_at = '2027-06-01 08:00:00' WHERE route_id = " . (int) $route['id']);
        $this->flow->pdo->exec('INSERT INTO route_opinions (tenant_id, route_id, step_id, reviewer_profile_id, requested_by, requested_at, due_at)
            VALUES (' . Flow::TENANT . ", {$route['id']}, {$step}, " . Flow::REVIEWER . ', ' . Flow::COORDINATOR . ", '{$at}', '{$due}')");

        return $submission;
    }

    /** @return list<array{to: string, subject: string, body: string}> */
    private function to(string $name): array
    {
        return array_values(array_filter($this->sent, static fn (array $mail): bool => $mail['to'] === "{$name}@example.test"));
    }

    /**
     * One hourly run; how many emails it sent.
     *
     * @phpstan-impure
     */
    private function hour(): int
    {
        $mailer = new class (function (array $mail): void {
            if ($this->mailIsDown) {
                throw new \RuntimeException('mail server down');
            }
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
        $sender = new BrandedEmailSender($mailer, new EmailLayout(), $this->flow->settings);
        $sender->useGate(new EmailGate($this->flow->settings, $this->flow->pdo));
        $result = (new WaitingEmailJob(
            $this->flow->pdo,
            $this->flow->settings,
            new ProfileEmailRepository($this->flow->pdo),
            $this->store,
            $sender,
            'https://app.example.test',
            fn (): \DateTimeImmutable => new \DateTimeImmutable($this->clock, new \DateTimeZone('UTC')),
            $this->subjects,
        ))->handle([]);

        return (int) $result['sent'];
    }
}
