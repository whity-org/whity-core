<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\TwoConnections;
use Whity\Api\FormSubmissionWithdrawalApiHandler;
use Whity\Api\GuidedReviewsApiHandler;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentWithdrawal;
use Whity\Core\Document\Embed\DocumentEmbedRegistry;
use Whity\Core\Document\Fields\DocumentFieldRegistry;
use Whity\Core\Document\Print\SourceDocumentPrinter;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteFinalisationRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\RouteTemplate\GuidedDecision;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\RouteTemplate\RouteCertificateRepository;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Form\CertificateReadyEmail;
use Whity\Core\Form\FormDecisionEmail;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\Print\FormPrintoutService;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Response;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * The final decision on the easy review pages, and the certificate signed by
 * hand (WHIT-1866): until somebody says it is ready, nothing tells the applicant.
 */
final class GuidedDecisionRealEngineTest extends TestCase
{
    use TwoConnections;

    private const PLACE = "The committee's office, Sunday to Thursday, 9 to 2.";

    private Flow $flow;
    private int $template;
    private BrandedEmailSender $sender;
    private GuidedReviewEmail $reviews;
    private FormDecisionEmail $decision;
    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $pdo = $this->flow->pdo;
        $this->template = $this->flow->template([], 'Guided');
        $this->flow->formId = $this->flow->form($this->template, 'guided_form');
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'project_title', 'text', ['en' => 'Title'], null, false, [], [], null, null, null);
        $this->turn(true, true);
        $pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
            VALUES (" . Flow::APPLICANT . ", 'applicant@example.test', TRUE, TRUE, CURRENT_TIMESTAMP)");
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
        $this->sender = new BrandedEmailSender($mailer, new EmailLayout(), $this->flow->settings);
        $this->sender->useGate(new EmailGate($this->flow->settings, $pdo));
        $this->reviews = new GuidedReviewEmail(
            $pdo,
            new GuidedReview($this->flow->templates),
            $this->flow->routes,
            $this->flow->steps,
            new RouteEdgeRepository($pdo),
            $this->flow->fields,
            new ProfileEmailRepository($pdo),
            $this->sender,
            'https://app.example.test',
        );
        $this->decision = new FormDecisionEmail($pdo, new ProfileEmailRepository($pdo), $this->sender, $this->flow->settings, 'https://app.example.test', null, new DatabaseSharedStore($pdo), $this->reviews);
        $this->decision->subscribe($this->flow->hooks);
        $this->decider()->subscribe($this->flow->hooks, $this->flow->dispatcher(), $this->flow->settings, new SubmissionNames($pdo));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** WHIT-1869: the workspace's language, unless the applicant chose their own. */
    public function testTheCertificateIsInTheWorkspacesLanguage(): void
    {
        [$submission, $route] = $this->passedOn();
        $this->approve($route);
        $pdo = $this->flow->pdo;
        $prints = new FormPrintoutService($pdo, new SourceDocumentPrinter(new DocumentFieldRegistry(), new DocumentEmbedRegistry(), $this->flow->settings), null, $this->flow->settings);
        $lang = static fn (bool $certificate = true): mixed => $prints->payload(Flow::TENANT, $submission, ['routeId' => (int) $route['id'], 'approved' => true, 'certificate' => $certificate])['lang'] ?? null;
        self::assertSame('en', $lang());
        (new TenantSettingsRepository($pdo))->set(Flow::TENANT, 'locale', 'ar');
        self::assertSame(['ar', 'en'], [$lang(), $lang(false)]);
        $pdo->exec("UPDATE profiles SET language_code = 'en' WHERE id = " . Flow::APPLICANT);
        self::assertSame('en', $lang());
        $pdo->exec('UPDATE profiles SET language_code = NULL WHERE id = ' . Flow::APPLICANT);
        $pdo->exec('DELETE FROM route_certificates');
        self::assertSame('en', $lang(), 'Any other final document stays as it was.');
    }

    public function testNothingTellsTheApplicantBeforeTheCertificateIsReady(): void
    {
        [$submission, $route] = $this->passedOn();
        $read = Flow::body($this->decide($route, Flow::HEAD))['data'];
        self::assertTrue($read['certificate']);
        self::assertNull($read['approved'], 'No email goes out for an approval.');
        self::assertSame(['Coordinator Rana', 'Coordinator Rana'], [$read['passed_on_by'], $read['return_to']]);
        self::assertSame(404, $this->certificate($route, Flow::HEAD)->getStatusCode(), 'Not approved yet.');

        $this->approve($route);
        $event = ['tenant_id' => Flow::TENANT, 'route_id' => (int) $route['id'], 'subject_type' => 'form_submission', 'subject_id' => $submission];
        self::assertFalse($this->decision->onFinalised($event));
        self::assertFalse($this->decision->onFinaliseFailed($event));
        self::assertCount(0, $this->mails());

        // What the applicant reads: still in progress, at the head's stage.
        $mine = $this->flow->submissions->find(Flow::TENANT, $submission, Flow::APPLICANT);
        self::assertNotNull($mine);
        self::assertSame(['in progress', null], [$mine['state'], $mine['document_id']]);
        self::assertSame(['in progress'], array_column($this->flow->submissions->listForTenant(Flow::TENANT, null, Flow::APPLICANT), 'state'));
        $progress = $this->flow->progress->forSubmission(Flow::TENANT, $mine, Flow::APPLICANT);
        self::assertSame([['done', null], ['current', null]], array_map(static fn (array $stage): array => [$stage['status'], $stage['outcome']], $progress['stages']));
        self::assertTrue($this->flow->submissions->certificateWaits(Flow::TENANT, $submission));
        $refused = $this->withdraw($submission);
        self::assertSame(409, $refused->getStatusCode());
        self::assertStringNotContainsStringIgnoringCase('decided', $refused->getBody());

        // The office reads what happened, and the head finds it first on their list.
        self::assertSame('completed', $this->flow->submissions->find(Flow::TENANT, $submission)['state'] ?? null);
        self::assertSame(['certificate'], array_column($this->list(Flow::HEAD), 'state'));
        self::assertSame([], $this->list(Flow::COORDINATOR));
        $told = array_values(array_filter($this->flow->notices(), static fn (array $one): bool => ($one['data']['action'] ?? null) === 'decided'));
        self::assertSame([Flow::COORDINATOR], array_column($told, 'to'));
        self::assertSame(['Approved: Orbit study'], array_column($told, 'subject'));
    }

    public function testTheApplicantIsToldOnceWithTheWordsThatWereRead(): void
    {
        [$submission, $route] = $this->passedOn();
        $this->approve($route);
        $read = Flow::body($this->certificate($route, Flow::HEAD))['data'];
        self::assertSame(['none', '', null, true], [$read['document'], $read['place'], $read['told'], $read['emailed']]);
        self::assertCount(0, $this->mails(), 'Reading it sends nothing.');

        $done = $this->ready($route, Flow::HEAD, self::PLACE, $this->flow->router->state(Flow::TENANT, (int) $route['id']));
        self::assertSame([200, ['data' => ['emailed' => true]]], [$done->getStatusCode(), Flow::body($done)]);
        self::assertCount(1, $this->mails());
        [$mail] = $this->mails();
        self::assertSame(['applicant@example.test', 'Your certificate is ready: Orbit study'], [$mail['to'], $mail['subject']]);
        self::assertSame($read['email']['subject'], $mail['subject']);
        foreach ([$read['email']['before'] . $read['email']['title'] . $read['email']['after'], '> ' . self::PLACE, $read['email']['button']] as $words) {
            self::assertStringContainsString($words, $mail['body']);
        }
        foreach (['Head Lina', 'Coordinator', 'Reviewer'] as $nobody) {
            self::assertStringNotContainsString($nobody, $mail['body']);
        }

        $again = $this->ready($route, Flow::HEAD, 'Somewhere else');
        self::assertSame([409, 'The applicant was already told by Head Lina.'], [$again->getStatusCode(), Flow::body($again)['error']]);
        self::assertCount(1, $this->mails());
        self::assertSame('completed', $this->flow->submissions->find(Flow::TENANT, $submission, Flow::APPLICANT)['state'] ?? null);
        self::assertSame([], $this->list(Flow::HEAD));
        self::assertSame(self::PLACE, Flow::body($this->certificate($route, Flow::HEAD))['data']['told']['place']);

        // The next one starts from the same place.
        [, $next] = $this->passedOn();
        $this->approve($next);
        self::assertSame(self::PLACE, Flow::body($this->certificate($next, Flow::HEAD))['data']['place']);
    }

    public function testOnlyWhoeverDecidesReadsOrSaysIt(): void
    {
        [, $route] = $this->passedOn();
        foreach ([Flow::APPLICANT, Flow::COORDINATOR, Flow::REVIEWER, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->decide($route, $other)->getStatusCode());
        }
        $this->approve($route);
        self::assertSame(404, $this->decide($route, Flow::HEAD)->getStatusCode(), 'It is decided.');
        foreach ([Flow::APPLICANT, Flow::COORDINATOR, Flow::REVIEWER, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->certificate($route, $other)->getStatusCode());
            self::assertSame(404, $this->ready($route, $other, self::PLACE)->getStatusCode());
        }
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->ready($route, Flow::HEAD, self::PLACE)->getStatusCode());
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        self::assertSame(422, $this->ready($route, Flow::HEAD, '  ')->getStatusCode());
        self::assertSame(422, $this->ready($route, Flow::HEAD, str_repeat('a', 501))->getStatusCode());
        self::assertCount(0, $this->mails());

        // Whoever manages forms can finish it when the person who decided left.
        self::assertSame(200, $this->ready($route, Flow::MEMBER, self::PLACE, null, true)->getStatusCode());
    }

    /** A stand-in on the project, whom the step leaves out, neither decides it nor hands out its certificate. */
    public function testAStandInTheStepLeavesOutIsNotShownTheDecisionOrTheCertificate(): void
    {
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'lead', 'profile_ref', ['en' => 'Lead'], null, false, [], [], null, null, null);
        $this->flow->pdo->prepare(
            "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
        )->execute([Flow::HEAD, Flow::MEMBER, gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 172800)]);
        [$submission, $route] = $this->passedOn();
        self::assertSame(200, $this->decide($route, Flow::MEMBER)->getStatusCode(), 'He decides for the head.');

        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"lead\":" . Flow::MEMBER . "}' WHERE tenant_id = 1 AND id = {$submission}");
        $this->flow->pdo->exec("UPDATE document_route_steps SET exclude_named_in = '[\"lead\"]' WHERE tenant_id = 1 AND position = 2 AND route_id = " . (int) $route['id']);
        self::assertSame(404, $this->decide($route, Flow::MEMBER)->getStatusCode());
        $this->approve($route);
        self::assertSame(404, $this->certificate($route, Flow::MEMBER)->getStatusCode());
        self::assertSame(200, $this->certificate($route, Flow::HEAD)->getStatusCode());
        self::assertSame([], $this->list(Flow::MEMBER));
        self::assertSame('certificate', $this->list(Flow::HEAD)[0]['state']);
    }

    /** WHIT-2103: the person who decided is away before they signed it; whoever covers for them finds it. */
    public function testAStandInFindsTheCertificateOnTheirListAndFinishesIt(): void
    {
        [, $route] = $this->passedOn();
        $this->approve($route);
        $before = $this->list(Flow::MEMBER);
        self::assertSame([], $before);

        $this->flow->pdo->prepare(
            "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
        )->execute([Flow::HEAD, Flow::MEMBER, gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 172800)]);
        [$waiting] = $this->list(Flow::MEMBER);
        self::assertSame(['certificate', Flow::HEAD], [$waiting['state'], $waiting['on_behalf_of']['profile_id'] ?? null]);
        self::assertNull($this->list(Flow::HEAD)[0]['on_behalf_of']);
        self::assertSame([], $this->list(Flow::COORDINATOR));

        self::assertSame(200, $this->ready($route, Flow::MEMBER, self::PLACE)->getStatusCode());
        self::assertSame([[], []], [$this->list(Flow::MEMBER), $this->list(Flow::HEAD)]);
    }

    /** WHIT-2139: whoever decides for the head does not hand out the certificate of their own request. */
    public function testAStandInNeitherSeesNorHandsOutTheirOwnCertificate(): void
    {
        $this->flow->pdo->prepare(
            "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
        )->execute([Flow::HEAD, Flow::APPLICANT, gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 172800)]);
        [, $route] = $this->passedOn();
        self::assertSame(404, $this->decide($route, Flow::APPLICANT)->getStatusCode());
        $this->approve($route);

        self::assertSame(404, $this->certificate($route, Flow::APPLICANT)->getStatusCode());
        self::assertSame(404, $this->ready($route, Flow::APPLICANT, self::PLACE)->getStatusCode());
        self::assertSame([], $this->list(Flow::APPLICANT));
        self::assertSame(200, $this->certificate($route, Flow::HEAD)->getStatusCode());

        // Somebody else's, sent by them, they do hand out for the head.
        $this->flow->pdo->exec('UPDATE document_routes SET created_by = ' . Flow::MEMBER . ' WHERE id = ' . (int) $route['id']);
        $this->flow->pdo->exec('UPDATE form_submissions SET submitted_by_profile_id = ' . Flow::MEMBER . ' WHERE id = ' . (int) $route['subject_id']);
        self::assertSame(200, $this->certificate($route, Flow::APPLICANT)->getStatusCode());
    }

    public function testARefusalGoesAtOnceWithItsReason(): void
    {
        [$submission, $route] = $this->passedOn();
        $read = Flow::body($this->decide($route, Flow::HEAD))['data'];
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, 'The risk is too high.', RouteVerdict::REJECTED);

        self::assertCount(1, $this->mails());
        [$mail] = $this->mails();
        self::assertSame($read['refused']['subject'], $mail['subject']);
        self::assertStringContainsString($read['refused']['heading'], $mail['body']);
        self::assertStringContainsString('> The risk is too high.', $mail['body']);
        self::assertStringNotContainsString('Head Lina', $mail['body']);
        self::assertSame('not approved', $this->flow->submissions->find(Flow::TENANT, $submission, Flow::APPLICANT)['state'] ?? null);
        self::assertSame(404, $this->certificate($route, Flow::HEAD)->getStatusCode());
        self::assertSame([], $this->list(Flow::HEAD));
    }

    public function testWithoutACertificateAnApprovalIsToldAtOnce(): void
    {
        $this->turn(true, false);
        [$submission, $route] = $this->passedOn();
        $read = Flow::body($this->decide($route, Flow::HEAD))['data'];
        self::assertFalse($read['certificate']);
        $this->approve($route);

        self::assertCount(1, $this->mails());
        [$mail] = $this->mails();
        self::assertSame($read['approved']['subject'], $mail['subject']);
        self::assertStringContainsString($read['approved']['heading'], $mail['body']);
        self::assertSame('completed', $this->flow->submissions->find(Flow::TENANT, $submission, Flow::APPLICANT)['state'] ?? null);
        self::assertSame(404, $this->certificate($route, Flow::HEAD)->getStatusCode());
    }

    public function testARouteKeepsWhatItStartedWith(): void
    {
        $this->turn(true, false);
        [, $before] = $this->passedOn();
        $this->turn(true, true);
        [$submission, $after] = $this->passedOn();
        $this->turn(false, true);
        [, $off] = $this->passedOn();
        $this->approve($before);
        self::assertCount(1, $this->mails());
        $this->approve($off);
        self::assertCount(2, $this->mails(), 'Off, an approval is told as before.');

        // Turned off before it was approved: it still waits, and can still be finished.
        $this->approve($after);
        self::assertCount(2, $this->mails());
        self::assertTrue($this->flow->submissions->certificateWaits(Flow::TENANT, $submission));
        self::assertSame(['certificate'], array_column($this->list(Flow::HEAD), 'state'));
        self::assertSame(200, $this->ready($after, Flow::HEAD, self::PLACE)->getStatusCode());
        self::assertCount(3, $this->mails());
    }

    /** Two people say it is ready at the same instant: the applicant is told once. */
    public function testTwoPeopleSayItIsReadyAtTheSameInstant(): void
    {
        $mine = $this->flow->pdo;
        if ($mine->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $theirs = $this->secondConnection($mine);
        [, $route] = $this->passedOn();
        $this->approve($route);
        $id = (int) $route['id'];
        $second = static fn (): bool => (new RouteCertificateRepository($theirs))->tell(Flow::TENANT, $id, Flow::MEMBER, 'Elsewhere');
        $mine->beginTransaction();
        self::assertSame(200, $this->ready($route, Flow::HEAD, self::PLACE)->getStatusCode());
        $this->waits($theirs, $second);
        $mine->commit();

        self::assertFalse($second());
        self::assertSame([Flow::HEAD, self::PLACE], array_values(array_slice((new RouteCertificateRepository($mine))->find(Flow::TENANT, $id) ?? [], 1)));
        self::assertCount(1, $this->mails());
    }

    /** @return list<array{to: string, subject: string, body: string}> */
    private function mails(): array
    {
        return $this->sent;
    }

    /** @return array{0: int, 1: array<string, mixed>} a form sent, and passed on to the head */
    private function passedOn(): array
    {
        [$submission] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"project_title\":\"Orbit study\"}' WHERE tenant_id = 1 AND id = {$submission}");
        $route = $this->flow->routeOf($submission);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, 'I suggest approving.');

        return [$submission, $route];
    }

    /** @param array<string, mixed> $route */
    private function approve(array $route): void
    {
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
    }

    /** @param array<string, mixed> $route */
    private function decide(array $route, int $by): Response
    {
        return $this->api()->decide(Flow::request('GET', '/x', $by), ['routeId' => (string) $route['id']]);
    }

    /** @param array<string, mixed> $route */
    private function certificate(array $route, int $by): Response
    {
        return $this->api()->certificate(Flow::request('GET', '/x', $by), ['routeId' => (string) $route['id']]);
    }

    /** @param array<string, mixed> $route */
    private function ready(array $route, int $by, string $place, ?int $seen = null, bool $managesForms = false): Response
    {
        return $this->api($managesForms)->certificateReady(
            Flow::request('POST', '/x', $by, ['place' => $place] + ($seen === null ? [] : ['seen' => $seen])),
            ['routeId' => (string) $route['id']],
        );
    }

    /** @return list<array<string, mixed>> */
    private function list(int $by): array
    {
        return Flow::body($this->api()->mine(Flow::request('GET', '/x', $by)))['data'];
    }

    private function withdraw(int $submission): Response
    {
        $f = $this->flow;

        return (new FormSubmissionWithdrawalApiHandler(
            $f->pdo,
            new FormSubmissionRepository($f->pdo),
            new DocumentRepository($f->pdo),
            (new \ReflectionClass(DocumentWithdrawal::class))->newInstanceWithoutConstructor(),
        ))->withdraw(Flow::request('POST', '/x', Flow::APPLICANT), ['id' => (string) $submission]);
    }

    private function decider(): GuidedDecision
    {
        $f = $this->flow;

        return new GuidedDecision($this->reviews, new RouteCertificateRepository($f->pdo), $f->steps, $f->events, $f->recipients, $this->decision);
    }

    private function api(bool $managesForms = false): GuidedReviewsApiHandler
    {
        $f = $this->flow;

        return new GuidedReviewsApiHandler(
            new GuidedReviewList($f->pdo, $f->steps, new RouteEdgeRepository($f->pdo), $f->recipients, $f->fields),
            $this->reviews,
            $f->router,
            (new \ReflectionClass(GuidedSendBack::class))->newInstanceWithoutConstructor(),
            $this->decider(),
            new RouteCertificates(
                $f->pdo,
                new RouteCertificateRepository($f->pdo),
                $f->routes,
                $f->events,
                $f->recipients,
                new RouteFinalisationRepository($f->pdo),
                $f->submissions,
                Flow::roles($managesForms),
                new CertificateReadyEmail($f->pdo, $this->reviews, new ProfileEmailRepository($f->pdo), $this->sender, 'https://app.example.test'),
                new AuditLogger($f->pdo),
            ),
        );
    }

    private function turn(bool $guided, bool $certificate): void
    {
        $this->flow->templates->update($this->template, Flow::TENANT, 'Guided', null, $guided, $certificate);
    }
}
