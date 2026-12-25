<?php

declare(strict_types=1);

namespace Tests\Core\Form;

use Database\Migrations\AddFormUsualAnswerDays;
use PHPUnit\Framework\TestCase;
use Tests\Support\CoordinatorFlow as Flow;
use Whity\Api\FormsApiHandler;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Form\PublicFormLink;
use Whity\Core\Form\SubmissionProgress;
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

    public function testItIsAWholeNumberOfDaysWithinAYear(): void
    {
        foreach ([0, -1, FormsApiHandler::USUAL_ANSWER_DAYS_MAX + 1, 2.5, '10', true] as $wrong) {
            self::assertSame(422, $this->patch(['usual_answer_days' => $wrong]), var_export($wrong, true));
        }
        self::assertNull(($this->flow->forms->find(Flow::TENANT, $this->flow->formId) ?? [])['usual_answer_days']);
        self::assertSame(200, $this->patch(['usual_answer_days' => 1]));
        self::assertSame(200, $this->patch(['usual_answer_days' => FormsApiHandler::USUAL_ANSWER_DAYS_MAX]));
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
