<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\LearningApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Learning\Courses;
use Whity\Core\Learning\Enrolments;
use Whity\Core\Learning\Items;
use Whity\Core\Learning\LearnerData;
use Whity\Core\Learning\Results;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;

/**
 * The staff side of learning (design 57): review of a question by someone
 * other than its writer, what only a person can do, teachers seeing only
 * their courses and groups, codes instead of names and no totals for small
 * groups when the caller is not a person, and the settings.
 */
final class LearningApiHandlerRealEngineTest extends TestCase
{
    private const AMRO = 11;   // writer
    private const AWSS = 12;   // reviewer, sees all results
    private const AHMAD = 13;  // teacher of group "a"

    private PDO $pdo;
    private TenantSettingsRepository $tenantSettings;
    private LearningApiHandler $handler;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Northwind', 'northwind')");
        $values = [];
        foreach ([11 => 'Amro Saleh', 12 => 'Awss Haddad', 13 => 'Ahmad Khalil'] as $id => $name) {
            $values[] = "({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)";
        }
        $this->pdo->exec('INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ' . implode(', ', $values));
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'member', '', NULL, CURRENT_TIMESTAMP)");
        foreach ([11, 12, 13] as $p) {
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$p}, 1, 901, 'active', 'member', CURRENT_TIMESTAMP)");
        }
        $contacts = [];
        for ($i = 1; $i <= 12; $i++) {
            $contacts[] = '(' . (100 + $i) . ", 1, 'Learner {$i}')";
        }
        $contacts[] = "(201, 2, 'Northwind learner')";
        $this->pdo->exec('INSERT INTO contacts (id, tenant_id, name) VALUES ' . implode(', ', $contacts));
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->tenantSettings = new TenantSettingsRepository($this->pdo);
        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_ENABLED, 'true');

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(
            static fn (int $profile, string $permission): bool => $permission === CorePermissions::LEARN_RESULTS_READ_ALL && $profile === self::AWSS,
        );
        $this->handler = new LearningApiHandler(
            $this->pdo,
            new SettingsService(new GlobalSettingsRepository($this->pdo), $this->tenantSettings),
            $roles,
            new Courses($this->pdo),
            new Items($this->pdo),
            new Enrolments($this->pdo),
            new Results($this->pdo, 'test-secret'),
            new LearnerData($this->pdo),
            $this->audit = new class implements \Whity\Core\Audit\AuditLoggerInterface {
                /** @var list<string> */
                public array $actions = [];

                public function record(string $action, array $options = []): void
                {
                    $this->actions[] = $action;
                }
            },
        );
        TenantContext::setTenantId(1);
    }

    /** @var \Whity\Core\Audit\AuditLoggerInterface&object{actions: list<string>} */
    private object $audit;

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed>  $body
     */
    private function call(string $method, string $path, int $as, array $params = [], array $body = [], bool $ai = false): Response
    {
        $request = new Request(strtoupper($method === 'createCourse' || $method === 'saveItem' ? 'POST' : 'GET'), $path, [], $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR));
        $request->user = (object) (['profile_id' => $as, 'tenant_id' => 1] + ($ai ? ['type' => 'mcp'] : []));

        return $this->handler->{$method}($request, $params);
    }

    /** @return array<string, mixed> */
    private static function data(Response $r): array
    {
        $j = json_decode($r->getBody(), true, 64, JSON_THROW_ON_ERROR);

        return is_array($j['data'] ?? null) ? $j['data'] : $j;
    }

    public function testTurningTimedOnlyOnTellsTheTeacherAboutCopiesAlreadyLoaded(): void
    {
        $course = $this->course();
        $on = self::data($this->handler->updateCourse(self::as(new Request('PATCH', "/api/learn/courses/{$course}", [], (string) json_encode(['timed_only' => true])), self::AMRO), ['id' => (string) $course]));
        self::assertTrue($on['timed_only']);
        self::assertStringContainsString('may still have its answers on their phones', (string) $on['note']);
        $again = self::data($this->handler->updateCourse(self::as(new Request('PATCH', "/api/learn/courses/{$course}", [], (string) json_encode(['title' => ['en' => 'Renamed']])), self::AMRO), ['id' => (string) $course]));
        self::assertArrayNotHasKey('note', $again, 'said once, when it is turned on');
        $bad = $this->handler->updateCourse(self::as(new Request('PATCH', "/api/learn/courses/{$course}", [], (string) json_encode(['timed_only' => 'yes'])), self::AMRO), ['id' => (string) $course]);
        self::assertSame(422, $bad->getStatusCode());
    }

    private static function as(Request $r, int $profile): Request
    {
        $r->user = (object) ['profile_id' => $profile, 'tenant_id' => 1];

        return $r;
    }

    private function waiting(int $item): int
    {
        return (int) self::one($this->pdo, 'SELECT MAX(id) FROM learn_item_versions WHERE item_id = ' . $item);
    }

    private function course(): int
    {
        $r = $this->call('createCourse', '/api/learn/courses', self::AMRO, [], ['handle' => 'bp-basics', 'title' => ['en' => 'Blood pressure basics']]);
        self::assertSame(201, $r->getStatusCode(), $r->getBody());

        return (int) self::data($r)['id'];
    }

    private function item(int $course, bool $ai = false): int
    {
        $r = $this->call('saveItem', "/api/learn/courses/{$course}/items", self::AMRO, ['id' => (string) $course], [
            'uid' => 'q1', 'type' => 'mcq_single',
            'draft' => [
                'stem' => ['en' => 'Normal resting heart rate in adults?'],
                'options' => [['id' => 'a', 'text' => ['en' => '40-60'], 'reason' => ['en' => 'Too low']], ['id' => 'b', 'text' => ['en' => '60-100'], 'reason' => ['en' => 'The usual range']]],
                'answer_key' => ['correct' => ['b']],
            ],
        ], $ai);
        self::assertSame(201, $r->getStatusCode(), $r->getBody());

        return (int) self::data($r)['item_id'];
    }

    public function testAQuestionIsReviewedBySomebodyElseAndPublishedByAPerson(): void
    {
        $course = $this->course();
        $item = $this->item($course);
        $p = ['id' => (string) $item];
        self::assertSame(200, $this->call('submitItem', '', self::AMRO, $p)->getStatusCode());
        self::assertSame(403, $this->call('approveItem', '', self::AMRO, $p, ['version_id' => $this->waiting($item)])->getStatusCode(), 'the writer approving their own');
        self::assertSame(403, $this->call('approveItem', '', self::AWSS, $p, ['version_id' => $this->waiting($item)], true)->getStatusCode(), 'an assistant approving');
        self::assertSame('approved', self::data($this->call('approveItem', '', self::AWSS, $p, ['version_id' => $this->waiting($item)]))['status']);
        self::assertSame(403, $this->call('publishItem', '', self::AWSS, $p, [], true)->getStatusCode(), 'an assistant publishing');
        $published = self::data($this->call('publishItem', '', self::AWSS, $p));
        self::assertSame('published', $published['status']);
        self::assertNotNull($published['published_version_id']);

        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_SELF_APPROVE, 'true');
        $this->call('saveItem', '', self::AMRO, ['id' => (string) $course], ['uid' => 'q2', 'type' => 'true_false', 'draft' => [
            'stem' => ['en' => 'The heart has four chambers.'], 'answer_key' => ['correct' => ['true']],
            'options' => [['id' => 'true', 'text' => ['en' => 'True'], 'reason' => ['en' => 'Two atria and two ventricles']], ['id' => 'false', 'text' => ['en' => 'False'], 'reason' => ['en' => 'It has four']]],
        ]]);
        $q2 = (int) self::one($this->pdo, "SELECT id FROM learn_items WHERE uid = 'q2'");
        $this->call('submitItem', '', self::AMRO, ['id' => (string) $q2]);
        self::assertSame(200, $this->call('approveItem', '', self::AMRO, ['id' => (string) $q2], ['version_id' => $this->waiting($q2)])->getStatusCode(), 'allowed by the workspace');
    }

    public function testAQuestionAnAssistantWroteIsMarkedAsSuch(): void
    {
        $course = $this->course();
        $item = $this->item($course, true);
        /** @var list<array<string, mixed>> $list */
        $list = self::data($this->call('items', "/api/learn/courses/{$course}/items", self::AMRO, ['id' => (string) $course]));
        self::assertSame('ai', $list[0]['latest']['origin']);
        self::assertSame('draft', $list[0]['status']);
        self::assertSame($item, $list[0]['id']);
    }

    public function testAnotherWorkspacesCourseIsNotHere(): void
    {
        $this->pdo->exec("INSERT INTO learn_courses (id, tenant_id, handle, title) VALUES (900, 2, 'theirs', '{\"en\":\"Theirs\"}')");
        self::assertSame(404, $this->call('course', '', self::AMRO, ['id' => '900'])->getStatusCode());
        self::assertSame(404, $this->call('items', '', self::AMRO, ['id' => '900'])->getStatusCode());
        $course = $this->course();
        self::assertSame(404, $this->call('enrol', '', self::AMRO, ['id' => (string) $course, 'contact' => '201'])->getStatusCode(), "another workspace's contact");
    }

    public function testATeacherSeesOnlyTheirGroupAndAnAssistantSeesCodesAndNoSmallGroups(): void
    {
        $course = $this->course();
        $enrol = new Enrolments($this->pdo);
        for ($i = 1; $i <= 7; $i++) {
            $enrol->enrol(1, $course, 100 + $i, $i <= 3 ? 'a' : 'b');
        }
        $enrol->addTeacher(1, $course, self::AHMAD, 'a');
        $p = ['id' => (string) $course];

        self::assertSame(404, $this->call('results', '', self::AMRO, $p)->getStatusCode(), 'not a teacher, no read_all');
        $all = self::data($this->call('results', '', self::AWSS, $p));
        self::assertSame(7, $all['learners']);
        self::assertSame('Learner 1', $all['rows'][0]['learner']);

        $teacher = self::data($this->call('results', '', self::AHMAD, $p));
        self::assertSame(3, $teacher['learners']);
        $byAi = self::data($this->call('results', '', self::AHMAD, $p, [], true));
        self::assertFalse($byAi['shown'], 'three learners is under five');
        self::assertSame([], $byAi['rows']);

        // All seven at once would be 3 + 4: the whole minus group b is group a's three.
        self::assertFalse(self::data($this->call('results', '', self::AWSS, $p, [], true))['shown'], 'a small group inside a big answer');
        for ($i = 8; $i <= 12; $i++) {
            $enrol->enrol(1, $course, 100 + $i, $i <= 9 ? 'a' : 'b');
        }
        self::assertSame(5, self::data($this->call('results', '', self::AHMAD, $p))['learners'], 'group a only, now five');
        foreach (self::data($this->call('results', '', self::AHMAD, $p))['rows'] as $row) {
            self::assertContains($row['learner'], ['Learner 1', 'Learner 2', 'Learner 3', 'Learner 8', 'Learner 9'], "never another group's learner");
        }
        $wide = self::data($this->call('results', '', self::AWSS, $p, [], true));
        self::assertTrue($wide['shown'], 'five and seven');
        self::assertMatchesRegularExpression('/^L-[A-Z2-9]{8}$/', $wide['rows'][0]['learner']);
        self::assertNull($wide['rows'][0]['contact_id']);
        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_AI_NAMES, 'true');
        self::assertSame('Learner 1', self::data($this->call('results', '', self::AWSS, $p, [], true))['rows'][0]['learner']);
    }

    public function testOnlyAPersonForgetsALearnerOrChangesTheSettings(): void
    {
        self::assertSame(403, $this->call('forget', '', self::AWSS, ['contact' => '101'], [], true)->getStatusCode());
        self::assertSame(404, $this->call('forget', '', self::AWSS, ['contact' => '201'])->getStatusCode(), "another workspace's contact");
        self::assertSame(200, $this->call('forget', '', self::AWSS, ['contact' => '101'])->getStatusCode());

        self::assertSame(403, $this->call('updateSettings', '', self::AWSS, [], ['ai_names' => true], true)->getStatusCode());
        self::assertSame(422, $this->call('updateSettings', '', self::AWSS, [], ['keep_months' => 1])->getStatusCode());
        $now = self::data($this->call('updateSettings', '', self::AWSS, [], ['keep_months' => 12, 'self_approve' => true]));
        self::assertSame(12, $now['keep_months']);
        self::assertTrue($now['self_approve']);
        self::assertTrue($now['enabled']);
    }

    /**
     * A published question of `$course`, linked to a skill.
     *
     * @return array<string, mixed>
     */
    private function published(int $course, string $uid, string $skill): array
    {
        $items = new Items($this->pdo);
        $saved = $items->saveDraft(1, $course, $uid, 'true_false', ['stem' => ['en' => 'The heart has four chambers'], 'options' => [['id' => 'true', 'text' => ['en' => 'True']], ['id' => 'false', 'text' => ['en' => 'False']]], 'answer_key' => ['correct' => ['true']]], self::AMRO);
        $items->submit(1, $saved['item_id']);
        $items->approve(1, $saved['item_id'], self::AWSS, false, $saved['version_id']);
        $items->publish(1, $saved['item_id']);
        (new Courses($this->pdo))->saveSkill(1, $course, $skill, ['en' => ucfirst($skill)]);
        (new Courses($this->pdo))->link(1, $course, $saved['item_id'], [$skill], []);

        return $saved;
    }

    public function testASkillAnsweredByFewerThanFiveLearnersIsLeftOutForMachines(): void
    {
        $course = $this->course();
        $enrol = new Enrolments($this->pdo);
        $practice = new \Whity\Core\Learning\Practice($this->pdo, new Items($this->pdo));
        $wide = $this->published($course, 'q-wide', 'wide');
        $narrow = $this->published($course, 'q-narrow', 'narrow');
        for ($i = 1; $i <= 6; $i++) {
            $enrol->enrol(1, $course, 100 + $i);
            $practice->answer(1, $course, 100 + $i, sprintf('8a1f0c52-4e7b-4c55-9e7e-%012d', $i), null, $wide['item_id'], $wide['version_id'], ['choices' => ['true']], null, 5, false, new \DateTimeImmutable());
        }
        foreach ([1, 2] as $i) {
            $practice->answer(1, $course, 100 + $i, sprintf('8a1f0c52-4e7b-4c55-9e7e-%012d', 50 + $i), null, $narrow['item_id'], $narrow['version_id'], ['choices' => ['false']], null, 5, false, new \DateTimeImmutable());
        }
        $p = ['id' => (string) $course];
        self::assertCount(2, self::data($this->call('results', '', self::AWSS, $p))['by_skill'], 'a person sees both');
        $byAi = self::data($this->call('results', '', self::AWSS, $p, [], true));
        self::assertTrue($byAi['shown']);
        self::assertCount(1, $byAi['by_skill'], 'two learners on the narrow skill');
        self::assertSame(6, $byAi['by_skill'][0]['total']);
    }

    public function testCodesAreLongAndDifferentInOneCourse(): void
    {
        $results = new Results($this->pdo, 'test-secret');
        $seen = [];
        for ($i = 1; $i <= 3000; $i++) {
            $code = $results->code(1, 1, $i);
            self::assertMatchesRegularExpression('/^L-[A-Z2-9]{7,}$/', $code);
            $seen[$code] = true;
        }
        self::assertCount(3000, $seen);
    }

    public function testOnlyAPersonAddsOrRemovesATeacher(): void
    {
        $course = $this->course();
        $p = ['id' => (string) $course, 'profile' => (string) self::AHMAD];
        self::assertSame(403, $this->call('addTeacher', '', self::AWSS, $p, [], true)->getStatusCode(), 'an assistant adding a teacher');
        self::assertSame(200, $this->call('addTeacher', '', self::AWSS, $p)->getStatusCode());
        self::assertSame(403, $this->call('removeTeacher', '', self::AWSS, $p, [], true)->getStatusCode(), 'an assistant removing one');
        self::assertSame(204, $this->call('removeTeacher', '', self::AWSS, $p)->getStatusCode());
    }

    public function testDifficultyIsAWord(): void
    {
        $course = $this->course();
        $saved = $this->published($course, 'q-d', 'basics');
        self::assertSame('medium', self::data($this->call('item', '', self::AWSS, ['id' => (string) $saved['item_id']]))['versions'][0]['difficulty']);
    }

    public function testWhoeverApprovesSeesHowManyQuestionsExplainNothing(): void
    {
        $course = $this->course();
        $items = new Items($this->pdo);
        $choices = static fn (?string $reason): array => [['id' => 'true', 'text' => ['en' => 'True'], 'reason' => $reason === null ? null : ['en' => $reason]], ['id' => 'false', 'text' => ['en' => 'False']]];
        $items->saveDraft(1, $course, 'bare', 'true_false', ['stem' => ['en' => 'Bare'], 'options' => $choices(null), 'answer_key' => ['correct' => ['true']]], self::AMRO);
        $items->saveDraft(1, $course, 'blank', 'true_false', ['stem' => ['en' => 'Blank'], 'options' => $choices(null), 'answer_key' => ['correct' => ['true']], 'explanation' => ['en' => '  ']], self::AMRO);
        $items->saveDraft(1, $course, 'reason', 'true_false', ['stem' => ['en' => 'One reason'], 'options' => $choices('Four chambers.'), 'answer_key' => ['correct' => ['true']]], self::AMRO);
        $items->saveDraft(1, $course, 'explained', 'true_false', ['stem' => ['en' => 'Explained'], 'options' => $choices(null), 'answer_key' => ['correct' => ['true']], 'explanation' => ['ar' => 'للقلب أربع حجرات.']], self::AMRO);

        $list = json_decode($this->call('items', '/api/learn/courses/' . $course . '/items?per_page=2', self::AWSS, ['id' => (string) $course])->getBody(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(['questions' => 4, 'explain_nothing' => 2, 'choices' => 8, 'choices_without_reason' => 7], $list['explained'], 'counted over the whole list, not the page');
        self::assertSame([true, true], array_column(array_column($list['data'], 'latest'), 'explains_nothing'));
        self::assertSame([2, 2], array_column(array_column($list['data'], 'latest'), 'choices_without_reason'));
    }

    public function testTheQuestionListComesInPages(): void
    {
        $course = $this->course();
        $items = new Items($this->pdo);
        for ($i = 1; $i <= 30; $i++) {
            $items->saveDraft(1, $course, 'q' . $i, 'true_false', ['stem' => ['en' => 'Question ' . $i], 'options' => [['id' => 'true', 'text' => ['en' => 'True']], ['id' => 'false', 'text' => ['en' => 'False']]], 'answer_key' => ['correct' => ['true']]], self::AMRO);
        }
        $page = json_decode($this->call('items', '/api/learn/courses/' . $course . '/items?page=2&per_page=10', self::AWSS, ['id' => (string) $course])->getBody(), true, 64, JSON_THROW_ON_ERROR);
        self::assertCount(10, $page['data']);
        self::assertSame('q11', $page['data'][0]['uid']);
        self::assertSame(30, $page['pagination']['total']);
        $first = json_decode($this->call('items', '/api/learn/courses/' . $course . '/items', self::AWSS, ['id' => (string) $course])->getBody(), true, 64, JSON_THROW_ON_ERROR);
        self::assertCount(25, $first['data'], 'core lists default to 25');
    }

    public function testTopicsSkillsAndLinksLeaveATrace(): void
    {
        $course = $this->course();
        $saved = (new Items($this->pdo))->saveDraft(1, $course, 'q1', 'true_false', ['stem' => ['en' => 'Question'], 'options' => [['id' => 'true', 'text' => ['en' => 'True']], ['id' => 'false', 'text' => ['en' => 'False']]], 'answer_key' => ['correct' => ['true']]], self::AMRO);
        self::assertSame(200, $this->call('saveFacet', '', self::AWSS, ['id' => (string) $course, 'key' => 'system'], ['name' => ['en' => 'System'], 'values' => [['key' => 'cardio', 'name' => ['en' => 'Heart']]]])->getStatusCode());
        self::assertSame(200, $this->call('saveSkill', '', self::AWSS, ['id' => (string) $course, 'key' => 'recall'], ['title' => ['en' => 'Recall']])->getStatusCode());
        self::assertSame(200, $this->call('linkItem', '', self::AWSS, ['id' => (string) $saved['item_id']], ['skills' => ['recall'], 'facets' => ['system' => ['cardio']]])->getStatusCode());
        foreach (['learn.facet_saved', 'learn.skill_saved', 'learn.item_linked'] as $action) {
            self::assertContains($action, $this->audit->actions);
        }
    }

    public function testWithLearningOffOnlyTheSettingsAndForgettingWork(): void
    {
        $course = $this->course();
        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_ENABLED, 'false');
        self::assertSame(404, $this->call('courses', '', self::AWSS)->getStatusCode());
        self::assertSame(404, $this->call('createCourse', '', self::AMRO, [], ['handle' => 'renal', 'title' => ['en' => 'Kidneys']])->getStatusCode());
        self::assertSame(404, $this->call('enrol', '', self::AWSS, ['id' => (string) $course, 'contact' => '101'])->getStatusCode());
        self::assertSame(404, $this->call('results', '', self::AWSS, ['id' => (string) $course])->getStatusCode());
        self::assertSame(200, $this->call('getSettings', '', self::AWSS)->getStatusCode(), 'to turn it on');
        self::assertSame(200, $this->call('forget', '', self::AWSS, ['contact' => '101'])->getStatusCode(), 'forgetting works while off');
    }

    public function testMachineRowsComeInCodeOrderWithoutGroups(): void
    {
        $course = $this->course();
        $enrol = new Enrolments($this->pdo);
        for ($i = 1; $i <= 12; $i++) {
            $enrol->enrol(1, $course, 100 + $i, $i <= 6 ? 'a' : 'b');
        }
        $rows = self::data($this->call('results', '', self::AWSS, ['id' => (string) $course], [], true))['rows'];
        $codes = array_column($rows, 'learner');
        $sorted = $codes;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $codes, 'not in the order of contact ids');
        foreach ($rows as $row) {
            self::assertArrayNotHasKey('group', $row, 'a group move would show which code is whose');
        }
        $this->tenantSettings->set(1, SettingsRegistry::LEARNING_AI_NAMES, 'true');
        self::assertSame('a', self::data($this->call('results', '', self::AWSS, ['id' => (string) $course], [], true))['rows'][0]['group'], 'with names on, groups show');
    }

    /** One value from the test database. */
    private static function one(\PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
