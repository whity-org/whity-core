<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\TwoConnections;
use Whity\Api\GuidedReviewsApiHandler;
use Whity\Core\Agent\ReviewProposalPreviews;
use Whity\Core\Document\Opinion\OpinionNotifier;
use Whity\Core\Document\RouteTemplate\GuidedDecision;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Form\FormSentBackEmail;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Tools\ProposalDiffRegistry;
use Whity\Sdk\Mcp\McpToolContext;

/**
 * WHIT-2357: a coordinator's AI app lists the applications, asks a reviewer,
 * chooses the notes and sends them on. A person approves each step after reading
 * the email that goes out. The applicant, a reviewer, a stranger and another
 * workspace get nothing from any of it.
 * On SQLite, and on PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class ReviewThroughAppRealEngineTest extends TestCase
{
    use TwoConnections;

    private const ASK = 'post_api_routes_routeid_opinions';
    private const NOTES = 'post_api_routes_routeid_opinion_notes';
    private const ACT = 'post_api_routes_routeid_actions';

    private Flow $flow;
    private GuidedReviewEmail $email;
    private GuidedSendBack $sendBack;
    private ProposalDiffRegistry $previews;
    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $f = $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $template = $f->template([], 'Guided');
        $f->formId = $f->form($template, 'guided_form');
        $f->templates->update($template, Flow::TENANT, 'Guided', null, true);
        $emails = new ProfileEmailRepository($f->pdo);
        foreach ([Flow::HEAD => 'head', Flow::APPLICANT => 'applicant', Flow::REVIEWER => 'omar'] as $profile => $name) {
            $f->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
                VALUES ({$profile}, '{$name}@example.test', TRUE, TRUE, CURRENT_TIMESTAMP)");
        }
        $mailer = new class (function (array $mail): void {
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
        $sender = new BrandedEmailSender($mailer, new EmailLayout(), $f->settings);
        $sender->useGate(new EmailGate($f->settings, $f->pdo));
        $f->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app,email');
        $f->opinions->notifyWith(new OpinionNotifier($f->dispatcher(), $f->settings, $sender, $emails, 'https://app.example.test'));
        $this->email = new GuidedReviewEmail(
            $f->pdo,
            new GuidedReview($f->templates),
            $f->routes,
            $f->steps,
            new RouteEdgeRepository($f->pdo),
            $f->fields,
            $emails,
            $sender,
            'https://app.example.test',
            new \Whity\Core\Notification\NotificationRepository($f->pdo),
        );
        $this->email->subscribe($f->hooks);
        $sentBack = new FormSentBackEmail($f->pdo, $emails, $sender, 'https://app.example.test', $this->email);
        $sentBack->subscribe($f->hooks);
        (new RoutingNotifications($f->dispatcher(), $f->settings, $f->pdo, reviewsEmailed: $this->email, recipients: $f->recipients))->subscribe($f->hooks);
        $this->sendBack = new GuidedSendBack($this->email, $f->steps, $f->recipients, $sentBack);
        $this->previews = new ProposalDiffRegistry();
        (new ReviewProposalPreviews($f->pdo, $f->routes, $f->router, $f->opinions, $this->email, $this->sendBack))->registerOn($this->previews);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheListSaysWhoHasEachWhoWasAskedAndFindsOneByItsSubmission(): void
    {
        [$first, $asked] = $this->flow->send();
        [$second, $waiting] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $asked['id'], [Flow::REVIEWER], 3, null);

        $all = array_column($this->queue(Flow::COORDINATOR), null, 'submission_id');
        self::assertCount(2, $all);
        self::assertSame((int) $asked['id'], $all[$first]['route_id']);
        self::assertSame(['reviewers', ['Reviewer Omar'], '2026-12-24 09:00:00'], [$all[$first]['with'], $all[$first]['reviewers'], $all[$first]['due_at']]);
        self::assertSame(['you', [], null, false], [$all[$second]['with'], $all[$second]['reviewers'], $all[$second]['due_at'], $all[$second]['late']]);
        self::assertSame(['Coordinator', ['Coordinator Rana', 'Coordinator Sami'], 'Applicant Huda'], [$all[$second]['stage'], $all[$second]['holders'], $all[$second]['applicant']]);

        self::assertSame([$first], array_column($this->queue(Flow::COORDINATOR, '?with=reviewers'), 'submission_id'));
        self::assertSame([$first], array_column($this->queue(Flow::COORDINATOR, '?reviewer=omar'), 'submission_id'));
        self::assertSame([$second], array_column($this->queue(Flow::COORDINATOR, "?submission_id={$second}"), 'submission_id'));
        self::assertSame([], $this->queue(Flow::COORDINATOR, '?min_days=5000'));
        self::assertSame(422, $this->reviews()->queue(Flow::request('GET', '/x?with=nowhere', Flow::COORDINATOR))->getStatusCode());
        self::assertSame(422, $this->reviews()->queue(Flow::request('GET', '/x?min_days=soon', Flow::COORDINATOR))->getStatusCode());

        // The state is the one an act compares with.
        $act = ['action' => RouteAction::FORWARDED, 'seen' => $all[$second]['state']];
        self::assertSame(201, $this->act($waiting, Flow::COORDINATOR, $act)->getStatusCode());
        self::assertSame(['decision'], array_column($this->queue(Flow::COORDINATOR, "?submission_id={$second}"), 'with'));
    }

    public function testNobodyElseGetsAnApplicationFromTheList(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], 3, null);

        foreach ([Flow::APPLICANT, Flow::REVIEWER, Flow::REVIEWER_TWO, Flow::HEAD, Flow::MEMBER, Flow::STRANGER] as $person) {
            self::assertSame([], $this->queue($person), "person {$person}");
        }
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame([], $this->queue(Flow::COORDINATOR), 'another workspace');
    }

    /** What the person approves is the email that goes out, and only they read the names. */
    public function testAskingShowsWhoIsAskedAndTheirEmail(): void
    {
        [, $route] = $this->flow->send();
        $arguments = ['routeId' => (int) $route['id'], 'reviewers' => [Flow::REVIEWER], 'days' => 3, 'message' => 'Is the budget right?'];
        $rows = $this->rows(self::ASK, $arguments, Flow::COORDINATOR);

        self::assertSame(['application', 'reviewers', 'days', 'message', 'reviewer_email'], array_keys($rows));
        self::assertSame(['Reviewer Omar', true], [$rows['reviewers']['after'], $rows['reviewers']['peopleOnly'] ?? false]);
        self::assertSame([], $this->sent, 'reading it asks nobody');

        self::assertNull($this->flow->opinionsApi()->askRefusal($this->call($arguments, Flow::COORDINATOR), $this->in($route)));
        self::assertSame(201, $this->flow->opinionsApi()->ask($this->call($arguments, Flow::COORDINATOR), $this->in($route))->getStatusCode());
        self::assertSame(['omar@example.test'], array_column($this->sent, 'to'));
        $this->assertWasShown($rows['reviewer_email']['after']);

        $again = $this->flow->opinionsApi()->askRefusal($this->call($arguments, Flow::COORDINATOR), $this->in($route));
        self::assertSame(422, $again?->getStatusCode(), 'asked already: nobody is asked to approve it again');
        $wrong = $this->flow->opinionsApi()->askRefusal($this->call(['reviewers' => [Flow::MEMBER]], Flow::COORDINATOR), $this->in($route));
        self::assertSame(422, $wrong?->getStatusCode(), 'not a reviewer');
    }

    public function testSeveralNotesAreChosenInOneGoAndGoBackInTheEmailThatWasRead(): void
    {
        [, $route] = $this->flow->send();
        $ids = $this->answered($route);
        $arguments = ['routeId' => (int) $route['id'], 'choices' => [
            ['opinion_id' => $ids[Flow::REVIEWER], 'decision' => 'edited', 'text' => 'Please explain the budget.'],
            ['opinion_id' => $ids[Flow::REVIEWER_TWO], 'decision' => 'removed'],
        ]];
        $rows = $this->previews->diffFor(self::NOTES, $arguments, Flow::TENANT, $this->as(Flow::COORDINATOR));
        self::assertNotNull($rows);
        self::assertSame(['application', 'note', 'note', 'email_when_sent_back'], array_column($rows, 'label'));
        self::assertSame(['Budget is too high!', 'Please explain the budget.'], [$rows[1]['before'] ?? null, $rows[1]['after']]);
        self::assertSame('Good', $rows[2]['before'] ?? null);
        self::assertStringContainsString('“Please explain the budget.”', $rows[3]['after']);

        $this->sent = [];
        self::assertNull($this->flow->opinionsApi()->chooseNotesRefusal($this->call($arguments, Flow::COORDINATOR), $this->in($route)));
        self::assertSame(0, $this->flow->count("SELECT COUNT(*) FROM route_opinion_notes WHERE kind <> 'original'"), 'a check writes nothing');
        $done = $this->flow->opinionsApi()->chooseNotes($this->call($arguments, Flow::COORDINATOR), $this->in($route));
        self::assertSame(200, $done->getStatusCode());
        $note = Flow::body($done)['data']['note'];
        self::assertSame('Please explain the budget.', $note);
        self::assertSame([], $this->sent, 'choosing sends nothing');

        $back = ['routeId' => (int) $route['id'], 'action' => RouteAction::SENT_BACK, 'note' => $note];
        $shown = $this->rows(self::ACT, $back, Flow::COORDINATOR);
        self::assertSame($rows[3]['after'], $shown['applicant_email']['after']);
        self::assertNull($this->flow->routesApi()->actRefusal($this->call($back, Flow::COORDINATOR), $this->in($route)));
        self::assertSame(201, $this->act($route, Flow::COORDINATOR, $back)->getStatusCode());
        self::assertSame(['applicant@example.test'], array_column($this->sent, 'to'));
        $this->assertWasShown($shown['applicant_email']['after']);
        foreach (['Omar', 'Dana', 'Good'] as $kept) {
            self::assertStringNotContainsString($kept, $shown['applicant_email']['after'] . $this->sent[0]['body']);
        }
    }

    public function testOneChoiceThatCannotBeMadeChangesNone(): void
    {
        [, $route] = $this->flow->send();
        $ids = $this->answered($route);
        [, $other] = $this->flow->send();
        $elsewhere = $this->answered($other)[Flow::REVIEWER];
        $kept = ['opinion_id' => $ids[Flow::REVIEWER], 'decision' => 'kept'];

        foreach ([
            'changed since' => [409, ['opinion_id' => $ids[Flow::REVIEWER_TWO], 'decision' => 'kept', 'seen' => 1_000_000]],
            'no words' => [422, ['opinion_id' => $ids[Flow::REVIEWER_TWO], 'decision' => 'edited', 'text' => ' ']],
            'twice' => [422, $kept],
            'not a choice' => [422, ['opinion_id' => $ids[Flow::REVIEWER_TWO], 'decision' => 'maybe']],
            'another application' => [404, ['opinion_id' => $elsewhere, 'decision' => 'kept']],
        ] as $why => [$status, $bad]) {
            $request = $this->call(['choices' => [$kept, $bad]], Flow::COORDINATOR);
            self::assertSame($status, $this->flow->opinionsApi()->chooseNotesRefusal($request, $this->in($route))?->getStatusCode(), $why);
            self::assertSame($status, $this->flow->opinionsApi()->chooseNotes($request, $this->in($route))->getStatusCode(), $why);
        }
        self::assertSame(422, $this->flow->opinionsApi()->chooseNotes($this->call(['choices' => []], Flow::COORDINATOR), $this->in($route))->getStatusCode());
        self::assertSame(0, $this->flow->count("SELECT COUNT(*) FROM route_opinion_notes WHERE kind <> 'original'"));
    }

    public function testPassingOnShowsWhoDecidesAndTheirEmail(): void
    {
        [, $route] = $this->flow->send();
        $arguments = ['routeId' => (int) $route['id'], 'action' => RouteAction::FORWARDED, 'note' => 'I suggest approving.'];
        $rows = $this->rows(self::ACT, $arguments, Flow::COORDINATOR);
        self::assertSame(['application', 'action', 'people', 'note', 'email'], array_keys($rows));
        self::assertSame('Head Lina', $rows['people']['after']);

        $this->sent = [];
        self::assertSame(201, $this->act($route, Flow::COORDINATOR, $arguments)->getStatusCode());
        self::assertSame(['head@example.test'], array_column($this->sent, 'to'));
        $this->assertWasShown($rows['email']['after']);
    }

    /** The applicant's app least of all: a preview would name the reviewers. */
    public function testNobodyElseIsShownAnythingOrAskedToApprove(): void
    {
        [, $route] = $this->flow->send();
        $ids = $this->answered($route);
        $ask = ['routeId' => (int) $route['id'], 'reviewers' => [Flow::REVIEWER]];
        $choose = ['routeId' => (int) $route['id'], 'choices' => [['opinion_id' => $ids[Flow::REVIEWER], 'decision' => 'kept']]];
        $back = ['routeId' => (int) $route['id'], 'action' => RouteAction::SENT_BACK, 'note' => 'Change it.'];
        $nobody = function (int $tenant, int $person) use ($route, $ask, $choose, $back): void {
            foreach ([self::ASK => $ask, self::NOTES => $choose, self::ACT => $back] as $tool => $arguments) {
                self::assertNull($this->previews->diffFor($tool, $arguments, $tenant, new McpToolContext($tenant, $person)), "{$tool} for {$person}");
            }
            $api = $this->flow->opinionsApi();
            self::assertSame(404, $api->list(Flow::request('GET', '/x', $person), $this->in($route))->getStatusCode(), "reading for {$person}");
            self::assertSame(404, $api->askRefusal($this->call($ask, $person), $this->in($route))?->getStatusCode(), "asking for {$person}");
            self::assertSame(404, $api->chooseNotesRefusal($this->call($choose, $person), $this->in($route))?->getStatusCode(), "notes for {$person}");
            self::assertSame(404, $api->chooseNotes($this->call($choose, $person), $this->in($route))->getStatusCode(), "choosing for {$person}");
        };
        foreach ([Flow::APPLICANT, Flow::REVIEWER, Flow::REVIEWER_TWO, Flow::MEMBER, Flow::STRANGER] as $person) {
            $nobody(Flow::TENANT, $person);
        }
        TenantContext::setTenantId(Flow::OTHER);
        $nobody(Flow::OTHER, Flow::COORDINATOR);
        $nobody(Flow::OTHER, Flow::STRANGER);
        self::assertSame(0, $this->flow->count("SELECT COUNT(*) FROM route_opinion_notes WHERE kind <> 'original'"));
    }

    /**
     * Both reviewers answer.
     *
     * @param array<string, mixed> $route
     * @return array<int, int> the opinion's id by reviewer
     */
    private function answered(array $route): array
    {
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER, Flow::REVIEWER_TWO], 3, null);
        $ids = [];
        foreach ($this->flow->opinionRows->listForRoute((int) $route['id'], Flow::TENANT) as $row) {
            $ids[(int) $row['reviewer_profile_id']] = (int) $row['id'];
        }
        self::assertTrue($this->flow->opinions->answer(Flow::TENANT, Flow::REVIEWER, $ids[Flow::REVIEWER], 'Budget is too high!'));
        self::assertTrue($this->flow->opinions->answer(Flow::TENANT, Flow::REVIEWER_TWO, $ids[Flow::REVIEWER_TWO], 'Good'));

        return $ids;
    }

    /** Every line of what was shown is in the email that went out. */
    private function assertWasShown(mixed $shown): void
    {
        self::assertIsString($shown);
        self::assertCount(1, $this->sent);
        $flat = static fn (string $text): string => (string) preg_replace('/\s+/u', ' ', $text);
        $mail = $flat($this->sent[0]['subject'] . ' ' . $this->sent[0]['body']);
        foreach (array_filter(array_map(trim(...), explode("\n", $shown)), static fn (string $line): bool => $line !== '') as $line) {
            self::assertStringContainsString(trim($flat($line), '“”'), $mail);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, array<string, mixed>> by label
     */
    private function rows(string $tool, array $arguments, int $person): array
    {
        $rows = $this->previews->diffFor($tool, $arguments, Flow::TENANT, $this->as($person));
        self::assertNotNull($rows);

        return array_column($rows, null, 'label');
    }

    private function as(int $person): McpToolContext
    {
        return new McpToolContext(Flow::TENANT, $person);
    }

    /** @param array<string, mixed> $arguments */
    private function call(array $arguments, int $person): \Whity\Core\Request
    {
        unset($arguments['routeId']);

        return Flow::request('POST', '/x', $person, $arguments);
    }

    /**
     * @param array<string, mixed> $route
     * @param array<string, mixed> $body
     */
    private function act(array $route, int $person, array $body): \Whity\Core\Response
    {
        return $this->flow->routesApi()->act($this->call($body, $person), $this->in($route));
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, string>
     */
    private function in(array $route): array
    {
        return ['routeId' => (string) $route['id']];
    }

    /** @return list<array<string, mixed>> */
    private function queue(int $person, string $query = ''): array
    {
        $response = $this->reviews()->queue(Flow::request('GET', '/x' . $query, $person));
        self::assertSame(200, $response->getStatusCode());

        return Flow::body($response)['data'];
    }

    private function reviews(): GuidedReviewsApiHandler
    {
        $f = $this->flow;

        return new GuidedReviewsApiHandler(
            new GuidedReviewList($f->pdo, $f->steps, new RouteEdgeRepository($f->pdo), $f->recipients, $f->fields),
            $this->email,
            $f->router,
            $this->sendBack,
            (new \ReflectionClass(GuidedDecision::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(RouteCertificates::class))->newInstanceWithoutConstructor(),
        );
    }
}
