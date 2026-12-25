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
        );
        TenantContext::setTenantId(1);
    }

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

    private function waiting(int $item): int
    {
        return (int) $this->pdo->query('SELECT MAX(id) FROM learn_item_versions WHERE item_id = ' . $item)->fetchColumn();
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
        $q2 = (int) $this->pdo->query("SELECT id FROM learn_items WHERE uid = 'q2'")->fetchColumn();
        $this->call('submitItem', '', self::AMRO, ['id' => (string) $q2]);
        self::assertSame(200, $this->call('approveItem', '', self::AMRO, ['id' => (string) $q2], ['version_id' => $this->waiting($q2)])->getStatusCode(), 'allowed by the workspace');
    }

    public function testAQuestionAnAssistantWroteIsMarkedAsSuch(): void
    {
        $course = $this->course();
        $item = $this->item($course, true);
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
        self::assertMatchesRegularExpression('/^L-[A-Z2-9]{4}$/', $wide['rows'][0]['learner']);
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
}
