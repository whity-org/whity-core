<?php

declare(strict_types=1);

namespace Tests\Core\Document\RouteTemplate;

use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Tests\Support\TwoConnections;
use Whity\Api\GuidedReviewsApiHandler;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\GuidedDecision;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Form\FormSentBackEmail;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * WHIT-1859: what is read before an application is passed on is what is sent.
 * On SQLite, and on PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class GuidedReviewEmailRealEngineTest extends TestCase
{
    use TwoConnections;

    private const SUMMARY = "Checked the consent form.\nI suggest approving.";

    private Flow $flow;
    private int $template;
    private GuidedReviewEmail $email;
    private FormSentBackEmail $sentBack;
    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->template = $this->flow->template([], 'Guided');
        $this->flow->formId = $this->flow->form($this->template, 'guided_form');
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'project_title', 'text', ['en' => 'Title'], null, false, [], [], null, null, null);
        $this->turn(true);
        foreach ([Flow::HEAD => 'head', Flow::APPLICANT => 'applicant', Flow::REVIEWER => 'reviewer', Flow::COORDINATOR_TWO => 'second'] as $profile => $name) {
            $this->flow->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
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
        $sender = new BrandedEmailSender($mailer, new EmailLayout(), $this->flow->settings);
        $sender->useGate(new EmailGate($this->flow->settings, $this->flow->pdo));
        $this->email = new GuidedReviewEmail(
            $this->flow->pdo,
            new GuidedReview($this->flow->templates),
            $this->flow->routes,
            $this->flow->steps,
            new RouteEdgeRepository($this->flow->pdo),
            $this->flow->fields,
            new ProfileEmailRepository($this->flow->pdo),
            $sender,
            'https://app.example.test',
            new \Whity\Core\Notification\NotificationRepository($this->flow->pdo),
        );
        $this->email->subscribe($this->flow->hooks);
        $this->sentBack = new FormSentBackEmail($this->flow->pdo, new ProfileEmailRepository($this->flow->pdo), $sender, 'https://app.example.test', $this->email);
        $this->sentBack->subscribe($this->flow->hooks);
        $this->flow->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app,email');
        (new RoutingNotifications($this->flow->dispatcher(), $this->flow->settings, $this->flow->pdo, reviewsEmailed: $this->email, recipients: $this->flow->recipients))->subscribe($this->flow->hooks);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testWhatIsReadBeforeSendingIsWhatIsSent(): void
    {
        [$submission, $route] = $this->sendForm();
        $read = $this->read($route, Flow::COORDINATOR);

        self::assertSame([['profile_id' => Flow::HEAD, 'name' => 'Head Lina', 'emailed' => true]], $read['people']);
        self::assertSame(1, $read['total']);
        self::assertTrue($read['decides']);
        self::assertNull($read['problem']);
        self::assertSame('An application waits for your decision: Orbit study', $read['email']['subject']);
        self::assertSame([], $this->sent, 'Reading it sends nothing.');

        $this->passOn($route);

        self::assertCount(1, $this->sent);
        $mail = $this->sent[0];
        self::assertSame('head@example.test', $mail['to']);
        self::assertSame($read['email']['subject'], $mail['subject']);
        self::assertStringContainsString($read['email']['heading'], $mail['body']);
        self::assertStringContainsString($read['email']['before'] . $read['email']['title'] . $read['email']['after'], $mail['body']);
        self::assertSame('Coordinator Rana sent you this application: ', $read['email']['before']);
        self::assertSame(', from Applicant Huda.', $read['email']['after']);
        self::assertStringContainsString("> Checked the consent form.\n> I suggest approving.", $mail['body']);
        self::assertStringContainsString("https://app.example.test/admin/routes/form_submission/{$submission}", $mail['body']);
        // One email, not two; in the app as before. The applicant hears nothing.
        self::assertSame(['in_app'], $this->channelsTo(Flow::HEAD));
        self::assertNotContains('applicant@example.test', array_column($this->sent, 'to'));
    }

    /** WHIT-2173: that it went is kept, and not a word of it. */
    public function testItIsKeptThatTheEmailWent(): void
    {
        [, $route] = $this->sendForm();
        $this->passOn($route);
        self::assertCount(1, $this->sent);

        $kept = $this->flow->pdo->query(
            "SELECT d.status, n.type, n.recipient_profile_id, n.subject, n.body, n.data FROM notification_deliveries d
               JOIN notifications n ON n.id = d.notification_id WHERE d.channel = 'email' AND n.recipient_profile_id IS NULL"
        );
        $rows = $kept !== false ? $kept->fetchAll(\PDO::FETCH_ASSOC) : [];
        self::assertCount(1, $rows);
        self::assertSame(['sent', GuidedReviewEmail::TYPE, null, '', ''], [$rows[0]['status'], $rows[0]['type'], $rows[0]['recipient_profile_id'], $rows[0]['subject'], $rows[0]['body']]);
        self::assertSame(['profile_id' => Flow::HEAD], json_decode((string) $rows[0]['data'], true));
    }

    /** WHIT-2104: it is on the stand-in's list, so they hear of it; what was read before sending still goes to the head alone. */
    public function testWhoeverStandsInForSomebodyAwayIsToldToo(): void
    {
        $this->flow->pdo->prepare(
            "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
        )->execute([Flow::HEAD, Flow::MEMBER, gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 172800)]);
        [, $route] = $this->sendForm();
        self::assertSame([], $this->channelsTo(Flow::MEMBER), 'It is with the coordinators, who are here.');
        $this->passOn($route);

        self::assertSame(['head@example.test'], array_column($this->sent, 'to'));
        self::assertEqualsCanonicalizing(['email', 'in_app'], $this->channelsTo(Flow::MEMBER));
        $told = $this->flow->pdo->query('SELECT subject, body FROM notifications WHERE recipient_profile_id = ' . Flow::MEMBER);
        $row = $told !== false ? $told->fetch(\PDO::FETCH_ASSOC) : [];
        self::assertStringContainsString('is waiting for you', (string) ($row['subject'] ?? ''));
        self::assertStringContainsString('because you stand in for Head Lina.', (string) ($row['body'] ?? ''));
    }

    /** Somebody the step leaves out never hears of it, stand-in or not. */
    public function testAStandInTheStepLeavesOutIsNotTold(): void
    {
        $this->flow->pdo->prepare(
            "INSERT INTO away_periods (tenant_id, profile_id, delegate_profile_id, starts_on, back_on, covers) VALUES (1, ?, ?, ?, ?, '[\"flows\"]')"
        )->execute([Flow::HEAD, Flow::MEMBER, gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d', time() + 172800)]);
        [$submission, $route] = $this->sendForm();
        $this->flow->fields->create(Flow::TENANT, $this->flow->formId, 'lead', 'profile_ref', ['en' => 'Lead'], null, false, [], [], null, null, null);
        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"lead\":" . Flow::MEMBER . "}' WHERE tenant_id = 1 AND id = {$submission}");
        $this->flow->pdo->exec("UPDATE document_route_steps SET exclude_named_in = '[\"lead\"]' WHERE tenant_id = 1 AND position = 2 AND route_id = " . (int) $route['id']);
        $this->passOn($route);

        self::assertSame([], $this->channelsTo(Flow::MEMBER));
        self::assertNotSame([], $this->channelsTo(Flow::HEAD));
    }

    public function testItIsWrittenInTheWorkspacesLanguage(): void
    {
        $this->flow->settings->setGlobal(SettingsRegistry::LOCALE, 'ar');
        [, $route] = $this->sendForm();
        $read = $this->read($route, Flow::COORDINATOR);
        $this->passOn($route);

        self::assertSame('ar', $read['email']['language']);
        self::assertSame('طلب ينتظر قرارك، Orbit study', $read['email']['subject']);
        self::assertSame($read['email']['subject'], $this->sent[0]['subject']);
    }

    public function testWhileThePagesAreOffNothingChanges(): void
    {
        $this->turn(false);
        [, $route] = $this->sendForm();

        self::assertSame(404, $this->answer($route, Flow::COORDINATOR));
        $this->passOn($route);
        self::assertSame([], $this->sent);
        self::assertSame(['in_app', 'email'], $this->channelsTo(Flow::HEAD));
    }

    public function testOnlyWhoeverHoldsItCanReadIt(): void
    {
        [, $route] = $this->sendForm();
        $this->flow->opinions->ask(Flow::TENANT, Flow::COORDINATOR, (int) $route['id'], [Flow::REVIEWER], null, null);
        foreach ([Flow::APPLICANT, Flow::REVIEWER, Flow::HEAD, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->answer($route, $other));
        }
        self::assertSame(200, $this->answer($route, Flow::COORDINATOR_TWO));

        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->answer($route, Flow::COORDINATOR));
        self::assertSame(404, $this->answer($route, Flow::STRANGER));
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);

        // The other coordinator was first: there is nothing left to pass on, and one email.
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR_TWO, $route, RouteAction::FORWARDED, self::SUMMARY);
        self::assertSame(404, $this->answer($route, Flow::COORDINATOR));
        try {
            $this->passOn($route);
            self::fail('It was passed on twice.');
        } catch (RoutingRejectedException) {
        }
        self::assertCount(1, $this->sent);
        // The head decides; there is nothing to pass on.
        self::assertSame(404, $this->answer($route, Flow::HEAD));
    }

    /**
     * WHIT-1861: both read it, and both press the last button at the same
     * instant. One goes through, with one email; the other waits for it and is
     * told who sent it on. Whoever is second, it is the same.
     */
    public function testOfTwoAtTheSameInstantOneSendsItAndTheOtherIsToldWho(): void
    {
        $mine = $this->flow->pdo;
        if ($mine->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $theirs = $this->secondConnection($mine);
        $second = $this->flow->routerOn($theirs);
        $people = [[Flow::COORDINATOR, Flow::COORDINATOR_TWO, 'Coordinator Rana'], [Flow::COORDINATOR_TWO, Flow::COORDINATOR, 'Coordinator Sami']];
        foreach ($people as [$one, $other, $name]) {
            [$submission, $route] = $this->sendForm();
            $this->sent = [];
            $id = (int) $route['id'];
            $seen = Flow::body($this->flow->routesApi()->bySubject(Flow::request('GET', "/api/v1/routes?subject_type=form_submission&subject_id={$submission}", $other)))['data']['routes'][0]['state'];
            $press = static fn (DocumentRouter $router, int $who, string $summary): array => $router->act(Flow::TENANT, $who, $route, RouteAction::FORWARDED, $summary, seen: $seen);

            $mine->beginTransaction();
            $press($this->flow->router, $one, self::SUMMARY);
            $this->waits($theirs, static fn () => $press($second, $other, 'The other summary.'));
            $mine->commit();
            try {
                $press($second, $other, 'The other summary.');
                self::fail('It was passed on twice.');
            } catch (RoutingRejectedException $refused) {
                self::assertStringContainsString($name, $refused->getMessage());
            }

            self::assertCount(1, $this->sent);
            self::assertSame('head@example.test', $this->sent[0]['to']);
            self::assertStringNotContainsString('The other summary.', $this->sent[0]['body']);
            self::assertSame(1, $this->flow->count("SELECT COUNT(*) FROM document_route_events WHERE route_id = {$id} AND action = 'forwarded'"));
            self::assertSame(1, $this->flow->count("SELECT COUNT(*) FROM document_route_recipients WHERE route_id = {$id} AND profile_id = " . Flow::HEAD));
        }
    }

    public function testNobodyIsEmailedWhoHasItOff(): void
    {
        (new NotificationPreferenceRepository($this->flow->pdo))->set(Flow::TENANT, Flow::HEAD, GuidedReviewEmail::TYPE, 'email', false);
        [, $route] = $this->sendForm();

        self::assertFalse($this->read($route, Flow::COORDINATOR)['people'][0]['emailed']);
        $this->passOn($route);
        self::assertSame([], $this->sent);
        self::assertSame(['in_app'], $this->channelsTo(Flow::HEAD));
    }

    public function testAConnectedAiAppReadsNoPrivatePersonsName(): void
    {
        $this->flow->pdo->exec("UPDATE roles SET private_set_by = 'test' WHERE id = " . Flow::ROLE_MEMBER);
        [, $route] = $this->sendForm();

        $asked = McpCallerScope::runAs((object) ['profile_id' => Flow::COORDINATOR], fn (): array => $this->read($route, Flow::COORDINATOR));
        self::assertSame(', from ' . PrivatePeople::NAME . '.', $asked['email']['after']);
        self::assertSame(', from Applicant Huda.', $this->read($route, Flow::COORDINATOR)['email']['after']);
    }

    public function testAStageWithNobodyInItIsSaidBeforeSending(): void
    {
        $this->flow->pdo->exec('DELETE FROM memberships WHERE tenant_id = 1 AND profile_id = ' . Flow::HEAD);
        [, $route] = $this->sendForm();
        $read = $this->read($route, Flow::COORDINATOR);

        self::assertSame(0, $read['total']);
        self::assertSame([], $read['people']);
    }

    public function testAReturnEmailsNobodyByItself(): void
    {
        [, $route] = $this->sendForm();
        $this->passOn($route);
        $this->sent = [];
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::RETURNED, 'Ask about the budget.');

        self::assertSame([], $this->sent);
    }

    /** WHIT-1865: the applicant gets what whoever sent it back has read, once, with nobody named. */
    public function testTheApplicantGetsTheLetterThatWasRead(): void
    {
        [$submission, $route] = $this->sendForm();
        $read = Flow::body($this->sendBack($route, Flow::COORDINATOR))['data'];
        self::assertTrue($read['emailed']);
        self::assertCount(0, $this->mails(), 'Reading it sends nothing.');

        $note = "Budget\nPlease raise it.\n\nSay who leads it.";
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, $note);
        self::assertCount(1, $this->mails());
        [$mail] = $this->mails();
        self::assertSame(['applicant@example.test', $read['email']['subject']], [$mail['to'], $mail['subject']]);
        foreach ([$read['email']['heading'], $read['email']['before'] . $read['email']['title'] . $read['email']['after'], $read['email']['button'], $read['email']['footnote'], "> Budget\n> Please raise it.", 'https://app.example.test/forms/' . $this->flow->formId . '?edit=' . $submission] as $words) {
            self::assertStringContainsString($words, $mail['body']);
        }
        foreach (['Coordinator', 'Reviewer'] as $nobody) {
            self::assertStringNotContainsString($nobody, $mail['body']);
        }
        self::assertSame(['in_app'], $this->channelsTo(Flow::APPLICANT));
        self::assertSame(404, $this->sendBack($route, Flow::COORDINATOR)->getStatusCode(), 'It is with the applicant now.');
    }

    public function testOnlyWhoeverMaySendItBackReadsTheLetter(): void
    {
        [, $route] = $this->sendForm();
        foreach ([Flow::APPLICANT, Flow::REVIEWER, Flow::HEAD, Flow::MEMBER, Flow::STRANGER] as $other) {
            self::assertSame(404, $this->sendBack($route, $other)->getStatusCode());
        }
        self::assertSame(200, $this->sendBack($route, Flow::COORDINATOR_TWO)->getStatusCode());
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $this->sendBack($route, Flow::COORDINATOR)->getStatusCode());
        TenantContext::reset();
        TenantContext::setTenantId(Flow::TENANT);
        $this->turn(false);
        self::assertSame(404, $this->sendBack($route, Flow::COORDINATOR)->getStatusCode());
        $this->turn(true);
        // The head's stage doesn't send back to the applicant.
        $this->passOn($route);
        self::assertSame(404, $this->sendBack($route, Flow::HEAD)->getStatusCode());
        self::assertSame(401, $this->api()->sendBack(new \Whity\Core\Request('GET', '/x', [], ''), ['routeId' => (string) $route['id']])->getStatusCode());
    }

    public function testWhileThePagesAreOffASendBackIsAsBefore(): void
    {
        $this->turn(false);
        [, $route] = $this->sendForm();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::SENT_BACK, 'Change the budget.');

        self::assertSame([], $this->sent);
        self::assertSame(['in_app', 'email'], $this->channelsTo(Flow::APPLICANT));
    }

    /** One sends it back while the other passes it on: only the first happens, and only its email goes out. */
    public function testSendingBackAndPassingOnAtTheSameInstant(): void
    {
        $mine = $this->flow->pdo;
        if ($mine->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $theirs = $this->secondConnection($mine);
        $second = $this->flow->routerOn($theirs);
        [, $route] = $this->sendForm();
        $this->sent = [];
        $back = static fn (): array => $second->act(Flow::TENANT, Flow::COORDINATOR_TWO, $route, RouteAction::SENT_BACK, 'Change the budget.');
        $mine->beginTransaction();
        $this->passOn($route);
        $this->waits($theirs, $back);
        $mine->commit();
        try {
            $back();
            self::fail('It went two ways.');
        } catch (RoutingRejectedException) {
        }
        self::assertSame(['head@example.test'], array_column($this->sent, 'to'));
        self::assertFalse($this->flow->holds($route, Flow::APPLICANT));
    }

    /** @return list<array{to: string, subject: string, body: string}> */
    private function mails(): array
    {
        return $this->sent;
    }

    /** @param array<string, mixed> $route */
    private function sendBack(array $route, int $by): \Whity\Core\Response
    {
        return $this->api()->sendBack(Flow::request('GET', '/x', $by), ['routeId' => (string) $route['id']]);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function sendForm(): array
    {
        [$submission] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE form_submissions SET data = '{\"project_title\":\"Orbit study\"}' WHERE tenant_id = 1 AND id = {$submission}");

        return [$submission, $this->flow->routeOf($submission)];
    }

    /** @param array<string, mixed> $route */
    private function passOn(array $route): void
    {
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, self::SUMMARY);
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function read(array $route, int $by): array
    {
        return Flow::body($this->api()->passOn(Flow::request('GET', '/x', $by), ['routeId' => (string) $route['id']]))['data'];
    }

    /** @param array<string, mixed> $route */
    private function answer(array $route, int $by): int
    {
        return $this->api()->passOn(Flow::request('GET', '/x', $by), ['routeId' => (string) $route['id']])->getStatusCode();
    }

    private function api(): GuidedReviewsApiHandler
    {
        $f = $this->flow;

        return new GuidedReviewsApiHandler(
            new GuidedReviewList($f->pdo, $f->steps, new RouteEdgeRepository($f->pdo), $f->recipients, $f->fields),
            $this->email,
            $f->router,
            new GuidedSendBack($this->email, $f->steps, $f->recipients, $this->sentBack),
            (new \ReflectionClass(GuidedDecision::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(RouteCertificates::class))->newInstanceWithoutConstructor(),
        );
    }

    private function turn(bool $on): void
    {
        $this->flow->templates->update($this->template, Flow::TENANT, 'Guided', null, $on);
    }

    /** @return list<string> */
    private function channelsTo(int $profileId): array
    {
        $statement = $this->flow->pdo->query("SELECT d.channel FROM notification_deliveries d JOIN notifications n ON n.id = d.notification_id
            WHERE n.recipient_profile_id = {$profileId} ORDER BY d.id");
        assert($statement !== false);

        return array_values(array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN)));
    }
}
