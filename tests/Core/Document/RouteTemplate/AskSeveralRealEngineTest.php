<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\GuidedAskingApiHandler;
use Whity\Api\InvitationsApiHandler;
use Whity\Core\Document\Opinion\OpinionNotifier;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\RouteTemplate\GuidedAsking;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-2173: a coordinator asks reviewers about several applications in one go,
 * and each reviewer is told once. On SQLite, and on PostgreSQL when
 * PHPUNIT_PG_DSN is set.
 */
final class AskSeveralRealEngineTest extends TestCase
{
    private Flow $flow;
    private int $template;
    private GuidedAskingApiHandler $api;
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];
    public bool $refuses = false;

    protected function setUp(): void
    {
        $f = $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->template = $f->template([], 'Guided');
        $f->formId = $f->form($this->template, 'guided_form');
        $f->templates->update($this->template, Flow::TENANT, 'Guided', null, true);
        foreach ([Flow::COORDINATOR => 'rana', Flow::REVIEWER => 'omar', Flow::REVIEWER_TWO => 'dana'] as $id => $name) {
            $f->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES ({$id}, '{$name}@example.test', true, true)");
        }
        $f->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app,email');
        $mailer = new class ($this) implements Mailer {
            public function __construct(private readonly AskSeveralRealEngineTest $test)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                if ($this->test->refuses) {
                    throw new \RuntimeException('refused ' . $toEmail);
                }
                $this->test->sent[] = ['to' => $toEmail, 'subject' => $subject, 'body' => $textBody];
            }
        };
        $sender = new BrandedEmailSender($mailer, new EmailLayout(), $f->settings);
        $sender->useGate(new EmailGate($f->settings, $f->pdo));
        $f->opinions->notifyWith(new OpinionNotifier($f->dispatcher(), $f->settings, $sender, new ProfileEmailRepository($f->pdo), 'https://app.example.test', new NotificationRepository($f->pdo)));
        $edges = new RouteEdgeRepository($f->pdo);
        $this->api = new GuidedAskingApiHandler(
            new GuidedAsking($f->pdo, new GuidedReview($f->templates), $f->opinions, $f->routes, $f->steps, $edges, fn (): DateTimeImmutable => $f->now),
            // Nothing here reaches an invitation.
            (new \ReflectionClass(InvitationsApiHandler::class))->newInstanceWithoutConstructor(),
            Flow::roles(false),
            new GuidedReviewList($f->pdo, $f->steps, $edges, $f->recipients, $f->fields),
            $f->opinions,
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testEachReviewerGetsOneEmailAndOneNoticeForAllOfThem(): void
    {
        $routes = $this->send(5);
        $page = $this->people($routes);
        self::assertSame($routes, $page['applications']);
        self::assertSame(['Reviewer Dana', 'Reviewer Omar'], array_column($page['people'], 'name'));
        self::assertSame([7, 7], [$page['days'], $page['default_days']]);
        self::assertCount(0, $this->mails(), 'Reading it sends nothing.');

        $page = $this->people($routes, 3);
        $done = $this->ask($routes, [Flow::REVIEWER, Flow::REVIEWER_TWO], 'Look at the cost.');
        self::assertCount(10, $done['asked']);
        self::assertSame([], $done['skipped']);

        self::assertEqualsCanonicalizing(['omar@example.test', 'dana@example.test'], array_column($this->sent, 'to'));
        $mail = $this->sent[0];
        self::assertSame('Your opinion is asked for on 5 applications', $mail['subject']);
        self::assertStringContainsString('Coordinator Rana asks for your opinion on 5 applications. The last day is 24 December 2026.', $mail['body']);
        self::assertStringContainsString('https://app.example.test/admin/reviews', $mail['body']);
        // What was read before sending is what was sent.
        $read = $page['people'][0]['email'];
        self::assertSame($read['subject'], $mail['subject']);
        self::assertStringContainsString($read['body'], $mail['body']);
        self::assertStringContainsString($read['button'], $mail['body']);
        foreach (['Orbit study', 'Applicant Huda', 'Look at the cost', 'Reviewer'] as $kept) {
            self::assertStringNotContainsString($kept, $mail['subject'] . $mail['body']);
        }

        $notices = $this->noticesTo(Flow::REVIEWER);
        self::assertCount(1, $notices);
        self::assertSame('Your opinion is asked for on 5 applications', $notices[0]['subject']);
        self::assertSame('/admin/reviews', $notices[0]['data']['url']);
        self::assertSame('مطلوب رأيك في 5 طلبات', $notices[0]['data']['subjectAr']);
        self::assertArrayNotHasKey('route_id', $notices[0]['data']);
        self::assertSame(10, $this->flow->count("SELECT COUNT(*) FROM audit_log WHERE action = 'route.opinion_requested'"));
        self::assertSame(10, $this->flow->count("SELECT COUNT(*) FROM route_opinions WHERE message = 'Look at the cost.'"), 'It waits on the page of each.');
    }

    public function testAboutOneTheyGetTheOrdinaryEmail(): void
    {
        [$one, $two] = $this->send(2);
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $one, [Flow::REVIEWER], 7, null);
        $this->forget();
        $page = array_column($this->people([$one, $two])['people'], null, 'profile_id');
        self::assertSame([[$two], [$one], []], [$page[Flow::REVIEWER]['applications'], $page[Flow::REVIEWER]['asked'], $page[Flow::REVIEWER]['left_out']]);

        $done = $this->ask([$one, $two], [Flow::REVIEWER, Flow::REVIEWER_TWO]);
        self::assertSame([['route_id' => $one, 'reviewer_profile_id' => Flow::REVIEWER, 'reason' => RouteOpinions::SKIPPED_ASKED]], $done['skipped']);
        self::assertCount(3, $done['asked']);
        $subjects = array_column($this->sent, 'subject', 'to');
        self::assertCount(2, $this->sent);
        self::assertSame('Your opinion is asked for: Grant request', $subjects['omar@example.test']);
        self::assertSame($page[Flow::REVIEWER]['email']['subject'], $subjects['omar@example.test']);
        self::assertSame('Your opinion is asked for on 2 applications', $subjects['dana@example.test']);
    }

    public function testWhatCannotBeAskedAboutIsNamedAndStopsNothing(): void
    {
        [$ok, $passed, $withdrawn, $plain] = $this->send(4);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $this->route($passed), RouteAction::FORWARDED, 'Fine.');
        $this->flow->pdo->exec('UPDATE form_submissions SET withdrawn_at = CURRENT_TIMESTAMP WHERE id = ' . (int) $this->route($withdrawn)['subject_id']);
        $this->flow->pdo->exec("UPDATE document_route_recipients SET closed_by_event_id = created_by_event_id WHERE route_id = {$withdrawn}");
        $this->flow->pdo->exec("UPDATE document_routes SET template_id = NULL WHERE id = {$plain}");
        self::assertSame([$ok], $this->people([$ok, $passed, $withdrawn, $plain, 9999])['applications']);

        $done = $this->ask([$passed, $withdrawn, $ok, $plain, 9999], [Flow::REVIEWER, Flow::HEAD]);
        self::assertSame([[$ok, Flow::REVIEWER]], array_map(static fn (array $one): array => [$one['route_id'], $one['reviewer_profile_id']], $done['asked']));
        self::assertSame([
            [$passed, null, 'gone'],
            [$withdrawn, null, 'withdrawn'],
            [$ok, Flow::HEAD, 'left_out'],
            [$plain, null, 'gone'],
            [9999, null, 'gone'],
        ], array_map(array_values(...), $done['skipped']));
        self::assertSame(['omar@example.test'], array_column($this->sent, 'to'));

        // Pressed twice: nobody hears of it again.
        $again = $this->ask([$ok], [Flow::REVIEWER]);
        self::assertSame([[], 'asked'], [$again['asked'], $again['skipped'][0]['reason']]);
        self::assertCount(1, $this->sent);
    }

    public function testTheListSaysWhichAndWhyNot(): void
    {
        [$free, $some, $everybody] = $this->send(3);
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $some, [Flow::REVIEWER], 7, null);
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $everybody, [Flow::REVIEWER, Flow::REVIEWER_TWO], 7, null);
        $list = array_column($this->listFor(Flow::COORDINATOR), null, 'route_id');
        self::assertSame([true, null, []], [$list[$free]['can_ask'], $list[$free]['reason'], $list[$free]['asked']]);
        self::assertSame([true, null, ['Reviewer Omar']], [$list[$some]['can_ask'], $list[$some]['reason'], $list[$some]['asked']]);
        self::assertSame([false, 'all_asked'], [$list[$everybody]['can_ask'], $list[$everybody]['reason']]);
        self::assertArrayNotHasKey('message', $list[$free]);

        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $this->route($free), RouteAction::FORWARDED, 'Fine.');
        self::assertSame([[$free, false, 'decide']], array_map(static fn (array $one): array => [$one['route_id'], $one['can_ask'], $one['reason']], $this->listFor(Flow::HEAD)));
        $theirs = $this->listFor(Flow::REVIEWER);
        self::assertSame(['give_opinion', 'give_opinion'], array_column($theirs, 'reason'));
        self::assertSame([null, null], array_column($theirs, 'applicant'), 'A reviewer is not told who applied.');
    }

    public function testNobodyElseAsksAnything(): void
    {
        $routes = $this->send(2);
        foreach ([Flow::APPLICANT, Flow::REVIEWER, Flow::HEAD, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertSame([], $this->people($routes, null, $other)['people']);
            $done = $this->ask($routes, [Flow::REVIEWER_TWO], null, 3, $other);
            self::assertSame([[], ['gone', 'gone']], [$done['asked'], array_column($done['skipped'], 'reason')]);
        }
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame([], $this->people($routes)['applications']);
        self::assertSame([], $this->ask($routes, [Flow::REVIEWER])['asked']);
        self::assertSame([], $this->sent);
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM route_opinions'));
    }

    public function testWhatCannotBeReadAsARequestIsRefused(): void
    {
        [$one] = $this->send(1);
        foreach ([
            ['routes' => [], 'reviewers' => [Flow::REVIEWER], 'days' => 3],
            ['routes' => range(1, 51), 'reviewers' => [Flow::REVIEWER], 'days' => 3],
            ['routes' => [$one], 'reviewers' => [], 'days' => 3],
            ['routes' => [$one], 'reviewers' => range(1, 21), 'days' => 3],
            ['routes' => [$one], 'reviewers' => ['13'], 'days' => 3],
            ['routes' => [$one], 'reviewers' => [Flow::REVIEWER], 'days' => 0],
            ['routes' => [$one], 'reviewers' => [Flow::REVIEWER]],
            ['routes' => [$one], 'reviewers' => [Flow::REVIEWER], 'days' => 3, 'message' => str_repeat('a', 4001)],
        ] as $body) {
            self::assertSame(422, $this->api->askSeveral(Flow::request('POST', '/x', Flow::COORDINATOR, $body), [])->getStatusCode(), (string) json_encode($body));
        }
        foreach (['', '?routes=', '?routes=1,x', "?routes={$one}&days=0", '?routes=' . implode(',', range(1, 51))] as $query) {
            self::assertSame(422, $this->api->severalPeople(Flow::request('GET', '/x' . $query, Flow::COORDINATOR), [])->getStatusCode(), $query);
        }
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM route_opinions'));
    }

    /** One reminder and one when the day has passed, for what is still open of them. */
    public function testTheyAreRemindedOnce(): void
    {
        $routes = $this->send(3);
        $done = $this->ask($routes, [Flow::REVIEWER]);
        $this->flow->opinions->answer(Flow::TENANT, Flow::REVIEWER, $done['asked'][0]['id'], 'Fine.');
        // One of its own, due the same day, is not part of them.
        [$alone] = $this->send(1);
        $this->flow->now = $this->flow->now->modify('+1 minute');
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $alone, [Flow::REVIEWER], 3, null);
        $this->forget();

        $this->flow->now = $this->flow->now->modify('+2 days');
        self::assertSame(['reminded' => 3, 'late' => 0], $this->flow->opinions->sweep());
        self::assertSame(['reminded' => 0, 'late' => 0], $this->flow->opinions->sweep());
        self::assertSame(['Reminder, your opinion is needed on 2 applications', 'Reminder, your opinion is needed: Grant request'], array_column($this->sent, 'subject'));
        self::assertStringContainsString('The last day is 24 December 2026.', $this->sent[0]['body']);
        $this->forget();

        $this->flow->now = $this->flow->now->modify('+2 days');
        self::assertSame(['reminded' => 0, 'late' => 3], $this->flow->opinions->sweep());
        $of = fn (string $who): array => array_values(array_filter($this->sent, static fn (array $mail): bool => $mail['to'] === $who));
        self::assertSame(['Your opinion is still needed on 2 applications', 'Your opinion is still needed: Grant request'], array_column($of('omar@example.test'), 'subject'));
        // Whoever asked hears of them as one too.
        $asker = $of('rana@example.test');
        self::assertCount(2, $asker);
        self::assertSame('An opinion is late on 2 applications', $asker[0]['subject']);
        self::assertStringContainsString('Reviewer Omar has not sent an opinion on 2 applications.', $asker[0]['body']);
        self::assertStringContainsString('https://app.example.test/admin/reviews', $asker[0]['body']);
    }

    public function testTakingThemBackTellsEachOnce(): void
    {
        $done = $this->ask($this->send(3), [Flow::REVIEWER, Flow::REVIEWER_TWO]);
        $ids = array_column($done['asked'], 'id');
        $this->flow->opinions->answer(Flow::TENANT, Flow::REVIEWER, $ids[0], 'Fine.');
        $this->forget();
        $before = count($this->noticesTo(Flow::REVIEWER_TWO));

        self::assertSame(['taken_back' => [], 'left' => $ids], $this->takeBack($ids, Flow::MEMBER));
        $result = $this->takeBack($ids, Flow::COORDINATOR);
        self::assertSame([array_slice($ids, 1), [$ids[0]]], [$result['taken_back'], $result['left']]);
        $notices = array_slice($this->noticesTo(Flow::REVIEWER_TWO), $before);
        self::assertSame(['Your opinion is no longer needed on 3 applications'], array_column($notices, 'subject'));
        self::assertSame([], $this->sent, 'No email about it, as for one.');
        self::assertSame(5, $this->flow->count("SELECT COUNT(*) FROM audit_log WHERE action = 'route.opinion_cancelled'"));
    }

    public function testInArabicTheNumberHasItsOwnWord(): void
    {
        $this->flow->settings->setGlobal(SettingsRegistry::LOCALE, 'ar-JO');
        $this->ask($this->send(2), [Flow::REVIEWER]);
        $this->ask($this->send(11), [Flow::REVIEWER]);
        self::assertSame(['مطلوب رأيك في طلبين', 'مطلوب رأيك في 11 طلبًا'], array_column($this->sent, 'subject'));
        self::assertStringContainsString('لا يقرأ رأيك إلا من يتولى الطلبين، ولا يصل إلى مقدّميهما.', $this->sent[0]['body']);
        self::assertStringContainsString('طلب منك Coordinator Rana رأيك في 11 طلبًا. آخر يوم للرد 24 كانون الأول 2026.', $this->sent[1]['body']);
    }

    /** Whether each email went is kept, and none of its words. */
    public function testItIsKeptWhetherEachEmailWent(): void
    {
        $routes = $this->send(3);
        $this->ask([$routes[0], $routes[1]], [Flow::REVIEWER]);
        $this->refuses = true;
        $done = $this->ask([$routes[2]], [Flow::REVIEWER]);
        self::assertCount(1, $done['asked'], 'A mail server that refuses undoes nothing.');

        $stmt = $this->flow->pdo->query(
            "SELECT d.tenant_id, d.status, d.error, n.type, n.recipient_profile_id, n.subject, n.body, n.data
               FROM notification_deliveries d JOIN notifications n ON n.id = d.notification_id WHERE d.channel = 'email' ORDER BY d.id"
        );
        assert($stmt !== false);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(['sent', 'failed'], array_column($rows, 'status'));
        foreach ($rows as $row) {
            self::assertSame([Flow::TENANT, OpinionNotifier::REQUESTED, null, '', ''], [(int) $row['tenant_id'], $row['type'], $row['recipient_profile_id'], $row['subject'], $row['body']]);
            self::assertSame(['profile_id' => Flow::REVIEWER], json_decode((string) $row['data'], true));
            self::assertStringNotContainsString('@', (string) $row['error']);
        }
    }

    /** @return list<array{to: string, subject: string, body: string}> */
    private function mails(): array
    {
        return $this->sent;
    }

    /** What was sent until now is no longer looked at. */
    private function forget(): void
    {
        $this->sent = [];
    }

    /** @return list<int> the routes */
    private function send(int $count): array
    {
        return array_map(fn (): int => (int) $this->flow->send()[1]['id'], range(1, $count));
    }

    /** @return array<string, mixed> */
    private function route(int $id): array
    {
        return $this->flow->routes->findById($id, Flow::TENANT) ?? throw new \LogicException('no route');
    }

    /** @return list<array<string, mixed>> */
    private function listFor(int $by): array
    {
        return array_values(self::ok($this->api->several(Flow::request('GET', '/x', $by), [])));
    }

    /**
     * @param list<int> $routes
     * @return array<string, mixed>
     */
    private function people(array $routes, ?int $days = null, int $by = Flow::COORDINATOR): array
    {
        return self::ok($this->api->severalPeople(Flow::request('GET', '/x?routes=' . implode(',', $routes) . ($days === null ? '' : "&days={$days}"), $by), []));
    }

    /**
     * @param list<int> $routes
     * @param list<int> $reviewers
     * @return array<string, mixed>
     */
    private function ask(array $routes, array $reviewers, ?string $message = null, int $days = 3, int $by = Flow::COORDINATOR): array
    {
        return self::ok($this->api->askSeveral(Flow::request('POST', '/x', $by, ['routes' => $routes, 'reviewers' => $reviewers, 'days' => $days, 'message' => $message]), []));
    }

    /**
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private function takeBack(array $ids, int $by): array
    {
        return self::ok($this->api->takeBack(Flow::request('POST', '/x', $by, ['opinions' => $ids]), []));
    }

    /** @return array<mixed> */
    private static function ok(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return Flow::body($response)['data'];
    }

    /** @return list<array{type: string, to: int, subject: string, data: array<string, mixed>}> */
    private function noticesTo(int $who): array
    {
        return array_values(array_filter($this->flow->notices(), static fn (array $one): bool => $one['to'] === $who));
    }
}
