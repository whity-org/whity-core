<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use Database\Migrations\CreateFormDraftReminders;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormRemindersApiHandler;
use Whity\Api\FormResponsesApiHandler;
use Whity\Api\FormsApiHandler;
use Whity\Core\Form\FormDraftReminders;
use Whity\Core\Form\FormDraftRepository;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Form\PublicFormLink;
use Whity\Core\Form\UnfinishedForms;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\QuietHours;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * WHIT-1762: people with an unfinished form are reminded after 2 days and once more
 * after 7, only for a form that says so, and its owners see numbers. On SQLite, and on
 * PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class FormDraftRemindersRealEngineTest extends TestCase
{
    private Flow $flow;
    private string $clock = '2026-12-23 10:00:00';
    /** @var list<array{to: string, subject: string, body: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
        foreach ([Flow::APPLICANT => 'one', Flow::MEMBER => 'two', Flow::REVIEWER => 'three'] as $id => $name) {
            $this->flow->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
                VALUES ({$id}, '{$name}@example.test', TRUE, TRUE, CURRENT_TIMESTAMP)");
        }
        $this->flow->pdo->exec("UPDATE forms SET open_to_members = TRUE WHERE id = {$this->flow->formId}");
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testOffUntilTheOwnerTurnsItOn(): void
    {
        $this->draft(Flow::APPLICANT, 3);
        self::assertSame(0, $this->runHour());
        self::assertFalse(($this->flow->forms->find(Flow::TENANT, $this->flow->formId) ?? [])['draft_reminders']);
    }

    public function testOneAfterTwoDaysOneAfterSevenAndNeverAThird(): void
    {
        $this->on();
        $this->draft(Flow::APPLICANT, 1);
        self::assertSame(0, $this->runHour());

        $this->draft(Flow::APPLICANT, 2);
        self::assertSame(1, $this->runHour());
        self::assertSame(0, $this->runHour());
        self::assertCount(1, $this->sent);
        $mail = $this->sent[0];
        self::assertSame('one@example.test', $mail['to']);
        self::assertStringStartsWith('Not sent yet: Grant request', $mail['subject']);
        self::assertStringContainsString("https://app.example.test/forms/{$this->flow->formId}", $mail['body']);
        self::assertStringContainsString('has not been sent yet', $mail['body']);
        self::assertStringNotContainsString('Orbit study', $mail['body']);
        self::assertSame(1, $this->flow->count("SELECT COUNT(*) FROM notifications WHERE type = 'form.unfinished' AND recipient_profile_id = " . Flow::APPLICANT));

        // Seven days after they last saved, but not on the heels of a late first one.
        $this->age(Flow::APPLICANT, 7);
        self::assertSame(0, $this->runHour());
        $this->flow->pdo->exec("UPDATE form_draft_reminders SET last_sent_at = '" . gmdate('Y-m-d H:i:s', time() - 5 * 86400) . "'");
        self::assertSame(1, $this->runHour());
        self::assertStringContainsString('not remind you about this form again', $this->sent[1]['body']);

        // Starting over never starts them again.
        (new FormDraftRepository($this->flow->pdo))->delete(Flow::TENANT, Flow::APPLICANT, $this->flow->formId, 'reminder-page-' . Flow::APPLICANT, null);
        $this->draft(Flow::APPLICANT, 30);
        $this->flow->pdo->exec("UPDATE form_draft_reminders SET last_sent_at = '2020-01-01 00:00:00'");
        self::assertSame(0, $this->runHour());
    }

    public function testPeopleWhoHadStartedAreLeftAloneOrGetOne(): void
    {
        $this->draft(Flow::APPLICANT, 9);
        $this->draft(Flow::MEMBER, 1);
        $this->on(since: 0);
        self::assertSame(0, $this->runHour());

        self::assertSame(200, $this->patch(['draft_reminders' => false]));
        self::assertSame(422, $this->patch(['draft_reminders' => false, 'remind_started' => true]));
        self::assertSame(422, $this->patch(['draft_reminders' => 'yes']));
        self::assertSame(200, $this->patch(['draft_reminders' => true, 'remind_started' => true]));
        self::assertSame(1, $this->runHour());
        self::assertStringContainsString('not remind you about this form again', $this->sent[0]['body']);
        $this->flow->pdo->exec("UPDATE form_draft_reminders SET last_sent_at = '2020-01-01 00:00:00' WHERE sent_count = 1");
        self::assertSame(0, $this->runHour());
        // The one who saved yesterday gets theirs on their second day, and only that one.
        $this->age(Flow::MEMBER, 8);
        self::assertSame(1, $this->runHour());
        $this->flow->pdo->exec("UPDATE form_draft_reminders SET last_sent_at = '2020-01-01 00:00:00'");
        self::assertSame(0, $this->runHour());
    }

    public function testNobodyWhoSentItLeftOrStoppedAndNoClosedForm(): void
    {
        $this->on();
        $this->flow->send(Flow::APPLICANT);
        $this->draft(Flow::APPLICANT, 3);
        self::assertSame(0, $this->runHour());

        $this->draft(Flow::MEMBER, 3);
        $id = $this->flow->formId;
        $this->flow->pdo->exec("UPDATE forms SET status = 'archived' WHERE id = {$id}");
        self::assertSame(0, $this->runHour());
        $this->flow->pdo->exec("UPDATE forms SET status = 'published', public_enabled = TRUE, public_slug = '" . str_repeat('a', 64) . "', public_closes_at = '2020-01-01 00:00:00' WHERE id = {$id}");
        self::assertSame(0, $this->runHour());
        $this->flow->pdo->exec("UPDATE forms SET public_closes_at = NULL, public_requires_sign_in = TRUE WHERE id = {$id}");
        $this->flow->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . Flow::MEMBER);
        self::assertSame(0, $this->runHour());
        $this->flow->pdo->exec("UPDATE memberships SET status = 'active' WHERE profile_id = " . Flow::MEMBER);
        self::assertSame(1, $this->runHour());
        // Signed out, the same link signs them in at the form.
        self::assertStringContainsString("/forms/{$id}?form=" . str_repeat('a', 64), $this->sent[0]['body']);
    }

    public function testItWaitsForTheDayAndTheirQuietHours(): void
    {
        $this->on();
        $this->draft(Flow::APPLICANT, 3);
        $this->clock = '2026-12-23 23:00:00';
        self::assertSame(0, $this->runHour());
        $this->clock = '2026-12-23 10:00:00';
        (new QuietHours($this->flow->pdo))->save(Flow::APPLICANT, ['on' => true, 'from' => '08:00', 'to' => '12:00', 'time_zone' => 'UTC', 'days_off' => []]);
        self::assertSame(0, $this->runHour());
        $this->clock = '2026-12-23 13:00:00';
        self::assertSame(1, $this->runHour());
    }

    public function testArabicWithTheStepAndNoEmailForSomebodyWhoTurnedThatOff(): void
    {
        $id = $this->flow->formId;
        $this->flow->pdo->exec("UPDATE form_fields SET section_key = 'about' WHERE form_id = {$id} AND field_key = 'subject'");
        $this->flow->pdo->exec("UPDATE form_fields SET section_key = 'files' WHERE form_id = {$id} AND field_key = 'budget'");
        $this->flow->forms->update(Flow::TENANT, $id, ['sections' => [['key' => 'files', 'title' => ['en' => 'Attachments', 'ar' => 'المرفقات']]]]);
        $this->flow->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = " . Flow::APPLICANT);
        $this->on();
        $this->draft(Flow::APPLICANT, 3, 1);
        $this->draft(Flow::MEMBER, 3, 2);
        (new NotificationPreferenceRepository($this->flow->pdo))->set(Flow::TENANT, Flow::MEMBER, 'form.unfinished', 'email', false);

        self::assertSame(2, $this->runHour());
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('الخطوة 2 من 3: المرفقات', $this->sent[0]['body']);
        self::assertStringContainsString('أكمل من حيث توقفت', $this->sent[0]['body']);
        $body = $this->flow->pdo->query("SELECT body FROM notifications WHERE type = 'form.unfinished' AND recipient_profile_id = " . Flow::MEMBER);
        self::assertStringContainsString('Step 3 of 3: Review', (string) ($body === false ? '' : $body->fetchColumn()));

        $summary = (new UnfinishedForms($this->flow->pdo, $this->flow->fields))->summary($this->flow->forms->find(Flow::TENANT, $id) ?? []);
        self::assertSame(2, $summary['total']);
        self::assertSame(1, $summary['review']);
        self::assertSame([0, 1], array_column($summary['steps'], 'count'));
        self::assertSame(0, $summary['can_remind']);
    }

    public function testOneClickStopsThemAndAnotherLinkDoesNothing(): void
    {
        $this->on();
        $this->draft(Flow::APPLICANT, 3);
        $this->runHour();
        self::assertSame(1, preg_match('#/stop-reminders/([a-f0-9]{64})\?lang=en#', $this->sent[0]['body'], $m));
        TenantContext::reset();
        $token = (string) ($m[1] ?? '');
        /** @phpstan-impure */
        $stop = fn (string $token): int => (new FormRemindersApiHandler($this->flow->pdo, new ArraySharedStore()))
            ->stop(Flow::request('POST', '/x', 0), ['token' => $token])->getStatusCode();
        self::assertSame(404, $stop(str_repeat('0', 64)));
        self::assertSame([200, 200], [$stop($token), $stop($token)]);
        $this->age(Flow::APPLICANT, 9);
        $this->flow->pdo->exec("UPDATE form_draft_reminders SET last_sent_at = '2020-01-01 00:00:00'");
        self::assertSame(0, $this->runHour());
    }

    public function testTheNumbersAreTheWorkspacesOwnAndNameNobody(): void
    {
        $this->draft(Flow::APPLICANT, 3);
        $this->draft(Flow::MEMBER, 0);
        $this->flow->send(Flow::REVIEWER);
        $this->draft(Flow::REVIEWER, 0);
        $api = new FormResponsesApiHandler($this->flow->forms, $this->flow->fields, $this->flow->submissions, null, new UnfinishedForms($this->flow->pdo, $this->flow->fields));
        $response = $api->unfinished(Flow::request('GET', '/x', Flow::HEAD), ['id' => (string) $this->flow->formId]);
        $data = Flow::body($response)['data'];
        self::assertSame([2, 2, 0], [$data['total'], $data['can_remind'], $data['review']]);
        self::assertStringNotContainsString('Orbit study', $response->getBody());
        TenantContext::reset();
        TenantContext::setTenantId(Flow::OTHER);
        self::assertSame(404, $api->unfinished(Flow::request('GET', '/x', Flow::STRANGER), ['id' => (string) $this->flow->formId])->getStatusCode());
    }

    public function testTheMigrationRunsTwiceAndUndoes(): void
    {
        require_once dirname(__DIR__, 3) . '/database/migrations/476_create_form_draft_reminders.php';
        $db = Database::withFactory(fn (): \PDO => $this->flow->pdo);
        CreateFormDraftReminders::up($db);
        CreateFormDraftReminders::down($db);
        CreateFormDraftReminders::up($db);
        self::assertSame(0, $this->flow->count('SELECT COUNT(*) FROM form_draft_reminders'));
    }

    /** Reminders are on, turned on this many days ago. */
    private function on(int $since = 60): void
    {
        self::assertSame(200, $this->patch(['draft_reminders' => true]));
        $this->flow->pdo->exec("UPDATE forms SET draft_reminders_since = '" . gmdate('Y-m-d H:i:s', time() - $since * 86400) . "' WHERE id = {$this->flow->formId}");
    }

    private function draft(int $profileId, int $daysAgo, int $step = 0): void
    {
        (new FormDraftRepository($this->flow->pdo))->save(
            Flow::TENANT,
            $profileId,
            $this->flow->formId,
            ['subject' => 'Orbit study'],
            $step,
            [],
            'reminder-page-' . $profileId,
            null,
        );
        $this->age($profileId, $daysAgo);
    }

    private function age(int $profileId, int $daysAgo): void
    {
        $at = gmdate('Y-m-d H:i:s', time() - $daysAgo * 86400 - 60);
        $this->flow->pdo->exec("UPDATE form_drafts SET updated_at = '{$at}' WHERE profile_id = {$profileId}");
    }

    /** @param array<string, mixed> $body */
    private function patch(array $body): int
    {
        $api = new FormsApiHandler(
            $this->flow->forms,
            $this->flow->fields,
            new FormRenderer($this->flow->fields, new PrefillResolver($this->flow->pdo)),
            $this->flow->submissions,
            new PublicFormLink('https://app.example.test'),
            null,
            $this->flow->pdo,
        );

        return $api->update(Flow::request('PATCH', '/x', Flow::HEAD, $body), ['id' => (string) $this->flow->formId])->getStatusCode();
    }

    /**
     * One hourly run.
     *
     * @phpstan-impure
     */
    private function runHour(): int
    {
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

        return (new FormDraftReminders(
            $this->flow->pdo,
            $this->flow->forms,
            $this->flow->fields,
            Flow::roles(false),
            new ProfileEmailRepository($this->flow->pdo),
            $sender,
            $this->flow->settings,
            $this->flow->dispatcher(),
            'https://app.example.test',
            fn (): \DateTimeImmutable => new \DateTimeImmutable($this->clock, new \DateTimeZone('UTC')),
        ))->run();
    }
}
