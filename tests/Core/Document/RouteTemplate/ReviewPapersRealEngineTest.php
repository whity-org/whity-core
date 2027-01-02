<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\GuidedReviewsApiHandler;
use Whity\Api\PdfResponse;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\Embed\DocumentEmbedRegistry;
use Whity\Core\Document\Fields\DocumentFieldRegistry;
use Whity\Core\Document\Print\SourceDocumentPrinter;
use Whity\Core\Document\RouteTemplate\GuidedDecision;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\RouteTemplate\ReviewPapers;
use Whity\Core\Document\RouteTemplate\RouteCertificateRepository;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteFinalisationRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Form\CertificateReadyEmail;
use Whity\Core\Form\FormDecisionEmail;
use Whity\Core\Form\FormReferences;
use Whity\Core\Form\Print\FormPrintoutService;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-2156: the certificate before it is issued, an application to review with
 * a pen, and whether the certificate was printed and signed.
 */
final class ReviewPapersRealEngineTest extends TestCase
{
    private Flow $flow;
    private GuidedReviewEmail $reviews;
    private BrandedEmailSender $sender;
    private int $template;

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $pdo = $this->flow->pdo;
        $this->template = $this->flow->template([], 'Guided', ['inputs' => [
            ['key' => 'conditions', 'label' => 'Conditions of the approval', 'label_ar' => 'شروط الموافقة', 'type' => 'text', 'required' => true, 'max_length' => 200],
        ]]);
        $this->flow->formId = $this->flow->form($this->template, 'guided_form');
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'project_title', 'text', ['en' => 'Title'], null, false, [], [], null, null, null);
        $this->flow->templates->update($this->template, Flow::TENANT, 'Guided', null, true, true);
        $this->sender = new BrandedEmailSender(new class implements Mailer {
            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
            }
        }, new EmailLayout(), $this->flow->settings);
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
        $this->decider()->subscribe($this->flow->hooks, $this->flow->dispatcher(), $this->flow->settings, new \Whity\Core\Form\SubmissionNames($pdo));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheCertificateCanBeReadBeforeAnybodyApproves(): void
    {
        [$submission, $route] = $this->passedOn();
        $id = (int) $route['id'];
        self::assertFalse($this->papers()->hasCertificate(Flow::TENANT, $id, $submission), 'This route makes no document.');
        self::assertNull($this->papers()->certificate(Flow::TENANT, Flow::HEAD, $id, []));

        $this->endsInACertificate($id);
        self::assertTrue($this->papers()->hasCertificate(Flow::TENANT, $id, $submission));
        self::assertTrue(Flow::body($this->api()->decide(Flow::request('GET', '/x', Flow::HEAD), ['routeId' => (string) $id]))['data']['preview']);
        $before = $this->counts();
        $payload = $this->papers()->certificate(Flow::TENANT, Flow::HEAD, $id, ['conditions' => 'Report every June', 'made_up' => 'no', 'nested' => ['no']]);
        self::assertNotNull($payload);
        $words = self::words($payload);
        foreach (['Preview only.', 'Orbit study', 'Report every June', 'Head Lina'] as $shown) {
            self::assertStringContainsString($shown, $words);
        }
        self::assertStringNotContainsString('made_up', $words);
        self::assertNotContains('qr', self::types($payload), 'Nothing to check yet, so no code.');
        self::assertArrayNotHasKey('cover', $payload);
        self::assertSame($before, $this->counts(), 'It is stored nowhere.');
        self::assertTrue($this->flow->holds($route, Flow::HEAD));

        foreach ([Flow::APPLICANT, Flow::COORDINATOR, Flow::REVIEWER, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertNull($this->papers()->certificate(Flow::TENANT, $other, $id, []));
        }
        $this->approve($route);
        self::assertNull($this->papers()->certificate(Flow::TENANT, Flow::HEAD, $id, []), 'The certificate itself is there now.');
    }

    public function testThePreviewShowsTheNumberApprovingWouldGiveWithoutTakingIt(): void
    {
        [$submission, $route] = $this->passedOn();
        $id = (int) $route['id'];
        $this->endsInACertificate($id);
        $preview = fn (): string => self::words($this->papers()->certificate(Flow::TENANT, Flow::HEAD, $id, []) ?? []);
        self::assertStringNotContainsString('(expected)', $preview(), 'This form gives no numbers.');

        $this->flow->pdo->exec("UPDATE forms SET reference_format = 'REC-{SEQ:2}-2026/2027', reference_assign = 'approval'");
        self::assertStringContainsString('REC-01-2026/2027 (expected)', $preview());
        self::assertStringContainsString('REC-01-2026/2027 (expected)', $preview(), 'Looking takes no number.');
        self::assertStringContainsString('The reference shown is the expected one', $preview());
        self::assertSame(0, $this->rows('sequence_counters'));

        // Another application already has that one: the next is expected.
        [$other] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE form_submissions SET reference = 'REC-01-2026/2027' WHERE id = {$other}");
        self::assertStringContainsString('REC-02-2026/2027 (expected)', $preview());

        self::assertSame('REC-02-2026/2027', (new FormReferences($this->flow->pdo))->onApproval(Flow::TENANT, $submission, $id), 'What was expected is what is given.');
        self::assertStringNotContainsString('(expected)', $preview());
    }

    public function testADesignOfItsOwnHasNoPreview(): void
    {
        [$submission, $route] = $this->passedOn();
        $this->endsInACertificate((int) $route['id']);
        $this->flow->pdo->exec("UPDATE document_route_steps SET final_template_id = 7 WHERE kind = 'finalise'");
        self::assertFalse($this->papers()->hasCertificate(Flow::TENANT, (int) $route['id'], $submission));
    }

    public function testEachStageReadsItsOwnQuestions(): void
    {
        [$submission] = $this->flow->send();
        $this->named($submission);
        $route = $this->flow->routeOf($submission);
        $id = (int) $route['id'];
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, $id, [Flow::REVIEWER], null, 'Please look at the budget.');

        $coordinator = $this->paper(Flow::COORDINATOR, $id);
        self::assertNotNull($coordinator);
        $words = self::words($coordinator);
        foreach (['Review on paper', 'Send it back to the applicant for changes', 'Ask a reviewer first', 'Send it on for the decision', 'Your notes', 'Orbit study', 'Applicant'] as $shown) {
            self::assertStringContainsString($shown, $words);
        }
        self::assertStringNotContainsString('Please look at the budget.', $words);
        self::assertContains('pageBreak', self::types($coordinator));

        $reviewer = $this->paper(Flow::REVIEWER, $id);
        self::assertNotNull($reviewer);
        $words = self::words($reviewer);
        foreach (['No changes needed', 'It needs changes', 'It should not go ahead', 'Please look at the budget.', 'Orbit study'] as $shown) {
            self::assertStringContainsString($shown, $words);
        }
        self::assertStringNotContainsString($this->reviews->nameOf(Flow::TENANT, Flow::APPLICANT), $words, 'Who applied is not for a reviewer.');
        self::assertStringNotContainsString('Send it back', $words);

        self::assertStringContainsString('Review on paper', self::words($this->paper(Flow::REVIEWER, $id, 'ar') ?? []), 'A form written only in English stays from the left.');
        $this->alsoInArabic();
        $arabic = $this->paper(Flow::REVIEWER, $id, 'ar');
        self::assertStringContainsString('المراجعة على الورق', self::words($arabic ?? []));

        foreach ([Flow::APPLICANT, Flow::HEAD, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertNull($this->paper($other, $id));
        }
    }

    public function testTheDeciderReadsNothingTheOfficeOrAReviewerWrote(): void
    {
        [, $route] = $this->passedOn('SECRET-FROM-THE-OFFICE');
        $id = (int) $route['id'];
        $paper = $this->paper(Flow::HEAD, $id);
        self::assertNotNull($paper);
        $words = self::words($paper);
        foreach (['Your decision', 'Approve', 'Return it to Coordinator Rana, with a question', 'Refuse', 'Conditions of the approval'] as $shown) {
            self::assertStringContainsString($shown, $words);
        }
        self::assertStringNotContainsString('SECRET-FROM-THE-OFFICE', $words);
        self::assertNull($this->paper(Flow::COORDINATOR, $id), 'It no longer waits for them.');
        $this->alsoInArabic();
        self::assertStringContainsString('شروط الموافقة', self::words($this->paper(Flow::HEAD, $id, 'ar') ?? []));
    }

    public function testWhereThePaperStands(): void
    {
        [$submission, $route] = $this->passedOn();
        self::assertSame(404, $this->answer($route, Flow::HEAD, ['printed' => true, 'signed' => true])->getStatusCode(), 'Not approved yet.');
        $this->approve($route);
        self::assertSame(
            ['by' => null, 'printed' => false, 'signed' => false, 'reason' => null, 'note' => null, 'at' => null],
            $this->read($route)['paper'],
            'Nobody answered yet.'
        );

        foreach ([
            [],
            ['printed' => true],
            ['printed' => 'yes', 'signed' => false, 'reason' => 'away'],
            ['printed' => false, 'signed' => true],
            ['printed' => false, 'signed' => false],
            ['printed' => false, 'signed' => false, 'reason' => 'tired'],
            ['printed' => true, 'signed' => false, 'reason' => 'other'],
            ['printed' => true, 'signed' => false, 'reason' => 'other', 'note' => str_repeat('a', 301)],
        ] as $wrong) {
            self::assertSame(422, $this->answer($route, Flow::HEAD, $wrong)->getStatusCode(), (string) json_encode($wrong));
        }
        foreach ([Flow::APPLICANT, Flow::COORDINATOR, Flow::REVIEWER, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->answer($route, $other, ['printed' => true, 'signed' => true])->getStatusCode());
        }

        $first = Flow::body($this->answer($route, Flow::HEAD, ['printed' => false, 'signed' => false, 'reason' => 'printing']))['data'];
        self::assertSame(['Head Lina', false, false, 'printing', null], [$first['by'], $first['printed'], $first['signed'], $first['reason'], $first['note']]);
        self::assertNotNull($first['at']);
        $listed = ['printed' => false, 'signed' => false, 'reason' => 'printing', 'note' => null];
        self::assertSame($listed, $this->listed(Flow::HEAD));
        self::assertSame($listed, $this->everyApplication(Flow::COORDINATOR)[0]['paper'], 'The coordinator sees why it waits.');

        $this->answer($route, Flow::HEAD, ['printed' => true, 'signed' => false, 'reason' => 'other', 'note' => ' The stamp is missing. ']);
        self::assertSame(['printed' => true, 'signed' => false, 'reason' => 'other', 'note' => 'The stamp is missing.'], $this->listed(Flow::HEAD));

        $progress = $this->flow->progress->forSubmission(Flow::TENANT, $this->flow->submissions->find(Flow::TENANT, $submission, Flow::APPLICANT) ?? [], Flow::APPLICANT);
        self::assertStringNotContainsString('stamp', (string) json_encode($progress), 'The applicant never reads why.');
        self::assertStringNotContainsString('paper_note', (string) json_encode($this->certificates()->onRoute(Flow::TENANT, Flow::HEAD, $route)));

        $signed = Flow::body($this->answer($route, Flow::HEAD, ['printed' => true, 'signed' => true, 'reason' => 'away', 'note' => 'left over']))['data'];
        self::assertSame([true, true, null, null], [$signed['printed'], $signed['signed'], $signed['reason'], $signed['note']]);
        self::assertSame(3, $this->rows("audit_log WHERE action = 'forms.certificate_paper'"));

        self::assertSame(200, $this->ready($route)->getStatusCode());
        self::assertSame(409, $this->answer($route, Flow::HEAD, ['printed' => false, 'signed' => false, 'reason' => 'away'])->getStatusCode());
    }

    public function testTellingTheApplicantSaysThatItIsSigned(): void
    {
        [, $route] = $this->passedOn();
        $this->approve($route);
        $this->answer($route, Flow::HEAD, ['printed' => true, 'signed' => false, 'reason' => 'away']);
        self::assertSame(200, $this->ready($route)->getStatusCode());
        $paper = $this->read($route)['paper'];
        self::assertSame([true, true, null, 'Head Lina'], [$paper['printed'], $paper['signed'], $paper['reason'], $paper['by']]);
    }

    public function testWithoutARendererThereIsNoPdf(): void
    {
        [, $route] = $this->passedOn();
        $params = ['routeId' => (string) $route['id']];
        self::assertSame(503, $this->api()->onPaper(Flow::request('GET', '/x?lang=ar', Flow::HEAD), $params)->getStatusCode());
        self::assertSame(404, $this->api()->onPaper(Flow::request('GET', '/x', Flow::MEMBER), $params)->getStatusCode());
        self::assertSame(404, $this->api()->certificatePreview(Flow::request('POST', '/x', Flow::HEAD, ['values' => []]), $params)->getStatusCode());
        $this->endsInACertificate((int) $route['id']);
        self::assertSame(503, $this->api()->certificatePreview(Flow::request('POST', '/x', Flow::HEAD, ['values' => []]), $params)->getStatusCode());
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function passedOn(string $note = 'I suggest approving.'): array
    {
        [$submission] = $this->flow->send();
        $this->named($submission);
        $route = $this->flow->routeOf($submission);
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, $note);

        return [$submission, $route];
    }

    private function alsoInArabic(): void
    {
        $this->flow->pdo->exec("UPDATE form_fields SET label = '{\"en\":\"Title\",\"ar\":\"العنوان\"}' WHERE field_key = 'project_title'");
    }

    private function named(int $submission): void
    {
        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"project_title\":\"Orbit study\"}' WHERE tenant_id = 1 AND id = {$submission}");
    }

    /** A last stage that makes the document, after the head's. */
    private function endsInACertificate(int $routeId): void
    {
        $this->flow->pdo->exec("INSERT INTO document_route_steps (tenant_id, route_id, position, rule_kind, rule_config, label, decision, satisfied_by, kind, created_at)
            VALUES (1, {$routeId}, 9, 'explicit', '{\"profile_ids\":[]}', 'Certificate', FALSE, 'delivery', 'finalise', CURRENT_TIMESTAMP)");
    }

    /** @param array<string, mixed> $route */
    private function approve(array $route): void
    {
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, values: ['conditions' => 'Report every June']);
    }

    /** @return array<string, mixed>|null */
    private function paper(int $by, int $routeId, string $lang = 'en'): ?array
    {
        return $this->papers()->review($this->flow->router, Flow::TENANT, $by, $routeId, $lang);
    }

    /**
     * @param array<string, mixed> $route
     * @param array<string, mixed> $body
     */
    private function answer(array $route, int $by, array $body): Response
    {
        return $this->api()->certificatePaper(Flow::request('POST', '/x', $by, $body), ['routeId' => (string) $route['id']]);
    }

    /** @param array<string, mixed> $route */
    private function ready(array $route): Response
    {
        return $this->api()->certificateReady(Flow::request('POST', '/x', Flow::HEAD, ['place' => 'The office']), ['routeId' => (string) $route['id']]);
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function read(array $route): array
    {
        return Flow::body($this->api()->certificate(Flow::request('GET', '/x', Flow::HEAD), ['routeId' => (string) $route['id']]))['data'];
    }

    private function listed(int $by): mixed
    {
        return Flow::body($this->api()->mine(Flow::request('GET', '/x', $by)))['data'][0]['paper'];
    }

    /** @return list<array<string, mixed>> */
    private function everyApplication(int $by): array
    {
        return Flow::body($this->api()->all(Flow::request('GET', '/x', $by)))['data']['applications'];
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $out = [];
        foreach (['document_route_events', 'documents', 'route_certificates', 'form_submissions'] as $table) {
            $out[$table] = $this->rows($table);
        }

        return $out;
    }

    private function rows(string $from): int
    {
        $stmt = $this->flow->pdo->query("SELECT COUNT(*) FROM {$from}");

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $payload */
    private static function words(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private static function types(array $payload): array
    {
        return array_column($payload['content'], 'type');
    }

    private function papers(): ReviewPapers
    {
        $f = $this->flow;

        return new ReviewPapers(
            $f->pdo,
            $this->reviews,
            $f->steps,
            $f->recipients,
            $f->opinionRows,
            $f->subjects,
            $f->submissions,
            $f->fields,
            new FormPrintoutService($f->pdo, new SourceDocumentPrinter(new DocumentFieldRegistry(), new DocumentEmbedRegistry(), $f->settings), null, $f->settings, 'https://app.example.test/r/'),
        );
    }

    private function decider(): GuidedDecision
    {
        $f = $this->flow;

        return new GuidedDecision(
            $this->reviews,
            new RouteCertificateRepository($f->pdo),
            $f->steps,
            $f->events,
            $f->recipients,
            new FormDecisionEmail($f->pdo, new ProfileEmailRepository($f->pdo), $this->sender, $f->settings, 'https://app.example.test'),
        );
    }

    private function certificates(): RouteCertificates
    {
        $f = $this->flow;

        return new RouteCertificates(
            $f->pdo,
            new RouteCertificateRepository($f->pdo),
            $f->routes,
            $f->events,
            $f->recipients,
            new RouteFinalisationRepository($f->pdo),
            $f->submissions,
            Flow::roles(false),
            new CertificateReadyEmail($f->pdo, $this->reviews, new ProfileEmailRepository($f->pdo), $this->sender, 'https://app.example.test'),
            new AuditLogger($f->pdo),
        );
    }

    private function api(): GuidedReviewsApiHandler
    {
        $f = $this->flow;

        return new GuidedReviewsApiHandler(
            new GuidedReviewList($f->pdo, $f->steps, new RouteEdgeRepository($f->pdo), $f->recipients, $f->fields),
            $this->reviews,
            $f->router,
            (new \ReflectionClass(GuidedSendBack::class))->newInstanceWithoutConstructor(),
            $this->decider(),
            $this->certificates(),
            papers: $this->papers(),
            pdf: new PdfResponse(null),
        );
    }
}
