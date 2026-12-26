<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Learning\Clock;
use Whity\Core\Learning\Enrolments;
use Whity\Core\Learning\Items;
use Whity\Core\Learning\LearnerData;
use Whity\Core\Learning\LearningRefused;
use Whity\Core\Learning\Practice;
use Whity\Core\Learning\Results;

/**
 * Design 57 on a real engine: review and versions, who reaches a course,
 * answers sent twice, a learner forgotten, a deleted account, two contacts
 * merged, and the keeping time. Example Bakery is workspace 1, Northwind 2.
 */
final class LearningServicesRealEngineTest extends TestCase
{
    private const AMRO = 11;   // writes questions
    private const AWSS = 12;   // approves them, teaches course 1
    private const AHMAD = 61;  // a learner's contact in workspace 1
    private const IBRAHIM = 62;
    private const EMAD = 71;   // a learner's contact in workspace 2

    private PDO $pdo;
    private Items $items;
    private Enrolments $enrolments;
    private Practice $practice;
    private LearnerData $data;
    private int $q1;
    private int $v1;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Northwind', 'northwind')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'member', '', NULL, CURRENT_TIMESTAMP)");
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', 31 => 'Ahmad Khalil'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        foreach ([[self::AMRO, 'member'], [self::AWSS, 'member'], [31, 'customer']] as [$p, $kind]) {
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$p}, 1, 901, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (61, 1, 'Ahmad Khalil'), (62, 1, 'Ibrahim Mansour'), (71, 2, 'Emad Nasser')");
        $this->pdo->exec(<<<'SQL'
            INSERT INTO learn_courses (id, tenant_id, handle, title, status) VALUES
                (1, 1, 'bp-basics', '{"en":"Blood pressure basics"}', 'published'),
                (2, 1, 'renal', '{"en":"Kidneys"}', 'published'),
                (3, 2, 'bp-basics', '{"en":"Blood pressure basics"}', 'published')
            SQL);
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->items = new Items($this->pdo);
        $this->enrolments = new Enrolments($this->pdo);
        $this->practice = new Practice($this->pdo, $this->items);
        $this->data = new LearnerData($this->pdo);

        $saved = $this->items->saveDraft(1, 1, 'q1', 'mcq_single', self::heartRate(), self::AMRO);
        $this->q1 = $saved['item_id'];
        $this->items->submit(1, $this->q1);
        $this->items->approve(1, $this->q1, self::AWSS, false, $saved['version_id']);
        $this->items->publish(1, $this->q1);
        $this->v1 = $saved['version_id'];
        $this->enrolments->enrol(1, 1, self::AHMAD);
    }

    /** @return array<string, mixed> */
    private static function heartRate(string $stem = 'Normal resting heart rate in adults?'): array
    {
        return [
            'stem' => ['en' => $stem, 'ar' => 'معدل ضربات القلب الطبيعي أثناء الراحة؟'],
            'options' => [
                ['id' => 'a', 'text' => ['en' => '40-60'], 'reason' => ['en' => 'Too low for most adults']],
                ['id' => 'b', 'text' => ['en' => '60-100'], 'reason' => ['en' => 'The usual range']],
            ],
            'answer_key' => ['correct' => ['b']],
            'key_point' => ['en' => '60 to 100 beats a minute'],
        ];
    }

    private static function uuid(int $n): string
    {
        return sprintf('8a1f0c52-4e7b-4c55-9e7e-%012d', $n);
    }

    public function testTheWriterCannotApproveTheirOwnUnlessTheWorkspaceAllows(): void
    {
        $saved = $this->items->saveDraft(1, 1, 'q2', 'true_false', ['stem' => ['en' => 'ACE inhibitors can cause a dry cough'], 'options' => [['id' => 'true', 'text' => ['en' => 'True']], ['id' => 'false', 'text' => ['en' => 'False']]], 'answer_key' => ['correct' => ['true']]], self::AMRO);
        $this->items->submit(1, $saved['item_id']);
        try {
            $this->items->approve(1, $saved['item_id'], self::AMRO, false, $saved['version_id']);
            self::fail('The writer approved their own question');
        } catch (LearningRefused $e) {
            self::assertSame(403, $e->status);
        }
        $this->items->approve(1, $saved['item_id'], self::AMRO, true, $saved['version_id']);
        self::assertSame('approved', $this->items->find(1, $saved['item_id'])['status']);
    }

    public function testAnEditWaitsForReviewWhileLearnersKeepThePublishedVersion(): void
    {
        $this->items->saveDraft(1, 1, 'q1', 'mcq_single', self::heartRate('CHANGED stem'), self::AMRO);
        $published = $this->items->published(1, 1, true);
        self::assertCount(1, $published);
        self::assertSame('Normal resting heart rate in adults?', $published[0]['stem']['en']);
        self::assertSame($this->v1, $published[0]['version_id']);
        $this->items->submit(1, $this->q1);
        self::assertCount(1, $this->items->published(1, 1, true), 'in review, still there');
        $this->items->retire(1, $this->q1);
        self::assertSame([], $this->items->published(1, 1, true));
    }

    public function testATimedTestGetsNoKeys(): void
    {
        $item = $this->items->published(1, 1, false)[0];
        self::assertArrayNotHasKey('answer_key', $item);
        self::assertArrayNotHasKey('reason', $item['options'][0]);
        self::assertArrayNotHasKey('explanation', $item);
    }

    public function testALearnerReachesOnlyTheCoursesTheyAreIn(): void
    {
        self::assertSame(self::AHMAD, $this->enrolments->learnerIn(1, 1, [self::AHMAD]));
        foreach ([[1, 2, [self::AHMAD]], [1, 1, [self::IBRAHIM]], [2, 3, [self::AHMAD]], [2, 1, [self::EMAD]]] as [$t, $c, $who]) {
            try {
                $this->enrolments->learnerIn($t, $c, $who);
                self::fail("Reached course {$c} in workspace {$t}");
            } catch (LearningRefused $e) {
                self::assertSame(404, $e->status);
            }
        }
        $this->enrolments->end(1, 1, self::AHMAD);
        $this->expectException(LearningRefused::class);
        $this->enrolments->learnerIn(1, 1, [self::AHMAD]);
    }

    public function testATeacherOfOneCourseIsNotATeacherOfAnother(): void
    {
        $this->enrolments->addTeacher(1, 1, self::AWSS, null);
        self::assertSame(['all' => true, 'groups' => []], $this->enrolments->teaches(1, 1, self::AWSS));
        self::assertNull($this->enrolments->teaches(1, 2, self::AWSS));
        $this->enrolments->addTeacher(1, 2, self::AMRO, 'evening');
        self::assertSame(['all' => false, 'groups' => ['evening']], $this->enrolments->teaches(1, 2, self::AMRO));
        $this->expectException(LearningRefused::class);
        $this->enrolments->addTeacher(1, 1, 31, null); // a customer, not staff
    }

    public function testAnAnswerSentTwiceIsStoredOnceAndMarkedOnTheServer(): void
    {
        $at = new \DateTimeImmutable('2026-12-25 09:00:00');
        $first = $this->practice->answer(1, 1, self::AHMAD, self::uuid(1), null, $this->q1, $this->v1, ['choices' => ['b']], false, 12, false, $at);
        $again = $this->practice->answer(1, 1, self::AHMAD, self::uuid(1), null, $this->q1, $this->v1, ['choices' => ['b']], false, 12, false, $at);
        self::assertTrue($first['stored']);
        self::assertFalse($again['stored']);
        self::assertTrue($first['response']['correct'], 'the server marks, not the phone');
        self::assertSame('1', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses'));
        try {
            $this->practice->answer(1, 1, self::AHMAD, self::uuid(1), null, $this->q1, $this->v1, ['choices' => ['a']], null, 3, true, $at);
            self::fail('The same id took another answer');
        } catch (LearningRefused $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame(1, $this->practice->state(1, 1, self::AHMAD)['states'][0]['seen']);
    }

    public function testALearnersOwnExportHoldsTheirLearningAndNobodyElses(): void
    {
        $at = new \DateTimeImmutable('2026-12-25 09:00:00');
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(7), null, $this->q1, $this->v1, ['choices' => ['b']], null, 12, false, $at);
        $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, 'Remember 60 to 100');
        $this->enrolments->enrol(1, 1, self::IBRAHIM);
        $this->practice->answer(1, 1, self::IBRAHIM, self::uuid(8), null, $this->q1, $this->v1, ['choices' => ['a']], null, 9, false, $at);

        $mine = (new LearnerData($this->pdo))->export(1, [self::AHMAD]);
        self::assertCount(1, $mine['answers']);
        self::assertTrue($mine['answers'][0]['correct']);
        self::assertSame('Remember 60 to 100', $mine['notes'][0]['note']);
        self::assertNotEmpty($mine['courses']);
        self::assertSame([], (new LearnerData($this->pdo))->export(2, [self::AHMAD]), 'another workspace');
        self::assertSame([], (new LearnerData($this->pdo))->export(1, []));
    }

    private function refused(int $status, \Closure $call, string $why): void
    {
        try {
            $call();
            self::fail($why);
        } catch (LearningRefused $e) {
            self::assertSame($status, $e->status, $why . ': ' . $e->clientMessage);
        }
    }

    /** A second version of q1, approved and published. */
    private function republish(): int
    {
        $next = $this->items->saveDraft(1, 1, 'q1', 'mcq_single', self::heartRate('Second version'), self::AMRO);
        $this->items->submit(1, $this->q1);
        $this->items->approve(1, $this->q1, self::AWSS, false, $next['version_id']);
        $this->items->publish(1, $this->q1);

        return $next['version_id'];
    }

    public function testATestHoldsOnlyPublishedQuestionsOfItsCourse(): void
    {
        $draft = $this->items->saveDraft(1, 1, 'q1', 'mcq_single', self::heartRate('A draft nobody approved'), self::AMRO);
        $this->refused(422, fn () => $this->practice->startSession(1, 1, self::AHMAD, self::uuid(301), 'tutor', [$draft['version_id']]), "a draft's id");
        $other = $this->items->saveDraft(1, 2, 'k1', 'true_false', ['stem' => ['en' => 'Kidneys filter blood'], 'options' => [['id' => 'true', 'text' => ['en' => 'True']], ['id' => 'false', 'text' => ['en' => 'False']]], 'answer_key' => ['correct' => ['true']]], self::AMRO);
        $this->refused(422, fn () => $this->practice->startSession(1, 1, self::AHMAD, self::uuid(302), 'tutor', [$other['version_id']]), "another course's question");
        $this->refused(422, fn () => $this->practice->startSession(1, 1, self::AHMAD, self::uuid(303), 'tutor', [$this->v1], ['a' => ['b' => ['c' => ['d' => 1]]]]), 'filters too deep');
        $this->refused(422, fn () => $this->practice->startSession(1, 1, self::AHMAD, self::uuid(304), 'tutor', [$this->v1], ['x' => str_repeat('y', 3000)]), 'filters too big');
        $this->refused(422, fn () => $this->practice->startSession(1, 1, self::AHMAD, self::uuid(305), 'timed', [$this->v1], [], 0), 'no time at all');
        $this->refused(422, fn () => $this->practice->startSession(1, 1, self::AHMAD, self::uuid(306), 'timed', [$this->v1], [], 999999), 'a time limit of days');
        self::assertSame('open', $this->practice->startSession(1, 1, self::AHMAD, self::uuid(307), 'timed', [$this->v1], ['topic' => ['cardio']], 3600)['state']);
    }

    public function testTheReviewShowsTheTestsOwnVersionsEvenAfterAnEditOrRetiring(): void
    {
        $s = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(311), 'tutor', [$this->v1]);
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(312), $s['id'], $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, new \DateTimeImmutable());
        $this->practice->updateSession(1, self::AHMAD, $s['id'], 1, 10, 'submitted');
        $this->republish();
        $this->items->retire(1, $this->q1);
        $review = $this->practice->review(1, self::AHMAD, $s['id']);
        self::assertCount(1, $review['items']);
        self::assertSame('Normal resting heart rate in adults?', $review['items'][0]['stem']['en'], 'the version the test held');
        self::assertSame(['correct' => ['b']], $review['items'][0]['answer_key']);
    }

    public function testAnEmptyTestGivesNoKeysInItsReview(): void
    {
        $s = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(321), 'tutor', [$this->v1]);
        $this->practice->updateSession(1, self::AHMAD, $s['id'], 1, 1, 'submitted');
        $item = $this->practice->review(1, self::AHMAD, $s['id'])['items'][0];
        self::assertArrayNotHasKey('answer_key', $item);
        self::assertArrayNotHasKey('explanation', $item);
        self::assertArrayNotHasKey('reason', $item['options'][0]);
    }

    public function testATimedTestSaysNothingAboutRightOrWrongUntilSubmitted(): void
    {
        $other = $this->items->saveDraft(1, 1, 'q9', 'true_false', ['stem' => ['en' => 'The heart has four chambers'], 'options' => [['id' => 'true', 'text' => ['en' => 'True']], ['id' => 'false', 'text' => ['en' => 'False']]], 'answer_key' => ['correct' => ['true']]], self::AMRO);
        $this->items->submit(1, $other['item_id']);
        $this->items->approve(1, $other['item_id'], self::AWSS, false, $other['version_id']);
        $this->items->publish(1, $other['item_id']);
        $s = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(331), 'timed', [$this->v1], [], 600);
        $now = new \DateTimeImmutable();
        $r = $this->practice->answer(1, 1, self::AHMAD, self::uuid(332), $s['id'], $this->q1, $this->v1, ['choices' => ['b'], 'extra' => str_repeat('x', 500)], null, 5, false, $now);
        self::assertArrayNotHasKey('correct', $r['response']);
        self::assertSame(['choices' => ['b']], $r['response']['answer'], 'only the marked part is stored');
        self::assertNull($this->practice->state(1, 1, self::AHMAD)['states'][0]['last_correct'], "doesn't count yet");
        $this->refused(422, fn () => $this->practice->answer(1, 1, self::AHMAD, self::uuid(333), $s['id'], $other['item_id'], $other['version_id'], ['choices' => ['true']], null, 5, false, $now), "a question the test doesn't hold");

        $this->practice->updateSession(1, self::AHMAD, $s['id'], 1, 300, 'submitted');
        self::assertTrue($this->practice->state(1, 1, self::AHMAD)['states'][0]['last_correct'], 'counts once submitted');
        $queued = $this->practice->answer(1, 1, self::AHMAD, self::uuid(334), $s['id'], $this->q1, $this->v1, ['choices' => ['a']], null, 5, false, $now);
        self::assertFalse($queued['response']['late'], "given before submitting, review not opened: a phone's queue");
        $this->practice->review(1, self::AHMAD, $s['id']);
        $late = $this->practice->answer(1, 1, self::AHMAD, self::uuid(335), $s['id'], $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $now);
        self::assertTrue($late['response']['late'], 'after the review was opened');
        self::assertSame(1, (int) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses WHERE late'));
    }

    public function testCoreTimesATimedTestByItsOwnClock(): void
    {
        $s = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(341), 'timed', [$this->v1], [], 600, 5);
        self::assertSame('core', $s['timed_by'], 'the start arrived 5 seconds after the test began');
        // Fifteen minutes have passed on core's clock since the test began.
        $this->pdo->exec("UPDATE learn_sessions SET started_at = '" . Clock::at((new \DateTimeImmutable('now'))->modify('-900 seconds')) . "' WHERE id = " . $s['id']);
        $now = new \DateTimeImmutable();

        $inTime = $this->practice->answer(1, 1, self::AHMAD, self::uuid(342), $s['id'], $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $now, 400);
        self::assertFalse($inTime['response']['late'], 'given 500 seconds in, it waited on the phone: in time');
        $after = $this->practice->answer(1, 1, self::AHMAD, self::uuid(343), $s['id'], $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $now, 0);
        self::assertTrue($after['response']['late'], 'given 900 seconds in: past the limit and the grace');
        $phoneClock = $this->practice->answer(1, 1, self::AHMAD, self::uuid(344), $s['id'], $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $now->modify('-3 hours'));
        self::assertTrue($phoneClock['response']['late'], "a phone clock hours behind doesn't make an answer early: core's arrival time counts");

        $done = $this->practice->updateSession(1, self::AHMAD, $s['id'], 1, 5000, 'submitted');
        self::assertGreaterThanOrEqual(900, $done['time_used_s']);
        self::assertLessThan(960, $done['time_used_s'], 'no more time used than really passed');
        self::assertSame(2, (int) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses WHERE late'), 'kept, marked late, never refused');
        self::assertSame(1, (int) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses WHERE NOT late'));
    }

    public function testATimedTestStartedOfflineIsTimedOnThePhone(): void
    {
        $s = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(351), 'timed', [$this->v1], [], 600, 3600);
        self::assertSame('phone', $s['timed_by'], 'the start reached core an hour after the test began');
        $r = $this->practice->answer(1, 1, self::AHMAD, self::uuid(352), $s['id'], $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, new \DateTimeImmutable(), 0);
        self::assertFalse($r['response']['late'], "core can't know: nothing is late for time");
        $done = $this->practice->updateSession(1, self::AHMAD, $s['id'], 1, 590, 'submitted');
        self::assertSame(590, $done['time_used_s'], "the phone's count stands");
        $tutor = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(353), 'tutor', [$this->v1]);
        self::assertNull($tutor['timed_by'], 'a tutor test has no clock');
        $this->refused(422, fn () => $this->practice->startSession(1, 1, self::AHMAD, self::uuid(354), 'timed', [$this->v1], [], 600, -1), 'a start before the test began');
    }

    public function testTeachersSeeWhoTimedEachLearnersTests(): void
    {
        $byCore = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(361), 'timed', [$this->v1], [], 600, 0);
        $this->practice->updateSession(1, self::AHMAD, $byCore['id'], 1, 30, 'submitted');
        $onPhone = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(362), 'timed', [$this->v1], [], 600, 7200);
        $this->practice->updateSession(1, self::AHMAD, $onPhone['id'], 1, 500, 'submitted');
        $this->practice->review(1, self::AHMAD, $byCore['id']);
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(363), $byCore['id'], $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, new \DateTimeImmutable(), 0);

        $rows = (new Results($this->pdo, 'test-secret'))->forCourse(1, 1, null, false, false)['rows'];
        self::assertSame(['by_school' => 1, 'on_phone' => 1, 'late_answers' => 1], $rows[0]['timed_tests'], 'the answer after the review was opened is late');
    }

    public function testRetiredQuestionsStayRetiredAndApprovalIsForTheVersionRead(): void
    {
        $this->items->retire(1, $this->q1);
        $this->refused(409, fn () => $this->items->giveBack(1, $this->q1), 'giving back a retired question');
        $this->refused(409, fn () => $this->items->submit(1, $this->q1), 'sending a retired question for review');
        self::assertSame('retired', $this->items->find(1, $this->q1)['status']);
        // A question retired with a draft waiting: sending it for review still doesn't wake it.
        $waiting = $this->items->saveDraft(1, 1, 'q6', 'mcq_single', self::heartRate('Waiting draft'), self::AMRO);
        $this->items->retire(1, $waiting['item_id']);
        $this->refused(409, fn () => $this->items->submit(1, $waiting['item_id']), 'sending a retired question with a draft for review');
        self::assertSame('retired', $this->items->find(1, $waiting['item_id'])['status']);

        $q = $this->items->saveDraft(1, 1, 'q5', 'mcq_single', self::heartRate('First draft'), self::AMRO);
        $this->items->submit(1, $q['item_id']);
        $this->refused(409, fn () => $this->items->approve(1, $q['item_id'], self::AWSS, false, $q['version_id'] + 999), 'a version the reviewer did not read');
        $this->items->approve(1, $q['item_id'], self::AWSS, false, $q['version_id']);
        self::assertSame('approved', $this->items->find(1, $q['item_id'])['status']);
    }

    public function testANoteIsPlainText(): void
    {
        $this->refused(422, fn () => $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, "bad\0note"), 'a NUL character');
        $this->refused(422, fn () => $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, "\xC3\x28"), 'not UTF-8');
        self::assertSame(1, $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, 'fine')['version']);
        $this->refused(409, fn () => $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, 'a second phone, at the same time'), 'a stale first write');
    }

    public function testOneLearnerNeverReachesAnothersTestsOrNotes(): void
    {
        $this->enrolments->enrol(1, 1, self::IBRAHIM);
        $s = $this->practice->startSession(1, 1, self::AHMAD, self::uuid(341), 'tutor', [$this->v1]);
        $this->practice->updateSession(1, self::AHMAD, $s['id'], 1, 1, 'submitted');
        $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, 'mine');
        $this->refused(404, fn () => $this->practice->review(1, self::IBRAHIM, $s['id']), "another learner's review");
        $this->refused(404, fn () => $this->practice->updateSession(1, self::IBRAHIM, $s['id'], 2, 1, 'open'), "another learner's test");
        self::assertSame([], $this->practice->state(1, 1, self::IBRAHIM)['notes']);
        $this->refused(409, fn () => $this->practice->startSession(1, 1, self::IBRAHIM, self::uuid(341), 'tutor', [$this->v1]), "another learner's test id");
    }

    public function testTheKeepingTimeEndsUnusedEnrolmentsAndDeletesUnlinkedAnswers(): void
    {
        $long = new \DateTimeImmutable('2024-01-10 09:00:00');
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(351), null, $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $long);
        $this->pdo->exec("UPDATE learn_enrolments SET started_at = '2024-01-01 00:00:00' WHERE contact_id = 61");
        $this->pdo->exec("UPDATE learn_responses SET received_at = '2024-01-10 09:00:00'");
        $this->enrolments->enrol(1, 1, self::IBRAHIM);
        $this->practice->answer(1, 1, self::IBRAHIM, self::uuid(352), null, $this->q1, $this->v1, ['choices' => ['a']], null, 5, false, $long);
        $this->data->accountDeleted(1, [self::IBRAHIM]);

        $counts = $this->data->keep(1, 12, new \DateTimeImmutable('2026-12-25 03:00:00'));
        self::assertSame(2, $counts['responses'], "Ahmad's, after his enrolment ended by itself, and the unlinked one");
        self::assertSame('ended', self::one($this->pdo, 'SELECT status FROM learn_enrolments WHERE contact_id = 61'));
        self::assertSame(0, (int) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses'));
    }

    public function testARemovalNoteOutlivesTheDeletedContact(): void
    {
        $this->pdo->exec('UPDATE contacts SET profile_id = 31 WHERE id = 61');
        $this->data->forget(1, self::AHMAD);
        $this->pdo->exec('DELETE FROM contacts WHERE id = 61');
        $left = $this->data->removalsSince(1, [], '1970-01-01 00:00:00', 31);
        self::assertSame(1, $left[0]['course_id']);
        self::assertSame([], $this->data->removalsSince(2, [], '1970-01-01 00:00:00', 31), 'another workspace');
    }

    public function testSomeoneEnrolledAgainWhileTheJobRunsKeepsTheirAnswers(): void
    {
        $long = new \DateTimeImmutable('2024-01-10 09:00:00');
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(361), null, $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $long);
        $this->enrolments->end(1, 1, self::AHMAD);
        $this->pdo->exec("UPDATE learn_enrolments SET ended_at = '2024-02-01 00:00:00' WHERE contact_id = 61");
        // Between the job picking the ended enrolment and deleting, Ahmad comes back.
        $data = new LearnerData($this->pdo, fn () => $this->enrolments->enrol(1, 1, self::AHMAD));
        $data->keep(1, 12, new \DateTimeImmutable('2026-12-25 03:00:00'));
        self::assertSame(1, (int) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses'), 'his answers stay');
    }

    public function testTheKeepingTimeTellsTheDevicesAndCountsNotesAsUse(): void
    {
        $long = new \DateTimeImmutable('2024-01-10 09:00:00');
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(371), null, $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $long);
        $this->pdo->exec("UPDATE learn_enrolments SET started_at = '2024-01-01 00:00:00' WHERE contact_id = 61");
        $this->enrolments->enrol(1, 1, self::IBRAHIM);
        $this->practice->answer(1, 1, self::IBRAHIM, self::uuid(372), null, $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $long);
        $this->pdo->exec("UPDATE learn_enrolments SET started_at = '2024-01-01 00:00:00' WHERE contact_id = 62");
        $this->practice->setNote(1, 1, self::IBRAHIM, $this->q1, 0, 'still reading this');
        $this->pdo->exec("UPDATE learn_notes SET updated_at = '2026-12-01 00:00:00'");
        $now = new \DateTimeImmutable('2026-12-25 03:00:00');

        $dry = $this->data->keep(1, 12, $now, true);
        self::assertSame(1, $dry['responses'], "a dry run counts what would end tonight: Ahmad's one answer");
        $done = $this->data->keep(1, 12, $now);
        self::assertSame(1, $done['responses']);
        self::assertSame('active', self::one($this->pdo, 'SELECT status FROM learn_enrolments WHERE contact_id = 62'), 'a note this month is use');
        self::assertSame('expired', $this->data->removalsSince(1, [self::AHMAD], '1970-01-01 00:00:00')[0]['reason'] ?? null, 'his phone is told');
    }

    public function testAnswersOfADeletedAccountGetNewIds(): void
    {
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(381), null, $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, new \DateTimeImmutable());
        $this->data->accountDeleted(1, [self::AHMAD]);
        $left = self::rows($this->pdo, 'SELECT client_uuid, contact_id FROM learn_responses');
        self::assertCount(1, $left);
        self::assertNull($left[0]['contact_id']);
        self::assertNotSame(self::uuid(381), $left[0]['client_uuid'], 'the phone still knows the old id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $left[0]['client_uuid']);
    }

    public function testADraftVersionCannotBeAnswered(): void
    {
        $draft = $this->items->saveDraft(1, 1, 'q1', 'mcq_single', self::heartRate('Next'), self::AMRO);
        $this->expectException(LearningRefused::class);
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(2), null, $this->q1, $draft['version_id'], ['choices' => ['b']], null, 1, false, new \DateTimeImmutable());
    }

    public function testStatesAndNotesNeedTheVersionTheyChanged(): void
    {
        $s = $this->practice->setState(1, 1, self::AHMAD, $this->q1, 0, true, ['a']);
        self::assertTrue($s['flagged']);
        try {
            $this->practice->setState(1, 1, self::AHMAD, $this->q1, 0, false, null);
            self::fail('A stale state was written');
        } catch (LearningRefused $e) {
            self::assertSame(409, $e->status);
        }
        $n = $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, 'Remember 60 to 100');
        self::assertSame(1, $n['version']);
        self::assertSame(0, $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 1, '  ')['version']);
        self::assertSame([], $this->practice->state(1, 1, self::AHMAD)['notes']);
    }

    public function testForgettingRemovesOneLearnerAndTellsTheirDevices(): void
    {
        $this->enrolments->enrol(1, 1, self::IBRAHIM);
        $at = new \DateTimeImmutable('2026-12-25 09:00:00');
        foreach ([self::AHMAD => 1, self::IBRAHIM => 2] as $who => $n) {
            $this->practice->startSession(1, 1, $who, self::uuid(100 + $n), 'tutor', [$this->v1]);
            $this->practice->answer(1, 1, $who, self::uuid($n), null, $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $at);
            $this->practice->setNote(1, 1, $who, $this->q1, 0, 'mine');
        }
        $counts = $this->data->forget(1, self::AHMAD, $at);
        self::assertSame(['courses' => 1, 'responses' => 1, 'sessions' => 1, 'states' => 1, 'notes' => 1], $counts);
        self::assertSame([['course_id' => 1, 'reason' => 'forgotten', 'at' => '2026-12-25 09:00:00']], $this->data->removalsSince(1, [self::AHMAD], '2026-12-24 00:00:00'));
        self::assertCount(1, $this->practice->state(1, 1, self::IBRAHIM)['notes'], "Ibrahim's are untouched");
        self::assertSame('1', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses'));
        $this->expectException(LearningRefused::class);
        $this->enrolments->learnerIn(1, 1, [self::AHMAD]);
    }

    public function testADeletedAccountKeepsAnswersButNotWhoseTheyWere(): void
    {
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(1), null, $this->q1, $this->v1, ['choices' => ['a']], null, 5, false, new \DateTimeImmutable());
        $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, 'private');
        $counts = $this->data->accountDeleted(1, [self::AHMAD]);
        self::assertSame(1, $counts['responses_unlinked']);
        self::assertSame(1, $counts['notes']);
        $row = self::rows($this->pdo, 'SELECT contact_id, correct FROM learn_responses')[0] ?? [];
        self::assertNull($row['contact_id']);
        self::assertSame('0', (string) (int) $row['correct'], "the question's totals still count it");
        self::assertSame('0', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_notes'));
    }

    public function testTwoContactsMergedKeepTheNewerStateAndBothNotes(): void
    {
        $this->enrolments->enrol(1, 1, self::IBRAHIM);
        $this->practice->setNote(1, 1, self::AHMAD, $this->q1, 0, 'older note');
        $this->pdo->exec("UPDATE learn_notes SET updated_at = '2026-12-01 00:00:00' WHERE contact_id = 61");
        $this->practice->setNote(1, 1, self::IBRAHIM, $this->q1, 0, 'newer note');
        $this->practice->setState(1, 1, self::AHMAD, $this->q1, 0, true, null);
        $this->pdo->exec("UPDATE learn_item_state SET updated_at = '2026-12-31 00:00:00' WHERE contact_id = 61");
        $this->practice->setState(1, 1, self::IBRAHIM, $this->q1, 0, false, null);

        $this->data->merge(1, self::IBRAHIM, self::AHMAD);

        $state = $this->practice->state(1, 1, self::AHMAD);
        self::assertSame("newer note\n\nolder note", $state['notes'][0]['body']);
        self::assertTrue($state['states'][0]['flagged'], "Ahmad's state was newer, so it stays");
        self::assertSame('0', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_item_state WHERE contact_id = 62'));
        self::assertSame('1', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_enrolments WHERE course_id = 1'));
    }

    public function testTheKeepingTimeDeletesOnlyWhatPassedIt(): void
    {
        $this->enrolments->enrol(1, 1, self::IBRAHIM);
        $at = new \DateTimeImmutable('2024-01-10 09:00:00');
        $this->practice->answer(1, 1, self::AHMAD, self::uuid(1), null, $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $at);
        $this->practice->answer(1, 1, self::IBRAHIM, self::uuid(2), null, $this->q1, $this->v1, ['choices' => ['b']], null, 5, false, $at);
        $this->enrolments->end(1, 1, self::AHMAD, new \DateTimeImmutable('2024-06-01'));
        $now = new \DateTimeImmutable('2026-12-25');

        self::assertSame(1, $this->data->keep(1, 24, $now, true)['responses'], 'counted a week before');
        self::assertSame('2', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses'));
        self::assertSame(1, $this->data->keep(1, 24, $now)['responses']);
        self::assertSame('0', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses WHERE contact_id = 61'));
        self::assertSame('1', (string) self::one($this->pdo, 'SELECT COUNT(*) FROM learn_responses WHERE contact_id = 62'), 'still enrolled');
        self::assertSame(0, $this->data->keep(1, 60, $now)['responses']);
    }

    /** One value from the test database. */
    private static function one(\PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private static function rows(\PDO $pdo, string $sql): array
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_values($stmt->fetchAll(\PDO::FETCH_ASSOC));
    }
}
