<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use Database\Migrations\AddFormApplicantEmails;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormsApiHandler;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteResume;
use Whity\Core\Document\Routing\RoutingNotifications;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormSentBackEmail;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Form\PublicFormLink;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * WHIT-1713: sending a form back emails the note and a link to the person who
 * sent it, for a form that says so. On SQLite, and on PostgreSQL when
 * PHPUNIT_PG_DSN is set.
 */
final class FormSentBackEmailRealEngineTest extends TestCase
{
    private Flow $flow;
    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        $this->flow->pdo->exec('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
            VALUES (' . Flow::APPLICANT . ", 'applicant@example.test', TRUE, TRUE, CURRENT_TIMESTAMP)");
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
        (new FormSentBackEmail($this->flow->pdo, new ProfileEmailRepository($this->flow->pdo), $sender, 'https://app.example.test'))
            ->subscribe($this->flow->hooks);
        $this->flow->settings->setGlobal(SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS, 'in_app,email');
        (new RoutingNotifications($this->flow->dispatcher(), $this->flow->settings, $this->flow->pdo))->subscribe($this->flow->hooks);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testNothingIsEmailedUnlessTheFormSaysSo(): void
    {
        $this->sendBack();
        self::assertSame([], $this->sent);
        self::assertSame(['in_app', 'email'], $this->channelsToTheApplicant());
    }

    public function testTheNoteAndTheLinkAreEmailedOnceAndNobodyIsNamed(): void
    {
        $this->turnOn();
        $submission = $this->sendBack();

        self::assertCount(1, $this->sent);
        self::assertSame('applicant@example.test', $this->sent[0]['to']);
        self::assertStringStartsWith('Changes needed: Grant request', $this->sent[0]['subject']);
        self::assertStringContainsString('> Please add the budget.', $this->sent[0]['body']);
        self::assertStringContainsString("https://app.example.test/forms/{$this->flow->formId}?edit={$submission}", $this->sent[0]['body']);
        self::assertStringNotContainsString('Coordinator', $this->sent[0]['body']);
        // The general notice stays in the app: one email, not two.
        self::assertSame(['in_app'], $this->channelsToTheApplicant());
    }

    public function testAnArabicNoteIsQuotedWhole(): void
    {
        $this->turnOn();
        $this->sendBack("السعر مناسب.\nأضف الميزانية.");

        self::assertStringContainsString("> السعر مناسب.\n> أضف الميزانية.", $this->sent[0]['body']);
    }

    public function testNothingElseOnTheRouteIsEmailedToThem(): void
    {
        $this->turnOn();
        [, $route] = $this->flow->send();
        $this->flow->router->act(Flow::TENANT, Flow::COORDINATOR, $route, RouteAction::FORWARDED, 'For the head only.');
        $this->flow->router->act(Flow::TENANT, Flow::HEAD, $route, RouteAction::RETURNED, 'Internal: check again.');
        self::assertSame([], $this->sent);
    }

    public function testItIsNotSentForAnotherWorkspaceOrAnUnmarkedNote(): void
    {
        $this->turnOn();
        $this->sendBack();
        $event = $this->flow->count("SELECT MAX(id) FROM document_route_events WHERE action = 'sent_back'");
        $route = $this->flow->count('SELECT MAX(id) FROM document_routes');
        $submission = $this->flow->count('SELECT MAX(id) FROM form_submissions');
        $this->sent = [];
        $acted = fn (int $tenant): null => $this->dispatch(['tenant_id' => $tenant, 'subject_type' => 'form_submission', 'subject_id' => $submission,
            'route_id' => $route, 'event_id' => $event, 'action' => 'sent_back', 'recipients' => []]);
        $acted(Flow::TENANT + 1);
        self::assertSame([], $this->sent);
        self::assertFalse(FormSentBackEmail::isOnFor($this->flow->pdo, Flow::TENANT + 1, $submission));
        $acted(Flow::TENANT);
        self::assertCount(1, $this->sent);

        // A note that is not marked for the applicant never leaves the office.
        $this->sent = [];
        $this->flow->pdo->exec("UPDATE document_route_events SET to_author = FALSE WHERE id = {$event}");
        $acted(Flow::TENANT);
        self::assertSame([], $this->sent);
    }

    public function testTheFormKeepsItsChoicesAndRefusesNonsense(): void
    {
        $forms = $this->flow->forms;
        $form = $forms->find(Flow::TENANT, $this->flow->formId) ?? [];
        self::assertFalse($form['sent_back_email']);
        self::assertNull($form['approved_email']);

        $api = new FormsApiHandler($forms, $this->flow->fields, new FormRenderer($this->flow->fields, new PrefillResolver($this->flow->pdo)), $this->flow->submissions, new PublicFormLink('https://app.example.test'));
        $patch = fn (array $body): int => $api->update(Flow::request('PATCH', '/x', Flow::COORDINATOR, $body), ['id' => (string) $this->flow->formId])->getStatusCode();
        self::assertSame(422, $patch(['sent_back_email' => 'yes']));
        self::assertSame(422, $patch(['approved_email' => ['en' => str_repeat('a', 2001)]]));
        self::assertSame(200, $patch(['sent_back_email' => true, 'approved_email' => ['en' => "Ready.\n\nRoom 12", 'ar' => 'جاهز']]));
        $form = $forms->find(Flow::TENANT, $this->flow->formId) ?? [];
        self::assertTrue($form['sent_back_email']);
        self::assertEquals(['en' => "Ready.\n\nRoom 12", 'ar' => 'جاهز'], $form['approved_email']);
        self::assertSame(200, $patch(['sent_back_email' => false, 'approved_email' => null]));
        $form = $forms->find(Flow::TENANT, $this->flow->formId) ?? [];
        self::assertNull($form['approved_email']);
        self::assertFalse($form['sent_back_email']);
    }

    public function testTheMigrationGoesDownAndUpAgain(): void
    {
        $pdo = $this->flow->pdo;
        $db = Database::withFactory(static fn () => $pdo);
        $db->forceConnect();
        AddFormApplicantEmails::down($db);
        AddFormApplicantEmails::up($db);
        AddFormApplicantEmails::up($db);
        self::assertFalse(($this->flow->forms->find(Flow::TENANT, $this->flow->formId) ?? [])['sent_back_email']);
    }

    private function turnOn(): void
    {
        $this->flow->pdo->exec("UPDATE forms SET sent_back_email = TRUE WHERE id = {$this->flow->formId}");
    }

    private function sendBack(string $note = 'Please add the budget.'): int
    {
        [$submission, $route] = $this->flow->send();
        $this->flow->router->sendBack(Flow::TENANT, Flow::COORDINATOR, $route, $note, RouteResume::SENDER);

        return $submission;
    }

    /** @param array<string, mixed> $payload */
    private function dispatch(array $payload): null
    {
        $this->flow->hooks->dispatch(\Whity\Sdk\Hooks\Events::DOCUMENT_ROUTE_ACTED, $payload);

        return null;
    }

    /** @return list<string> */
    private function channelsToTheApplicant(): array
    {
        $statement = $this->flow->pdo->query('SELECT d.channel FROM notification_deliveries d JOIN notifications n ON n.id = d.notification_id
            WHERE n.recipient_profile_id = ' . Flow::APPLICANT . ' ORDER BY d.id');
        assert($statement !== false);

        return array_values(array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN)));
    }
}
