<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use DateTimeImmutable;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;

/**
 * The workspace's goals (WHIT-1512, design section 48 §3, §7, §10, register
 * GK.1-GK.10): one sentence, an owner, a period and a way to tell it is
 * reached; check-ins; closing with a lesson; the history of its targets and
 * dates; a snapshot a day.
 *
 * WHO SEES A GOAL (GK.6). The whole company's goals are for everyone with
 * `goals:read`; a branch's for those who reach the branch (a deleted
 * branch's for managers); a personal goal for the person, its owner, and
 * their manager: someone with `goals:write` who reaches the person's branch,
 * or anyone with `goals:manage`. To anyone else a goal does not exist.
 *
 * SEEING A GOAL NEVER OPENS DATA. A goal counted from a KPI shows its
 * percentage and amounts only to people who see the KPI's number
 * ({@see KpiView::sees()}); the others get the verdict. A goal averaged from
 * goals below hides its percentage when any of them does, since the average
 * would give it away. THE AUDIT LOG NEVER HOLDS AN AMOUNT.
 *
 * WHO CHANGES ONE. `goals:manage` everywhere; `goals:write` for the branches a
 * manager reaches and for personal goals of themselves and of the people in
 * those branches. A goal's owner (and the person of a personal goal) also
 * checks in. Agents never change a goal here: the handler refuses them, and
 * what they do arrives later as proposals (G7).
 *
 * TENANT-OWNED: every statement binds `tenant_id`, except {@see tenantsWithOpenGoals()}.
 */
final class Goals
{
    public const MAX_OPEN = 500;

    public const WORKSPACE = 'workspace';
    public const BRANCH = 'branch';
    public const PERSON = 'person';
    public const LEVELS = [self::WORKSPACE, self::BRANCH, self::PERSON];

    public const FROM_KPI = 'kpi';
    public const FROM_GOALS = 'goals';
    public const FROM_HAND = 'hand';
    public const FROM_TASKS = 'tasks';

    public const WEEK = 'week';
    public const MONTH = 'month';

    public const VIEWS = ['on_track', 'unsure', 'off_track'];
    public const RESULTS = [GoalProgress::REACHED, GoalProgress::MISSED, GoalProgress::DROPPED];

    /**
     * @param \Closure(int): array<string, string> $effective a workspace's settings
     * @param \Closure(): DateTimeImmutable $now UTC now
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $effective,
        private readonly \Closure $now,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * @param array{state?: string, branch_id?: int|null, mine?: bool} $filter
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId, KpiViewer $viewer, array $filter = []): array
    {
        $book = $this->book($tenantId, $viewer);
        $state = ($filter['state'] ?? 'open') === 'closed' ? 'closed' : 'open';
        $out = [];
        foreach ($book->rows as $row) {
            if ((string) $row['state'] !== $state || !$book->visible($row)) {
                continue;
            }
            if (array_key_exists('branch_id', $filter) && $filter['branch_id'] !== null && InventoryDb::int($row['ou_id']) !== $filter['branch_id']) {
                continue;
            }
            if (($filter['mine'] ?? false) && !in_array($viewer->profileId, [InventoryDb::int($row['owner_profile_id']), InventoryDb::int($row['person_profile_id'])], true)) {
                continue;
            }
            $out[] = $book->summary($row);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id, KpiViewer $viewer): array
    {
        $book = $this->book($tenantId, $viewer);
        $row = $book->visibleRow($id);
        $seesProgress = $book->progressVisible($id);
        $kpiVisible = $book->kpiVisible($row);

        $children = [];
        foreach ($book->rows as $child) {
            if (InventoryDb::int($child['parent_id']) === $id && $book->visible($child)) {
                $children[] = $book->summary($child);
            }
        }
        $updates = array_map(fn (array $u): array => $this->entry($u, $kpiVisible), \Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $this->db->all(
            'SELECT u.*, p.display_name AS author_name FROM goal_updates u LEFT JOIN profiles p ON p.id = u.author_profile_id
              WHERE u.tenant_id = :tenant_id AND u.goal_id = :goal_id ORDER BY u.created_at DESC, u.id DESC LIMIT 200',
            [':tenant_id' => $tenantId, ':goal_id' => $id]
        ), $tenantId, ['author_name' => 'author_profile_id']));
        $snapshots = array_map(static fn (array $s): array => [
            'on_date' => substr((string) $s['on_date'], 0, 10),
            'progress' => $seesProgress ? InventoryDb::int($s['progress']) : null,
            'verdict' => (string) $s['verdict'],
        ], array_reverse($this->db->all(
            'SELECT on_date, progress, verdict FROM goal_snapshots WHERE tenant_id = :tenant_id AND goal_id = :goal_id ORDER BY on_date DESC LIMIT 400',
            [':tenant_id' => $tenantId, ':goal_id' => $id]
        )));

        return $book->summary($row) + ['children' => $children, 'updates' => $updates, 'snapshots' => $snapshots];
    }

    /**
     * What a new goal can be made of, for this person: the levels and
     * branches they may make one at, the people, the KPIs whose number they
     * see, and the open goals it could support.
     *
     * @return array<string, mixed>
     */
    public function choices(int $tenantId, KpiViewer $viewer): array
    {
        $book = $this->book($tenantId, $viewer);
        $branches = array_values(array_filter(
            $this->db->all('SELECT id, name FROM organizational_units WHERE tenant_id = :tenant_id ORDER BY name, id', [':tenant_id' => $tenantId]),
            fn (array $b): bool => $this->writesAt($tenantId, $viewer, self::BRANCH, (int) $b['id'], null)
        ));
        $people = array_values(array_filter(
            $this->db->all(
                "SELECT DISTINCT p.id, p.display_name FROM memberships m JOIN profiles p ON p.id = m.profile_id
                  WHERE m.tenant_id = :tenant_id AND m.status = 'active'" . \Whity\Core\Privacy\PrivatePeople::leaveOut('m.profile_id', 'm.tenant_id') . ' ORDER BY p.display_name, p.id',
                [':tenant_id' => $tenantId]
            ),
            fn (array $p): bool => $this->writesAt($tenantId, $viewer, self::PERSON, null, (int) $p['id'])
        ));
        $kpis = [];
        foreach ($book->kpis as $kpi) {
            if ($kpi['archived_at'] === null && KpiView::exists($kpi, $viewer) && KpiView::sees($kpi, $viewer)) {
                $kpis[] = ['id' => (int) $kpi['id'], 'name' => (string) $kpi['name'], 'names' => LocalizedText::decode($kpi['names']), 'unit' => (string) $kpi['unit'], 'currency' => self::nullable($kpi['currency'])];
            }
        }
        $parents = [];
        foreach ($book->rows as $row) {
            if ($row['state'] === 'open' && $book->visible($row)) {
                $parents[] = ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'level' => (string) $row['level']];
            }
        }
        $levels = array_values(array_filter([
            $viewer->manages() ? self::WORKSPACE : null,
            $branches !== [] ? self::BRANCH : null,
            $people !== [] ? self::PERSON : null,
        ]));

        return [
            'levels' => $levels,
            'branches' => array_map(static fn (array $b): array => ['id' => (int) $b['id'], 'name' => (string) $b['name']], $branches),
            'people' => array_map(static fn (array $p): array => ['profile_id' => (int) $p['id'], 'name' => (string) $p['display_name']], $people),
            'kpis' => $kpis,
            'parents' => $parents,
            'today' => $this->today($tenantId),
        ];
    }

    /** Whether this person may make a goal anywhere at all. */
    public function canCreate(KpiViewer $viewer): bool
    {
        return $viewer->manages() || $viewer->may(CorePermissions::GOALS_WRITE);
    }

    // ── changing ─────────────────────────────────────────────────────────

    /**
     * Makes a goal.
     *
     * @param array<string, mixed> $data `title`, `reason`, `level`, `branch_id`, `person_profile_id`,
     *     `owner_profile_id`, `parent_id`, `period_from`, `period_to`, `progress_from`, `kpi_id`,
     *     `start_value`, `target_value`, `check_in_every`
     */
    public function create(int $tenantId, KpiViewer $viewer, array $data): int
    {
        $open = (int) ($this->db->one("SELECT COUNT(*) AS n FROM goals WHERE tenant_id = :tenant_id AND state = 'open'", [':tenant_id' => $tenantId])['n'] ?? 0);
        if ($open >= self::MAX_OPEN) {
            throw new GoalsRejectedException('This workspace has ' . self::MAX_OPEN . ' open goals. Close some that are done first.', 409, ['code' => 'most_goals', 'max' => self::MAX_OPEN]);
        }
        $title = self::text($data['title'] ?? null, 'title', 300, 'Write the goal in one sentence, such as "Ten paying companies by 31 March"');
        $reason = self::text($data['reason'] ?? '', 'reason', 1000);
        $level = self::oneOf($data['level'] ?? self::WORKSPACE, self::LEVELS, 'level', 'Choose whose goal it is: the company\'s, a branch\'s or a person\'s');
        $branch = null;
        $person = null;
        if ($level === self::BRANCH) {
            $branch = $this->branch($tenantId, $data['branch_id'] ?? null);
        } elseif ($level === self::PERSON) {
            $person = $this->member($tenantId, $data['person_profile_id'] ?? null, 'person_profile_id');
        }
        if (!$this->writesAt($tenantId, $viewer, $level, $branch, $person)) {
            throw GoalsRejectedException::forbidden(match ($level) {
                self::WORKSPACE => 'Only someone who manages the goals of the whole company makes one for it',
                self::BRANCH => 'You can make goals for your own branch or team',
                default => 'You can make personal goals for yourself and the people in your branch or team',
            });
        }
        [$from, $to] = self::period($data['period_from'] ?? null, $data['period_to'] ?? null);
        $owner = array_key_exists('owner_profile_id', $data) ? $this->member($tenantId, $data['owner_profile_id'], 'owner_profile_id') : ($person ?? $viewer->profileId);
        $source = self::oneOf($data['progress_from'] ?? null, [self::FROM_KPI, self::FROM_GOALS, self::FROM_HAND, self::FROM_TASKS], 'progress_from', 'Choose how its progress is counted: from a KPI, from the goals below it, or typed by hand');
        if ($source === self::FROM_TASKS) {
            throw GoalsRejectedException::field('progress_from', 'Progress from tasks arrives once Whity reads linked work from Taskaat. Choose a KPI, the goals below it, or typed by hand for now.', code: 'no_tasks_yet');
        }
        $book = $this->book($tenantId, $viewer);
        $parent = $this->parent($book, $data['parent_id'] ?? null, null);
        $kpiId = null;
        $start = null;
        $target = null;
        if ($source === self::FROM_KPI) {
            $kpi = $this->seenKpi($book, $viewer, $data['kpi_id'] ?? null);
            $kpiId = (int) $kpi['id'];
            $target = KpiAmount::parse($data['target_value'] ?? null, (string) $kpi['unit'], self::nullable($kpi['currency']), 'target_value');
            $start = array_key_exists('start_value', $data) && $data['start_value'] !== null && $data['start_value'] !== ''
                ? KpiAmount::parse($data['start_value'], (string) $kpi['unit'], self::nullable($kpi['currency']), 'start_value')
                : ($book->latestAmount($kpiId) ?? 0);
            if ($start === $target) {
                throw GoalsRejectedException::field('target_value', 'The target is where the number starts. Choose where it should get to.', code: 'target_is_start');
            }
        }
        $every = self::oneOf($data['check_in_every'] ?? self::WEEK, [self::WEEK, self::MONTH], 'check_in_every', 'Check-ins are weekly or monthly');

        $stamp = $this->stamp();
        $id = $this->db->insert(
            'INSERT INTO goals (tenant_id, title, reason, level, ou_id, person_profile_id, owner_profile_id, parent_id, period_from, period_to,
                    progress_from, kpi_id, start_amount, target_amount, check_in_every, created_by_profile_id, created_at, updated_at)
             VALUES (:tenant_id, :title, :reason, :level, :ou_id, :person, :owner, :parent, :from, :to,
                    :source, :kpi, :start, :target, :every, :actor, :at, :at2)',
            [
                ':tenant_id' => $tenantId, ':title' => $title, ':reason' => $reason, ':level' => $level, ':ou_id' => $branch, ':person' => $person,
                ':owner' => $owner, ':parent' => $parent, ':from' => $from, ':to' => $to, ':source' => $source, ':kpi' => $kpiId,
                ':start' => $start, ':target' => $target, ':every' => $every, ':actor' => $viewer->profileId, ':at' => $stamp, ':at2' => $stamp,
            ]
        );
        $this->log('goal.created', $tenantId, $id, ['title' => $title, 'level' => $level, 'progress_from' => $source, 'period_from' => $from, 'period_to' => $to]);
        // Snapshots begin on the day a goal is made.
        $this->snapshot($tenantId, [$id]);

        return $id;
    }

    /**
     * Changes a goal. A change of a target or a date is kept in its history,
     * with who made it and from what.
     *
     * @param array<string, mixed> $changes `title`, `reason`, `owner_profile_id`, `parent_id`, `check_in_every`,
     *     `period_from`, `period_to`, `start_value`, `target_value`
     */
    public function update(int $tenantId, int $id, KpiViewer $viewer, array $changes): void
    {
        $book = $this->book($tenantId, $viewer);
        $row = $this->editable($tenantId, $book, $viewer, $id);
        if ($row['state'] !== 'open') {
            throw new GoalsRejectedException('This goal is closed. It stays as it was.', 409, ['code' => 'goal_closed']);
        }
        foreach (['level', 'branch_id', 'person_profile_id', 'progress_from', 'kpi_id'] as $fixed) {
            if (array_key_exists($fixed, $changes)) {
                throw GoalsRejectedException::field($fixed, 'This is fixed when the goal is made. Close this goal and make a new one instead.', code: 'fixed_goal');
            }
        }
        $sets = [];
        $params = [':tenant_id' => $tenantId, ':id' => $id];
        $logged = [];
        $history = [];
        if (array_key_exists('title', $changes)) {
            $sets[] = 'title = :title';
            $params[':title'] = self::text($changes['title'], 'title', 300, 'Write the goal in one sentence');
            $logged['title'] = $params[':title'];
        }
        if (array_key_exists('reason', $changes)) {
            $sets[] = 'reason = :reason';
            $params[':reason'] = self::text($changes['reason'], 'reason', 1000);
            $logged['reason'] = true;
        }
        if (array_key_exists('owner_profile_id', $changes)) {
            $sets[] = 'owner_profile_id = :owner';
            $params[':owner'] = $this->member($tenantId, $changes['owner_profile_id'], 'owner_profile_id');
            $logged['owner_profile_id'] = $params[':owner'];
        }
        if (array_key_exists('parent_id', $changes)) {
            $sets[] = 'parent_id = :parent';
            $params[':parent'] = $this->parent($book, $changes['parent_id'], $id);
            $logged['parent_id'] = $params[':parent'];
        }
        if (array_key_exists('check_in_every', $changes)) {
            $sets[] = 'check_in_every = :every';
            $params[':every'] = self::oneOf($changes['check_in_every'], [self::WEEK, self::MONTH], 'check_in_every', 'Check-ins are weekly or monthly');
            $logged['check_in_every'] = $params[':every'];
        }
        if (array_key_exists('period_from', $changes) || array_key_exists('period_to', $changes)) {
            $oldFrom = substr((string) $row['period_from'], 0, 10);
            $oldTo = substr((string) $row['period_to'], 0, 10);
            [$from, $to] = self::period($changes['period_from'] ?? $oldFrom, $changes['period_to'] ?? $oldTo);
            $sets[] = 'period_from = :from, period_to = :to';
            $params[':from'] = $from;
            $params[':to'] = $to;
            foreach (['period_from' => [$oldFrom, $from], 'period_to' => [$oldTo, $to]] as $field => [$old, $new]) {
                if ($old !== $new) {
                    $history[] = [$field, $old, $new];
                    $logged[$field] = $new;
                }
            }
        }
        foreach (['start_value' => 'start_amount', 'target_value' => 'target_amount'] as $field => $column) {
            if (!array_key_exists($field, $changes)) {
                continue;
            }
            if ($row['progress_from'] !== self::FROM_KPI) {
                throw GoalsRejectedException::field($field, 'Only a goal counted from a KPI has a starting value and a target', code: 'no_target');
            }
            $kpi = $book->kpi(InventoryDb::int($row['kpi_id']));
            if ($kpi === null || !KpiView::sees($kpi, $viewer)) {
                throw GoalsRejectedException::forbidden('Changing a target needs permission to see the KPI\'s number');
            }
            $unit = (string) $kpi['unit'];
            $currency = self::nullable($kpi['currency']);
            $new = KpiAmount::parse($changes[$field], $unit, $currency, $field);
            $old = InventoryDb::int($row[$column]);
            $sets[] = "{$column} = :{$column}";
            $params[":{$column}"] = $new;
            if ($old !== $new) {
                $history[] = [$field, $old === null ? null : KpiAmount::text($old, $unit, $currency), KpiAmount::text($new, $unit, $currency)];
                // Which one moved, never the amount.
                $logged[$field] = true;
            }
        }
        $start = $params[':start_amount'] ?? InventoryDb::int($row['start_amount']);
        if ($row['progress_from'] === self::FROM_KPI && $start === ($params[':target_amount'] ?? InventoryDb::int($row['target_amount']))) {
            throw GoalsRejectedException::field('target_value', 'The target is where the number starts. Choose where it should get to.', code: 'target_is_start');
        }
        if ($sets === []) {
            return;
        }
        $this->db->transaction(function () use ($tenantId, $id, $sets, $params, $history, $viewer): void {
            $stamp = $this->stamp();
            $this->db->run('UPDATE goals SET ' . implode(', ', $sets) . ', updated_at = :at WHERE tenant_id = :tenant_id AND id = :id', $params + [':at' => $stamp]);
            foreach ($history as [$field, $old, $new]) {
                $this->db->insert(
                    "INSERT INTO goal_updates (tenant_id, goal_id, kind, author_profile_id, field, old_value, new_value, created_at)
                     VALUES (:tenant_id, :goal_id, 'change', :actor, :field, :old, :new, :at)",
                    [':tenant_id' => $tenantId, ':goal_id' => $id, ':actor' => $viewer->profileId, ':field' => $field, ':old' => $old, ':new' => $new, ':at' => $stamp]
                );
            }
        });
        if ($logged !== []) {
            $this->log('goal.updated', $tenantId, $id, $logged);
        }
    }

    /**
     * A check-in: what moved, what is in the way, how sure the person is. On a
     * goal typed by hand it also carries the new percentage. The counted
     * verdict at that moment is kept beside the person's own view.
     *
     * @param array<string, mixed> $data `view` (on_track, unsure, off_track), `body`, `progress` (by hand only)
     */
    public function checkIn(int $tenantId, int $id, KpiViewer $viewer, array $data): void
    {
        $book = $this->book($tenantId, $viewer);
        $row = $book->visibleRow($id);
        if (!$this->checksIn($tenantId, $viewer, $row)) {
            throw GoalsRejectedException::forbidden('Only the goal\'s owner or a manager of it checks in');
        }
        if ($row['state'] !== 'open') {
            throw new GoalsRejectedException('This goal is closed. Its numbers no longer change.', 409, ['code' => 'goal_closed']);
        }
        $view = self::oneOf($data['view'] ?? null, self::VIEWS, 'view', 'Say how sure you are: on track, not sure, or off track');
        $body = self::text($data['body'] ?? null, 'body', 1000, 'Write a sentence or two: what moved, and what is in the way');
        $hand = null;
        if (array_key_exists('progress', $data) && $data['progress'] !== null && $data['progress'] !== '') {
            if ($row['progress_from'] !== self::FROM_HAND) {
                throw GoalsRejectedException::field('progress', 'Whity counts this goal\'s progress, so it can\'t be typed', code: 'whity_counts');
            }
            $hand = GoalProgress::typed($data['progress']);
        }
        $this->db->transaction(function () use ($tenantId, $id, $viewer, $view, $body, $hand, $row, $book): void {
            $stamp = $this->stamp();
            if ($hand !== null) {
                $this->db->run(
                    'UPDATE goals SET hand_progress = :hand, hand_by_profile_id = :actor, hand_at = :at, updated_at = :at2 WHERE tenant_id = :tenant_id AND id = :id',
                    [':hand' => $hand, ':actor' => $viewer->profileId, ':at' => $stamp, ':at2' => $stamp, ':tenant_id' => $tenantId, ':id' => $id]
                );
            }
            $verdict = $hand !== null
                ? GoalProgress::verdict($hand, substr((string) $row['period_from'], 0, 10), substr((string) $row['period_to'], 0, 10), $this->today($tenantId))
                : $book->verdict($id);
            $this->db->insert(
                "INSERT INTO goal_updates (tenant_id, goal_id, kind, author_profile_id, person_view, body, hand_progress, counted_verdict, created_at)
                 VALUES (:tenant_id, :goal_id, 'check_in', :actor, :view, :body, :hand, :verdict, :at)",
                [':tenant_id' => $tenantId, ':goal_id' => $id, ':actor' => $viewer->profileId, ':view' => $view, ':body' => $body, ':hand' => $hand, ':verdict' => $verdict, ':at' => $stamp]
            );
        });
        $this->log('goal.checked_in', $tenantId, $id, ['view' => $view]);
    }

    /**
     * Ends a goal as reached, missed or dropped, with what was learned. Its
     * progress and verdict stop changing.
     *
     * @param array<string, mixed> $data `result`, `lesson`
     */
    public function close(int $tenantId, int $id, KpiViewer $viewer, array $data): void
    {
        $book = $this->book($tenantId, $viewer);
        $row = $this->editable($tenantId, $book, $viewer, $id);
        if ($row['state'] !== 'open') {
            throw new GoalsRejectedException('This goal is already closed', 409, ['code' => 'goal_closed']);
        }
        $result = self::oneOf($data['result'] ?? null, self::RESULTS, 'result', 'Choose how it ended: reached, missed or dropped');
        $lesson = self::text($data['lesson'] ?? '', 'lesson', 1000);
        $stamp = $this->stamp();
        $this->db->run(
            "UPDATE goals SET state = 'closed', result = :result, lesson = :lesson, final_progress = :progress, final_verdict = :verdict,
                    closed_by_profile_id = :actor, closed_at = :at, updated_at = :at2
              WHERE tenant_id = :tenant_id AND id = :id AND state = 'open'",
            [':result' => $result, ':lesson' => $lesson, ':progress' => $book->progress($id), ':verdict' => $result, ':actor' => $viewer->profileId, ':at' => $stamp, ':at2' => $stamp, ':tenant_id' => $tenantId, ':id' => $id]
        );
        $this->log('goal.closed', $tenantId, $id, ['result' => $result]);
    }

    // ── for the daily job and Home ───────────────────────────────────────

    /** @return list<int> workspaces with at least one open goal; the one query without a workspace */
    public function tenantsWithOpenGoals(): array
    {
        // @tenant-guard-ignore: finds which workspaces have open goals; the daily job then works on each in its own context
        return array_map(static fn (array $r): int => (int) $r['tenant_id'], $this->db->all("SELECT DISTINCT tenant_id FROM goals WHERE state = 'open' ORDER BY tenant_id"));
    }

    /**
     * Today's snapshot of each open goal (or of the ones named) that has
     * none yet. Counted as someone who sees everything; who may read it back
     * is decided when it is shown.
     *
     * @param list<int>|null $only
     * @return int how many were taken
     */
    public function snapshot(int $tenantId, ?array $only = null): int
    {
        $book = $this->book($tenantId, self::everyone());
        $today = $this->today($tenantId);
        $taken = 0;
        foreach ($book->rows as $row) {
            $id = (int) $row['id'];
            if ($row['state'] !== 'open' || ($only !== null && !in_array($id, $only, true))) {
                continue;
            }
            if ($this->db->one('SELECT 1 AS hit FROM goal_snapshots WHERE tenant_id = :tenant_id AND goal_id = :goal_id AND on_date = :day', [':tenant_id' => $tenantId, ':goal_id' => $id, ':day' => $today]) !== null) {
                continue;
            }
            $this->db->insert(
                'INSERT INTO goal_snapshots (tenant_id, goal_id, on_date, progress, verdict, created_at) VALUES (:tenant_id, :goal_id, :day, :progress, :verdict, :at)',
                [':tenant_id' => $tenantId, ':goal_id' => $id, ':day' => $today, ':progress' => $book->progress($id), ':verdict' => $book->verdict($id), ':at' => $this->stamp()]
            );
            $taken++;
        }

        return $taken;
    }

    /**
     * The open goals whose check-in is due and whose owner has not been
     * reminded since their last one: one quiet reminder (GK.7), then nothing
     * until they check in. Marks them reminded.
     *
     * @return list<array{goal_id: int, profile_id: int, title: string}>
     */
    public function dueReminders(int $tenantId): array
    {
        $today = $this->today($tenantId);
        $due = [];
        foreach ($this->db->all(
            "SELECT g.id, g.title, g.owner_profile_id, g.person_profile_id, g.check_in_every, g.reminded_on, g.created_at, g.period_from, g.period_to,
                    (SELECT MAX(u.created_at) FROM goal_updates u WHERE u.tenant_id = g.tenant_id AND u.goal_id = g.id AND u.kind = 'check_in') AS last_check_in
               FROM goals g WHERE g.tenant_id = :tenant_id AND g.state = 'open'",
            [':tenant_id' => $tenantId]
        ) as $row) {
            $profileId = InventoryDb::int($row['owner_profile_id']) ?? InventoryDb::int($row['person_profile_id']);
            if ($profileId === null || substr((string) $row['period_from'], 0, 10) > $today || substr((string) $row['period_to'], 0, 10) < $today) {
                continue;
            }
            $since = substr((string) ($row['last_check_in'] ?? $row['created_at']), 0, 10);
            $dueOn = (new DateTimeImmutable($since))->modify($row['check_in_every'] === self::MONTH ? '+1 month' : '+7 days')->format('Y-m-d');
            $reminded = is_string($row['reminded_on']) ? substr($row['reminded_on'], 0, 10) : null;
            if ($dueOn > $today || ($reminded !== null && $reminded >= $since)) {
                continue;
            }
            $this->db->run('UPDATE goals SET reminded_on = :day WHERE tenant_id = :tenant_id AND id = :id', [':day' => $today, ':tenant_id' => $tenantId, ':id' => (int) $row['id']]);
            $due[] = ['goal_id' => (int) $row['id'], 'profile_id' => $profileId, 'title' => (string) $row['title']];
        }

        return $due;
    }

    /** The workspace's day now, `Y-m-d`. */
    public function today(int $tenantId): string
    {
        return ($this->now)()->setTimezone(CalendarSettings::fromSettings(($this->effective)($tenantId))->zone)->format('Y-m-d');
    }

    // ── rules ────────────────────────────────────────────────────────────

    /** Whether this person may make or change a goal at this level, branch or person. */
    public function writesAt(int $tenantId, KpiViewer $viewer, string $level, ?int $branch, ?int $person): bool
    {
        if ($viewer->manages()) {
            return true;
        }
        if (!$viewer->may(CorePermissions::GOALS_WRITE)) {
            return false;
        }

        return match ($level) {
            self::BRANCH => $branch !== null && $viewer->reaches($branch),
            self::PERSON => $person !== null && ($person === $viewer->profileId || $this->managesPerson($tenantId, $viewer, $person)),
            default => false,
        };
    }

    /** Someone with `goals:write` who reaches the branch the person works in. */
    public function managesPerson(int $tenantId, KpiViewer $viewer, int $person): bool
    {
        if (!$viewer->may(CorePermissions::GOALS_WRITE)) {
            return false;
        }
        foreach ($this->unitsOf($tenantId, $person) as $ou) {
            if ($viewer->reaches($ou)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> the branches a person works in */
    public function unitsOf(int $tenantId, int $profileId): array
    {
        return array_map(static fn (array $r): int => (int) $r['ou_id'], $this->db->all(
            "SELECT DISTINCT ou_id FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active' AND ou_id IS NOT NULL",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ));
    }

    /** @param array<string, mixed> $row */
    public function edits(int $tenantId, KpiViewer $viewer, array $row): bool
    {
        if ($row['level'] === self::BRANCH && $row['ou_id'] === null) {
            return $viewer->manages();
        }

        return $this->writesAt($tenantId, $viewer, (string) $row['level'], InventoryDb::int($row['ou_id']), InventoryDb::int($row['person_profile_id']));
    }

    /** @param array<string, mixed> $row */
    public function checksIn(int $tenantId, KpiViewer $viewer, array $row): bool
    {
        return in_array($viewer->profileId, [InventoryDb::int($row['owner_profile_id']), InventoryDb::int($row['person_profile_id'])], true)
            || $this->edits($tenantId, $viewer, $row);
    }

    // ── rows ─────────────────────────────────────────────────────────────

    private function book(int $tenantId, KpiViewer $viewer): GoalBook
    {
        $rows = $this->db->all(
            'SELECT g.*, o.name AS ou_name, pp.display_name AS person_name, op.display_name AS owner_name,
                    hp.display_name AS hand_by_name, cp.display_name AS closed_by_name,
                    (SELECT MAX(u.created_at) FROM goal_updates u WHERE u.tenant_id = g.tenant_id AND u.goal_id = g.id AND u.kind = \'check_in\') AS last_check_in_at
               FROM goals g
               LEFT JOIN organizational_units o ON o.id = g.ou_id AND o.tenant_id = g.tenant_id
               LEFT JOIN profiles pp ON pp.id = g.person_profile_id
               LEFT JOIN profiles op ON op.id = g.owner_profile_id
               LEFT JOIN profiles hp ON hp.id = g.hand_by_profile_id
               LEFT JOIN profiles cp ON cp.id = g.closed_by_profile_id
              WHERE g.tenant_id = :tenant_id
              ORDER BY g.period_to, g.id LIMIT 2000',
            [':tenant_id' => $tenantId]
        );
        $rows = \Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $rows, $tenantId, [
            'person_name' => 'person_profile_id',
            'owner_name' => 'owner_profile_id',
            'hand_by_name' => 'hand_by_profile_id',
            'closed_by_name' => 'closed_by_profile_id',
        ]);
        $kpis = [];
        foreach ($this->db->all('SELECT * FROM kpis WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId]) as $kpi) {
            $kpis[(int) $kpi['id']] = $kpi;
        }
        $latest = [];
        $used = array_values(array_unique(array_filter(array_map(static fn (array $r): ?int => InventoryDb::int($r['kpi_id']), $rows))));
        if ($used !== []) {
            foreach ($this->db->all(
                'SELECT kpi_id, amount, period_from FROM kpi_values
                  WHERE tenant_id = :tenant_id AND replaced_at IS NULL AND kpi_id IN (' . implode(', ', array_map('intval', $used)) . ')
                  ORDER BY period_from DESC, id DESC',
                [':tenant_id' => $tenantId]
            ) as $v) {
                $latest[(int) $v['kpi_id']] ??= (int) $v['amount'];
            }
        }

        return new GoalBook(
            $rows,
            $kpis,
            $latest,
            $viewer,
            $this->today($tenantId),
            fn (array $row): bool => $this->sees($tenantId, $viewer, $row),
            fn (array $row): bool => $this->edits($tenantId, $viewer, $row),
            fn (array $row): bool => $this->checksIn($tenantId, $viewer, $row),
        );
    }

    /** @param array<string, mixed> $row */
    private function sees(int $tenantId, KpiViewer $viewer, array $row): bool
    {
        if ($viewer->manages()) {
            return true;
        }
        if (!$viewer->may(CorePermissions::GOALS_READ)) {
            return false;
        }

        return match ((string) $row['level']) {
            self::BRANCH => ($ou = InventoryDb::int($row['ou_id'])) !== null && $viewer->reaches($ou),
            self::PERSON => in_array($viewer->profileId, [InventoryDb::int($row['person_profile_id']), InventoryDb::int($row['owner_profile_id'])], true)
                || (($person = InventoryDb::int($row['person_profile_id'])) !== null && $this->managesPerson($tenantId, $viewer, $person)),
            default => true,
        };
    }

    /** @return array<string, mixed> */
    private function editable(int $tenantId, GoalBook $book, KpiViewer $viewer, int $id): array
    {
        $row = $book->visibleRow($id);
        if (!$this->edits($tenantId, $viewer, $row)) {
            throw GoalsRejectedException::forbidden('Only a manager of this goal changes it');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function seenKpi(GoalBook $book, KpiViewer $viewer, mixed $id): array
    {
        $kpi = is_int($id) ? $book->kpi($id) : null;
        if ($kpi === null || $kpi['archived_at'] !== null || !KpiView::exists($kpi, $viewer)) {
            throw GoalsRejectedException::field('kpi_id', 'Choose a KPI the company watches', code: 'choose_kpi');
        }
        if (!KpiView::sees($kpi, $viewer)) {
            throw GoalsRejectedException::forbidden('A goal from this KPI needs permission to see its number');
        }

        return $kpi;
    }

    /** A goal it may support: one this person sees, open, and not itself or below it. */
    private function parent(GoalBook $book, mixed $id, ?int $self): ?int
    {
        if ($id === null) {
            return null;
        }
        if (!is_int($id) || ($row = $book->row($id)) === null || !$book->visible($row) || $row['state'] !== 'open') {
            throw GoalsRejectedException::field('parent_id', 'Choose an open goal this one supports', code: 'choose_goal');
        }
        if ($self !== null && ($id === $self || $book->isBelow($id, $self))) {
            throw GoalsRejectedException::field('parent_id', 'A goal can\'t support itself or a goal below it', code: 'goal_loop');
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $u
     * @return array<string, mixed>
     */
    private function entry(array $u, bool $kpiVisible): array
    {
        $amount = in_array($u['field'], ['start_value', 'target_value'], true);

        return [
            'id' => (int) $u['id'],
            'kind' => (string) $u['kind'],
            'by' => $u['author_profile_id'] === null ? null : ['profile_id' => (int) $u['author_profile_id'], 'name' => (string) $u['author_name']],
            'at' => KpiView::at($u['created_at']),
            'view' => self::nullable($u['person_view']),
            'body' => (string) $u['body'],
            'progress' => InventoryDb::int($u['hand_progress']),
            'counted_verdict' => self::nullable($u['counted_verdict']),
            'field' => self::nullable($u['field']),
            'old_value' => $amount && !$kpiVisible ? null : self::nullable($u['old_value']),
            'new_value' => $amount && !$kpiVisible ? null : self::nullable($u['new_value']),
        ];
    }

    // ── checking ─────────────────────────────────────────────────────────

    /** @return array{0: string, 1: string} */
    private static function period(mixed $from, mixed $to): array
    {
        if (!is_string($from) || !KpiPeriods::isDay($from)) {
            throw GoalsRejectedException::field('period_from', 'Choose the day it starts', code: 'choose_start');
        }
        if (!is_string($to) || !KpiPeriods::isDay($to)) {
            throw GoalsRejectedException::field('period_to', 'Choose the day it should be reached by', code: 'choose_end');
        }
        if ($to < $from) {
            throw GoalsRejectedException::field('period_to', 'It ends before it starts', code: 'ends_before');
        }
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 3 * 366) {
            throw GoalsRejectedException::field('period_to', 'A goal lasts at most three years. Split a longer one into steps.', code: 'goal_too_long');
        }

        return [$from, $to];
    }

    private function branch(int $tenantId, mixed $id): int
    {
        if (!is_int($id) || $this->db->one('SELECT 1 AS hit FROM organizational_units WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) === null) {
            throw GoalsRejectedException::field('branch_id', 'Choose a branch or team of this company', code: 'choose_branch');
        }

        return $id;
    }

    private function member(int $tenantId, mixed $id, string $field): int
    {
        if (!is_int($id) || $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active'",
            [':tenant_id' => $tenantId, ':profile_id' => $id]
        ) === null) {
            throw GoalsRejectedException::field($field, 'Choose someone who works here', code: 'choose_person');
        }

        return $id;
    }

    private static function text(mixed $value, string $field, int $max, ?string $required = null): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) > $max) {
            $empty = $required !== null && (!is_string($value) || trim($value) === '');
            throw GoalsRejectedException::field($field, $required ?? "{$field} is text of at most {$max} characters", code: $empty ? 'text_empty' : 'text_long', values: $empty ? [] : ['max' => $max]);
        }
        $value = trim($value);
        if ($required !== null && $value === '') {
            throw GoalsRejectedException::field($field, $required, code: 'text_empty');
        }

        return $value;
    }

    /** @param list<string> $allowed */
    private static function oneOf(mixed $value, array $allowed, string $field, string $message): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw GoalsRejectedException::field($field, $message, code: 'choose_one');
        }

        return $value;
    }

    private static function everyone(): KpiViewer
    {
        return new KpiViewer(0, static fn (string $permission): bool => true, static fn (int $ouId): bool => true);
    }

    /** @param array<string, mixed> $metadata never an amount */
    private function log(string $action, int $tenantId, int $id, array $metadata): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId, 'target_type' => 'goal', 'target_id' => $id, 'metadata' => $metadata,
        ]);
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }

    private static function nullable(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
