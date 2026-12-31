<?php

declare(strict_types=1);

namespace Whity\Core\Taskaat;

use Whity\Core\RBAC\CorePermissions;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ToolSurface;
use Whity\Sdk\Mcp\McpToolContext;

/**
 * Taskaat in the workspace MCP (A10): an agent working in Whity reaches the workspace's Taskaat
 * projects, tasks, done-when checks, evidence, the review gate and decisions through Whity's own
 * MCP, with Whity's permissions and agent rules on top of Taskaat's.
 *
 * Each tool forwards one Taskaat tool (`taskaat_<name>` calls Taskaat's `<name>`) with the
 * workspace's connection, and returns Taskaat's answer as it came. Taskaat checks the arguments
 * strictly, so the schemas here name the common ones without trying to restate Taskaat's.
 *
 * Reads need `tasks:read`. Writes need `tasks:write`, and an agent's write is a proposal a person
 * accepts (CLAUDE.md: agents never change anything directly). `get_task` is always a peek: in
 * Taskaat, opening a task starts it, and reading through Whity must not change anything.
 *
 * Taskaat records who graded a review and who wrote a decision. Everything here comes from an
 * assistant, so core says that itself (WHIT-2182); a person's own review is sent by
 * {@see \Whity\Api\TasksApiHandler}.
 *
 * Registered under the key of this class, so the toolset is `taskaat` and the names start with
 * `taskaat_`. Registered again whenever the plugin tools are collected (the registry is reset
 * then), see public/index.php.
 */
final class TaskaatTools
{
    public const KEY = self::class;

    /** Said to an assistant, app or key that would change the rules its own work is judged by (WHIT-2200). */
    public const RULES_ARE_SET = 'This task has started, so only a person can change what "done" means for it, in Whity. Nothing was changed.';

    private const PREFIX = 'taskaat_';

    private const ID = ['type' => 'string', 'description' => 'Task short id (e.g. WHIT-12) or UUID.'];
    private const PROJECT = ['type' => 'string', 'description' => 'Project prefix, slug or UUID. A board is a Taskaat project.'];

    /**
     * Taskaat tool => [description, properties, required, writes].
     *
     * @var array<string, array{0: string, 1: array<string, array<string, mixed>>, 2: list<string>, 3: bool}>
     */
    private const TOOLS = [
        'list_projects' => ['List the workspace\'s Taskaat projects (each is a board) with progress.', [], [], false],
        'get_project' => ['A Taskaat project (board): its sections and open tasks with status and priority.', [
            'project_id' => self::PROJECT,
            'include_completed' => ['type' => 'boolean'],
        ], ['project_id'], false],
        'list_tasks' => ['List tasks in a Taskaat project. Status pending, in_progress, done or all; gate_status valid, invalid or unverified.', [
            'project_id' => self::PROJECT,
            'status' => ['type' => 'string', 'enum' => ['pending', 'in_progress', 'done', 'all']],
            'gate_status' => ['type' => 'string', 'enum' => ['valid', 'invalid', 'unverified']],
            'updated_since' => ['type' => 'string'],
            'limit' => ['type' => 'integer'],
            'cursor' => ['type' => 'string'],
        ], ['project_id'], false],
        'get_task' => ['Read one Taskaat task: its body, done-when check, review and milestones. Reading never starts it.', [
            'task_id' => self::ID,
            'summary' => ['type' => 'boolean'],
        ], ['task_id'], false],
        'get_task_activity' => ['What happened on a Taskaat task, newest first.', ['task_id' => self::ID], ['task_id'], false],
        'get_task_gate_history' => ['The review gate\'s verdicts on a Taskaat task: sent back or accepted, by whom and why.', ['task_id' => self::ID], ['task_id'], false],
        'list_kb_entries' => ['List a Taskaat project\'s decisions and knowledge entries.', ['project_id' => self::PROJECT], ['project_id'], false],
        'create_task' => ['Create a task in a Taskaat project. Write the detail so someone with no context can act on it.', [
            'project_id' => self::PROJECT,
            'text' => ['type' => 'string', 'description' => 'Title.'],
            'detail' => ['type' => 'string'],
            'priority' => ['type' => 'string', 'enum' => ['rush', 'high', 'medium', 'low']],
            'due_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
            'section_id' => ['type' => 'string'],
            'milestones' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], ['project_id', 'text'], true],
        'update_task' => ['Change a Taskaat task: title, detail, priority, due date, status, or which tasks it waits for. Setting done runs the same checks as completing it.', [
            'task_id' => self::ID,
            'text' => ['type' => 'string'],
            'detail' => ['type' => 'string'],
            'priority' => ['type' => 'string', 'enum' => ['rush', 'high', 'medium', 'low']],
            'status' => ['type' => 'string', 'enum' => ['pending', 'in_progress', 'done']],
            'due_date' => ['type' => 'string'],
            'blocked_by' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The tasks this one waits for, by id (WHIT-12). The whole list: read the task first, because what you leave out is removed. [] removes them all. A circle is refused.'],
            'enforce_blocked_by' => ['type' => 'boolean', 'description' => 'Send it with blocked_by. true: this task can\'t be closed until those are done. false: for information only, which is also what leaving it out does.'],
            'agent_ready' => ['type' => 'boolean', 'description' => 'true: a runner may start this task by itself. Only a person decides that, so it always waits for their approval, each time. false takes it back.'],
        ], ['task_id'], true],
        'complete_task' => ['Mark a Taskaat task done. Without passing evidence it stays Done, unverified.', ['task_id' => self::ID], ['task_id'], true],
        'uncomplete_task' => ['Reopen a done Taskaat task.', ['task_id' => self::ID], ['task_id'], true],
        'add_milestone' => ['Add a milestone to a Taskaat task.', [
            'task_id' => self::ID,
            'text' => ['type' => 'string'],
        ], ['task_id', 'text'], true],
        'complete_milestone' => ['Tick a milestone on a Taskaat task, by its position.', [
            'task_id' => self::ID,
            'index' => ['type' => 'number', 'description' => 'The milestone\'s position, from 0.'],
        ], ['task_id', 'index'], true],
        'set_output_contract' => ['Write a Taskaat task\'s done-when check: the rules its evidence must meet. An agent\'s task needs one before work starts. Refused once the task has started: only a person changes it then.', [
            'task_id' => self::ID,
            'contract' => ['type' => 'object', 'description' => 'The rules, as Taskaat\'s set_output_contract takes them.'],
        ], ['task_id', 'contract'], true],
        'store_artifact' => ['Attach evidence to a Taskaat task for the reviewer.', [
            'task_id' => self::ID,
            'content' => ['type' => 'string'],
            'format' => ['type' => 'string', 'enum' => ['text', 'markdown', 'code', 'json']],
        ], ['task_id', 'content'], true],
        'submit_task_review' => ['The review gate: a verdict per done-when rule (pass or fail, with a note on any fail). A blocker failure sends the task back. Recorded as an assistant\'s review.', [
            'task_id' => self::ID,
            'results' => ['type' => 'array', 'items' => ['type' => 'object']],
        ], ['task_id', 'results'], true],
        'create_kb_entry' => ['Record a decision in a Taskaat project, with the reasons, so later people and agents see why.', [
            'project_id' => self::PROJECT,
            'title' => ['type' => 'string'],
            'content' => ['type' => 'string'],
        ], ['project_id', 'title', 'content'], true],
    ];

    /** Arguments core sets, over whatever the call says: Taskaat tool => name => value. */
    private const SET_BY_CORE = [
        'get_task' => ['peek' => true],
        'submit_task_review' => ['validator' => 'ai-reviewer'],
        'create_kb_entry' => ['source' => 'agent'],
    ];

    public function __construct(
        private readonly TaskaatClient $client,
        // WHIT-2200: keeps that an assistant set the rules; a person's name never goes through here.
        private readonly ?TaskRulesSetBy $rulesSetBy = null,
    ) {
    }

    /** Whether this is the tool that sets what "done" means. */
    public static function setsRules(string $toolName): bool
    {
        return $toolName === self::PREFIX . 'set_output_contract';
    }

    /**
     * Whether a call waits for a person whatever they chose for the app that asks: a
     * runner starts a task that is marked ready, so only a person marks one (WHIT-2196).
     * On every Taskaat tool, because arguments core doesn't know are passed through; and
     * any value but false, because Taskaat reads the value, not core.
     *
     * @param array<string, mixed> $arguments
     */
    public static function alwaysWaits(string $toolName, array $arguments): bool
    {
        return str_starts_with($toolName, self::PREFIX) && ($arguments['agent_ready'] ?? false) !== false;
    }

    /**
     * Whether work on a task ever began. Taskaat keeps the time it did, also when the task
     * goes back to To do, so moving it back doesn't open its rules again.
     *
     * @param array<string, mixed> $record from get_task_record
     */
    public static function hasStarted(array $record): bool
    {
        return ($record['status'] ?? null) !== 'pending' || ($record['started_at'] ?? null) !== null;
    }

    /** @return list<string> Taskaat tool names forwarded. */
    public static function forwarded(): array
    {
        return array_keys(self::TOOLS);
    }

    /**
     * Add the Taskaat tools to the registry. Returns the reasons any were refused, for the log.
     *
     * @return list<string>
     */
    public function register(AuthoredToolRegistry $registry): array
    {
        $refused = $registry->registerToolsets([[
            'id' => '',
            'title' => 'Taskaat',
            'titleAr' => 'Taskaat',
            'description' => 'Tasks and boards in the workspace\'s Taskaat: checks, evidence, the review gate and decisions.',
        ]], self::KEY);

        foreach (self::TOOLS as $tool => [$description, $properties, $required, $writes]) {
            $schema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
            if ($required !== []) {
                $schema['required'] = $required;
            }
            $reason = $registry->register([
                'name' => self::PREFIX . $tool,
                'description' => $description . ' Other Taskaat arguments are passed through.',
                'inputSchema' => $schema,
                'annotations' => $writes
                    ? ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true]
                    : ['readOnlyHint' => true, 'openWorldHint' => true],
                'requiredPermission' => $writes ? CorePermissions::TASKS_WRITE : CorePermissions::TASKS_READ,
                'agentPolicy' => $writes ? ToolSurface::AGENT_PROPOSE : ToolSurface::AGENT_ALLOW,
                'handler' => fn (array $arguments, McpToolContext $context): array|string => $this->forward($tool, $arguments, $context),
            ], self::KEY, true);
            if ($reason !== null) {
                $refused[] = $reason;
            }
        }

        return $refused;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>|string
     */
    public function forward(string $tool, array $arguments, McpToolContext $context): array|string
    {
        $arguments = array_replace($arguments, self::SET_BY_CORE[$tool] ?? []);

        try {
            // Whoever does the work doesn't change what it is judged by.
            if ($tool === 'set_output_contract' && self::hasStarted($this->client->callJson($context->tenantId, 'get_task_record', ['task_id' => $arguments['task_id'] ?? '']))) {
                return ['error' => self::RULES_ARE_SET];
            }
            $result = $this->client->callTool($context->tenantId, $tool, $arguments);
        } catch (TaskaatException $e) {
            return ['error' => $e->clientMessage];
        }

        if ($result['isError']) {
            return ['error' => $result['text']];
        }
        if ($tool === 'set_output_contract') {
            $this->rulesSetBy?->assistant($context->tenantId, $arguments);
        }

        return $result['text'];
    }
}
