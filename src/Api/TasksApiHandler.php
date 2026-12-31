<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Taskaat\TaskActivityText;
use Whity\Core\Taskaat\TaskaatClient;
use Whity\Core\Taskaat\TaskaatException;
use Whity\Core\Taskaat\TaskaatTools;
use Whity\Core\Taskaat\TaskPeople;
use Whity\Core\Taskaat\TaskRulesSetBy;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\SignedInPerson;

/**
 * Tasks and Boards, read and written through the workspace's Taskaat (A10, T.2-T.4). Whity keeps
 * no copy: every call goes to Taskaat's record tools, which answer in JSON.
 *
 * - GET   /api/tasks/boards              the boards (Taskaat projects); include_archived=true: archived ones too
 * - POST  /api/tasks/boards              a new board (a Taskaat project): name, optional prefix
 * - GET   /api/tasks/boards/{board}      one board: columns, sections, labels, tasks
 * - PATCH /api/tasks/boards/{board}      rename a board, change its prefix, or archive it
 * - POST   /api/tasks/boards/{board}/sections            a new section on the board
 * - PATCH  /api/tasks/boards/{board}/sections/{section}  rename a section
 * - DELETE /api/tasks/boards/{board}/sections/{section}  delete a section (with_tasks=true: and its tasks)
 * - GET   /api/tasks                     tasks: view=mine|by_me|agents|all, board, status
 * - GET   /api/tasks/{task}              one task with its checks, evidence and gate
 * - POST  /api/tasks                     a new task, optionally in a section (its id), with someone on it and labels
 * - PUT /api/tasks/{task}/done-means     the rules that say when the task is done
 * - PATCH /api/tasks/{task}              title, due date, priority, who, labels, the tasks it waits for, whether a runner may start it, or the column
 * - DELETE /api/tasks/{task}             to Taskaat's Recycle Bin, restorable there for 7 days
 * - POST  /api/tasks/{task}/review       the gate: accept as done, or send back with a reason
 * - POST   /api/tasks/{task}/checklist          add a checklist item (a Taskaat milestone)
 * - PATCH  /api/tasks/{task}/checklist/{index}  rename and/or tick an item
 * - DELETE /api/tasks/{task}/checklist/{index}  remove an item
 * - GET    /api/tasks/{task}/comments           the task's activity thread, newest first
 * - POST   /api/tasks/{task}/comments           add a comment, written under the person's name
 * - POST   /api/tasks/{task}/move               to another board of this workspace, and a column
 *
 * Reads need `tasks:read`, writes `tasks:write`. Agents use the `taskaat_*` MCP tools instead,
 * where their writes are proposals; these routes are not exposed as MCP tools.
 *
 * A Taskaat that does not know the record tools yet answers 501 with words saying so, and the
 * page falls back to "Open in Taskaat".
 */
final class TasksApiHandler
{
    private const ID = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$/';
    private const COLUMNS = ['todo' => 'pending', 'doing' => 'in_progress'];
    private const PRIORITIES = ['rush', 'high', 'medium', 'low'];
    private const PREFIX = '/^[A-Z0-9]{2,6}$/';
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const MAX_LINKS = 50;
    private const MAX_RULES = 50;
    /** What a screen calls it => the key of a task record that an older Taskaat doesn't send. */
    private const NEWER_PARTS = ['links' => 'blocked_by', 'ready' => 'agent_ready', 'done_means' => 'contract'];
    private const LABELS_UPDATE_NEEDED = 'Taskaat needs an update before labels can be set here. Set them in Taskaat meanwhile.';

    public function __construct(
        private readonly TaskaatClient $client,
        private readonly TaskPeople $people,
        private readonly TaskRulesSetBy $rulesSetBy,
    ) {
    }

    /** @param array<string, string> $params */
    public function boards(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            if ((self::query($request)['include_archived'] ?? '') !== 'true') {
                return Response::json(['data' => $this->client->callJson($tenantId, 'list_boards', [])]);
            }

            $included = true;
            try {
                $data = $this->client->callJson($tenantId, 'list_boards', ['include_archived' => true]);
            } catch (TaskaatException $e) {
                if (!self::refusedArgument($e, 'include_archived')) {
                    throw $e;
                }
                // An older Taskaat: the boards in use still show, and the app is told the rest is unknown.
                $included = false;
                $data = $this->client->callJson($tenantId, 'list_boards', []);
            }

            return Response::json(['data' => ['archived_included' => $included] + $data]);
        });
    }

    /** @param array<string, string> $params */
    public function board(Request $request, array $params = []): Response
    {
        $board = (string) ($params['board'] ?? '');
        if (preg_match(self::ID, $board) !== 1) {
            return Response::error('No such board.', 404);
        }

        return $this->run($request, fn (int $tenantId): Response => Response::json([
            'data' => $this->client->callJson($tenantId, 'get_board', ['project_id' => $board]),
        ]));
    }

    /** @param array<string, string> $params */
    public function createBoard(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            $body = self::body($request);
            $name = self::text($body['name'] ?? null, 200);
            if ($name === null) {
                return Response::error('Give the board a name of up to 200 characters.', 422);
            }
            $arguments = ['name' => $name];
            $prefix = $body['prefix'] ?? null;
            if ($prefix !== null && $prefix !== '') {
                if (!is_string($prefix) || preg_match(self::PREFIX, $prefix) !== 1) {
                    return Response::error('prefix is 2 to 6 capital letters or digits, like OPS.', 422);
                }
                $arguments['prefix'] = $prefix;
            }

            $this->write($tenantId, 'create_project', $arguments);

            return Response::json(['data' => [
                'created' => true,
                'board' => $this->findBoard($tenantId, $name, $arguments['prefix'] ?? null),
            ]], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateBoard(Request $request, array $params = []): Response
    {
        $board = (string) ($params['board'] ?? '');
        if (preg_match(self::ID, $board) !== 1) {
            return Response::error('No such board.', 404);
        }

        return $this->run($request, function (int $tenantId) use ($request, $board): Response {
            $body = self::body($request);
            $arguments = ['project_id' => $board];
            if (array_key_exists('name', $body)) {
                $name = self::text($body['name'], 200);
                if ($name === null) {
                    return Response::error('Give the board a name of up to 200 characters.', 422);
                }
                $arguments['name'] = $name;
            }
            if (array_key_exists('prefix', $body)) {
                if (!is_string($body['prefix']) || preg_match(self::PREFIX, $body['prefix']) !== 1) {
                    return Response::error('prefix is 2 to 6 capital letters or digits, like OPS.', 422);
                }
                $arguments['prefix'] = $body['prefix'];
            }
            if (array_key_exists('archived', $body)) {
                if (!is_bool($body['archived'])) {
                    return Response::error('archived is true or false.', 422);
                }
                $arguments['archived'] = $body['archived'];
            }
            if (count($arguments) === 1) {
                return Response::error('Change the name, the prefix, or whether the board is archived.', 422);
            }

            $this->write($tenantId, 'update_project', $arguments, !isset($arguments['archived']) ? null : 'Taskaat needs an update before boards can be archived.');

            // A board asked for by its old prefix is found again under the new one.
            $lookup = isset($arguments['prefix']) && preg_match(self::UUID, $board) !== 1 ? $arguments['prefix'] : $board;

            return Response::json(['data' => $this->client->callJson($tenantId, 'get_board', ['project_id' => $lookup])]);
        });
    }

    /** @param array<string, string> $params */
    public function createSection(Request $request, array $params = []): Response
    {
        $board = (string) ($params['board'] ?? '');
        if (preg_match(self::ID, $board) !== 1) {
            return Response::error('No such board.', 404);
        }

        return $this->run($request, function (int $tenantId) use ($request, $board): Response {
            $name = self::text(self::body($request)['name'] ?? null, 200);
            if ($name === null) {
                return Response::error('Give the section a name of up to 200 characters.', 422);
            }

            $text = $this->write($tenantId, 'create_section', ['project_id' => $board, 'name' => $name]);
            if (str_starts_with($text, 'Nothing created')) {
                return Response::error('This board already has a section with that name.', 422, ['code' => 'section_exists']);
            }
            if (preg_match('/\bid: ([0-9a-f-]{36})\b/i', $text, $m) !== 1) {
                return self::refusal($text, 'No such board.');
            }

            $data = $this->client->callJson($tenantId, 'get_board', ['project_id' => $board]);

            return Response::json(['data' => [
                'section' => self::section($data, $m[1]) ?? ['id' => $m[1], 'name' => $name],
                'board' => $data,
            ]], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateSection(Request $request, array $params = []): Response
    {
        $board = (string) ($params['board'] ?? '');
        $section = (string) ($params['section'] ?? '');
        if (preg_match(self::ID, $board) !== 1 || preg_match(self::UUID, $section) !== 1) {
            return Response::error('No such section.', 404);
        }

        return $this->run($request, function (int $tenantId) use ($request, $board, $section): Response {
            $name = self::text(self::body($request)['name'] ?? null, 200);
            if ($name === null) {
                return Response::error('Give the section a name of up to 200 characters.', 422);
            }
            if (self::section($this->client->callJson($tenantId, 'get_board', ['project_id' => $board]), $section) === null) {
                return Response::error('No such section.', 404);
            }

            $text = $this->write($tenantId, 'rename_section', ['project_id' => $board, 'section_id' => $section, 'name' => $name]);
            if (!str_starts_with($text, 'Renamed section')) {
                return self::refusal($text, 'No such section.');
            }

            $data = $this->client->callJson($tenantId, 'get_board', ['project_id' => $board]);

            return Response::json(['data' => [
                'section' => self::section($data, $section) ?? ['id' => $section, 'name' => $name],
                'board' => $data,
            ]]);
        });
    }

    /** @param array<string, string> $params */
    public function deleteSection(Request $request, array $params = []): Response
    {
        $board = (string) ($params['board'] ?? '');
        $section = (string) ($params['section'] ?? '');
        if (preg_match(self::ID, $board) !== 1 || preg_match(self::UUID, $section) !== 1) {
            return Response::error('No such section.', 404);
        }

        return $this->run($request, function (int $tenantId) use ($request, $board, $section): Response {
            $withTasks = (self::query($request)['with_tasks'] ?? '') === 'true';
            if (self::section($this->client->callJson($tenantId, 'get_board', ['project_id' => $board]), $section) === null) {
                return Response::error('No such section.', 404);
            }

            $arguments = ['project_id' => $board, 'section_id' => $section];
            if ($withTasks) {
                // Its tasks go to Taskaat's Recycle Bin; the section itself is gone for good.
                $arguments['delete_tasks'] = true;
            }
            $text = $this->write($tenantId, 'delete_section', $arguments);
            if (str_contains($text, 'still has')) {
                return Response::error('This section still has tasks. Move them to another section first, or delete them with it.', 422, ['code' => 'section_not_empty']);
            }
            if (!str_starts_with($text, 'Deleted section')) {
                return self::refusal($text, 'No such section.');
            }

            return Response::json(['data' => $this->client->callJson($tenantId, 'get_board', ['project_id' => $board])]);
        });
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $tenantId, int $actor) use ($request): Response {
            $query = self::query($request);
            $view = is_string($query['view'] ?? null) ? $query['view'] : 'mine';
            $arguments = ['limit' => 200];

            $board = is_string($query['board'] ?? null) ? $query['board'] : '';
            if ($board !== '') {
                if (preg_match(self::ID, $board) !== 1) {
                    return Response::error('No such board.', 404);
                }
                $arguments['project_id'] = $board;
            }
            $status = is_string($query['status'] ?? null) ? $query['status'] : 'open';
            if (!in_array($status, ['open', 'pending', 'in_progress', 'done', 'all'], true)) {
                return Response::error('status is open, pending, in_progress, done or all.', 422);
            }
            $arguments['status'] = $status;

            match ($view) {
                'mine' => $arguments['assignee_ref'] = TaskPeople::personRef($tenantId, $actor),
                'by_me' => $arguments['assigned_by_ref'] = TaskPeople::personRef($tenantId, $actor),
                default => null,
            };
            if (!in_array($view, ['mine', 'by_me', 'agents', 'all'], true)) {
                return Response::error('view is mine, by_me, agents or all.', 422);
            }

            $result = $this->client->callJson($tenantId, 'list_task_records', $arguments);
            if ($view === 'agents') {
                $tasks = is_array($result['tasks'] ?? null) ? $result['tasks'] : [];
                $result['tasks'] = array_values(array_filter(
                    $tasks,
                    static fn (mixed $task): bool => is_array($task) && is_array($task['assignee'] ?? null)
                        && ($task['assignee']['kind'] ?? null) === 'agent',
                ));
            }

            return Response::json(['data' => $result]);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, fn (int $tenantId): Response => $this->record($tenantId, $task));
    }

    /** @param array<string, string> $params */
    public function create(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $tenantId, int $actor) use ($request): Response {
            $body = self::body($request);
            $board = is_string($body['board'] ?? null) ? $body['board'] : '';
            $title = is_string($body['title'] ?? null) ? trim($body['title']) : '';
            if (preg_match(self::ID, $board) !== 1) {
                return Response::error('Choose a board.', 422);
            }
            if ($title === '' || mb_strlen($title) > 500) {
                return Response::error('Give the task a title of up to 500 characters.', 422);
            }
            $section = $body['section'] ?? null;
            if ($section !== null && (!is_string($section) || preg_match(self::UUID, $section) !== 1)) {
                return Response::error('section is the id of a section on that board.', 422);
            }

            $arguments = ['project_id' => $board, 'text' => $title];
            if (is_string($body['detail'] ?? null) && trim($body['detail']) !== '') {
                $arguments['detail'] = mb_substr(trim($body['detail']), 0, 20000);
            }
            $refusal = self::fields($body, $arguments);
            if ($refusal !== null) {
                return $refusal;
            }
            if (array_key_exists('assignee', $body)) {
                $assignee = $this->assignee($tenantId, $actor, $body['assignee']);
                if ($assignee instanceof Response) {
                    return $assignee;
                }
                if ($assignee !== null) {
                    $arguments['assignee'] = $assignee;
                }
            }
            if ($section !== null) {
                // Taskaat takes any section id, so one from another board is refused here.
                if (self::section($this->client->callJson($tenantId, 'get_board', ['project_id' => $board]), $section) === null) {
                    return Response::error('No such section.', 404);
                }
                $arguments['section_id'] = $section;
            }

            $text = $this->write($tenantId, 'create_task', $arguments, isset($arguments['labels']) ? self::LABELS_UPDATE_NEEDED : null);
            // "Created ..." first: a new task's own title may mention the guard.
            if (!str_starts_with($text, 'Created')) {
                return stripos($text, 'DUPLICATE GUARD') !== false ? self::duplicate($text) : self::refusal($text, 'No such board.');
            }

            // The new task's short id, when Taskaat's answer names it, so a page can open or show it.
            $task = preg_match('/^Created (?:task|seed) ([A-Za-z0-9]{1,10}-[A-Za-z0-9-]{1,40})\b/', $text, $m) === 1 ? $m[1] : null;

            return Response::json(['data' => ['created' => true] + ($task !== null ? ['task' => $task] : [])], 201);
        });
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, function (int $tenantId, int $actor) use ($request, $task): Response {
            $body = self::body($request);
            $arguments = ['task_id' => $task];
            if (array_key_exists('title', $body)) {
                $title = is_string($body['title']) ? trim($body['title']) : '';
                if ($title === '' || mb_strlen($title) > 500) {
                    return Response::error('Give the task a title of up to 500 characters.', 422);
                }
                $arguments['text'] = $title;
            }
            if (array_key_exists('description', $body)) {
                if (!is_string($body['description']) || mb_strlen($body['description']) > 20000) {
                    return Response::error('description is text of up to 20000 characters.', 422);
                }
                $arguments['detail'] = $body['description'];
            }
            $refusal = self::fields($body, $arguments);
            if ($refusal !== null) {
                return $refusal;
            }
            $refusal = self::links($body, $arguments);
            if ($refusal !== null) {
                return $refusal;
            }
            if (array_key_exists('agent_ready', $body)) {
                if (!is_bool($body['agent_ready'])) {
                    return Response::error('agent_ready is true or false.', 422);
                }
                // A runner starts what is ready, so no app or key says so for a person (WHIT-2196).
                if ($body['agent_ready'] && !SignedInPerson::is($request)) {
                    return Response::error('Only a person signed in to Whity can mark a task ready for a runner.', 403);
                }
                $arguments['agent_ready'] = $body['agent_ready'];
            }
            if (array_key_exists('assignee', $body)) {
                $assignee = $this->assignee($tenantId, $actor, $body['assignee']);
                if ($assignee instanceof Response) {
                    return $assignee;
                }
                $arguments['assignee'] = $assignee;
            }

            $column = $body['column'] ?? null;
            if ($column !== null && !is_string($column)) {
                return Response::error('column is todo, doing or done.', 422);
            }
            if ($column === 'review') {
                return Response::error('A task reaches Awaiting review when its evidence is submitted.', 422);
            }
            if ($column !== null && $column !== 'done' && !isset(self::COLUMNS[$column])) {
                return Response::error('column is todo, doing or done.', 422);
            }
            if ($column !== null && $column !== 'done') {
                $arguments['status'] = self::COLUMNS[$column];
            }

            if (isset($arguments['enforce_blocked_by'])) {
                $this->assertKnows($tenantId, $task, 'links', 'Taskaat needs an update before links between tasks can be set here.');
            }
            if (isset($arguments['agent_ready'])) {
                $this->assertKnows($tenantId, $task, 'ready', 'Taskaat needs an update before a task can be marked ready for a runner here.');
            }
            if (count($arguments) > 1) {
                $this->write($tenantId, 'update_task', $arguments, isset($arguments['labels']) ? self::LABELS_UPDATE_NEEDED : null);
            }
            if ($column === 'done') {
                // Taskaat runs its gates: a task with a check and no passing evidence is refused
                // here, or closes as "Done, unverified".
                $this->write($tenantId, 'complete_task', ['task_id' => $task]);
            }

            return $this->record($tenantId, $task);
        });
    }

    /**
     * What "done" means for a task: the whole list of rules, saved over the one the person
     * read. Not `checks`, which Taskaat keeps apart: those are its review's own rules.
     *
     * @param array<string, string> $params
     */
    public function doneMeans(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, function (int $tenantId, int $actor) use ($request, $task): Response {
            $body = self::body($request);
            $rules = self::rules($body['rules'] ?? null);
            if ($rules instanceof Response) {
                return $rules;
            }
            if (!array_key_exists('edited_at', $body) || ($body['edited_at'] !== null && !is_string($body['edited_at']))) {
                return Response::error('edited_at is the time the rules you read were saved, or null when there were none.', 422);
            }

            $record = $this->client->callJson($tenantId, 'get_task_record', ['task_id' => $task]);
            if (in_array('done_means', self::missingFrom($record), true)) {
                throw new TaskaatException('Taskaat needs an update before what "done" means can be changed here.', 501, TaskaatException::UPDATE_NEEDED);
            }
            if (TaskaatTools::hasStarted($record) && !SignedInPerson::is($request)) {
                return Response::error(TaskaatTools::RULES_ARE_SET, 403);
            }
            if (($record['contract']['edited_at'] ?? null) !== $body['edited_at']) {
                return Response::error('Somebody changed these rules since you opened them. Nothing was saved. Look at the new ones and change them again.', 409, ['code' => TaskaatException::RULES_CHANGED]);
            }

            $this->write($tenantId, 'set_output_contract', ['task_id' => $task, 'contract' => ['rules' => $rules]]);
            $saved = $this->client->callJson($tenantId, 'get_task_record', ['task_id' => $task]);
            // A key's save names nobody.
            if ($actor > 0 && SignedInPerson::is($request)) {
                $this->rulesSetBy->person($tenantId, $actor, $saved, $rules);
            }

            return $this->answer($tenantId, $saved);
        });
    }

    /** @return list<array<string, string>>|Response the rules as Taskaat takes them, or what is wrong with them */
    private static function rules(mixed $sent): array|Response
    {
        if (!is_array($sent) || !array_is_list($sent) || count($sent) > self::MAX_RULES) {
            return Response::error('rules is a list of up to ' . self::MAX_RULES . ' rules.', 422);
        }
        $rules = [];
        $ids = [];
        foreach ($sent as $i => $rule) {
            $n = $i + 1;
            if (!is_array($rule)) {
                return Response::error("Rule {$n} is not a rule.", 422);
            }
            $clean = [];
            foreach (['id' => 100, 'label' => 200, 'rule' => 2000, 'description' => 2000] as $key => $max) {
                $value = $rule[$key] ?? null;
                if ($value !== null && (!is_string($value) || mb_strlen($value) > $max)) {
                    return Response::error("Rule {$n}: {$key} is text of up to {$max} letters.", 422);
                }
                if ($value !== null && trim($value) !== '') {
                    $clean[$key] = trim($value);
                }
            }
            if (!isset($clean['rule'])) {
                return Response::error("Rule {$n} says nothing.", 422);
            }
            foreach (['kind' => ['judgment', 'check'], 'severity' => ['blocker', 'warning']] as $key => $allowed) {
                $value = $rule[$key] ?? $allowed[0];
                if (!in_array($value, $allowed, true)) {
                    return Response::error("Rule {$n}: {$key} is " . implode(' or ', $allowed) . '.', 422);
                }
                $clean[$key] = $value;
            }
            if (isset($clean['id'])) {
                if (isset($ids[$clean['id']])) {
                    return Response::error("Rule {$n} has the same id as another rule.", 422);
                }
                $ids[$clean['id']] = true;
            }
            $rules[] = $clean;
        }
        // Taskaat numbers a rule with no id by its place, which may be the id of another one here.
        $next = 1;
        foreach ($rules as $i => $rule) {
            if (!isset($rule['id'])) {
                while (isset($ids['r' . $next])) {
                    $next++;
                }
                $ids['r' . $next] = true;
                $rules[$i] = ['id' => 'r' . $next] + $rule;
            }
        }

        return $rules;
    }

    /** @param array<string, string> $params */
    public function review(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, function (int $tenantId) use ($request, $task): Response {
            $body = self::body($request);
            $decision = $body['decision'] ?? null;
            $note = is_string($body['note'] ?? null) ? trim($body['note']) : '';
            if ($decision !== 'accept' && $decision !== 'send_back') {
                return Response::error('decision is accept or send_back.', 422);
            }
            if ($decision === 'send_back' && $note === '') {
                return Response::error('Say why it goes back, so whoever works on it knows what to change.', 422);
            }

            $record = $this->client->callJson($tenantId, 'get_task_record', ['task_id' => $task]);
            $checks = is_array($record['checks'] ?? null) ? $record['checks'] : [];
            if ($checks === []) {
                return Response::error('This task has no check to review against.', 422);
            }
            $unmet = array_filter($checks, static fn (mixed $c): bool => is_array($c) && ($c['status'] ?? null) !== 'met');
            $results = [];
            foreach ($checks as $check) {
                if (!is_array($check) || !is_string($check['id'] ?? null)) {
                    continue;
                }
                // Sending back fails what isn't met; when everything looked met, the person
                // still judged it not done, so every rule carries their reason.
                $fails = $decision === 'send_back' && ($unmet === [] || ($check['status'] ?? null) !== 'met');
                $result = ['rule_id' => $check['id'], 'status' => $fails ? 'fail' : 'pass'];
                if ($fails) {
                    $result['note'] = mb_substr($note, 0, 2000);
                }
                if ($fails === false && $note !== '') {
                    $result['note'] = mb_substr($note, 0, 2000);
                }
                $results[] = $result;
            }

            $this->write($tenantId, 'submit_task_review', ['task_id' => $task, 'validator' => 'human', 'results' => $results]);
            if ($decision === 'accept') {
                // A passing verdict leaves the task open in Taskaat; accepting is also closing it.
                $this->write($tenantId, 'complete_task', ['task_id' => $task]);
            }

            return $this->record($tenantId, $task);
        });
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, function (int $tenantId) use ($task): Response {
            // Taskaat's Recycle Bin: off every board at once, restorable in Taskaat for 7 days.
            $text = $this->write($tenantId, 'delete_task', ['task_id' => $task]);
            if (!str_starts_with($text, 'Deleted ')) {
                return self::refusal($text, 'No such task.');
            }

            return Response::json(['data' => ['deleted' => true, 'task' => $task]]);
        });
    }

    /** @param array<string, string> $params */
    public function addCheckItem(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, function (int $tenantId) use ($request, $task): Response {
            $text = self::text(self::body($request)['text'] ?? null, 500);
            if ($text === null) {
                return Response::error('Give the item text of up to 500 characters.', 422);
            }
            $this->write($tenantId, 'add_milestone', ['task_id' => $task, 'text' => $text]);

            return $this->record($tenantId, $task, 201);
        });
    }

    /** @param array<string, string> $params */
    public function updateCheckItem(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        $index = self::index($params['index'] ?? null);
        if (preg_match(self::ID, $task) !== 1 || $index === null) {
            return Response::error('No such item.', 404);
        }

        return $this->run($request, function (int $tenantId) use ($request, $task, $index): Response {
            $body = self::body($request);
            $text = null;
            if (array_key_exists('text', $body)) {
                $text = self::text($body['text'], 500);
                if ($text === null) {
                    return Response::error('Give the item text of up to 500 characters.', 422);
                }
            }
            $done = $body['done'] ?? null;
            if ($done !== null && !is_bool($done)) {
                return Response::error('done is true or false.', 422);
            }
            if ($text === null && $done === null) {
                return Response::error('Send text, done, or both.', 422);
            }

            $items = $this->items($tenantId, $task);
            if (!isset($items[$index])) {
                return Response::error('No such item.', 404);
            }
            if ($text !== null && $text !== $items[$index]['text']) {
                // Taskaat has no rename: rewrite this item and the ones after it, in order, keeping
                // what was ticked.
                $items[$index]['text'] = $text;
                for ($i = count($items) - 1; $i >= $index; $i--) {
                    $this->write($tenantId, 'delete_milestone', ['task_id' => $task, 'index' => $i]);
                }
                foreach (array_slice($items, $index, null, true) as $i => $item) {
                    $this->write($tenantId, 'add_milestone', ['task_id' => $task, 'text' => $item['text']]);
                    $tick = $i === $index && $done !== null ? $done : $item['done'];
                    if ($tick) {
                        $this->write($tenantId, 'complete_milestone', ['task_id' => $task, 'index' => $i]);
                    }
                }
            } elseif ($done !== null && $done !== $items[$index]['done']) {
                $this->write($tenantId, $done ? 'complete_milestone' : 'uncomplete_milestone', ['task_id' => $task, 'index' => $index]);
            }

            return $this->record($tenantId, $task);
        });
    }

    /** @param array<string, string> $params */
    public function deleteCheckItem(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        $index = self::index($params['index'] ?? null);
        if (preg_match(self::ID, $task) !== 1 || $index === null) {
            return Response::error('No such item.', 404);
        }

        return $this->run($request, function (int $tenantId) use ($task, $index): Response {
            if (!isset($this->items($tenantId, $task)[$index])) {
                return Response::error('No such item.', 404);
            }
            $this->write($tenantId, 'delete_milestone', ['task_id' => $task, 'index' => $index]);

            return $this->record($tenantId, $task);
        });
    }

    /** @param array<string, string> $params */
    public function comments(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, fn (int $tenantId): Response => Response::json([
            'data' => $this->activity($tenantId, $task),
        ]));
    }

    /** @param array<string, string> $params */
    public function addComment(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, function (int $tenantId, int $actor) use ($request, $task): Response {
            $body = self::text(self::body($request)['body'] ?? null, 5000);
            if ($body === null) {
                return Response::error('Write the comment, up to 5000 characters.', 422);
            }
            $who = $this->people->person($tenantId, $actor);
            $logged = $this->write($tenantId, 'append_session_activity', array_filter([
                'task_id' => $task,
                'type' => 'progress',
                'body' => $body,
                'actor' => $who['name'] ?? null,
            ], static fn (mixed $v): bool => $v !== null));
            // Taskaat answers a refusal here as plain text, not as an error.
            if (TaskActivityText::isMissingTask($logged)) {
                return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
            }
            if (preg_match('/^(Invalid type|body is required)/i', $logged) === 1) {
                return Response::error(mb_substr($logged, 0, 500), 422);
            }

            // The comment is saved. Reading the thread back is a courtesy: if that fails, the
            // person still hears that it worked, with their own comment as the thread.
            try {
                $thread = $this->activity($tenantId, $task);
            } catch (TaskaatException $e) {
                \Whity\Core\Log\ScrubbedErrorLog::write('[TasksApiHandler] comment saved, thread not read back: ' . mb_substr($e->getMessage(), 0, 300));
                $thread = ['sessions' => [], 'activity' => [[
                    'id' => 'new', 'type' => 'progress', 'body' => $body, 'actor' => $who['name'] ?? null,
                    'created_at' => gmdate('Y-m-d\\TH:i:s\\Z'), 'session_opened_at' => null, 'session_state' => null,
                ]]];
            }

            return Response::json(['data' => $thread], 201);
        });
    }

    /** @param array<string, string> $params */
    public function move(Request $request, array $params = []): Response
    {
        $task = (string) ($params['task'] ?? '');
        if (preg_match(self::ID, $task) !== 1) {
            return Response::error('No such task.', 404, ['code' => TaskaatException::TASK_GONE]);
        }

        return $this->run($request, function (int $tenantId) use ($request, $task): Response {
            $body = self::body($request);
            $board = is_string($body['board'] ?? null) ? $body['board'] : '';
            if (preg_match(self::ID, $board) !== 1) {
                return Response::error('Choose a board.', 422);
            }
            $section = $body['section'] ?? null;
            if ($section !== null && (!is_string($section) || preg_match(self::ID, $section) !== 1)) {
                return Response::error('section is the id of a section on that board.', 422);
            }
            $column = $body['column'] ?? null;
            if ($column !== null && (!is_string($column) || !isset(self::COLUMNS[$column]))) {
                return Response::error('column is todo or doing.', 422);
            }

            $arguments = ['task_id' => $task, 'target_project_id' => $board];
            if ($section !== null) {
                $arguments['target_section_id'] = $section;
            }
            $this->write($tenantId, 'move_task_to_project', $arguments);
            if ($column !== null) {
                // The move gives the task a new short id, so the column is set on the id the
                // record now carries.
                $moved = $this->client->callJson($tenantId, 'get_task_record', ['task_id' => $task]);
                $id = is_string($moved['short_id'] ?? null) ? $moved['short_id'] : $task;
                $this->write($tenantId, 'update_task', ['task_id' => $id, 'status' => self::COLUMNS[$column]]);

                return $this->record($tenantId, $id);
            }

            return $this->record($tenantId, $task);
        });
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function record(int $tenantId, string $task, int $status = 200): Response
    {
        return $this->answer($tenantId, $this->client->callJson($tenantId, 'get_task_record', ['task_id' => $task]), $status);
    }

    /** @param array<string, mixed> $data the task as Taskaat gave it */
    private function answer(int $tenantId, array $data, int $status = 200): Response
    {
        return Response::json(['data' => $data + ['needs_update' => self::missingFrom($data), 'rules_set' => $this->rulesSetBy->of($tenantId, $data)]], $status);
    }

    /**
     * The parts of a task this Taskaat is too old to give, so a screen says so rather
     * than showing "none": the record always has the key once Taskaat knows it.
     *
     * @param array<string, mixed> $record
     * @return list<string>
     */
    private static function missingFrom(array $record): array
    {
        return array_keys(array_filter(self::NEWER_PARTS, static fn (string $key): bool => !array_key_exists($key, $record)));
    }

    /**
     * Refuses a change to a part this Taskaat does not know. Asked before the write,
     * because an older one takes `blocked_by` and drops what it can't find in silence.
     */
    private function assertKnows(int $tenantId, string $task, string $part, string $updateNeeded): void
    {
        if (in_array($part, self::missingFrom($this->client->callJson($tenantId, 'get_task_record', ['task_id' => $task])), true)) {
            throw new TaskaatException($updateNeeded, 501, TaskaatException::UPDATE_NEEDED);
        }
    }

    /**
     * The tasks this one waits for, checked and copied into Taskaat's arguments: the whole
     * list, and whether it can close before they are done. Taskaat reads a list without
     * the second as "information only", so an app says which it means.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $arguments
     */
    private static function links(array $body, array &$arguments): ?Response
    {
        if (!array_key_exists('blocked_by', $body) && !array_key_exists('enforce_blocked_by', $body)) {
            return null;
        }
        if (!is_bool($body['enforce_blocked_by'] ?? null)) {
            return Response::error('enforce_blocked_by is true or false. Send it with blocked_by.', 422);
        }
        $arguments['enforce_blocked_by'] = $body['enforce_blocked_by'];
        if (!array_key_exists('blocked_by', $body)) {
            return null;
        }
        $ids = $body['blocked_by'];
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > self::MAX_LINKS
            || array_filter($ids, static fn (mixed $id): bool => !is_string($id) || preg_match(self::ID, $id) !== 1) !== []) {
            return Response::error('blocked_by is a list of up to ' . self::MAX_LINKS . ' task ids, like WHIT-12.', 422);
        }
        $arguments['blocked_by'] = array_values(array_unique($ids));

        return null;
    }

    /** Taskaat's refusal of a link, by the code on its first line, in words for a person; null for any other refusal. */
    private static function linkRefused(string $text): ?TaskaatException
    {
        if (preg_match('/^blocked_by_(not_found|self|circle)\b(?::[ ]*([^\r\n]{1,300}))?/', $text, $m) !== 1) {
            return null;
        }
        $named = trim($m[2] ?? '');

        return match ($m[1]) {
            'not_found' => new TaskaatException('Not found among the tasks you can open here' . ($named !== '' ? ": {$named}" : '') . '. Nothing was saved.', 422, TaskaatException::LINK_NOT_FOUND),
            'self' => new TaskaatException('A task can\'t wait for itself. Nothing was saved.', 422, TaskaatException::LINK_SELF),
            'circle' => new TaskaatException('These tasks would wait for each other, so none could start' . ($named !== '' ? ": {$named}" : '') . '. Nothing was saved.', 422, TaskaatException::LINK_CIRCLE),
        };
    }

    /**
     * The board just made, from the list: by its prefix when one was given, else the newest with
     * that name. Null when the list does not show it (the client then reloads the list).
     *
     * @return array<string, mixed>|null
     */
    private function findBoard(int $tenantId, string $name, ?string $prefix): ?array
    {
        $list = $this->client->callJson($tenantId, 'list_boards', []);
        $boards = $list['boards'] ?? $list['projects'] ?? [];
        $found = null;
        foreach (is_array($boards) ? $boards : [] as $board) {
            if (!is_array($board)) {
                continue;
            }
            $matches = $prefix !== null
                ? strcasecmp((string) ($board['prefix'] ?? ''), $prefix) === 0
                : ($board['name'] ?? null) === $name;
            if ($matches) {
                $found = $board;
            }
        }

        return $found;
    }

    /** @return array<int, array{text: string, done: bool}> the checklist by position */
    private function items(int $tenantId, string $task): array
    {
        $record = $this->client->callJson($tenantId, 'get_task_record', ['task_id' => $task]);
        $items = [];
        foreach (is_array($record['milestones'] ?? null) ? $record['milestones'] : [] as $position => $m) {
            if (is_array($m)) {
                $items[is_int($m['index'] ?? null) ? $m['index'] : (int) $position] = [
                    'text' => is_string($m['text'] ?? null) ? $m['text'] : '',
                    'done' => ($m['done'] ?? false) === true,
                ];
            }
        }
        ksort($items);

        return $items;
    }

    private static function index(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^\d{1,4}$/', $value) === 1 ? (int) $value : null;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' || mb_strlen($value) > $max ? null : $value;
    }

    /**
     * Who the task is with, as Taskaat stores it, from {kind: person|agent, id} or null.
     *
     * @return array<string, mixed>|Response|null
     */
    private function assignee(int $tenantId, int $actor, mixed $value): array|Response|null
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !in_array($value['kind'] ?? null, ['person', 'agent'], true) || !is_int($value['id'] ?? null)) {
            return Response::error('assignee is {kind: person or agent, id}.', 422);
        }
        $who = $value['kind'] === 'person' ? $this->people->person($tenantId, $value['id']) : $this->people->agent($tenantId, $value['id']);
        if ($who === null) {
            return Response::error($value['kind'] === 'person' ? 'That person is not in this workspace.' : 'That agent is not in this workspace.', 422, ['code' => 'assignee_gone']);
        }
        $by = $this->people->person($tenantId, $actor);

        return [
            'kind' => $value['kind'],
            'ref' => $who['ref'],
            'name' => $who['name'],
            // An agent's task is done for the person who gave it.
            'for' => $value['kind'] === 'agent' ? $by : null,
            'by' => $by,
        ];
    }

    /**
     * Due date and priority, checked and copied into Taskaat's arguments.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $arguments
     */
    private static function fields(array $body, array &$arguments): ?Response
    {
        if (array_key_exists('labels', $body)) {
            // The board's labels by id (`labels[].id` on the board); the list replaces the task's
            // labels, and an empty list clears them.
            $labels = $body['labels'];
            if (!is_array($labels) || !array_is_list($labels) || count($labels) > 20) {
                return Response::error('labels is a list of up to 20 label ids from the board.', 422);
            }
            foreach ($labels as $label) {
                if (!is_string($label) || preg_match(self::UUID, $label) !== 1) {
                    return Response::error('labels is a list of up to 20 label ids from the board.', 422);
                }
            }
            $arguments['labels'] = array_values(array_unique(array_map('strtolower', $labels)));
        }
        if (array_key_exists('due_date', $body)) {
            $due = $body['due_date'];
            if (!is_string($due) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) !== 1) {
                return Response::error('due_date is a date like 2026-11-30.', 422);
            }
            $arguments['due_date'] = $due;
        }
        if (array_key_exists('priority', $body)) {
            if (!in_array($body['priority'], self::PRIORITIES, true)) {
                return Response::error('priority is rush, high, medium or low.', 422);
            }
            $arguments['priority'] = $body['priority'];
        }

        return null;
    }

    /**
     * A write through Taskaat; Taskaat's refusal (a gate, a dependency) reaches the person as written.
     * Taskaat can prefix a refusal with "Error: " twice; both go.
     *
     * A Taskaat that does not know the tool, or an argument of it, answers 501 with
     * $updateNeeded (or the general words) so the screens can say Taskaat needs an update.
     *
     * @param array<string, mixed> $arguments
     * @return string what Taskaat answered
     */
    private function write(int $tenantId, string $tool, array $arguments, ?string $updateNeeded = null): string
    {
        $result = $this->client->callTool($tenantId, $tool, $arguments);
        if ($result['isError']) {
            $text = trim((string) preg_replace('/^(Taskaat: )?(Error:\s*)+/', '', $result['text']));
            if (preg_match('/^Unknown (tool|argument)/i', $text) === 1) {
                \Whity\Core\Log\ScrubbedErrorLog::write('[TasksApiHandler] ' . $tool . ' unavailable: ' . mb_substr($text, 0, 300));
                throw new TaskaatException($updateNeeded ?? 'Taskaat needs an update before this can be changed here. Change it in Taskaat meanwhile.', 501, TaskaatException::UPDATE_NEEDED);
            }
            // "task created (<id>) but its labels were not saved: ...": the task is there, so it must
            // not read like a refusal, or the person makes it again.
            if ($tool === 'create_task' && preg_match('/^task created \([^)]*\) but its (labels|assignee)/i', $text, $m) === 1) {
                \Whity\Core\Log\ScrubbedErrorLog::write('[TasksApiHandler] create_task incomplete: ' . mb_substr($text, 0, 300));
                throw new TaskaatException(strtolower($m[1]) === 'labels'
                    ? 'The task was created, but its labels were not saved. Open the task to set them.'
                    : 'The task was created, but not given to the person you chose. Open the task to set who has it.', 502, TaskaatException::CREATED_INCOMPLETE);
            }
            // Taskaat names the board's labels with their ids here, for an agent; a person needs neither.
            if (isset($arguments['labels']) && preg_match('/^("[^"]*"(, )?)+ (is not a label|are not labels) on this board/i', $text) === 1) {
                throw new TaskaatException('A label you chose is not on this board any more. Nothing was saved: choose the labels again.', 422, TaskaatException::UNKNOWN_LABEL);
            }
            throw self::linkRefused($text) ?? new TaskaatException($text !== '' ? mb_substr($text, 0, 500) : 'Taskaat refused the change.', 422);
        }

        return trim($result['text']);
    }

    /**
     * A task's activity thread, newest first. Taskaat answers `format: json` with every entry's own
     * time and author, passed on as it came. A Taskaat from before that argument refuses it; it is
     * asked once more without it, and its text is read instead (no time per entry there).
     *
     * @return array<string, mixed>
     */
    private function activity(int $tenantId, string $task): array
    {
        $arguments = ['task_id' => $task, 'limit' => 100];
        try {
            $answer = $this->client->callJsonOrText($tenantId, 'get_task_activity', $arguments + ['format' => 'json']);
        } catch (TaskaatException $e) {
            if (!self::refusedArgument($e, 'format')) {
                throw $e;
            }
            $answer = $this->client->callJsonOrText($tenantId, 'get_task_activity', $arguments);
        }
        if ($answer['structured'] !== null) {
            return $answer['structured'];
        }
        $parsed = TaskActivityText::parse($answer['text']);
        if ($parsed !== null) {
            return $parsed;
        }
        if (TaskActivityText::isMissingTask($answer['text'])) {
            throw new TaskaatException('No such task.', 404, TaskaatException::TASK_GONE);
        }
        \Whity\Core\Log\ScrubbedErrorLog::write('[TasksApiHandler] get_task_activity answered in an unknown shape: ' . mb_substr($answer['text'], 0, 300));

        throw new TaskaatException('Taskaat answered in a way Whity cannot read yet. Open the task in Taskaat meanwhile.', 502, TaskaatException::UNREADABLE);
    }

    /**
     * Whether Taskaat refused a read because it does not know this argument yet: "Unknown
     * argument(s) provided: format. Allowed arguments are: ...". Only the part before the allowed
     * list counts. Only reads are asked again; a write never is.
     */
    private static function refusedArgument(TaskaatException $e, string $argument): bool
    {
        return preg_match('/^Unknown argument[^:]*:([^.]*)/i', $e->clientMessage, $m) === 1
            && in_array($argument, array_map(trim(...), explode(',', $m[1])), true);
    }

    /**
     * Taskaat answers some refusals as plain text rather than as an error: a missing board,
     * section or task becomes 404 with $missing, anything else reaches the person as written.
     */
    private static function refusal(string $text, string $missing): Response
    {
        if (stripos($text, 'not found') !== false) {
            return Response::error($missing, 404);
        }
        $text = trim((string) preg_replace('/^(Error:\s*)+/', '', $text));

        return Response::error($text !== '' ? mb_substr($text, 0, 500) : 'Taskaat refused the change.', 422);
    }

    /**
     * Taskaat's duplicate guard refuses a task whose title matches an open task on the board,
     * and says so as plain text rather than as an error. 409 with the existing task's short id
     * when the answer names one, so an app can open that task instead.
     */
    private static function duplicate(string $text): Response
    {
        $existing = preg_match('/•\s+([A-Za-z0-9]{1,10}-[A-Za-z0-9-]{1,40})\s+[\["]/u', $text, $m) === 1
            && preg_match(self::ID, $m[1]) === 1 ? $m[1] : null;

        return Response::error(
            $existing !== null
                ? "This board already has an open task with that title: {$existing}. Work on that task, or give this one a different title."
                : 'This board already has an open task with that title. Work on that task, or give this one a different title.',
            409,
            ['code' => 'task_duplicate'] + ($existing !== null ? ['existing_task' => $existing] : []),
        );
    }

    /**
     * One section of a board read with get_board, by id.
     *
     * @param array<string, mixed> $board
     * @return array<string, mixed>|null
     */
    private static function section(array $board, string $id): ?array
    {
        foreach (is_array($board['sections'] ?? null) ? $board['sections'] : [] as $section) {
            if (is_array($section) && is_string($section['id'] ?? null) && strcasecmp($section['id'], $id) === 0) {
                return $section;
            }
        }

        return null;
    }

    /**
     * The query string, from the path the router saw (and $_GET under a web server).
     *
     * @return array<string, string>
     */
    private static function query(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        $body = json_decode($request->getBody(), true);

        return is_array($body) ? $body : [];
    }

    /**
     * @param callable(int, int): Response $work
     */
    private function run(Request $request, callable $work): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $user = $request->user;
        $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : 0;

        try {
            return $work($tenantId, $actor);
        } catch (TaskaatException $e) {
            return Response::error($e->clientMessage, $e->status, $e->errorCode !== null ? ['code' => $e->errorCode] : []);
        } catch (\Throwable $e) {
            error_log('[TasksApiHandler] failed: ' . $e->getMessage());

            return Response::error('Taskaat could not be reached. Try again in a minute.', 500, ['code' => TaskaatException::NOT_ANSWERING]);
        }
    }
}
