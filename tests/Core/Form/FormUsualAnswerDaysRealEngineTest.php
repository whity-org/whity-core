<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use Database\Migrations\AddFormUsualAnswerDays;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormsApiHandler;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Core\Document\Routing\RouteResume;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Form\PublicFormLink;
use Whity\Core\Form\SubmissionProgress;
use Whity\Core\Form\UsualAnswerTime;
use Whity\Core\Storage\LocalStorageDriver;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * WHIT-1970: the office says how many working days an answer usually takes, and the
 * person who sent the form reads it while they wait.
 */
final class FormUsualAnswerDaysRealEngineTest extends TestCase
{
    private Flow $flow;

    protected function setUp(): void
    {
        $this->flow = new Flow();
        TenantContext::setTenantId(Flow::TENANT);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheSenderReadsWhatTheOfficeSaidAndNothingBeforeThat(): void
    {
        [$submission] = $this->flow->send();
        self::assertNull($this->sees($submission));

        self::assertSame(200, $this->patch(['usual_answer_days' => 10]));
        self::assertSame(10, $this->sees($submission));

        // Another change leaves it alone; null takes it away.
        self::assertSame(200, $this->patch(['sent_back_email' => true]));
        self::assertSame(10, $this->sees($submission));
        self::assertSame(200, $this->patch(['usual_answer_days' => null]));
        self::assertNull($this->sees($submission));
    }

    public function testItIsAWholeNumberFromOneToSixtyInTheDatabaseToo(): void
    {
        foreach ([0, -1, UsualAnswerTime::MAX_DAYS + 1, 2.5, '10', true] as $wrong) {
            self::assertSame(422, $this->patch(['usual_answer_days' => $wrong]), var_export($wrong, true));
        }
        self::assertNull(($this->flow->forms->find(Flow::TENANT, $this->flow->formId) ?? [])['usual_answer_days']);
        self::assertSame(200, $this->patch(['usual_answer_days' => 1]));
        self::assertSame(200, $this->patch(['usual_answer_days' => UsualAnswerTime::MAX_DAYS]));

        $this->expectException(\PDOException::class);
        $this->flow->pdo->exec('UPDATE forms SET usual_answer_days = 61 WHERE id = ' . $this->flow->formId);
    }

    /** Friday and Saturday are the weekend here. It is sent on a Thursday; an answer usually takes 3 days. */
    public function testTheWeekendAndClosedDaysAreNotCounted(): void
    {
        $submission = $this->sentOnThursday();
        self::assertFalse($this->longer($submission, '2026-12-08'), 'Sunday, Monday, Tuesday: the third day is not over');
        self::assertTrue($this->longer($submission, '2026-12-09'));

        $this->flow->pdo->exec("INSERT INTO calendar_shared_categories (tenant_id, names, closes) VALUES (1, '{\"en\":\"Closed\"}', TRUE)");
        $category = $this->flow->count('SELECT MAX(id) FROM calendar_shared_categories');
        $this->flow->pdo->exec("INSERT INTO calendar_shared_events (tenant_id, category_id, titles, start_date, end_date) VALUES (1, {$category}, '{\"en\":\"Holiday\"}', '2026-12-07', '2026-12-07')");
        self::assertFalse($this->longer($submission, '2026-12-09'), 'closed on Monday');
        self::assertTrue($this->longer($submission, '2026-12-10'));
    }

    public function testTimeWithTheSenderIsNotTheOffices(): void
    {
        $submission = $this->sentOnThursday();
        $this->flow->router->sendBack(Flow::TENANT, Flow::COORDINATOR, $this->flow->routeOf($submission), 'Please add the budget.', RouteResume::SENDER);
        $pdo = $this->flow->pdo;
        // Sent back on Sunday, and still with the sender long after.
        $pdo->exec("UPDATE document_route_recipients SET created_at = '2026-12-06 10:00:00' WHERE role = 'author'");
        self::assertFalse($this->longer($submission, '2026-12-31'));
        self::assertSame([], $this->usual('2026-12-31')->late(Flow::TENANT, null));

        // Sent again on Tuesday: Sunday, Wednesday and Thursday are the office's, then the weekend.
        $this->flow->resubmit($submission);
        $pdo->exec("UPDATE document_route_events SET occurred_at = '2026-12-08 10:00:00' WHERE id IN (SELECT closed_by_event_id FROM document_route_recipients WHERE role = 'author')");
        self::assertFalse($this->longer($submission, '2026-12-12'));
        self::assertTrue($this->longer($submission, '2026-12-13'));
        self::assertSame([$submission], $this->usual('2026-12-13')->late(Flow::TENANT, $this->flow->formId));
    }

    public function testTheOfficeListsTheLateOnesAndTheSenderIsToldTheTruth(): void
    {
        $late = $this->sentOnThursday();
        [$new] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE form_submissions SET submitted_at = '2026-12-09 10:00:00' WHERE id = {$new}");
        $usual = $this->usual('2026-12-10');
        $flow = $this->flow;
        $api = new FormSubmissionsApiHandler($flow->forms, $flow->fields, $flow->submissions, $flow->issuer, new FormUploadRepository($flow->pdo), new LocalStorageDriver(sys_get_temp_dir()), usual: $usual);
        $list = static fn (string $query): array => array_column(Flow::body($api->list(Flow::request('GET', '/x?' . $query, Flow::COORDINATOR)))['data'], 'late', 'id');
        self::assertEquals([$late => true, $new => false], $list('form_id=' . $flow->formId));
        self::assertSame([$late => true], $list('form_id=' . $flow->formId . '&late=1'));
        $mine = Flow::body($api->listMine(Flow::request('GET', '/x', Flow::APPLICANT)))['data'];
        self::assertArrayNotHasKey('late', $mine[0]);

        $progress = new SubmissionProgress($flow->pdo, $flow->routes, $flow->steps, $flow->events, $flow->recipients, $flow->settings, usual: $usual);
        $told = static fn (int $id): bool => $progress->forSubmission(Flow::TENANT, $flow->submissions->find(Flow::TENANT, $id) ?? [], Flow::APPLICANT)['longer_than_usual'];
        self::assertTrue($told($late));
        self::assertFalse($told($new));

        // Another workspace never sees them, and a form that says nothing has no late ones.
        self::assertSame([], $usual->late(Flow::OTHER, null));
        self::assertSame([], $usual->longer(Flow::OTHER, [$late]));
        $this->patch(['usual_answer_days' => null]);
        self::assertSame([], $usual->late(Flow::TENANT, null));
    }

    public function testArabicCountsInItsOwnWay(): void
    {
        self::assertSame('An answer usually takes 1 working day.', UsualAnswerTime::sentence(1, false));
        self::assertSame('An answer usually takes 11 working days.', UsualAnswerTime::sentence(11, false));
        self::assertSame(
            ['يستغرق الرد عادةً يوم عمل واحدًا.', 'يستغرق الرد عادةً يومي عمل.', 'يستغرق الرد عادةً 3 أيام عمل.', 'يستغرق الرد عادةً 10 أيام عمل.', 'يستغرق الرد عادةً 11 يوم عمل.', 'يستغرق الرد عادةً 60 يوم عمل.'],
            array_map(static fn (int $days): string => UsualAnswerTime::sentence($days, true), [1, 2, 3, 10, 11, 60]),
        );
    }

    public function testTheMigrationGoesDownAndUpAgain(): void
    {
        $pdo = $this->flow->pdo;
        $db = Database::withFactory(static fn () => $pdo);
        $db->forceConnect();
        AddFormUsualAnswerDays::down($db);
        AddFormUsualAnswerDays::up($db);
        AddFormUsualAnswerDays::up($db);
        self::assertNull(($this->flow->forms->find(Flow::TENANT, $this->flow->formId) ?? [])['usual_answer_days']);
    }

    private function sentOnThursday(): int
    {
        $this->patch(['usual_answer_days' => 3]);
        [$submission] = $this->flow->send();
        $this->flow->pdo->exec("UPDATE form_submissions SET submitted_at = '2026-12-03 10:00:00' WHERE id = {$submission}");

        return $submission;
    }

    private function usual(string $today): UsualAnswerTime
    {
        return new UsualAnswerTime($this->flow->pdo, $this->flow->settings, static fn (): \DateTimeImmutable => new \DateTimeImmutable($today . ' 09:00:00', new \DateTimeZone('UTC')));
    }

    private function longer(int $submission, string $today): bool
    {
        return $this->usual($today)->longer(Flow::TENANT, [$submission]) !== [];
    }

    /** @param array<string, mixed> $body */
    private function patch(array $body): int
    {
        $api = new FormsApiHandler($this->flow->forms, $this->flow->fields, new FormRenderer($this->flow->fields, new PrefillResolver($this->flow->pdo)), $this->flow->submissions, new PublicFormLink('https://app.example.test'));

        return $api->update(Flow::request('PATCH', '/x', Flow::COORDINATOR, $body), ['id' => (string) $this->flow->formId])->getStatusCode();
    }

    private function sees(int $submissionId): ?int
    {
        $progress = new SubmissionProgress($this->flow->pdo, $this->flow->routes, $this->flow->steps, $this->flow->events, $this->flow->recipients, $this->flow->settings);
        $submission = $this->flow->submissions->find(Flow::TENANT, $submissionId) ?? [];

        return $progress->forSubmission(Flow::TENANT, $submission, Flow::APPLICANT)['usual_answer_days'];
    }
}
