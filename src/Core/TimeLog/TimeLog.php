<?php

declare(strict_types=1);

namespace Whity\Core\TimeLog;

use Whity\Core\Db\DbBool;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * The time log (WHIT-1466, design section 44 §6, register PQ.10; owner, 2 Dec
 * 2026, Q2: a minimal core time log now).
 *
 * Proposals need real hours twice: the hourly rate divides the business's
 * costs by the BILLABLE hours people logged (section 44 §7), and the
 * calibration loop compares each accepted option's estimate with the hours
 * logged to its code (§8). So people log minutes on a day against a code.
 *
 * - CODES are the workspace's own (`general`: Internal, Sales, Training and
 *   Client work are seeded the first time codes are read) or made for an
 *   accepted proposal option (`proposal_item`, a later phase). A code says
 *   whether its time is billable by default; an entry may differ.
 * - ENTRIES are one person's minutes on a day. A day holds at most 24 hours
 *   per person. A closed code takes no new time. A LOCKED entry (its month
 *   fed an approved hourly rate) can't change or go.
 * - THE TIMER is an entry with `running_since`; starting one stops the
 *   person's running one first. Stopping writes the minutes since it started
 *   (at least one) on the day it started.
 *
 * WHO SEES WHAT: everyone sees and changes their own time. `time:read:all`
 * lets a person read everyone's; nobody changes someone else's entries
 * (an agent logs as a proposal its person accepts).
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class TimeLog
{
    public const KINDS = ['general', 'proposal_item'];
    public const SOURCES = ['manual', 'timer', 'agent', 'plugin'];
    public const MAX_DAY_MINUTES = 1440;

    /** @var list<array{code: string, name: array<string, string>, billable: bool}> */
    public const DEFAULT_CODES = [
        ['code' => 'client', 'name' => ['en' => 'Client work', 'ar' => 'عمل للعملاء'], 'billable' => true],
        ['code' => 'internal', 'name' => ['en' => 'Internal', 'ar' => 'عمل داخلي'], 'billable' => false],
        ['code' => 'sales', 'name' => ['en' => 'Sales', 'ar' => 'مبيعات'], 'billable' => false],
        ['code' => 'training', 'name' => ['en' => 'Training', 'ar' => 'تدريب'], 'billable' => false],
    ];

    private const ENTRY_COLUMNS = 'e.*, c.code AS code_key, c.name AS code_name, c.names AS code_names, p.display_name AS person_name';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now UTC now; the clock by default
     * @param (\Closure(int): \DateTimeZone)|null $zone a workspace's time zone, for the day a timer starts on when the caller doesn't say; UTC by default
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly ?HookManager $hooks = null,
        ?\Closure $now = null,
        private readonly ?\Closure $zone = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    // ── codes ────────────────────────────────────────────────────────────

    /** Seeds the general codes once per workspace. Safe under concurrency. */
    public function ensureDefaults(int $tenantId): void
    {
        if ($this->db->one('SELECT id FROM time_codes WHERE tenant_id = :tenant_id LIMIT 1', [':tenant_id' => $tenantId]) !== null) {
            return;
        }
        $this->db->transaction(function () use ($tenantId): void {
            if ($this->db->isPostgres()) {
                $this->db->run('SELECT id FROM tenants WHERE id = :tenant_id FOR UPDATE', [':tenant_id' => $tenantId]);
            }
            if ($this->db->one('SELECT id FROM time_codes WHERE tenant_id = :tenant_id LIMIT 1', [':tenant_id' => $tenantId]) !== null) {
                return;
            }
            foreach (self::DEFAULT_CODES as $position => $code) {
                $this->db->insert(
                    'INSERT INTO time_codes (tenant_id, code, name, names, kind, billable, position)
                     VALUES (:tenant_id, :code, :name, :names, \'general\', :billable, :position)',
                    [
                        ':tenant_id' => $tenantId, ':code' => $code['code'], ':name' => $code['name']['en'],
                        ':names' => LocalizedText::encode($code['name']), ':billable' => $code['billable'] ? 1 : 0, ':position' => $position,
                    ]
                );
            }
        });
    }

    /**
     * @param string|null $taskRef only the codes tied to this Taskaat task (WHIT-1677)
     * @return list<array<string, mixed>> open codes in order, and closed ones with `$withClosed`
     */
    public function codes(int $tenantId, bool $withClosed = false, ?string $taskRef = null): array
    {
        $this->ensureDefaults($tenantId);
        $params = [':tenant_id' => $tenantId];
        $task = '';
        if ($taskRef !== null) {
            $task = ' AND taskaat_task_ref = :task';
            $params[':task'] = self::taskRef($taskRef);
        }
        $rows = $this->db->all(
            'SELECT * FROM time_codes WHERE tenant_id = :tenant_id' . $task . ($withClosed ? '' : ' AND closed_at IS NULL') . ' ORDER BY position, id',
            $params
        );

        return array_map(static fn (array $r): array => self::presentCode($r), $rows);
    }

    /** @return array<string, mixed> */
    public function code(int $tenantId, int $id): array
    {
        return self::presentCode($this->codeRow($tenantId, $id));
    }

    /**
     * Adds a general code.
     *
     * @param array<string, mixed> $data `code` (a short key), `name` (text or {en, ar}), `billable`, `contact_id`
     * @param array<string, mixed> $meta `kind`, `proposal_item_id`, `taskaat_task_ref`, `owner_plugin`
     * @return array<string, mixed>
     */
    public function createCode(int $tenantId, array $data, ?int $actor, array $meta = []): array
    {
        $this->ensureDefaults($tenantId);
        $key = $data['code'] ?? null;
        if (!is_string($key) || preg_match('/^[a-z0-9][a-z0-9_.-]{0,39}$/', $key) !== 1) {
            throw TimeLogRejectedException::field('code', 'code is a short key of lowercase letters, digits, dots, dashes or underscores');
        }
        $kind = $meta['kind'] ?? 'general';
        if (!in_array($kind, self::KINDS, true)) {
            throw TimeLogRejectedException::field('kind', 'kind is general or proposal_item');
        }
        if ($this->db->one('SELECT id FROM time_codes WHERE tenant_id = :tenant_id AND code = :code', [':tenant_id' => $tenantId, ':code' => $key]) !== null) {
            throw new TimeLogRejectedException('There is already a code ' . $key, 409, ['field' => 'code', 'code' => 'exists']);
        }
        $name = $this->label($data['name'] ?? null);
        $billable = $data['billable'] ?? false;
        if (!is_bool($billable)) {
            throw TimeLogRejectedException::field('billable', 'billable is true or false');
        }
        $contact = $this->contact($tenantId, $data['contact_id'] ?? null);
        $position = (int) ($this->db->one('SELECT COALESCE(MAX(position), -1) + 1 AS n FROM time_codes WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId])['n'] ?? 0);

        $id = $this->db->insert(
            'INSERT INTO time_codes (tenant_id, code, name, names, kind, billable, proposal_item_id, taskaat_task_ref, contact_id, position, created_by_profile_id, owner_plugin)
             VALUES (:tenant_id, :code, :name, :names, :kind, :billable, :item, :task, :contact, :position, :actor, :owner_plugin)',
            [
                ':tenant_id' => $tenantId, ':code' => $key, ':name' => $name['en'] ?? $name['ar'] ?? '', ':names' => LocalizedText::encode($name),
                ':kind' => $kind, ':billable' => $billable ? 1 : 0, ':item' => InventoryDb::int($meta['proposal_item_id'] ?? null),
                ':task' => is_string($meta['taskaat_task_ref'] ?? null) ? $meta['taskaat_task_ref'] : null, ':contact' => $contact,
                ':position' => $position, ':actor' => $actor, ':owner_plugin' => is_string($meta['owner_plugin'] ?? null) ? $meta['owner_plugin'] : null,
            ]
        );

        return $this->code($tenantId, $id);
    }

    /**
     * The code for a Taskaat task (WHIT-1677): the one already tied to the
     * task's ref, or a new general code for it. Anyone who logs time may ask,
     * so a person can time a task without first asking for a code; only the
     * workspace's settings rename or close it afterwards. An open code is
     * preferred over a closed one; a task whose only code is closed gets that
     * closed code back (it takes no new time until it is opened again).
     *
     * @param array<string, mixed> $data `taskaat_task_ref` (needed), `name` (text or {en, ar}; the ref when left out), `billable`
     * @return array{code: array<string, mixed>, created: bool}
     */
    public function codeForTask(int $tenantId, array $data, ?int $actor): array
    {
        $ref = self::taskRef($data['taskaat_task_ref'] ?? null);
        $found = $this->taskCode($tenantId, $ref);
        if ($found !== null) {
            return ['code' => $found, 'created' => false];
        }
        $key = self::taskCodeKey($ref);
        $create = [
            'code' => $key,
            'name' => $data['name'] ?? $ref,
            'billable' => $data['billable'] ?? false,
        ];
        try {
            return ['code' => $this->createCode($tenantId, $create, $actor, ['taskaat_task_ref' => $ref]), 'created' => true];
        } catch (TimeLogRejectedException $e) {
            if ($e->status !== 409) {
                throw $e;
            }
        } catch (\PDOException) {
            // Two people asked at once and the other insert won the unique key.
        }
        $found = $this->taskCode($tenantId, $ref);
        if ($found !== null) {
            return ['code' => $found, 'created' => false];
        }
        // The key is taken by a code that isn't this task's: make it unique to the ref.
        $create['code'] = substr($key, 0, 31) . '-' . substr(hash('sha256', $ref), 0, 8);

        return ['code' => $this->createCode($tenantId, $create, $actor, ['taskaat_task_ref' => $ref]), 'created' => true];
    }

    /** @return array<string, mixed>|null the task's open code, or its newest closed one */
    private function taskCode(int $tenantId, string $ref): ?array
    {
        $row = $this->db->one(
            'SELECT * FROM time_codes WHERE tenant_id = :tenant_id AND taskaat_task_ref = :task
              ORDER BY CASE WHEN closed_at IS NULL THEN 0 ELSE 1 END, id DESC LIMIT 1',
            [':tenant_id' => $tenantId, ':task' => $ref]
        );

        return $row === null ? null : self::presentCode($row);
    }

    /** A Taskaat task ref, such as `WHIT-1677`: up to 128 letters, digits, dots, dashes, underscores, colons or slashes. */
    public static function taskRef(mixed $value): string
    {
        if (!is_string($value) || preg_match('#^[A-Za-z0-9][A-Za-z0-9_.:/-]{0,127}$#', $value) !== 1) {
            throw TimeLogRejectedException::field('taskaat_task_ref', 'taskaat_task_ref is a task reference, such as ABC-12');
        }

        return $value;
    }

    /** `task-` and the ref in lowercase, kept to a code's 40 characters. */
    private static function taskCodeKey(string $ref): string
    {
        $clean = trim((string) preg_replace('/[^a-z0-9_.-]+/', '-', strtolower($ref)), '-');
        $key = 'task-' . $clean;
        if ($clean === '' || strlen($key) > 40) {
            $key = 'task-' . substr($clean, 0, 26) . '-' . substr(hash('sha256', $ref), 0, 8);
        }

        return $key;
    }

    /**
     * Renames a code, changes whether it is billable, or closes and reopens it.
     *
     * @param array<string, mixed> $changes `name`, `billable`, `closed`
     * @return array<string, mixed>
     */
    public function updateCode(int $tenantId, int $id, array $changes): array
    {
        $row = $this->codeRow($tenantId, $id);
        $sets = [];
        $params = [':tenant_id' => $tenantId, ':id' => $id];
        if (array_key_exists('name', $changes)) {
            $name = $this->label($changes['name']);
            $sets[] = 'name = :name, names = :names';
            $params[':name'] = $name['en'] ?? $name['ar'] ?? '';
            $params[':names'] = LocalizedText::encode($name);
        }
        if (array_key_exists('billable', $changes)) {
            if (!is_bool($changes['billable'])) {
                throw TimeLogRejectedException::field('billable', 'billable is true or false');
            }
            $sets[] = 'billable = :billable';
            $params[':billable'] = $changes['billable'] ? 1 : 0;
        }
        if (array_key_exists('closed', $changes)) {
            if (!is_bool($changes['closed'])) {
                throw TimeLogRejectedException::field('closed', 'closed is true or false');
            }
            $sets[] = 'closed_at = :closed_at';
            $params[':closed_at'] = $changes['closed'] ? ($row['closed_at'] ?? $this->stamp()) : null;
        }
        if ($sets === []) {
            return self::presentCode($row);
        }
        $this->db->run(
            'UPDATE time_codes SET ' . implode(', ', $sets) . ', updated_at = :updated_at WHERE tenant_id = :tenant_id AND id = :id',
            $params + [':updated_at' => $this->stamp()]
        );

        return $this->code($tenantId, $id);
    }

    // ── entries ──────────────────────────────────────────────────────────

    /**
     * Entries between two days (inclusive), newest day first. Without
     * `$canSeeAll` only the viewer's own; asking for someone else's refuses.
     *
     * With `taskaat_task_ref` (WHIT-1677) only time against that task's codes,
     * and then the days are optional: left out, all of the task's time.
     *
     * @param array<string, mixed> $filter `from`, `to` (YYYY-MM-DD, needed unless `taskaat_task_ref`), `profile_id`, `time_code_id`, `billable`, `taskaat_task_ref`
     * @return array{data: list<array<string, mixed>>, total_minutes: int, billable_minutes: int}
     */
    public function entries(int $tenantId, int $viewer, bool $canSeeAll, array $filter): array
    {
        $where = [];
        $params = [':tenant_id' => $tenantId];
        $taskRef = isset($filter['taskaat_task_ref']) ? self::taskRef($filter['taskaat_task_ref']) : null;
        if ($taskRef === null || isset($filter['from']) || isset($filter['to'])) {
            [$from, $to] = $this->range($filter);
            $where = ['e.work_date >= :from', 'e.work_date <= :to'];
            $params += [':from' => $from, ':to' => $to];
        }
        if ($taskRef !== null) {
            $where[] = 'c.taskaat_task_ref = :task';
            $params[':task'] = $taskRef;
        }
        $person = $filter['profile_id'] ?? null;
        if ($person === 'all') {
            if (!$canSeeAll) {
                throw TimeLogRejectedException::forbidden();
            }
        } else {
            $person = $person === null || $person === 'me' ? $viewer : $person;
            if (!is_int($person)) {
                throw TimeLogRejectedException::field('profile_id', 'profile_id is me, all or a person\'s id');
            }
            if ($person !== $viewer && !$canSeeAll) {
                throw TimeLogRejectedException::forbidden();
            }
            $where[] = 'e.profile_id = :person';
            $params[':person'] = $person;
        }
        if (is_int($filter['time_code_id'] ?? null)) {
            $where[] = 'e.time_code_id = :code';
            $params[':code'] = $filter['time_code_id'];
        }
        if (is_bool($filter['billable'] ?? null)) {
            $where[] = 'e.billable = :billable';
            $params[':billable'] = $filter['billable'] ? 1 : 0;
        }
        $rows = $this->db->all(
            'SELECT ' . self::ENTRY_COLUMNS . ' FROM time_entries e
               JOIN time_codes c ON c.id = e.time_code_id AND c.tenant_id = e.tenant_id
               LEFT JOIN profiles p ON p.id = e.profile_id
              WHERE e.tenant_id = :tenant_id AND ' . implode(' AND ', $where) . '
              ORDER BY e.work_date DESC, e.id DESC
              LIMIT 2000',
            $params
        );
        $rows = \Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $rows, $tenantId, ['person_name' => 'profile_id']);
        $entries = array_map(fn (array $r): array => $this->presentEntry($r), $rows);
        $total = 0;
        $billable = 0;
        foreach ($entries as $entry) {
            $total += $entry['minutes'];
            $billable += $entry['billable'] ? $entry['minutes'] : 0;
        }

        return ['data' => $entries, 'total_minutes' => $total, 'billable_minutes' => $billable];
    }

    /**
     * Minutes per person and per code between two days, for the week grid's
     * totals and, later, the hourly rate's billable hours.
     *
     * @param array<string, mixed> $filter `from`, `to`, `profile_id` (`me`, `all` or an id)
     * @return array{from: string, to: string, total_minutes: int, billable_minutes: int, by_person: list<array<string, mixed>>, by_code: list<array<string, mixed>>}
     */
    public function summary(int $tenantId, int $viewer, bool $canSeeAll, array $filter): array
    {
        [$from, $to] = $this->range($filter, 400);
        $person = $filter['profile_id'] ?? 'me';
        $params = [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to];
        $who = '';
        if ($person !== 'all') {
            $person = $person === 'me' ? $viewer : $person;
            if (!is_int($person)) {
                throw TimeLogRejectedException::field('profile_id', 'profile_id is me, all or a person\'s id');
            }
            if ($person !== $viewer && !$canSeeAll) {
                throw TimeLogRejectedException::forbidden();
            }
            $who = ' AND e.profile_id = :person';
            $params[':person'] = $person;
        } elseif (!$canSeeAll) {
            throw TimeLogRejectedException::forbidden();
        }
        $byPerson = $this->db->all(
            'SELECT e.profile_id, p.display_name AS person_name, SUM(e.minutes) AS minutes,
                    SUM(CASE WHEN e.billable THEN e.minutes ELSE 0 END) AS billable_minutes
               FROM time_entries e LEFT JOIN profiles p ON p.id = e.profile_id
              WHERE e.tenant_id = :tenant_id AND e.work_date >= :from AND e.work_date <= :to' . $who . '
              GROUP BY e.profile_id, p.display_name ORDER BY p.display_name',
            $params
        );
        $byCode = $this->db->all(
            'SELECT c.id, c.code, c.name, c.names, SUM(e.minutes) AS minutes,
                    SUM(CASE WHEN e.billable THEN e.minutes ELSE 0 END) AS billable_minutes
               FROM time_entries e JOIN time_codes c ON c.id = e.time_code_id AND c.tenant_id = e.tenant_id
              WHERE e.tenant_id = :tenant_id AND e.work_date >= :from AND e.work_date <= :to' . $who . '
              GROUP BY c.id, c.code, c.name, c.names, c.position ORDER BY c.position, c.id',
            $params
        );
        $byPerson = \Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $byPerson, $tenantId, ['person_name' => 'profile_id']);
        $total = 0;
        $billable = 0;
        foreach ($byPerson as $row) {
            $total += (int) $row['minutes'];
            $billable += (int) $row['billable_minutes'];
        }

        return [
            'from' => $from,
            'to' => $to,
            'total_minutes' => $total,
            'billable_minutes' => $billable,
            'by_person' => array_map(static fn (array $r): array => [
                'profile_id' => (int) $r['profile_id'],
                'person_name' => is_string($r['person_name']) ? $r['person_name'] : null,
                'minutes' => (int) $r['minutes'],
                'billable_minutes' => (int) $r['billable_minutes'],
            ], $byPerson),
            'by_code' => array_map(static fn (array $r): array => [
                'time_code_id' => (int) $r['id'],
                'code' => (string) $r['code'],
                'name' => (string) $r['name'],
                'names' => LocalizedText::decode($r['names']),
                'minutes' => (int) $r['minutes'],
                'billable_minutes' => (int) $r['billable_minutes'],
            ], $byCode),
        ];
    }

    /** @return array<string, mixed> */
    public function entry(int $tenantId, int $viewer, bool $canSeeAll, int $id): array
    {
        $row = $this->entryRow($tenantId, $id);
        if ((int) $row['profile_id'] !== $viewer && !$canSeeAll) {
            throw TimeLogRejectedException::notFound('Time entry');
        }

        return $this->presentEntry($row);
    }

    /**
     * Logs the person's own time.
     *
     * @param array<string, mixed> $data `work_date`, `minutes`, `time_code_id`, `billable` (the code's when left out), `note`
     * @param array<string, mixed> $meta `source`, `external_ref`, `agent_id`, `on_behalf_of`, `owner_plugin`
     * @return array{entry: array<string, mixed>, repeated: bool}
     */
    public function log(int $tenantId, int $profileId, array $data, array $meta = []): array
    {
        $this->member($tenantId, $profileId);
        $ref = $meta['external_ref'] ?? null;
        if ($ref !== null && (!is_string($ref) || $ref === '' || strlen($ref) > 128)) {
            throw TimeLogRejectedException::field('external_ref', 'external_ref is text of up to 128 characters');
        }
        if (is_string($ref)) {
            $done = $this->db->one(
                'SELECT id, profile_id FROM time_entries WHERE tenant_id = :tenant_id AND external_ref = :ref',
                [':tenant_id' => $tenantId, ':ref' => $ref]
            );
            if ($done !== null) {
                if ((int) $done['profile_id'] !== $profileId) {
                    throw new TimeLogRejectedException('This external_ref is already in use', 409, ['code' => 'external_ref_conflict']);
                }

                return ['entry' => $this->presentEntry($this->entryRow($tenantId, (int) $done['id'])), 'repeated' => true];
            }
        }
        $source = $meta['source'] ?? 'manual';
        if (!in_array($source, self::SOURCES, true)) {
            throw TimeLogRejectedException::field('source', 'source is manual, timer, agent or plugin');
        }
        $date = $this->date($data['work_date'] ?? null, 'work_date');
        $minutes = $this->minutes($data['minutes'] ?? null);
        $code = $this->openCode($tenantId, $data['time_code_id'] ?? null);
        $billable = $data['billable'] ?? null;
        if ($billable !== null && !is_bool($billable)) {
            throw TimeLogRejectedException::field('billable', 'billable is true or false');
        }
        $note = $this->note($data['note'] ?? '');

        $id = $this->db->transaction(function () use ($tenantId, $profileId, $date, $minutes, $code, $billable, $note, $source, $ref, $meta): int {
            $this->lockPerson($profileId);
            $this->dayFits($tenantId, $profileId, $date, $minutes, null);

            return $this->db->insert(
                'INSERT INTO time_entries (tenant_id, profile_id, work_date, minutes, time_code_id, billable, note, source,
                        created_by_profile_id, agent_id, on_behalf_of_profile_id, external_ref, owner_plugin)
                 VALUES (:tenant_id, :profile_id, :work_date, :minutes, :code, :billable, :note, :source,
                        :actor, :agent_id, :on_behalf_of, :ref, :owner_plugin)',
                [
                    ':tenant_id' => $tenantId, ':profile_id' => $profileId, ':work_date' => $date, ':minutes' => $minutes,
                    ':code' => (int) $code['id'], ':billable' => ($billable ?? DbBool::of($code['billable'])) ? 1 : 0, ':note' => $note,
                    ':source' => $source, ':actor' => $profileId, ':agent_id' => InventoryDb::int($meta['agent_id'] ?? null),
                    ':on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null), ':ref' => $ref,
                    ':owner_plugin' => is_string($meta['owner_plugin'] ?? null) ? $meta['owner_plugin'] : null,
                ]
            );
        });
        $entry = $this->presentEntry($this->entryRow($tenantId, $id));
        $this->event($tenantId, $entry, $profileId);

        return ['entry' => $entry, 'repeated' => false];
    }

    /**
     * Changes one of the person's own entries.
     *
     * @param array<string, mixed> $changes `work_date`, `minutes`, `time_code_id`, `billable`, `note`
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $profileId, int $id, array $changes): array
    {
        $row = $this->ownEntry($tenantId, $profileId, $id);
        if ($row['running_since'] !== null) {
            throw new TimeLogRejectedException('Stop the timer before changing this entry', 409, ['code' => 'running']);
        }
        $date = array_key_exists('work_date', $changes) ? $this->date($changes['work_date'], 'work_date') : (string) $row['work_date'];
        $minutes = array_key_exists('minutes', $changes) ? $this->minutes($changes['minutes']) : (int) $row['minutes'];
        $codeId = (int) $row['time_code_id'];
        $billable = DbBool::of($row['billable']);
        if (array_key_exists('time_code_id', $changes) && $changes['time_code_id'] !== $codeId) {
            $code = $this->openCode($tenantId, $changes['time_code_id']);
            $codeId = (int) $code['id'];
            $billable = DbBool::of($code['billable']);
        }
        if (array_key_exists('billable', $changes)) {
            if (!is_bool($changes['billable'])) {
                throw TimeLogRejectedException::field('billable', 'billable is true or false');
            }
            $billable = $changes['billable'];
        }
        $note = array_key_exists('note', $changes) ? $this->note($changes['note']) : (string) $row['note'];

        $this->db->transaction(function () use ($tenantId, $profileId, $id, $date, $minutes, $codeId, $billable, $note): void {
            $this->lockPerson($profileId);
            $this->dayFits($tenantId, $profileId, $date, $minutes, $id);
            $updated = $this->db->run(
                'UPDATE time_entries SET work_date = :work_date, minutes = :minutes, time_code_id = :code, billable = :billable, note = :note, updated_at = :updated_at
                  WHERE tenant_id = :tenant_id AND id = :id AND profile_id = :profile_id AND locked_at IS NULL',
                [
                    ':work_date' => $date, ':minutes' => $minutes, ':code' => $codeId, ':billable' => $billable ? 1 : 0, ':note' => $note,
                    ':updated_at' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id, ':profile_id' => $profileId,
                ]
            );
            if ($updated->rowCount() !== 1) {
                throw new TimeLogRejectedException('This entry is locked and can no longer be changed', 409, ['code' => 'locked']);
            }
        });

        return $this->presentEntry($this->entryRow($tenantId, $id));
    }

    public function delete(int $tenantId, int $profileId, int $id): void
    {
        $this->ownEntry($tenantId, $profileId, $id);
        $deleted = $this->db->run(
            'DELETE FROM time_entries WHERE tenant_id = :tenant_id AND id = :id AND profile_id = :profile_id AND locked_at IS NULL',
            [':tenant_id' => $tenantId, ':id' => $id, ':profile_id' => $profileId]
        );
        if ($deleted->rowCount() !== 1) {
            throw new TimeLogRejectedException('This entry is locked and can no longer be removed', 409, ['code' => 'locked']);
        }
    }

    // ── the timer ────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null the person's running entry */
    public function running(int $tenantId, int $profileId): ?array
    {
        $row = $this->db->one(
            'SELECT ' . self::ENTRY_COLUMNS . ' FROM time_entries e
               JOIN time_codes c ON c.id = e.time_code_id AND c.tenant_id = e.tenant_id
               LEFT JOIN profiles p ON p.id = e.profile_id
              WHERE e.tenant_id = :tenant_id AND e.profile_id = :profile_id AND e.running_since IS NOT NULL',
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        );

        return $row === null ? null : $this->presentEntry($row);
    }

    /**
     * Starts a timer on a code, stopping the person's running one first.
     *
     * @param array<string, mixed> $data `time_code_id`, `note`, `work_date` (the person's own today; the workspace's when left out)
     * @return array{entry: array<string, mixed>, stopped: array<string, mixed>|null}
     */
    public function start(int $tenantId, int $profileId, array $data): array
    {
        $this->member($tenantId, $profileId);
        $code = $this->openCode($tenantId, $data['time_code_id'] ?? null);
        $note = $this->note($data['note'] ?? '');
        $day = $this->today($tenantId, $data['work_date'] ?? null);

        [$id, $stopped] = $this->db->transaction(function () use ($tenantId, $profileId, $code, $note, $day): array {
            $this->lockPerson($profileId);
            $stopped = $this->running($tenantId, $profileId) !== null ? $this->stopInsideTx($tenantId, $profileId) : null;
            $now = ($this->now)();
            $id = $this->db->insert(
                'INSERT INTO time_entries (tenant_id, profile_id, work_date, minutes, time_code_id, billable, note, source, running_since, created_by_profile_id)
                 VALUES (:tenant_id, :profile_id, :work_date, 0, :code, :billable, :note, \'timer\', :since, :profile_id2)',
                [
                    ':tenant_id' => $tenantId, ':profile_id' => $profileId, ':work_date' => $day, ':code' => (int) $code['id'],
                    ':billable' => DbBool::of($code['billable']) ? 1 : 0, ':note' => $note, ':since' => $now->format('Y-m-d H:i:s'), ':profile_id2' => $profileId,
                ]
            );

            return [$id, $stopped];
        });

        if ($stopped !== null) {
            $this->event($tenantId, $stopped, $profileId);
        }

        return ['entry' => $this->presentEntry($this->entryRow($tenantId, $id)), 'stopped' => $stopped];
    }

    /**
     * Stops the person's timer, writing the minutes since it started (at
     * least one, at most what is left of that day's 24 hours).
     *
     * @return array<string, mixed> the stopped entry
     */
    public function stop(int $tenantId, int $profileId): array
    {
        $entry = $this->db->transaction(function () use ($tenantId, $profileId): array {
            $this->lockPerson($profileId);

            return $this->stopInsideTx($tenantId, $profileId);
        });
        $this->event($tenantId, $entry, $profileId);

        return $entry;
    }

    /** @return array<string, mixed> */
    private function stopInsideTx(int $tenantId, int $profileId): array
    {
        $running = $this->running($tenantId, $profileId) ?? throw new TimeLogRejectedException('No timer is running', 409, ['code' => 'not_running']);
        if (($running['locked_at'] ?? null) !== null) {
            throw new TimeLogRejectedException('This entry is locked and can no longer be changed', 409, ['code' => 'locked']);
        }
        $since = new \DateTimeImmutable((string) $running['running_since'], new \DateTimeZone('UTC'));
        $minutes = max(1, (int) ceil((($this->now)()->getTimestamp() - $since->getTimestamp()) / 60));
        $id = (int) $running['id'];
        $used = (int) ($this->db->one(
            'SELECT COALESCE(SUM(minutes), 0) AS n FROM time_entries WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND work_date = :work_date AND id <> :id',
            [':tenant_id' => $tenantId, ':profile_id' => $profileId, ':work_date' => $running['work_date'], ':id' => $id]
        )['n'] ?? 0);
        $updated = $this->db->run(
            'UPDATE time_entries SET minutes = :minutes, running_since = NULL, updated_at = :updated_at
              WHERE tenant_id = :tenant_id AND id = :id AND profile_id = :profile_id AND running_since IS NOT NULL AND locked_at IS NULL',
            [':minutes' => max(0, min($minutes, self::MAX_DAY_MINUTES - $used)), ':updated_at' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id, ':profile_id' => $profileId]
        );
        if ($updated->rowCount() !== 1) {
            throw new TimeLogRejectedException('No timer is running', 409, ['code' => 'not_running']);
        }

        return $this->presentEntry($this->entryRow($tenantId, $id));
    }

    private function lockPerson(int $profileId): void
    {
        if ($this->db->isPostgres()) {
            $this->db->run('SELECT id FROM profiles WHERE id = :id FOR UPDATE', [':id' => $profileId]);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function codeRow(int $tenantId, int $id): array
    {
        return $this->db->one('SELECT * FROM time_codes WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw TimeLogRejectedException::notFound('Time code');
    }

    /** @return array<string, mixed> */
    private function openCode(int $tenantId, mixed $id): array
    {
        if (!is_int($id) || $id <= 0) {
            throw TimeLogRejectedException::field('time_code_id', 'Choose what the time was for', code: 'choose_code');
        }
        $row = $this->db->one('SELECT * FROM time_codes WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        if ($row === null) {
            throw TimeLogRejectedException::field('time_code_id', 'Choose what the time was for', code: 'choose_code');
        }
        if ($row['closed_at'] !== null) {
            throw TimeLogRejectedException::field('time_code_id', 'This code is closed and takes no new time', 409, code: 'code_closed');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function entryRow(int $tenantId, int $id): array
    {
        return $this->db->one(
            'SELECT ' . self::ENTRY_COLUMNS . ' FROM time_entries e
               JOIN time_codes c ON c.id = e.time_code_id AND c.tenant_id = e.tenant_id
               LEFT JOIN profiles p ON p.id = e.profile_id
              WHERE e.tenant_id = :tenant_id AND e.id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw TimeLogRejectedException::notFound('Time entry');
    }

    /** @return array<string, mixed> an entry that is the person's own and not locked */
    private function ownEntry(int $tenantId, int $profileId, int $id): array
    {
        $row = $this->entryRow($tenantId, $id);
        if ((int) $row['profile_id'] !== $profileId) {
            throw TimeLogRejectedException::notFound('Time entry');
        }
        if ($row['locked_at'] !== null) {
            throw new TimeLogRejectedException('This time fed an approved hourly rate and can\'t change', 409, ['code' => 'locked']);
        }

        return $row;
    }

    private function dayFits(int $tenantId, int $profileId, string $date, int $minutes, ?int $exceptId): void
    {
        $used = (int) ($this->db->one(
            'SELECT COALESCE(SUM(minutes), 0) AS n FROM time_entries
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND work_date = :work_date AND id <> :except',
            [':tenant_id' => $tenantId, ':profile_id' => $profileId, ':work_date' => $date, ':except' => $exceptId ?? 0]
        )['n'] ?? 0);
        if ($used + $minutes > self::MAX_DAY_MINUTES) {
            throw TimeLogRejectedException::field('minutes', 'A day holds at most 24 hours; ' . intdiv($used, 60) . 'h ' . ($used % 60) . 'm are logged already', code: 'day_full', values: ['hours' => intdiv($used, 60), 'minutes' => $used % 60]);
        }
    }

    private function member(int $tenantId, int $profileId): void
    {
        if ($this->db->one(
            "SELECT 1 AS ok FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active' AND kind <> 'customer' LIMIT 1",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) === null) {
            throw TimeLogRejectedException::forbidden('Only people working in this workspace log time here');
        }
    }

    private function contact(int $tenantId, mixed $id): ?int
    {
        if ($id === null) {
            return null;
        }
        if (!is_int($id) || $this->db->one('SELECT id FROM contacts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) === null) {
            throw TimeLogRejectedException::field('contact_id', 'Choose a contact in this workspace', code: 'choose_contact');
        }

        return $id;
    }

    /** @return array<string, string> */
    private function label(mixed $raw): array
    {
        try {
            $label = LocalizedText::label($raw, 'name');
        } catch (LocalizedTextRejected $e) {
            throw TimeLogRejectedException::field('name', $e->getMessage());
        }
        foreach ($label as $text) {
            if (mb_strlen($text) > 200) {
                throw TimeLogRejectedException::field('name', 'name is at most 200 characters');
            }
        }

        return $label;
    }

    private function date(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw TimeLogRejectedException::field($field, $field . ' is a day, YYYY-MM-DD', code: 'choose_day');
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $value) {
            throw TimeLogRejectedException::field($field, $field . ' is a day, YYYY-MM-DD', code: 'choose_day');
        }
        // Time zones put "today" up to a day ahead of UTC; nothing further.
        if ($day > ($this->now)()->setTime(0, 0)->modify('+1 day')) {
            throw TimeLogRejectedException::field($field, 'Time can\'t be logged for a day that hasn\'t come yet', code: 'day_ahead');
        }

        return $value;
    }

    /** The day a timer belongs to: the one the person is in, which is at most a day from UTC's. */
    private function today(int $tenantId, mixed $given): string
    {
        $now = ($this->now)();
        if ($given === null) {
            return $now->setTimezone($this->zone === null ? new \DateTimeZone('UTC') : ($this->zone)($tenantId))->format('Y-m-d');
        }
        $day = $this->date($given, 'work_date');
        if ($day < $now->modify('-1 day')->format('Y-m-d')) {
            throw TimeLogRejectedException::field('work_date', 'A timer starts today; log earlier time by hand', code: 'timer_today');
        }

        return $day;
    }

    private function minutes(mixed $value): int
    {
        if (!is_int($value) || $value < 1 || $value > self::MAX_DAY_MINUTES) {
            throw TimeLogRejectedException::field('minutes', 'minutes is a whole number from 1 to 1440', code: 'minutes_range');
        }

        return $value;
    }

    private function note(mixed $value): string
    {
        if (!is_string($value) || mb_strlen($value) > 1000) {
            throw TimeLogRejectedException::field('note', 'note is text of up to 1,000 characters', code: 'text_long', values: ['max' => 1000]);
        }

        return trim($value);
    }

    /**
     * @param array<string, mixed> $filter
     * @return array{0: string, 1: string}
     */
    private function range(array $filter, int $maxDays = 93): array
    {
        $from = $filter['from'] ?? null;
        $to = $filter['to'] ?? null;
        foreach (['from' => $from, 'to' => $to] as $field => $value) {
            if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || \DateTimeImmutable::createFromFormat('!Y-m-d', $value) === false) {
                throw TimeLogRejectedException::field($field, $field . ' is a day, YYYY-MM-DD', code: 'choose_day');
            }
        }
        /** @var string $from */
        /** @var string $to */
        if ($from > $to) {
            throw TimeLogRejectedException::field('to', 'to is on or after from');
        }
        $days = (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days;
        if ($days > $maxDays) {
            throw TimeLogRejectedException::field('to', 'Ask for at most ' . $maxDays . ' days at a time');
        }

        return [$from, $to];
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $entry */
    private function event(int $tenantId, array $entry, int $actor): void
    {
        $payload = [
            'tenant_id' => $tenantId, 'entry_id' => $entry['id'], 'profile_id' => $entry['profile_id'], 'work_date' => $entry['work_date'],
            'minutes' => $entry['minutes'], 'time_code_id' => $entry['time_code_id'], 'billable' => $entry['billable'],
            'source' => $entry['source'], 'acting_profile_id' => $actor,
        ];
        $this->hooks?->dispatch(Events::TIME_ENTRY_LOGGED, $payload);
        try {
            $this->hooks?->dispatchAsync(Events::TIME_ENTRY_LOGGED_ASYNC, $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[time] ' . Events::TIME_ENTRY_LOGGED_ASYNC . ' could not be queued', $e);
        }
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function presentCode(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'code' => (string) $r['code'],
            'name' => (string) $r['name'],
            'names' => LocalizedText::decode($r['names']),
            'kind' => (string) $r['kind'],
            'billable' => DbBool::of($r['billable']),
            'proposal_item_id' => InventoryDb::int($r['proposal_item_id']),
            'taskaat_task_ref' => is_string($r['taskaat_task_ref']) ? $r['taskaat_task_ref'] : null,
            'contact_id' => InventoryDb::int($r['contact_id']),
            'position' => (int) $r['position'],
            'closed_at' => is_string($r['closed_at']) && $r['closed_at'] !== '' ? $r['closed_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function presentEntry(array $r): array
    {
        $running = is_string($r['running_since']) && $r['running_since'] !== '' ? $r['running_since'] : null;
        $minutes = (int) $r['minutes'];
        if ($running !== null) {
            $since = new \DateTimeImmutable($running, new \DateTimeZone('UTC'));
            $minutes = max(0, intdiv(($this->now)()->getTimestamp() - $since->getTimestamp(), 60));
        }

        return [
            'id' => (int) $r['id'],
            'profile_id' => (int) $r['profile_id'],
            'person_name' => is_string($r['person_name'] ?? null) && $r['person_name'] !== '' ? $r['person_name'] : null,
            'work_date' => substr((string) $r['work_date'], 0, 10),
            'minutes' => $minutes,
            'time_code_id' => (int) $r['time_code_id'],
            'code' => (string) ($r['code_key'] ?? ''),
            'code_name' => (string) ($r['code_name'] ?? ''),
            'code_names' => LocalizedText::decode($r['code_names'] ?? null),
            'billable' => DbBool::of($r['billable']),
            'note' => (string) $r['note'],
            'source' => (string) $r['source'],
            'running_since' => $running,
            'locked' => $r['locked_at'] !== null,
            'agent_id' => InventoryDb::int($r['agent_id']),
            'external_ref' => is_string($r['external_ref']) ? $r['external_ref'] : null,
            'created_at' => (string) $r['created_at'],
        ];
    }
}
