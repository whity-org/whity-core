<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\GuidedReviewsApiHandler;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\Question\RouteQuestionNotifier;
use Whity\Core\Document\Question\RouteQuestions;
use Whity\Core\Document\RouteTemplate\GuidedDecision;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\RouteTemplate\ReviewNotes;
use Whity\Core\Document\RouteTemplate\ReviewSettled;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;

/** WHIT-2156: every application and how far it is, and what became of the notes on one. */
final class ReviewProgressRealEngineTest extends TestCase
{
    private Flow $flow;
    private ReviewNotes $notes;
    private RouteQuestions $questions;
    private GuidedReviewEmail $email;
    private BrandedEmailSender $sender;
    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->flow = $f = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $template = $f->template([], 'Guided');
        $f->formId = $f->form($template, 'guided_form');
        $f->templates->update($template, Flow::TENANT, 'Guided', null, true);
        $f->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES
            (" . Flow::APPLICANT . ", 'applicant@example.test', TRUE, TRUE, CURRENT_TIMESTAMP), (" . Flow::COORDINATOR . ", 'first@example.test', TRUE, TRUE, CURRENT_TIMESTAMP)");
        $guided = new GuidedReview($f->templates);
        $edges = new RouteEdgeRepository($f->pdo);
        $this->notes = new ReviewNotes($f->pdo, $guided, $f->routes, $f->steps, $edges, $f->recipients);
        $this->notes->subscribe($f->hooks);
        $this->questions = new RouteQuestions($f->pdo, $guided, $f->routes, $f->steps, $edges, $f->recipients, fn (): \DateTimeImmutable => $f->now);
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
        $this->sender = new BrandedEmailSender($mailer, new EmailLayout(), $f->settings);
        $this->sender->useGate(new EmailGate($f->settings, $f->pdo));
        $emails = new ProfileEmailRepository($f->pdo);
        $this->email = new GuidedReviewEmail($f->pdo, $guided, $f->routes, $f->steps, $edges, $f->fields, $emails, $this->sender, 'https://app.example.test');
        $this->questions->notifyWith(new RouteQuestionNotifier($f->dispatcher(), $f->settings, $this->email, $emails, $this->sender, 'https://app.example.test'));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testOnePageFollowsAnApplicationFromStartToEnd(): void
    {
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $row = $this->all(Flow::COORDINATOR)['applications'][0];
        self::assertSame([$id, 'you', [], 0, 'Applicant Huda', null], [$row['route_id'], $row['with'], $row['people'], $row['more'], $row['applicant'], $row['outcome']]);
        self::assertSame(['sent' => 'done', 'review' => 'now', 'opinions' => 'next', 'decision' => 'next'], $this->line($row));
        self::assertSame('flow_head', $row['decider']);

        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $id, [Flow::REVIEWER], 3, null);
        $row = $this->all(Flow::COORDINATOR)['applications'][0];
        self::assertSame(['reviewers', ['Reviewer Omar'], true], [$row['with'], $row['people'], $row['due_at'] !== null]);
        self::assertSame(['sent' => 'done', 'review' => 'done', 'opinions' => 'now', 'decision' => 'next'], $this->line($row));

        $this->opinion($id, Flow::REVIEWER, 'changes', [['part' => 'field:budget', 'text' => 'Say why.']]);
        $row = $this->all(Flow::COORDINATOR)['applications'][0];
        self::assertSame(['you', 1], [$row['with'], $row['undecided']]);
        self::assertSame('done', $this->line($row)['opinions']);

        $opinion = $this->flow->opinionRows->listForRoute($id, Flow::TENANT)[0]['id'];
        $this->flow->opinions->decide(Flow::TENANT, Flow::COORDINATOR, $opinion, 'kept', null, 'field:budget');
        $this->act(Flow::COORDINATOR, $submission, RouteAction::SENT_BACK, 'Say why.');
        $row = $this->all(Flow::COORDINATOR)['applications'][0];
        self::assertSame(['applicant', 1], [$row['with'], $row['sent_notes']]);

        $this->flow->resubmit($submission);
        $this->act(Flow::COORDINATOR, $submission, RouteAction::FORWARDED);
        $row = $this->all(Flow::COORDINATOR)['applications'][0];
        self::assertSame(['decision', ['Head Lina']], [$row['with'], $row['people']]);

        $this->act(Flow::HEAD, $submission, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $row = $this->all(Flow::COORDINATOR)['applications'][0];
        self::assertSame(['finished', 'approved'], [$row['with'], $row['outcome']]);
        self::assertNotContains('now', $this->line($row));

        // Its certificate waits for a signature: with whoever approved it.
        $this->flow->pdo->exec("INSERT INTO route_certificates (tenant_id, route_id) VALUES (1, {$id})");
        $row = $this->all(Flow::COORDINATOR)['applications'][0];
        self::assertSame(['certificate', ['Head Lina'], 0], [$row['with'], $row['people'], $row['more']]);
    }

    public function testOnlyThoseItReachedAtAReviewStageFindIt(): void
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        $this->opinion((int) $route['id'], Flow::REVIEWER, 'good', []);
        $this->act(Flow::COORDINATOR, $submission, RouteAction::FORWARDED);

        self::assertCount(1, $this->all(Flow::COORDINATOR_TWO)['applications']);
        foreach ([Flow::HEAD, Flow::REVIEWER, Flow::APPLICANT, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertSame([], $this->all($other)['applications']);
        }
        self::assertSame(['applications' => [], 'answered' => []], $this->list()->all(Flow::OTHER, Flow::COORDINATOR));
        // The reviewer finds what they answered, without who applied.
        $answered = $this->all(Flow::REVIEWER)['answered'];
        self::assertSame([$submission, 'Coordinator Rana'], [$answered[0]['subject_id'], $answered[0]['to']]);
        self::assertArrayNotHasKey('applicant', $answered[0]);
        self::assertSame([], $this->all(Flow::REVIEWER_TWO)['answered']);
    }

    public function testTheListSaysWhatTheReviewersSaidAndWhatTheHeadNeeds(): void
    {
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $id, [Flow::REVIEWER], null, 'Look at the budget.');
        self::assertSame('Look at the budget.', $this->list()->forPerson(Flow::TENANT, Flow::REVIEWER)[0]['message']);
        $this->opinion($id, Flow::REVIEWER, 'changes', [['part' => 'field:budget', 'text' => 'Say why.'], ['part' => 'field:subject', 'text' => 'Shorter.']]);

        $item = $this->list()->forPerson(Flow::TENANT, Flow::COORDINATOR)[0];
        self::assertSame('opinions', $item['state']);
        self::assertSame([['name' => 'Reviewer Omar', 'overall' => 'changes', 'notes' => 2]], $item['answers']['people']);
        self::assertSame(2, $item['answers']['notes']);
        self::assertSame(2, array_sum(array_column($item['answers']['sections'], 'notes')));

        $opinion = $this->flow->opinionRows->listForRoute($id, Flow::TENANT)[0]['id'];
        foreach (['field:budget', 'field:subject'] as $part) {
            $this->flow->opinions->decide(Flow::TENANT, Flow::COORDINATOR, $opinion, 'removed', null, $part);
        }
        $this->act(Flow::COORDINATOR, $submission, RouteAction::FORWARDED);
        self::assertSame(['notes' => 2, 'settled' => 2, 'readers' => 1], $this->list()->forPerson(Flow::TENANT, Flow::HEAD)[0]['settled']);
    }

    public function testTheSummaryFollowsEachNoteUntilItIsSettled(): void
    {
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['id'];
        self::assertSame(['notes' => 0, 'questions' => 0, 'settled' => 0, 'items' => [], 'readers' => 0], $this->settled($id, Flow::COORDINATOR));

        $this->notes->write(Flow::TENANT, Flow::COORDINATOR, $id, 'subject', 'Say it in one line.');
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $id, [Flow::REVIEWER], null, null);
        $this->opinion($id, Flow::REVIEWER, 'changes', [['part' => 'field:budget', 'text' => 'Say why.']]);
        self::assertSame(['subject' => 'to_send', 'budget' => 'undecided'], $this->states($id, Flow::COORDINATOR));
        // Somebody's unsent note is theirs alone.
        self::assertSame(['budget' => 'undecided'], $this->states($id, Flow::COORDINATOR_TWO));

        $opinion = $this->flow->opinionRows->listForRoute($id, Flow::TENANT)[0]['id'];
        $this->flow->opinions->decide(Flow::TENANT, Flow::COORDINATOR, $opinion, 'kept', null, 'field:budget');
        $this->act(Flow::COORDINATOR, $submission, RouteAction::SENT_BACK, 'Two things.');
        self::assertSame(['subject' => 'sent', 'budget' => 'sent'], $this->states($id, Flow::COORDINATOR));

        // The budget is changed; the subject is as it was.
        $this->flow->resubmit($submission);
        self::assertSame(['subject' => 'sent', 'budget' => 'changed'], $this->states($id, Flow::COORDINATOR));

        $this->questions->ask(Flow::TENANT, Flow::COORDINATOR, $id, 'budget', 'One year?');
        self::assertSame('asked', $this->states($id, Flow::COORDINATOR)['budget']);
        $question = $this->questions->page(Flow::TENANT, Flow::APPLICANT, $id)['questions'][0]['id'] ?? 0;
        $this->questions->write(Flow::TENANT, Flow::APPLICANT, $question, 'Yes.');
        self::assertSame('changed', $this->states($id, Flow::COORDINATOR)['budget']);

        $this->act(Flow::COORDINATOR, $submission, RouteAction::FORWARDED);
        $head = $this->settled($id, Flow::HEAD);
        self::assertSame([2, 1, 1, 1], [$head['notes'], $head['questions'], $head['settled'], $head['readers']]);
        self::assertStringNotContainsString('Say why', (string) json_encode($head));
    }

    public function testOnlyThoseWhoHoldAStageReadTheSummary(): void
    {
        [, $route] = $this->flow->send();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        foreach ([Flow::COORDINATOR => 200, Flow::COORDINATOR_TWO => 200, Flow::REVIEWER => 404, Flow::APPLICANT => 404, Flow::HEAD => 404, Flow::STRANGER => 404] as $who => $status) {
            self::assertSame($status, $this->api()->settled(Flow::request('GET', '/x', $who), ['routeId' => (string) $route['id']])->getStatusCode());
        }
    }

    public function testTheApplicantIsToldOnceForEachTurnAndNeverByWhom(): void
    {
        $this->flow->settings->setTenant(Flow::TENANT, SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app,email');
        [$submission, $route] = $this->flow->send();
        $id = (int) $route['id'];
        $this->sent = [];
        $this->questions->ask(Flow::TENANT, Flow::COORDINATOR, $id, 'budget', 'Is it for one year?');
        $this->questions->ask(Flow::TENANT, Flow::COORDINATOR, $id, 'budget', 'Or for two?');

        $mails = array_values(array_filter($this->mails(), static fn (array $mail): bool => $mail['to'] === 'applicant@example.test'));
        self::assertCount(1, $mails);
        self::assertStringContainsString('Is it for one year?', $mails[0]['body']);
        self::assertStringContainsString("my-form-submissions?id={$submission}", $mails[0]['body']);
        self::assertStringNotContainsString('Rana', $mails[0]['subject'] . $mails[0]['body']);
        $told = array_values(array_filter($this->flow->notices(), static fn (array $n): bool => $n['type'] === RouteQuestionNotifier::ASKED));
        self::assertCount(1, $told);
        self::assertStringNotContainsString('Rana', (string) json_encode($told));

        $page = $this->questions->page(Flow::TENANT, Flow::COORDINATOR, $id);
        self::assertTrue($page['emailed'] ?? null);
        $this->questions->write(Flow::TENANT, Flow::APPLICANT, $page['questions'][0]['id'] ?? 0, 'One year.');
        $sent = $this->mails();
        $last = $sent[count($sent) - 1];
        self::assertSame('first@example.test', $last['to']);
        self::assertStringNotContainsString('One year.', $last['body']);
    }

    /** @return list<array{to: string, subject: string, body: string}> */
    private function mails(): array
    {
        return $this->sent;
    }

    /** @param list<array{part: string, text: string}> $parts */
    private function opinion(int $routeId, int $reviewer, string $overall, array $parts): void
    {
        foreach ($this->flow->opinionRows->listForRoute($routeId, Flow::TENANT) as $row) {
            if ($row['reviewer_profile_id'] === $reviewer && $row['answered_at'] === null) {
                self::assertTrue($this->flow->opinions->answerInParts(Flow::TENANT, $reviewer, $row['id'], $overall, $parts, null));

                return;
            }
        }
        self::fail('Nobody asked them.');
    }

    /** @return array{applications: list<array<string, mixed>>, answered: list<array<string, mixed>>} */
    private function all(int $who): array
    {
        return $this->list()->all(Flow::TENANT, $who);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function line(array $row): array
    {
        return array_column($row['progress'], 'state', 'part');
    }

    /** @return array<string, mixed> */
    private function settled(int $routeId, int $who): array
    {
        return Flow::body($this->api()->settled(Flow::request('GET', '/x', $who), ['routeId' => (string) $routeId]))['data'];
    }

    /** @return array<string, string> */
    private function states(int $routeId, int $who): array
    {
        return array_column($this->settled($routeId, $who)['items'], 'state', 'field');
    }

    private function list(): GuidedReviewList
    {
        $f = $this->flow;

        return new GuidedReviewList($f->pdo, $f->steps, new RouteEdgeRepository($f->pdo), $f->recipients, $f->fields);
    }

    private function api(): GuidedReviewsApiHandler
    {
        return new GuidedReviewsApiHandler(
            $this->list(),
            $this->email,
            $this->flow->router,
            (new \ReflectionClass(GuidedSendBack::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(GuidedDecision::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(RouteCertificates::class))->newInstanceWithoutConstructor(),
            new ReviewSettled($this->flow->pdo, $this->flow->opinionRows, $this->flow->events, $this->flow->versions),
            $this->flow->recipients,
        );
    }

    private function act(int $by, int $submission, string $action, ?string $note = null, ?string $verdict = null): void
    {
        $this->flow->router->act(Flow::TENANT, $by, $this->flow->routeOf($submission), $action, $note, $verdict);
    }
}
