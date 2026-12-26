<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CustomerLearning;
use Whity\Core\Learning\Courses;
use Whity\Core\Learning\Enrolments;
use Whity\Core\Learning\Items;
use Whity\Core\Learning\LearnerData;
use Whity\Core\Learning\Practice;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * The learner's routes (design 57, sections 7 to 9): off means 404, a course
 * one isn't in is 404, timed content has no keys, the review comes after
 * submitting, fetching a bank is limited, and a forgotten learner's device
 * is told to remove its copy.
 */
final class CustomerLearningRealEngineTest extends TestCase
{
    private const AHMAD = 61;
    private const IBRAHIM = 62;

    private PDO $pdo;
    private TenantSettingsRepository $tenantSettings;
    private CustomerLearning $learning;
    private LearnerData $data;
    private int $item;
    private int $version;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Northwind', 'northwind')");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name) VALUES (61, 1, 'Ahmad Khalil'), (62, 1, 'Ibrahim Mansour')");
        $this->pdo->exec(<<<'SQL'
            INSERT INTO learn_courses (id, tenant_id, handle, title, status) VALUES
                (1, 1, 'bp-basics', '{"en":"Blood pressure basics"}', 'published'),
                (2, 1, 'renal', '{"en":"Kidneys"}', 'published')
            SQL);
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->tenantSettings = new TenantSettingsRepository($this->pdo);
        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_ENABLED, 'true');
        $items = new Items($this->pdo);
        $saved = $items->saveDraft(1, 1, 'q1', 'mcq_single', [
            'stem' => ['en' => 'Normal resting heart rate in adults?'],
            'options' => [['id' => 'a', 'text' => ['en' => '40-60'], 'reason' => ['en' => 'Too low']], ['id' => 'b', 'text' => ['en' => '60-100'], 'reason' => ['en' => 'The usual range']]],
            'answer_key' => ['correct' => ['b']],
        ], 11);
        $items->submit(1, $saved['item_id']);
        $items->approve(1, $saved['item_id'], 12, false, $saved['version_id']);
        $items->publish(1, $saved['item_id']);
        $this->item = $saved['item_id'];
        $this->version = $saved['version_id'];
        $enrolments = new Enrolments($this->pdo);
        $enrolments->enrol(1, 1, self::AHMAD);
        $this->data = new LearnerData($this->pdo);
        $this->learning = new CustomerLearning(
            $this->pdo,
            new DatabaseSharedStore($this->pdo),
            $enrolments,
            $items,
            new Practice($this->pdo, $items),
            $this->data,
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /**
     * @param list<int>             $who
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function call(string $method, string $rest, array $who, array $body = [], array $headers = []): Response
    {
        [$path, $query] = array_pad(explode('?', $rest, 2), 2, '');
        $request = new Request($method, '/api/v1/customer-area/example-bakery/learn/' . $rest, $headers, $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR));

        return $this->learning->answer($request, $this->tenant, $who, $path);
    }

    private int $tenant = 1;

    /** @return array<string, mixed> */
    private static function data(Response $r): array
    {
        $j = json_decode($r->getBody(), true, 64, JSON_THROW_ON_ERROR);

        return is_array($j['data'] ?? null) ? $j['data'] : $j;
    }

    public function testWithLearningOffEveryAddressIsNotHere(): void
    {
        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_ENABLED, 'false');
        foreach (['courses', 'courses/1/content', 'courses/1/state'] as $rest) {
            self::assertSame(404, $this->call('GET', $rest, [self::AHMAD])->getStatusCode(), $rest);
        }
    }

    public function testWithLearningOffOnlyAnEnrolledLearnerHearsItIsPaused(): void
    {
        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_ENABLED, 'false');
        $answer = ['course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000401', 'item_id' => $this->item, 'item_version_id' => $this->version, 'answer' => ['choices' => ['b']], 'seconds' => 30];
        foreach ([['GET', 'courses/1/content', []], ['POST', 'responses', $answer]] as [$method, $rest, $body]) {
            $paused = $this->call($method, $rest, [self::AHMAD], $body);
            self::assertSame(404, $paused->getStatusCode(), $rest);
            self::assertSame(CustomerLearning::PAUSED_CODE, self::body($paused)['details']['code'] ?? null, 'an enrolled learner: paused, not gone');
        }
        foreach ([[self::IBRAHIM], []] as $who) {
            $plain = $this->call('GET', 'courses/1/content', $who);
            self::assertSame(404, $plain->getStatusCode());
            self::assertArrayNotHasKey('details', self::body($plain), 'someone not enrolled learns nothing');
        }
        $this->pdo->exec("UPDATE learn_courses SET status = 'draft' WHERE id = 1");
        self::assertArrayNotHasKey('details', self::body($this->call('GET', 'courses/1/content', [self::AHMAD])), 'only a published course counts');
    }

    /** @return array<string, mixed> */
    private static function body(Response $r): array
    {
        return json_decode((string) $r->getBody(), true, 16, JSON_THROW_ON_ERROR);
    }

    public function testALearnerSeesOnlyTheirCourses(): void
    {
        $mine = self::data($this->call('GET', 'courses', [self::AHMAD]));
        self::assertSame([1], array_column($mine, 'id'));
        self::assertSame([], self::data($this->call('GET', 'courses', [self::IBRAHIM])));
        self::assertSame(404, $this->call('GET', 'courses/2/content', [self::AHMAD])->getStatusCode());
        self::assertSame(404, $this->call('GET', 'courses/1/content', [self::IBRAHIM])->getStatusCode());
    }

    public function testTimedContentHasNoKeysAndTheReviewComesAfterSubmitting(): void
    {
        $tutor = self::data($this->call('GET', 'courses/1/content', [self::AHMAD]));
        self::assertSame(['correct' => ['b']], $tutor['items'][0]['answer_key']);
        $timed = self::data($this->call('GET', 'courses/1/content?mode=timed', [self::AHMAD]));
        self::assertArrayNotHasKey('answer_key', $timed['items'][0]);

        $session = self::data($this->call('POST', 'sessions', [self::AHMAD], ['course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000101', 'mode' => 'timed', 'item_version_ids' => [$this->version]]));
        self::assertSame(409, $this->call('GET', 'sessions/' . $session['id'] . '/review', [self::AHMAD])->getStatusCode());
        self::assertSame(201, $this->call('POST', 'responses', [self::AHMAD], [
            'course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000001', 'session_uuid' => $session['client_uuid'],
            'item_id' => $this->item, 'item_version_id' => $this->version, 'answer' => ['choices' => ['a']], 'seconds' => 30,
        ])->getStatusCode());
        self::assertSame(428, $this->call('PATCH', 'sessions/' . $session['id'], [self::AHMAD], ['state' => 'submitted'])->getStatusCode());
        self::assertSame(200, $this->call('PATCH', 'sessions/' . $session['id'], [self::AHMAD], ['state' => 'submitted'], ['If-Match' => '"1"'])->getStatusCode());
        $review = self::data($this->call('GET', 'sessions/' . $session['id'] . '/review', [self::AHMAD]));
        self::assertFalse($review['answers'][0]['correct']);
        self::assertSame(['correct' => ['b']], $review['items'][0]['answer_key']);
        self::assertSame(404, $this->call('GET', 'sessions/' . $session['id'] . '/review', [self::IBRAHIM])->getStatusCode(), "another learner's test");
    }

    public function testFetchingABankWithKeysIsLimitedButAnUnchangedOneIsFree(): void
    {
        $first = $this->call('GET', 'courses/1/content', [self::AHMAD]);
        $etag = (string) ($first->getHeaders()['ETag'] ?? $first->getHeaders()['etag'] ?? '');
        self::assertNotSame('', $etag);
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(304, $this->call('GET', 'courses/1/content', [self::AHMAD], [], ['If-None-Match' => $etag])->getStatusCode());
        }
        for ($i = 1; $i < 20; $i++) {
            self::assertSame(200, $this->call('GET', 'courses/1/content', [self::AHMAD])->getStatusCode(), "fetch {$i}");
        }
        self::assertSame(429, $this->call('GET', 'courses/1/content', [self::AHMAD])->getStatusCode());
    }

    public function testAForgottenLearnersDeviceIsToldToRemoveItsCopy(): void
    {
        $this->call('PUT', 'items/' . $this->item . '/note', [self::AHMAD], ['body' => 'mine'], ['If-Match' => '"0"']);
        $this->data->forget(1, self::AHMAD);
        $gone = $this->call('GET', 'courses/1/state', [self::AHMAD]);
        self::assertSame(410, $gone->getStatusCode());
        self::assertSame('forgotten', self::data($gone)['removed'][0]['reason']);
        self::assertSame(404, $this->call('GET', 'courses/2/state', [self::AHMAD])->getStatusCode());
    }

    public function testFlagsAndNotesNeedIfMatch(): void
    {
        self::assertSame(428, $this->call('PUT', 'items/' . $this->item . '/state', [self::AHMAD], ['flagged' => true])->getStatusCode());
        $ok = $this->call('PUT', 'items/' . $this->item . '/state', [self::AHMAD], ['flagged' => true], ['If-Match' => '"0"']);
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame(409, $this->call('PUT', 'items/' . $this->item . '/state', [self::AHMAD], ['flagged' => false], ['If-Match' => '"0"'])->getStatusCode());
        self::assertSame(404, $this->call('PUT', 'items/' . $this->item . '/note', [self::IBRAHIM], ['body' => 'x'], ['If-Match' => '"0"'])->getStatusCode());
    }

    public function testStudentsSeeACourseOnlyOnceItIsPublished(): void
    {
        // The settings text promises this: staff prepare a course after turning learning on, in peace.
        $this->pdo->exec("UPDATE learn_courses SET status = 'draft' WHERE id = 1");
        self::assertSame([], self::data($this->call('GET', 'courses', [self::AHMAD])), 'an enrolment in a draft course shows nothing');
        foreach (['courses/1/content', 'courses/1/state', 'courses/1/results'] as $rest) {
            self::assertSame(404, $this->call('GET', $rest, [self::AHMAD])->getStatusCode(), $rest);
        }
        $this->pdo->exec("UPDATE learn_courses SET status = 'published' WHERE id = 1");
        self::assertCount(1, self::data($this->call('GET', 'courses', [self::AHMAD])));
    }

    public function testAnotherWorkspacesAddressReachesNothing(): void
    {
        $this->tenantSettings->set(2, SettingsRegistry::LEARNING_ENABLED, 'true');
        $this->tenant = 2;
        // Ahmad's contact id in workspace 1, sent to workspace 2's address.
        self::assertSame([], self::data($this->call('GET', 'courses', [self::AHMAD])));
        foreach (['courses/1/content', 'courses/1/state', 'courses/1/results'] as $rest) {
            self::assertSame(404, $this->call('GET', $rest, [self::AHMAD])->getStatusCode(), $rest);
        }
        self::assertSame(404, $this->call('POST', 'sessions', [self::AHMAD], ['course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000201', 'mode' => 'tutor', 'item_version_ids' => [$this->version]])->getStatusCode());
        self::assertSame(404, $this->call('PUT', 'items/' . $this->item . '/note', [self::AHMAD], ['body' => 'x'], ['If-Match' => '"0"'])->getStatusCode());
    }

    public function testAnInstallationWideSwitchTurnsNothingOn(): void
    {
        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_ENABLED, 'false');
        (new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo))->set(SettingsRegistry::LEARNING_ENABLED, 'true');
        $this->pdo->exec("DELETE FROM tenant_settings WHERE tenant_id = 1 AND setting_key = '" . SettingsRegistry::LEARNING_ENABLED . "'");
        self::assertSame(404, $this->call('GET', 'courses', [self::AHMAD])->getStatusCode());
    }

    public function testATimedAnswerSaysNothingAndAnUnknownTestIsRefused(): void
    {
        $session = self::data($this->call('POST', 'sessions', [self::AHMAD], ['course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000301', 'mode' => 'timed', 'item_version_ids' => [$this->version], 'time_limit_s' => 600]));
        $reply = $this->call('POST', 'responses', [self::AHMAD], [
            'course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000302', 'session_uuid' => $session['client_uuid'],
            'item_id' => $this->item, 'item_version_id' => $this->version, 'answer' => ['choices' => ['b']], 'seconds' => 30,
        ]);
        self::assertSame(201, $reply->getStatusCode());
        self::assertArrayNotHasKey('correct', self::data($reply));
        self::assertSame(0, self::data($this->call('GET', 'courses/1/results', [self::AHMAD]))['overall']['total'], 'an open timed test is not in results');
        self::assertSame(404, $this->call('POST', 'responses', [self::AHMAD], [
            'course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000303', 'session_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000009999',
            'item_id' => $this->item, 'item_version_id' => $this->version, 'answer' => ['choices' => ['b']], 'seconds' => 30,
        ])->getStatusCode(), 'a test that does not exist');
    }

    public function testATimedOnlyCourseGivesNoKeysBeforeTheHandInWhateverIsAsked(): void
    {
        (new Courses($this->pdo))->save(1, 1, ['timed_only' => true], 12);
        $keyless = static function (string $body, string $why): void {
            self::assertStringNotContainsString('answer_key', $body, $why);
            self::assertStringNotContainsString('The usual range', $body, $why . ': no reasons');
            self::assertStringNotContainsString('"correct"', $body, $why . ': nothing about right or wrong');
        };

        $courses = array_values(self::data($this->call('GET', 'courses', [self::AHMAD])));
        self::assertIsArray($courses[0] ?? null);
        self::assertTrue($courses[0]['timed_only'], 'the phone offers timed tests only');
        foreach (['', '?mode=tutor', '?mode=timed', '?mode=exam', '?mode=', '?mode[]=tutor', '?mode=TUTOR'] as $mode) {
            $r = $this->call('GET', 'courses/1/content' . $mode, [self::AHMAD]);
            self::assertSame(200, $r->getStatusCode(), $mode);
            self::assertFalse(self::data($r)['with_keys'], "content{$mode}");
            $keyless($r->getBody(), "content{$mode}");
        }

        $tutor = $this->call('POST', 'sessions', [self::AHMAD], ['course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000601', 'mode' => 'tutor', 'item_version_ids' => [$this->version]]);
        self::assertSame(422, $tutor->getStatusCode(), 'no tutor test: it shows the answer after each question');
        $loose = $this->call('POST', 'responses', [self::AHMAD], ['client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000602', 'course_id' => 1, 'item_id' => $this->item, 'item_version_id' => $this->version, 'answer' => ['choices' => ['b']]]);
        self::assertSame(422, $loose->getStatusCode(), 'an answer outside a test would be marked at once');

        $session = self::data($this->call('POST', 'sessions', [self::AHMAD], ['course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000603', 'mode' => 'timed', 'item_version_ids' => [$this->version], 'time_limit_s' => 600]));
        $answer = $this->call('POST', 'responses', [self::AHMAD], ['client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000604', 'course_id' => 1, 'session_uuid' => $session['client_uuid'], 'item_id' => $this->item, 'item_version_id' => $this->version, 'answer' => ['choices' => ['b']]]);
        self::assertSame(201, $answer->getStatusCode(), $answer->getBody());
        $keyless($answer->getBody(), 'the answer\'s reply');
        $state = $this->call('GET', 'courses/1/state', [self::AHMAD]);
        $keyless($state->getBody(), 'the state route');
        self::assertNull(self::data($state)['states'][0]['last_correct']);
        self::assertSame(0, self::data($this->call('GET', 'courses/1/results', [self::AHMAD]))['overall']['total'], 'results');
        $download = $this->data->export(1, [self::AHMAD]);
        self::assertNull($download['answers'][0]['correct'], "the learner's own download");
        self::assertSame(409, $this->call('GET', 'sessions/' . $session['id'] . '/review', [self::AHMAD])->getStatusCode(), 'no review before the hand-in');

        $this->call('PATCH', 'sessions/' . $session['id'], [self::AHMAD], ['state' => 'submitted', 'time_used_s' => 60], ['If-Match' => '"1"']);
        $review = self::data($this->call('GET', 'sessions/' . $session['id'] . '/review', [self::AHMAD]));
        self::assertSame(['correct' => ['b']], $review['items'][0]['answer_key'], 'after the hand-in: that test\'s questions');
        self::assertCount(1, $review['items']);
        self::assertTrue($this->data->export(1, [self::AHMAD])['answers'][0]['correct'], 'and the download says so then');
        $keyless($this->call('GET', 'courses/1/content', [self::AHMAD])->getBody(), 'content after a hand-in still has no keys');
    }

    public function testAPracticeCourseStaysAsItIs(): void
    {
        $content = self::data($this->call('GET', 'courses/1/content', [self::AHMAD]));
        self::assertTrue($content['with_keys']);
        self::assertFalse($content['timed_only']);
        self::assertSame(201, $this->call('POST', 'sessions', [self::AHMAD], ['course_id' => 1, 'client_uuid' => '8a1f0c52-4e7b-4c55-9e7e-000000000701', 'mode' => 'tutor', 'item_version_ids' => [$this->version]])->getStatusCode());
    }

    public function testALearnerEnrolledAgainStillHearsOfTheRemoval(): void
    {
        $this->data->forget(1, self::AHMAD);
        (new Enrolments($this->pdo))->enrol(1, 1, self::AHMAD);
        $state = $this->call('GET', 'courses/1/state', [self::AHMAD]);
        self::assertSame(200, $state->getStatusCode());
        self::assertSame('forgotten', self::data($state)['removed'][0]['reason']);
    }
}
