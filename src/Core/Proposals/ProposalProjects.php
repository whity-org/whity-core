<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\Print\ProposalFacts;
use Whity\Core\Taskaat\TaskaatClient;
use Whity\Core\Taskaat\TaskaatException;
use Whity\Core\TimeLog\TimeLog;

/**
 * The work of an accepted proposal, in the workspace's Taskaat (WHIT-1486,
 * design section 44 §11, register PQ.22): one project for the proposal, a
 * section for each accepted phase, and a task for each accepted option with
 * its scope. The option's time code is linked to the task, so time logged on
 * the task counts for the option, and a finished task closes the code.
 *
 * A change request adds its sections to the project of the proposal it
 * changes. Whity keeps only Taskaat's ids: tasks are Taskaat's (T.3).
 *
 * SAFE TO RUN AGAIN. It looks at what Taskaat has before it makes anything,
 * and one run at a time holds the proposal. What stopped the last run is kept
 * for the person who looks at the proposal.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class ProposalProjects
{
    /** A run that never came back is let go after this. */
    private const CLAIM_MINUTES = 10;
    private const MAX_PAGES = 10;

    private readonly TimeLog $time;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /** @param (\Closure(): \DateTimeImmutable)|null $now UTC now */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly TaskaatClient $taskaat,
        private readonly string $frontendBase,
        ?\Closure $now = null,
    ) {
        $this->time = new TimeLog($db);
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function connected(int $tenantId): bool
    {
        return $this->taskaat->connection()->isConnected($tenantId);
    }

    /**
     * Where the proposal's project stands.
     *
     * @return array{connected: bool, project_id: ?string, working: bool, problem: ?string, missing: int}
     */
    public function state(int $tenantId, int $proposalId): array
    {
        $row = $this->proposal($tenantId, $proposalId);
        $root = $this->root($tenantId, $row);
        $missing = $this->db->one(
            'SELECT COUNT(*) AS n FROM prop_proposal_items i JOIN time_codes c ON c.tenant_id = i.tenant_id AND c.proposal_item_id = i.id
              WHERE i.tenant_id = :tenant_id AND i.proposal_id = :id AND c.taskaat_task_ref IS NULL AND c.closed_at IS NULL',
            [':tenant_id' => $tenantId, ':id' => $proposalId]
        );

        return [
            'connected' => $this->connected($tenantId), 'project_id' => $this->projectRef($tenantId, $row, $root),
            'working' => is_string($root['taskaat_claimed_at']) && $root['taskaat_claimed_at'] >= $this->stale(),
            'problem' => is_string($row['taskaat_problem']) && $row['taskaat_problem'] !== '' ? $row['taskaat_problem'] : null,
            'missing' => (int) ($missing['n'] ?? 0),
        ];
    }

    /**
     * Makes what is missing: the project, the sections of accepted phases and
     * the tasks of their options.
     *
     * @return array{connected: bool, project_id: ?string, working: bool, problem: ?string, missing: int}
     */
    public function make(int $tenantId, int $proposalId): array
    {
        $row = $this->proposal($tenantId, $proposalId);
        if (!$this->connected($tenantId)) {
            return $this->state($tenantId, $proposalId);
        }
        $root = $this->root($tenantId, $row);
        // A change request shares the project, so it waits for a run on the proposal it changes.
        $claimed = $this->db->run(
            'UPDATE prop_proposals SET taskaat_claimed_at = :now WHERE tenant_id = :tenant_id AND id = :id AND (taskaat_claimed_at IS NULL OR taskaat_claimed_at < :stale)',
            [':now' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => (int) $root['id'], ':stale' => $this->stale()]
        )->rowCount() === 1;
        if (!$claimed) {
            return $this->state($tenantId, $proposalId);
        }
        $problem = null;
        try {
            $this->build($tenantId, $row, $root);
        } catch (TaskaatException $e) {
            $problem = $e->clientMessage;
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[proposals] the Taskaat project could not be made', $e);
            $problem = 'The tasks could not be made. Try again in a minute.';
        } finally {
            $this->db->run('UPDATE prop_proposals SET taskaat_claimed_at = NULL WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => (int) $root['id']]);
        }
        $this->db->run(
            'UPDATE prop_proposals SET taskaat_problem = :problem WHERE tenant_id = :tenant_id AND id = :id',
            [':problem' => $problem === null ? null : mb_substr($problem, 0, 500), ':tenant_id' => $tenantId, ':id' => $proposalId]
        );

        return $this->state($tenantId, $proposalId);
    }

    /**
     * Closes the time codes of options whose task is done in Taskaat, so
     * their hours count as finished. An option a person opened again stays
     * open until its task is finished anew.
     *
     * @return int how many were closed
     */
    public function closeFinished(int $tenantId): int
    {
        if (!$this->connected($tenantId)) {
            return 0;
        }
        $open = [];
        foreach ($this->db->all(
            'SELECT i.id, i.taskaat_done_at, c.id AS code_id, c.taskaat_task_ref, f.taskaat_project_ref
               FROM time_codes c
               JOIN prop_proposal_items i ON i.tenant_id = c.tenant_id AND i.id = c.proposal_item_id
               JOIN prop_phase_quotes f ON f.tenant_id = i.tenant_id AND f.id = i.phase_quote_id
              WHERE c.tenant_id = :tenant_id AND c.closed_at IS NULL AND c.taskaat_task_ref IS NOT NULL AND f.taskaat_project_ref IS NOT NULL
              ORDER BY i.id',
            [':tenant_id' => $tenantId]
        ) as $r) {
            $open[(string) $r['taskaat_project_ref']][] = $r;
        }
        $closed = 0;
        foreach ($open as $project => $options) {
            try {
                $done = $this->done($tenantId, (string) $project);
            } catch (TaskaatException $e) {
                // A project someone deleted must not stop the others.
                ScrubbedErrorLog::failure('[proposals] finished tasks could not be read from Taskaat', $e);
                continue;
            }
            foreach ($options as $r) {
                $at = $done[(string) $r['taskaat_task_ref']] ?? null;
                if ($at === null || $at === $r['taskaat_done_at']) {
                    continue;
                }
                $this->time->updateCode($tenantId, (int) $r['code_id'], ['closed' => true]);
                $this->db->run('UPDATE prop_proposal_items SET taskaat_done_at = :at WHERE tenant_id = :tenant_id AND id = :id', [':at' => $at, ':tenant_id' => $tenantId, ':id' => (int) $r['id']]);
                $closed++;
            }
        }

        return $closed;
    }

    // ── inside ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $root
     */
    private function build(int $tenantId, array $row, array $root): void
    {
        $lang = $row['language'] === 'ar' ? 'ar' : 'en';
        $items = $this->db->all(
            'SELECT i.id, i.minutes, i.phase_quote_id, v.name, v.names, v.summary, v.includes, v.excludes, v.limits, v.pricing,
                    c.id AS code_id, c.code, c.taskaat_task_ref, f.names AS phase_names
               FROM prop_proposal_items i
               JOIN prop_option_versions v ON v.tenant_id = i.tenant_id AND v.id = i.option_version_id
               JOIN prop_phase_quotes f ON f.tenant_id = i.tenant_id AND f.id = i.phase_quote_id
               JOIN time_codes c ON c.tenant_id = i.tenant_id AND c.proposal_item_id = i.id
              WHERE i.tenant_id = :tenant_id AND i.proposal_id = :id AND f.accepted_at IS NOT NULL AND c.closed_at IS NULL AND c.taskaat_task_ref IS NULL
              ORDER BY f.position, f.id, i.position, i.id',
            [':tenant_id' => $tenantId, ':id' => (int) $row['id']]
        );
        if ($items === []) {
            return;
        }
        [$project, $board] = $this->project($tenantId, $row, $root);
        $phases = [];
        foreach ($items as $item) {
            $phases[(int) $item['phase_quote_id']][] = $item;
        }
        foreach ($phases as $phaseId => $options) {
            $this->db->run(
                'UPDATE prop_phase_quotes SET taskaat_project_ref = :ref WHERE tenant_id = :tenant_id AND id = :id',
                [':ref' => $project, ':tenant_id' => $tenantId, ':id' => $phaseId]
            );
            $name = self::text($options[0]['phase_names'], $lang);
            $name = mb_substr($name !== '' ? $name : (string) $row['title'], 0, 100);
            if ((int) $row['id'] !== (int) $root['id']) {
                // Told apart from the phases of the proposal it changes.
                $name .= ' (' . $row['number'] . ')';
            }
            $section = self::named($board['sections'] ?? [], $name);
            if ($section === null) {
                $this->write($tenantId, 'create_section', ['project_id' => $project, 'name' => $name]);
                $board = $this->board($tenantId, $project);
                $section = self::named($board['sections'] ?? [], $name) ?? throw new TaskaatException('Taskaat did not keep the section. Try again in a minute.', 502);
            }
            $board = $this->tasks($tenantId, $row, $project, $section, $board, $options, $lang);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $board
     * @param non-empty-list<array<string, mixed>> $options without a task yet
     * @return array<string, mixed> the board as it is now
     */
    private function tasks(int $tenantId, array $row, string $project, string $section, array $board, array $options, string $lang): array
    {
        $linked = array_column($this->db->all('SELECT taskaat_task_ref FROM time_codes WHERE tenant_id = :tenant_id AND taskaat_task_ref IS NOT NULL', [':tenant_id' => $tenantId]), 'taskaat_task_ref');
        foreach ($options as $option) {
            $title = self::text($option['names'], $lang);
            $title = trim(mb_substr($title !== '' ? $title : (string) $option['name'], 0, 300));
            $task = self::unlinked($board, $section, $title, $linked);
            if ($task === null) {
                $this->write($tenantId, 'create_task', [
                    'project_id' => $project, 'section_id' => $section, 'text' => $title, 'detail' => $this->detail($row, $option, $lang), 'executor' => 'user', 'allow_duplicate' => true,
                ]);
                $board = $this->board($tenantId, $project);
                $task = self::unlinked($board, $section, $title, $linked) ?? throw new TaskaatException('Taskaat did not keep a task. Try again in a minute.', 502);
            }
            $linked[] = $task;
            $this->db->run('UPDATE time_codes SET taskaat_task_ref = :ref WHERE tenant_id = :tenant_id AND id = :id', [':ref' => $task, ':tenant_id' => $tenantId, ':id' => (int) $option['code_id']]);
        }

        return $board;
    }

    /**
     * The proposal's project in Taskaat, made the first time.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $root
     * @return array{0: string, 1: array<string, mixed>} its id and its board
     */
    private function project(int $tenantId, array $row, array $root): array
    {
        $ref = $this->projectRef($tenantId, $row, $root);
        if ($ref !== null) {
            try {
                return [$ref, $this->board($tenantId, $ref)];
            } catch (TaskaatException $e) {
                if ($e->status !== 422) {
                    throw $e;
                }
                // Someone deleted it in Taskaat: it is made again below.
            }
        }
        // The proposal's number is in the name, which finds it after a run that stopped halfway.
        $name = mb_substr((string) $root['title'], 0, 80) . ' (' . $root['number'] . ')';
        $project = self::named($this->taskaat->callJson($tenantId, 'list_boards', [])['boards'] ?? [], $name);
        if ($project === null) {
            $this->write($tenantId, 'create_project', ['name' => $name]);
            $project = self::named($this->taskaat->callJson($tenantId, 'list_boards', [])['boards'] ?? [], $name)
                ?? throw new TaskaatException('Taskaat did not keep the project. Try again in a minute.', 502);
        }

        return [$project, $this->board($tenantId, $project)];
    }

    /**
     * What to build, so whoever opens the task needs nothing else.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $option
     */
    private function detail(array $row, array $option, string $lang): string
    {
        $ar = $lang === 'ar';
        $parts = [self::text($option['summary'], $lang)];
        foreach ([['includes', 'Includes', 'يشمل'], ['excludes', 'Not included', 'لا يشمل'], ['limits', 'Accepted limits', 'حدود مقبولة']] as [$field, $en, $arabic]) {
            $text = self::text($option[$field], $lang);
            if ($text !== '') {
                $parts[] = ($ar ? $arabic : $en) . ":\n" . $text;
            }
        }
        $facts = [];
        if ($option['pricing'] === 'hours' && (int) $option['minutes'] > 0) {
            $facts[] = ($ar ? 'الساعات المقدَّرة: ' : 'Estimated hours: ') . ProposalFacts::hours((int) $option['minutes']);
        }
        $facts[] = ($ar ? 'رمز الوقت: ' : 'Time code: ') . $option['code'];
        $facts[] = ($ar ? 'العرض: ' : 'Proposal: ') . $row['number'] . ($this->frontendBase === '' ? '' : ' ' . rtrim($this->frontendBase, '/') . '/sales/proposals/' . $row['id']);
        $parts[] = implode("\n", $facts);

        return mb_substr(implode("\n\n", array_filter($parts, static fn (string $p): bool => $p !== '')), 0, 20000);
    }

    /** @return array<string, string> when each finished task was done, by its id */
    private function done(int $tenantId, string $project): array
    {
        $done = [];
        $cursor = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $answer = $this->taskaat->callJson($tenantId, 'list_task_records', ['project_id' => $project, 'status' => 'done', 'limit' => 200] + ($cursor === null ? [] : ['cursor' => $cursor]));
            foreach (is_array($answer['tasks'] ?? null) ? $answer['tasks'] : [] as $task) {
                if (is_array($task) && is_string($task['id'] ?? null) && is_string($task['completed_at'] ?? null)) {
                    $done[$task['id']] = mb_substr($task['completed_at'], 0, 40);
                }
            }
            $cursor = $answer['next_cursor'] ?? null;
            if (!is_string($cursor) || $cursor === '') {
                break;
            }
        }

        return $done;
    }

    /** @return array<string, mixed> */
    private function board(int $tenantId, string $project): array
    {
        return $this->taskaat->callJson($tenantId, 'get_board', ['project_id' => $project]);
    }

    /** @param array<string, mixed> $arguments */
    private function write(int $tenantId, string $tool, array $arguments): void
    {
        $result = $this->taskaat->callTool($tenantId, $tool, $arguments);
        if ($result['isError']) {
            $text = trim((string) preg_replace('/^(Taskaat: )?Error:\s*/', '', $result['text']));
            throw new TaskaatException($text !== '' ? mb_substr($text, 0, 500) : 'Taskaat refused the change.', 422);
        }
    }

    /** The id of the one with that name. */
    private static function named(mixed $list, string $name): ?string
    {
        foreach (is_array($list) ? $list : [] as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null) && is_string($entry['name'] ?? null) && trim($entry['name']) === trim($name)) {
                return $entry['id'];
            }
        }

        return null;
    }

    /**
     * A task with that title in the section that no option has yet.
     *
     * @param array<string, mixed> $board
     * @param array<array-key, mixed> $linked
     */
    private static function unlinked(array $board, string $section, string $title, array $linked): ?string
    {
        foreach (is_array($board['tasks'] ?? null) ? $board['tasks'] : [] as $task) {
            if (is_array($task) && is_string($task['id'] ?? null) && ($task['section_id'] ?? null) === $section
                && is_string($task['title'] ?? null) && trim($task['title']) === $title && !in_array($task['id'], $linked, true)) {
                return $task['id'];
            }
        }

        return null;
    }

    private static function text(mixed $stored, string $lang): string
    {
        $both = ProposalFacts::both(ProposalText::decode($stored));

        return trim($both[$lang]);
    }

    /**
     * Its project, or that of the proposal it changes.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $root
     */
    private function projectRef(int $tenantId, array $row, array $root): ?string
    {
        $ref = $this->db->one(
            'SELECT taskaat_project_ref FROM prop_phase_quotes WHERE tenant_id = :tenant_id AND proposal_id IN (:id, :root) AND taskaat_project_ref IS NOT NULL ORDER BY id DESC LIMIT 1',
            [':tenant_id' => $tenantId, ':id' => (int) $row['id'], ':root' => (int) $root['id']]
        );

        return $ref === null ? null : (string) $ref['taskaat_project_ref'];
    }

    /**
     * The proposal a chain of change requests started from.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function root(int $tenantId, array $row): array
    {
        for ($i = 0; $i < 20 && $row['change_of_id'] !== null; $i++) {
            $row = $this->proposal($tenantId, (int) $row['change_of_id']);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function proposal(int $tenantId, int $id): array
    {
        return $this->db->one(
            'SELECT id, number, title, language, change_of_id, taskaat_claimed_at, taskaat_problem FROM prop_proposals WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw ProposalsRejectedException::notFound('Proposal');
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }

    private function stale(): string
    {
        return ($this->now)()->modify('-' . self::CLAIM_MINUTES . ' minutes')->format('Y-m-d H:i:s');
    }
}
