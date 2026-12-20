<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\TimeLogApiHandler;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeLog;
use Whity\OpenAPI\TimeLogApiSchemas;

/**
 * The time log's routes (WHIT-1466, design section 44 §6 and §12): that each
 * declares the permission the design says and is registered with it, logging
 * and reading time through the handler, the timer, the plain refusals, and
 * that a key with no person and another workspace's ids get nowhere.
 */
final class TimeLogApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private TimeLogApiHandler $handler;
    private ?int $actor = 11;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, {$role}, 'active'), (13, 1, {$role}, 'active')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $now = new \DateTimeImmutable('2026-12-02 09:00:00', new \DateTimeZone('UTC'));
        $this->handler = new TimeLogApiHandler(new TimeLog(new InventoryDb($this->pdo), null, static fn (): \DateTimeImmutable => $now));
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $_GET = [];
    }

    public function testEveryRouteDeclaresTheDesignsPermissionAndIsRegisteredWithIt(): void
    {
        $constants = ['time:log' => 'TIME_LOG', 'settings:write' => 'SETTINGS_WRITE'];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $routes = TimeLogApiSchemas::routes();
        self::assertCount(13, $routes);
        foreach ($routes as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            // Section 44 §6: everyone logs their own time; changing codes is the workspace's setting.
            $expected = str_starts_with($route['path'], '/api/time/codes') && $route['method'] !== 'GET' ? 'settings:write' : 'time:log';
            self::assertSame($expected, $route['requiredPermission'], $key);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $route['method'] . '\',\s+\'' . preg_quote($route['path'], '#') . '\',\s+\[\$timeLogHandler, \'\w+\'\],\s+null, null, CorePermissions::' . $constants[$expected] . '\);#',
                $index,
                $key . ' is registered with its permission'
            );
        }
    }

    public function testLoggingReadingAndChangingTime(): void
    {
        $codes = $this->call('codes', 'GET', '/api/time/codes');
        self::assertSame(200, $codes['status']);
        $client = $codes['body']['data'][0]['id'];

        $created = $this->call('createEntry', 'POST', '/api/time/entries', ['work_date' => '2026-12-02', 'minutes' => 90, 'time_code_id' => $client, 'note' => 'Menu screens']);
        self::assertSame(201, $created['status']);
        $entry = $created['body']['data'];
        self::assertTrue($entry['billable']);

        $again = $this->call('createEntry', 'POST', '/api/time/entries', ['work_date' => '2026-12-02', 'minutes' => 30, 'time_code_id' => $client, 'external_ref' => 'git:1']);
        self::assertSame(201, $again['status']);
        self::assertSame(200, $this->call('createEntry', 'POST', '/api/time/entries', ['work_date' => '2026-12-02', 'minutes' => 30, 'time_code_id' => $client, 'external_ref' => 'git:1'])['status']);

        $_GET = ['from' => '2026-12-01', 'to' => '2026-12-07'];
        $list = $this->call('entries', 'GET', '/api/time/entries');
        self::assertSame(200, $list['status']);
        self::assertSame(120, $list['body']['total_minutes']);
        self::assertCount(2, $list['body']['data']);

        $changed = $this->call('updateEntry', 'PATCH', '/api/time/entries/' . $entry['id'], ['minutes' => 60], ['id' => (string) $entry['id']]);
        self::assertSame(60, $changed['body']['data']['minutes']);

        $summary = $this->call('summary', 'GET', '/api/time/summary');
        self::assertSame(90, $summary['body']['data']['total_minutes']);

        self::assertSame(200, $this->call('deleteEntry', 'DELETE', '/api/time/entries/' . $entry['id'], null, ['id' => (string) $entry['id']])['status']);
        self::assertSame(404, $this->call('entry', 'GET', '/api/time/entries/' . $entry['id'], null, ['id' => (string) $entry['id']])['status']);
    }

    public function testTimeTiedToATaskThroughItsCode(): void
    {
        // WHIT-1677: the first ask adds the task's code, the next finds it.
        $made = $this->call('taskCode', 'POST', '/api/time/task-code', ['taskaat_task_ref' => 'ABC-12', 'name' => 'Menu screens']);
        self::assertSame(201, $made['status']);
        $code = $made['body']['data'];
        self::assertSame('ABC-12', $code['taskaat_task_ref']);
        self::assertSame('task-abc-12', $code['code']);
        self::assertSame('Menu screens', $code['name']);
        self::assertFalse($code['billable']);

        $found = $this->call('taskCode', 'POST', '/api/time/task-code', ['taskaat_task_ref' => 'ABC-12']);
        self::assertSame(200, $found['status']);
        self::assertSame($code['id'], $found['body']['data']['id']);

        $_GET = ['taskaat_task_ref' => 'ABC-12'];
        $codes = $this->call('codes', 'GET', '/api/time/codes');
        self::assertSame([$code['id']], array_column($codes['body']['data'], 'id'));
        $_GET = [];

        // Time against the task's code, and other time that must not count.
        $client = $this->call('codes', 'GET', '/api/time/codes')['body']['data'][0]['id'];
        self::assertSame(201, $this->call('createEntry', 'POST', '/api/time/entries', ['work_date' => '2026-08-01', 'minutes' => 45, 'time_code_id' => $code['id']])['status']);
        self::assertSame(201, $this->call('createEntry', 'POST', '/api/time/entries', ['work_date' => '2026-12-02', 'minutes' => 30, 'time_code_id' => $code['id']])['status']);
        self::assertSame(201, $this->call('createEntry', 'POST', '/api/time/entries', ['work_date' => '2026-12-02', 'minutes' => 60, 'time_code_id' => $client])['status']);
        $started = $this->call('startTimer', 'POST', '/api/time/timer/start', ['time_code_id' => $code['id']]);
        self::assertSame(201, $started['status']);
        self::assertSame('ABC-12', $this->call('codes', 'GET', '/api/time/codes')['body']['data'][4]['taskaat_task_ref']);
        $this->call('stopTimer', 'POST', '/api/time/timer/stop');

        // No days: all of the task's time, months apart.
        $_GET = ['taskaat_task_ref' => 'ABC-12'];
        $all = $this->call('entries', 'GET', '/api/time/entries');
        self::assertSame(200, $all['status']);
        self::assertCount(3, $all['body']['data']);
        self::assertSame(76, $all['body']['total_minutes'], '45 + 30 + the timer\'s one minute');

        // With days, only those days.
        $_GET = ['taskaat_task_ref' => 'ABC-12', 'from' => '2026-12-01', 'to' => '2026-12-07'];
        self::assertSame(31, $this->call('entries', 'GET', '/api/time/entries')['body']['total_minutes']);

        // Another task has none of it.
        $_GET = ['taskaat_task_ref' => 'ABC-13'];
        self::assertSame(0, $this->call('entries', 'GET', '/api/time/entries')['body']['total_minutes']);
        $_GET = [];
    }

    public function testATasksCodeIsFoundAfterClosingAndRefusesABadRef(): void
    {
        $code = $this->call('taskCode', 'POST', '/api/time/task-code', ['taskaat_task_ref' => 'ABC-14', 'billable' => true])['body']['data'];
        self::assertSame('ABC-14', $code['name'], 'the ref names it when no name is given');
        self::assertTrue($code['billable']);
        $this->call('updateCode', 'PATCH', '/api/time/codes/' . $code['id'], ['closed' => true], ['id' => (string) $code['id']]);
        $again = $this->call('taskCode', 'POST', '/api/time/task-code', ['taskaat_task_ref' => 'ABC-14']);
        self::assertSame(200, $again['status']);
        self::assertSame($code['id'], $again['body']['data']['id']);
        self::assertNotNull($again['body']['data']['closed_at']);

        // A code someone made by hand with the key a task would take: the task gets its own.
        $this->call('createCode', 'POST', '/api/time/codes', ['code' => 'task-abc-15', 'name' => 'By hand']);
        $own = $this->call('taskCode', 'POST', '/api/time/task-code', ['taskaat_task_ref' => 'ABC-15']);
        self::assertSame(201, $own['status']);
        self::assertStringStartsWith('task-abc-15-', $own['body']['data']['code']);

        // A long ref still makes a key of at most 40.
        $long = $this->call('taskCode', 'POST', '/api/time/task-code', ['taskaat_task_ref' => str_repeat('A', 60) . '-1']);
        self::assertSame(201, $long['status']);
        self::assertLessThanOrEqual(40, strlen($long['body']['data']['code']));

        foreach ([null, '', 'has space', '-lead', str_repeat('a', 129)] as $bad) {
            $refused = $this->call('taskCode', 'POST', '/api/time/task-code', ['taskaat_task_ref' => $bad]);
            self::assertSame(422, $refused['status'], var_export($bad, true));
            self::assertSame('taskaat_task_ref', $refused['body']['details']['field'] ?? null);
        }
        $_GET = ['taskaat_task_ref' => 'has space'];
        self::assertSame(422, $this->call('entries', 'GET', '/api/time/entries')['status']);
        self::assertSame(422, $this->call('codes', 'GET', '/api/time/codes')['status']);
        $_GET = [];

        // Another workspace's task code isn't found here.
        TenantContext::reset();
        TenantContext::setTenantId(2);
        $_GET = ['taskaat_task_ref' => 'ABC-14', 'closed' => 'true'];
        self::assertSame([], $this->call('codes', 'GET', '/api/time/codes')['body']['data']);
        $_GET = [];
    }

    public function testTheTimerThroughTheRoutes(): void
    {
        $client = $this->call('codes', 'GET', '/api/time/codes')['body']['data'][0]['id'];
        self::assertNull($this->call('timer', 'GET', '/api/time/timer')['body']['data']);
        $started = $this->call('startTimer', 'POST', '/api/time/timer/start', ['time_code_id' => $client]);
        self::assertSame(201, $started['status']);
        self::assertNull($started['body']['data']['stopped']);
        self::assertSame($started['body']['data']['entry']['id'], $this->call('timer', 'GET', '/api/time/timer')['body']['data']['id']);
        self::assertSame(200, $this->call('stopTimer', 'POST', '/api/time/timer/stop')['status']);
        $none = $this->call('stopTimer', 'POST', '/api/time/timer/stop');
        self::assertSame(409, $none['status']);
    }

    public function testPlainRefusals(): void
    {
        $client = $this->call('codes', 'GET', '/api/time/codes')['body']['data'][0]['id'];
        $tooLong = $this->call('createEntry', 'POST', '/api/time/entries', ['work_date' => '2026-12-02', 'minutes' => 1441, 'time_code_id' => $client]);
        self::assertSame(422, $tooLong['status']);
        self::assertSame('minutes', $tooLong['body']['details']['field'] ?? null);

        $_GET = ['from' => '2026-12-01', 'to' => '2026-12-07', 'profile_id' => 'all'];
        self::assertSame(403, $this->call('entries', 'GET', '/api/time/entries')['status'], 'everyone\'s time needs time:read:all');
        $_GET = ['from' => '2026-12-01'];
        self::assertSame(422, $this->call('entries', 'GET', '/api/time/entries')['status']);
        $_GET = [];

        $this->actor = null;
        self::assertSame(403, $this->call('codes', 'GET', '/api/time/codes')['status'], 'time is always someone\'s');
    }

    public function testAnotherWorkspacesIdsGetNowhere(): void
    {
        $client = $this->call('codes', 'GET', '/api/time/codes')['body']['data'][0]['id'];
        $entry = $this->call('createEntry', 'POST', '/api/time/entries', ['work_date' => '2026-12-02', 'minutes' => 30, 'time_code_id' => $client])['body']['data'];
        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame(404, $this->call('entry', 'GET', '/api/time/entries/' . $entry['id'], null, ['id' => (string) $entry['id']])['status']);
        self::assertSame(404, $this->call('updateCode', 'PATCH', '/api/time/codes/' . $client, ['closed' => true], ['id' => (string) $client])['status']);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $params
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, string $http, string $path, ?array $body = null, array $params = []): array
    {
        $request = new Request($http, $path, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = $this->actor === null ? (object) [] : (object) ['profile_id' => $this->actor];
        $response = $params === [] ? $this->handler->{$method}($request) : $this->handler->{$method}($request, $params);
        $decoded = json_decode($response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
