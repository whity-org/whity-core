<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\ProposalText;
use Whity\Sdk\Hooks\Events;

/**
 * Activities and the timeline (WHIT-1455, design section 42 §8, register
 * CR.22-CR.23).
 *
 * An activity is a note, a call, an email, a meeting or a task (or a
 * plugin's own kind, `WorkspaceActivityKinds`), on a deal or a contact.
 * It is either done (`occurred_at`) or planned (`due_at` with an assignee);
 * Done marks a planned one done, with its outcome. A deal keeps two
 * projections: `last_activity_at` (the latest done one) and
 * `next_activity_at` (the earliest planned one), so the board and the list
 * show "Quiet for n days" and the next step without reading activities.
 *
 * The timeline merges, newest first and read each time (nothing copied):
 * the stored activities, the deal's moves, and, for readers who may see them,
 * quotes sent and answered, invoices issued and bookings. A contact's
 * timeline includes the deals they are on; a company's also its people's.
 *
 * Mentions and assignments notify the person (in-app); every logged or
 * planned activity fires `crm.activity.logged`.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Activities
{
    public const KINDS = ['note', 'call', 'email', 'meeting', 'task'];
    public const OUTCOMES = ['', 'reached', 'no_answer', 'left_message', 'busy'];
    public const DIRECTIONS = ['', 'in', 'out'];
    public const TIMELINE_LIMIT = 100;
    private const BODY_MAX = 10000;

    /**
     * @param \Closure(int, int, string, array{subject: string, subjectAr: string, body: string, url: string}): void|null $notify tenant, profile, type, message
     * @param \Closure(): \DateTimeImmutable|null $clock
     * @param list<string> $pluginKinds activity kinds plugins declared
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Deals $deals,
        private readonly ?HookManager $hooks = null,
        private readonly ?\Closure $notify = null,
        private readonly ?\Closure $clock = null,
        private array $pluginKinds = [],
    ) {
    }

    /** Kinds plugins add through `WorkspaceActivityKinds`, as `plugin.kind`. */
    public function addKinds(string ...$kinds): void
    {
        foreach ($kinds as $kind) {
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,29}\.[a-z0-9][a-z0-9_-]{0,29}$/', $kind) === 1 && !in_array($kind, $this->pluginKinds, true)) {
                $this->pluginKinds[] = $kind;
            }
        }
    }

    // ── writing ──────────────────────────────────────────────────────────

    /**
     * Logs a done activity, or plans one when `due_at` is given and `done` is
     * not true.
     *
     * @param array<string, mixed> $data `kind`, `deal_id` and/or `contact_id`, or `lead_id`, `subject`, `body`, `outcome`, `direction`, `duration_minutes`, `occurred_at`, `due_at`, `done`, `assignee_profile_id`, `booking_id`, `taskaat_task_ref`, `mentions` (profile ids)
     * @param array<string, mixed> $meta `agent_id`, `on_behalf_of`, `owner_plugin`
     * @return array<string, mixed>
     */
    public function log(int $tenantId, DealViewer $viewer, ?int $actor, array $data, array $meta = []): array
    {
        $kind = $data['kind'] ?? 'note';
        if (!is_string($kind) || (!in_array($kind, self::KINDS, true) && !in_array($kind, $this->pluginKinds, true))) {
            throw CrmRejectedException::field('kind', 'kind is note, call, email, meeting or task');
        }
        [$dealId, $contactId, $leadId] = $this->subject($tenantId, $viewer, $data['deal_id'] ?? null, $data['contact_id'] ?? null, $data['lead_id'] ?? null);
        $fields = $this->fields($tenantId, $data, $kind);
        $due = array_key_exists('due_at', $data) && $data['due_at'] !== null ? self::moment($data['due_at'], 'due_at') : null;
        $planned = $due !== null && ($data['done'] ?? false) !== true;
        $occurred = $planned ? null : (array_key_exists('occurred_at', $data) && $data['occurred_at'] !== null ? self::moment($data['occurred_at'], 'occurred_at') : $this->now());
        $assignee = array_key_exists('assignee_profile_id', $data) && $data['assignee_profile_id'] !== null
            ? $this->member($tenantId, $data['assignee_profile_id'], 'assignee_profile_id')
            : ($planned ? ($actor ?? InventoryDb::int($meta['on_behalf_of'] ?? null)) : null);
        if ($planned && $assignee === null) {
            throw CrmRejectedException::field('assignee_profile_id', 'A planned activity needs someone to do it', code: 'needs_person');
        }
        $mentions = $this->mentions($tenantId, $data['mentions'] ?? []);

        $id = $this->db->transaction(function () use ($tenantId, $actor, $kind, $dealId, $contactId, $leadId, $fields, $due, $occurred, $planned, $assignee, $mentions, $meta): int {
            $id = $this->db->insert(
                'INSERT INTO crm_activities (tenant_id, kind, deal_id, contact_id, lead_id, subject, body, outcome, direction, duration_minutes,
                        occurred_at, due_at, done_at, assignee_profile_id, booking_id, taskaat_task_ref, mentions,
                        created_by_profile_id, agent_id, on_behalf_of_profile_id, owner_plugin)
                 VALUES (:tenant_id, :kind, :deal_id, :contact_id, :lead_id, :subject, :body, :outcome, :direction, :duration,
                        :occurred_at, :due_at, :done_at, :assignee, :booking_id, :task_ref, :mentions,
                        :actor, :agent_id, :on_behalf_of, :owner_plugin)',
                [
                    ':tenant_id' => $tenantId, ':kind' => $kind, ':deal_id' => $dealId, ':contact_id' => $contactId, ':lead_id' => $leadId,
                    ':subject' => $fields['subject'], ':body' => $fields['body'], ':outcome' => $fields['outcome'], ':direction' => $fields['direction'],
                    ':duration' => $fields['duration_minutes'], ':occurred_at' => $occurred, ':due_at' => $due,
                    ':done_at' => $planned ? null : $occurred, ':assignee' => $assignee, ':booking_id' => $fields['booking_id'],
                    ':task_ref' => $fields['taskaat_task_ref'], ':mentions' => (string) json_encode($mentions),
                    ':actor' => $actor, ':agent_id' => InventoryDb::int($meta['agent_id'] ?? null),
                    ':on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null),
                    ':owner_plugin' => is_string($meta['owner_plugin'] ?? null) ? $meta['owner_plugin'] : null,
                ]
            );
            if ($dealId !== null) {
                $this->project($tenantId, $dealId);
            }
            // A call, email or meeting that happened marks a new lead contacted.
            if ($leadId !== null && !$planned && in_array($kind, ['call', 'email', 'meeting'], true)) {
                $this->db->run(
                    "UPDATE crm_leads SET status = 'contacted', updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id AND status = 'new'",
                    [':tenant_id' => $tenantId, ':id' => $leadId]
                );
            }

            return $id;
        });

        $activity = $this->get($tenantId, $id);
        $this->event(Events::CRM_ACTIVITY_LOGGED, $tenantId, $activity, $actor);
        $this->tell($tenantId, $activity, $actor, $mentions, $planned && $assignee !== $actor ? $assignee : null);

        return $activity;
    }

    /**
     * Changes an activity: its text and details, or (for a planned one) its
     * time and assignee. Only its author, or someone who manages deals.
     *
     * @param array<string, mixed> $changes `subject`, `body`, `outcome`, `direction`, `duration_minutes`, `due_at`, `assignee_profile_id`, `mentions`
     * @return array<string, mixed>
     */
    public function update(int $tenantId, DealViewer $viewer, int $id, array $changes, ?int $actor): array
    {
        $row = $this->writable($tenantId, $viewer, $id, $actor);
        $fields = $this->fields($tenantId, $changes + [
            'subject' => $row['subject'], 'body' => $row['body'], 'outcome' => $row['outcome'], 'direction' => $row['direction'],
            'duration_minutes' => $row['duration_minutes'], 'booking_id' => $row['booking_id'], 'taskaat_task_ref' => $row['taskaat_task_ref'],
        ], (string) $row['kind']);
        $due = $row['due_at'];
        if (array_key_exists('due_at', $changes)) {
            if ($row['done_at'] !== null) {
                throw CrmRejectedException::field('due_at', 'This one is done; its time can\'t change', code: 'done_time');
            }
            $due = self::moment($changes['due_at'], 'due_at');
        }
        $assignee = InventoryDb::int($row['assignee_profile_id']);
        $newAssignee = $assignee;
        if (array_key_exists('assignee_profile_id', $changes) && $changes['assignee_profile_id'] !== null) {
            $newAssignee = $this->member($tenantId, $changes['assignee_profile_id'], 'assignee_profile_id');
        }
        $mentions = array_key_exists('mentions', $changes) ? $this->mentions($tenantId, $changes['mentions']) : (array) json_decode((string) $row['mentions'], true);

        $this->db->transaction(function () use ($tenantId, $id, $fields, $due, $newAssignee, $mentions, $row): void {
            $this->db->run(
                'UPDATE crm_activities SET subject = :subject, body = :body, outcome = :outcome, direction = :direction,
                        duration_minutes = :duration, due_at = :due_at, assignee_profile_id = :assignee, mentions = :mentions,
                        edited_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                  WHERE tenant_id = :tenant_id AND id = :id',
                [
                    ':subject' => $fields['subject'], ':body' => $fields['body'], ':outcome' => $fields['outcome'], ':direction' => $fields['direction'],
                    ':duration' => $fields['duration_minutes'], ':due_at' => is_string($due) ? $due : null, ':assignee' => $newAssignee,
                    ':mentions' => (string) json_encode(array_values(array_map('intval', $mentions))), ':tenant_id' => $tenantId, ':id' => $id,
                ]
            );
            if ($row['deal_id'] !== null) {
                $this->project($tenantId, (int) $row['deal_id']);
            }
        });
        $activity = $this->get($tenantId, $id);
        if ($newAssignee !== $assignee && $newAssignee !== null && $newAssignee !== $actor) {
            $this->tell($tenantId, $activity, $actor, [], $newAssignee);
        }

        return $activity;
    }

    /**
     * Marks a planned activity done, with how it went.
     *
     * @param array<string, mixed> $data `outcome`, `body` (added to the text), `duration_minutes`
     * @return array<string, mixed>
     */
    public function complete(int $tenantId, DealViewer $viewer, int $id, array $data, ?int $actor): array
    {
        $row = $this->visible($tenantId, $viewer, $id);
        if ($row['deleted_at'] !== null) {
            throw CrmRejectedException::notFound('Activity');
        }
        if ($row['done_at'] !== null) {
            return $this->get($tenantId, $id);
        }
        $fields = $this->fields($tenantId, [
            'subject' => $row['subject'],
            'body' => trim((string) $row['body'] . (is_string($data['body'] ?? null) && trim($data['body']) !== '' ? "\n\n" . trim($data['body']) : '')),
            'outcome' => $data['outcome'] ?? $row['outcome'],
            'direction' => $row['direction'],
            'duration_minutes' => $data['duration_minutes'] ?? $row['duration_minutes'],
            'booking_id' => $row['booking_id'], 'taskaat_task_ref' => $row['taskaat_task_ref'],
        ], (string) $row['kind']);
        $now = $this->now();
        $this->db->transaction(function () use ($tenantId, $id, $fields, $now, $row): void {
            $this->db->run(
                'UPDATE crm_activities SET done_at = :now, occurred_at = :now2, outcome = :outcome, body = :body, duration_minutes = :duration,
                        updated_at = CURRENT_TIMESTAMP
                  WHERE tenant_id = :tenant_id AND id = :id AND done_at IS NULL',
                [':now' => $now, ':now2' => $now, ':outcome' => $fields['outcome'], ':body' => $fields['body'], ':duration' => $fields['duration_minutes'], ':tenant_id' => $tenantId, ':id' => $id]
            );
            if ($row['deal_id'] !== null) {
                $this->project($tenantId, (int) $row['deal_id']);
            }
        });
        $activity = $this->get($tenantId, $id);
        $this->event(Events::CRM_ACTIVITY_LOGGED, $tenantId, $activity, $actor);

        return $activity;
    }

    /** Deletes an activity softly: the timeline says "Deleted". Its author or a manager. */
    public function delete(int $tenantId, DealViewer $viewer, int $id, ?int $actor): void
    {
        $row = $this->writable($tenantId, $viewer, $id, $actor);
        $this->db->transaction(function () use ($tenantId, $id, $row): void {
            $this->db->run('UPDATE crm_activities SET deleted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
            // Gone from the data feed's Activities, answered as deleted for 90 days (WHIT-1554).
            \Whity\Core\Report\Feed\FeedDeletions::record($this->db->pdo, $tenantId, \Whity\Core\Report\Feed\FeedDeletions::ACTIVITIES, [$id]);
            if ($row['deal_id'] !== null) {
                $this->project($tenantId, (int) $row['deal_id']);
            }
        });
    }

    // ── reading ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        $row = $this->db->one(
            'SELECT a.*, p.display_name AS author_name, s.display_name AS assignee_name, d.title AS deal_title, c.name AS contact_name
               FROM crm_activities a
               LEFT JOIN profiles p ON p.id = a.created_by_profile_id
               LEFT JOIN profiles s ON s.id = a.assignee_profile_id
               LEFT JOIN crm_deals d ON d.tenant_id = a.tenant_id AND d.id = a.deal_id
               LEFT JOIN contacts c ON c.tenant_id = a.tenant_id AND c.id = a.contact_id
              WHERE a.tenant_id = :tenant_id AND a.id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw CrmRejectedException::notFound('Activity');

        return self::present($row);
    }

    /**
     * The timeline of a deal or a contact (a company includes its people):
     * the planned activities (`next`, soonest first) and everything that
     * happened (`items`, newest first).
     *
     * @param 'deal'|'contact'|'lead' $subject
     * @param \Closure(string): bool $can whether the reader holds a permission
     * @param list<string> $only item types to keep (`note`, `call`, `email`, `meeting`, `task`, `stage`, `quote`, `invoice`, `booking`); empty for all
     * @return array{next: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    public function timeline(int $tenantId, DealViewer $viewer, string $subject, int $id, \Closure $can, array $only = [], ?string $before = null, string $invoices = ''): array
    {
        [$dealIds, $contactIds] = $this->scope($tenantId, $viewer, $subject, $id);
        $before = $before === null ? null : self::moment($before, 'before');
        $items = [];
        $next = [];

        // Stored activities: on these deals, or on these contacts, or on the lead.
        [$where, $params] = $subject === 'lead' ? ['a.lead_id = :al', [':al' => $id]] : self::inClause('a', $dealIds, $contactIds);
        if ($where !== '') {
            // A contact's activities can be on a deal the reader doesn't see; the lead itself was checked above.
            [$visible, $visibleParams] = $subject === 'lead' ? ['', []] : $viewer->activityWhere();
            foreach ($this->db->all(
                'SELECT a.*, p.display_name AS author_name, s.display_name AS assignee_name, d.title AS deal_title, c.name AS contact_name
                   FROM crm_activities a
                   LEFT JOIN profiles p ON p.id = a.created_by_profile_id
                   LEFT JOIN profiles s ON s.id = a.assignee_profile_id
                   LEFT JOIN crm_deals d ON d.tenant_id = a.tenant_id AND d.id = a.deal_id
                   LEFT JOIN contacts c ON c.tenant_id = a.tenant_id AND c.id = a.contact_id
                  WHERE a.tenant_id = :tenant_id AND (' . $where . ')' . $visible . '
                  ORDER BY COALESCE(a.occurred_at, a.due_at) DESC, a.id DESC LIMIT 500',
                $params + $visibleParams + [':tenant_id' => $tenantId]
            ) as $row) {
                $activity = self::present($row);
                if ($activity['planned'] && $activity['deleted_at'] === null) {
                    $next[] = $activity;
                    continue;
                }
                $items[] = ['type' => $activity['kind'], 'at' => (string) ($activity['occurred_at'] ?? $activity['created_at']), 'id' => 'activity:' . $activity['id'], 'activity' => $activity];
            }
        }

        // Stage and status changes.
        if ($dealIds !== []) {
            [$in, $inParams] = self::ids('m.deal_id', 'md', $dealIds);
            foreach ($this->db->all(
                'SELECT m.*, d.title AS deal_title, fs.names AS from_names, ts.names AS to_names, pr.display_name AS moved_by_name
                   FROM crm_deal_moves m
                   JOIN crm_deals d ON d.tenant_id = m.tenant_id AND d.id = m.deal_id
                   LEFT JOIN crm_stages fs ON fs.tenant_id = m.tenant_id AND fs.id = m.from_stage_id
                   LEFT JOIN crm_stages ts ON ts.tenant_id = m.tenant_id AND ts.id = m.to_stage_id
                   LEFT JOIN profiles pr ON pr.id = m.moved_by_profile_id
                  WHERE m.tenant_id = :tenant_id AND ' . $in . ' ORDER BY m.moved_at DESC LIMIT 300',
                $inParams + [':tenant_id' => $tenantId]
            ) as $m) {
                $items[] = [
                    'type' => 'stage', 'at' => (string) $m['moved_at'], 'id' => 'move:' . $m['id'],
                    'deal_id' => (int) $m['deal_id'], 'deal_title' => (string) $m['deal_title'],
                    'from_status' => is_string($m['from_status']) ? $m['from_status'] : null, 'to_status' => (string) $m['to_status'],
                    'from_stage_names' => is_string($m['from_names']) ? json_decode($m['from_names'], true) : null,
                    'to_stage_names' => is_string($m['to_names']) ? json_decode($m['to_names'], true) : null,
                    'value_minor' => (int) $m['value_minor'], 'currency' => (string) $m['currency'],
                    'by_name' => is_string($m['moved_by_name']) ? $m['moved_by_name'] : null,
                    'by_profile_id' => InventoryDb::int($m['moved_by_profile_id']),
                ];
            }
        }

        // Quotes, for readers of quotes: on these deals or to these contacts.
        if ($can('quotes:read')) {
            [$where, $params] = self::inClause('q', $dealIds, $contactIds);
            if ($where !== '') {
                foreach ($this->db->all(
                    "SELECT q.id, q.number, q.revision, q.status, q.total_minor, q.currency, q.sent_at, q.decided_at, q.deal_id, p.id AS proposal_id, p.number AS proposal_number, f.names AS phase_names
                       FROM sales_quotes q
                       LEFT JOIN prop_proposals p ON p.tenant_id = q.tenant_id AND p.id = q.proposal_id
                       LEFT JOIN prop_phase_quotes f ON f.tenant_id = q.tenant_id AND f.quote_id = q.id
                      WHERE q.tenant_id = :tenant_id AND ({$where}) AND q.sent_at IS NOT NULL ORDER BY q.sent_at DESC LIMIT 200",
                    $params + [':tenant_id' => $tenantId]
                ) as $q) {
                    $base = ['quote_id' => (int) $q['id'], 'number' => (string) $q['number'], 'revision' => (int) $q['revision'], 'total_minor' => (int) $q['total_minor'], 'currency' => (string) $q['currency'], 'deal_id' => InventoryDb::int($q['deal_id'])]
                        + ($q['proposal_id'] === null ? [] : ['proposal_id' => (int) $q['proposal_id'], 'proposal_number' => (string) $q['proposal_number'], 'phase' => (object) ProposalText::decode($q['phase_names'])]);
                    $items[] = ['type' => 'quote', 'event' => 'sent', 'at' => (string) $q['sent_at'], 'id' => 'quote-sent:' . $q['id']] + $base;
                    if (is_string($q['decided_at']) && in_array($q['status'], ['accepted', 'declined', 'converted'], true)) {
                        $items[] = ['type' => 'quote', 'event' => $q['status'] === 'declined' ? 'declined' : 'accepted', 'at' => $q['decided_at'], 'id' => 'quote-decided:' . $q['id']] + $base;
                    }
                }
            }
        }

        // Invoices issued, for readers of invoices.
        if ($can('invoices:read')) {
            [$where, $params] = self::inClause('i', $dealIds, $contactIds);
            if ($where !== '') {
                foreach ($this->db->all(
                    "SELECT i.id, i.number, i.status, i.total_minor, i.paid_minor, i.currency, i.issue_date, i.deal_id
                       FROM acc_invoices i
                      WHERE i.tenant_id = :tenant_id AND ({$where}) AND i.kind = 'sale' AND i.number IS NOT NULL{$invoices} ORDER BY i.issue_date DESC LIMIT 200",
                    $params + [':tenant_id' => $tenantId]
                ) as $inv) {
                    $items[] = [
                        'type' => 'invoice', 'at' => (string) $inv['issue_date'], 'id' => 'invoice:' . $inv['id'],
                        'invoice_id' => (int) $inv['id'], 'number' => (string) $inv['number'], 'status' => (string) $inv['status'],
                        'total_minor' => (int) $inv['total_minor'], 'paid_minor' => (int) $inv['paid_minor'], 'currency' => (string) $inv['currency'],
                        'deal_id' => InventoryDb::int($inv['deal_id']),
                    ];
                }
            }
        }

        // Bookings, for readers of the calendar: these contacts'.
        if ($can('calendar:read') && $contactIds !== []) {
            [$in, $inParams] = self::ids('b.contact_id', 'bc', $contactIds);
            foreach ($this->db->all(
                'SELECT b.id, b.starts_at, b.status, b.attendance FROM calendar_bookings b
                  WHERE b.tenant_id = :tenant_id AND ' . $in . ' ORDER BY b.starts_at DESC LIMIT 200',
                $inParams + [':tenant_id' => $tenantId]
            ) as $b) {
                $items[] = ['type' => 'booking', 'at' => (string) $b['starts_at'], 'id' => 'booking:' . $b['id'], 'booking_id' => (int) $b['id'], 'status' => (string) $b['status'], 'attendance' => is_string($b['attendance'] ?? null) ? $b['attendance'] : null];
            }
        }

        if ($only !== []) {
            $items = array_values(array_filter($items, static fn (array $i): bool => in_array($i['type'], $only, true)));
        }
        if ($before !== null) {
            $items = array_values(array_filter($items, static fn (array $i): bool => strcmp($i['at'], $before) < 0));
        }
        usort($items, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']) ?: strcmp($b['id'], $a['id']));
        usort($next, static fn (array $a, array $b): int => strcmp((string) $a['due_at'], (string) $b['due_at']));

        return ['next' => $next, 'items' => array_slice($items, 0, self::TIMELINE_LIMIT)];
    }

    /**
     * Planned activities due by now and assigned to a person, for Waiting for you.
     *
     * @return list<array<string, mixed>>
     */
    public function dueFor(int $tenantId, int $profileId, int $limit = 100): array
    {
        return array_map(static fn (array $r): array => self::present($r), $this->db->all(
            'SELECT a.*, NULL AS author_name, NULL AS assignee_name, d.title AS deal_title, c.name AS contact_name
               FROM crm_activities a
               LEFT JOIN crm_deals d ON d.tenant_id = a.tenant_id AND d.id = a.deal_id
               LEFT JOIN contacts c ON c.tenant_id = a.tenant_id AND c.id = a.contact_id
              WHERE a.tenant_id = :tenant_id AND a.assignee_profile_id = :profile_id AND a.done_at IS NULL AND a.deleted_at IS NULL
                AND a.due_at IS NOT NULL AND a.due_at <= :now
              ORDER BY a.due_at, a.id LIMIT :limit',
            [':tenant_id' => $tenantId, ':profile_id' => $profileId, ':now' => $this->now(), ':limit' => max(1, min(500, $limit))]
        ));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** Keeps a deal's last and next activity times true. */
    private function project(int $tenantId, int $dealId): void
    {
        $row = $this->db->one(
            'SELECT MAX(CASE WHEN done_at IS NOT NULL THEN occurred_at END) AS last_at,
                    MIN(CASE WHEN done_at IS NULL THEN due_at END) AS next_at
               FROM crm_activities WHERE tenant_id = :tenant_id AND deal_id = :deal_id AND deleted_at IS NULL',
            [':tenant_id' => $tenantId, ':deal_id' => $dealId]
        );
        $this->db->run(
            'UPDATE crm_deals SET last_activity_at = :last_at, next_activity_at = :next_at WHERE tenant_id = :tenant_id AND id = :id',
            [':last_at' => is_string($row['last_at'] ?? null) ? $row['last_at'] : null, ':next_at' => is_string($row['next_at'] ?? null) ? $row['next_at'] : null, ':tenant_id' => $tenantId, ':id' => $dealId]
        );
    }

    /**
     * The deal and contact an activity belongs to. A deal's activity also
     * names the deal's contact, so the contact's timeline has it. A lead's
     * activity is on the lead alone until it converts.
     *
     * @return array{0: ?int, 1: ?int, 2: ?int}
     */
    private function subject(int $tenantId, DealViewer $viewer, mixed $dealId, mixed $contactId, mixed $leadId = null): array
    {
        if ($leadId !== null) {
            if (!is_int($leadId) || $leadId <= 0) {
                throw CrmRejectedException::field('lead_id', 'lead_id is the id of a lead');
            }
            if ($dealId !== null || $contactId !== null) {
                throw CrmRejectedException::field('lead_id', 'An activity is on a lead, or on a deal or contact, not both');
            }
            $lead = $this->lead($tenantId, $viewer, $leadId);
            if (!in_array($lead['status'], ['new', 'contacted'], true)) {
                throw new CrmRejectedException('This lead is closed; log it on its contact or deal', 409, ['code' => 'closed', 'kind' => 'lead']);
            }

            return [null, null, $leadId];
        }
        $deal = null;
        if ($dealId !== null) {
            if (!is_int($dealId) || $dealId <= 0) {
                throw CrmRejectedException::field('deal_id', 'deal_id is a deal\'s id');
            }
            $deal = $this->deals->get($tenantId, $viewer, $dealId);
        }
        if ($contactId !== null) {
            if (!is_int($contactId) || $contactId <= 0 || $this->db->one(
                'SELECT id FROM contacts WHERE tenant_id = :tenant_id AND id = :id',
                [':tenant_id' => $tenantId, ':id' => $contactId]
            ) === null) {
                throw CrmRejectedException::field('contact_id', 'Choose a contact of this workspace', code: 'choose_contact');
            }
        } elseif ($deal !== null) {
            $contactId = $deal['contact_id'];
        }
        if ($deal === null && $contactId === null) {
            throw CrmRejectedException::field('deal_id', 'Say which deal or contact this is about');
        }

        return [$deal['id'] ?? null, $contactId, null];
    }

    /** @return array<string, mixed> the lead, if this viewer sees it (its owner, unless they see every deal) */
    private function lead(int $tenantId, DealViewer $viewer, int $id): array
    {
        $row = $this->db->one('SELECT id, status, owner_profile_id FROM crm_leads WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL', [':tenant_id' => $tenantId, ':id' => $id]);
        if ($row === null || (!$viewer->seesAll && InventoryDb::int($row['owner_profile_id']) !== $viewer->profileId)) {
            throw CrmRejectedException::notFound('Lead');
        }

        return $row;
    }

    /**
     * The deals and contacts a timeline covers, after checking the reader may
     * see its subject.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private function scope(int $tenantId, DealViewer $viewer, string $subject, int $id): array
    {
        if ($subject === 'lead') {
            $this->lead($tenantId, $viewer, $id);

            return [[], []];
        }
        if ($subject === 'deal') {
            $this->deals->get($tenantId, $viewer, $id);

            return [[$id], []];
        }
        $contact = $this->db->one('SELECT id, kind FROM contacts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw CrmRejectedException::notFound('Contact');
        $contactIds = [$id];
        if ($contact['kind'] === 'company') {
            foreach ($this->db->all('SELECT id FROM contacts WHERE tenant_id = :tenant_id AND company_id = :id', [':tenant_id' => $tenantId, ':id' => $id]) as $p) {
                $contactIds[] = (int) $p['id'];
            }
        }
        [$visible, $params] = $viewer->where();
        [$in, $inParams] = self::ids('d.contact_id', 'dc', $contactIds);
        [$inCompany, $companyParams] = self::ids('d.company_id', 'dco', $contactIds);
        $dealIds = array_map(static fn (array $r): int => (int) $r['id'], $this->db->all(
            'SELECT d.id FROM crm_deals d WHERE d.tenant_id = :tenant_id AND (' . $in . ' OR ' . $inCompany . ')' . $visible,
            $params + $inParams + $companyParams + [':tenant_id' => $tenantId]
        ));

        return [$dealIds, $contactIds];
    }

    /**
     * `alias.deal_id IN (…) OR alias.contact_id IN (…)`, or '' for nothing.
     *
     * @param list<int> $dealIds
     * @param list<int> $contactIds
     * @return array{0: string, 1: array<string, int>}
     */
    private static function inClause(string $alias, array $dealIds, array $contactIds): array
    {
        $parts = [];
        $params = [];
        if ($dealIds !== []) {
            [$sql, $p] = self::ids("{$alias}.deal_id", "{$alias}d", $dealIds);
            $parts[] = $sql;
            $params += $p;
        }
        if ($contactIds !== []) {
            [$sql, $p] = self::ids("{$alias}.contact_id", "{$alias}c", $contactIds);
            $parts[] = $sql;
            $params += $p;
        }

        return [implode(' OR ', $parts), $params];
    }

    /**
     * @param list<int> $ids
     * @return array{0: string, 1: array<string, int>}
     */
    private static function ids(string $column, string $prefix, array $ids): array
    {
        if ($ids === []) {
            return ['1 = 0', []];
        }
        $marks = [];
        $params = [];
        foreach (array_values(array_unique($ids)) as $i => $id) {
            $marks[] = ":{$prefix}{$i}";
            $params[":{$prefix}{$i}"] = $id;
        }

        return [$column . ' IN (' . implode(', ', $marks) . ')', $params];
    }

    /** @return array<string, mixed> the row, if the activity is on something this viewer sees */
    private function visible(int $tenantId, DealViewer $viewer, int $id): array
    {
        [$visible, $params] = $viewer->activityWhere();
        $row = $this->db->one(
            'SELECT a.* FROM crm_activities a LEFT JOIN crm_deals d ON d.tenant_id = a.tenant_id AND d.id = a.deal_id
              WHERE a.tenant_id = :tenant_id AND a.id = :id' . $visible,
            $params + [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw CrmRejectedException::notFound('Activity');
        if ($row['deal_id'] !== null) {
            $this->deals->get($tenantId, $viewer, (int) $row['deal_id']);
        } elseif ($row['lead_id'] !== null && $row['contact_id'] === null) {
            $this->lead($tenantId, $viewer, (int) $row['lead_id']);
        }

        return $row;
    }

    /** @return array<string, mixed> the row, if this person may change it */
    private function writable(int $tenantId, DealViewer $viewer, int $id, ?int $actor): array
    {
        $row = $this->visible($tenantId, $viewer, $id);
        if ($row['deleted_at'] !== null) {
            throw CrmRejectedException::notFound('Activity');
        }
        if (!$viewer->canManage && ($actor === null || InventoryDb::int($row['created_by_profile_id']) !== $actor)) {
            throw CrmRejectedException::forbidden('Only the person who wrote it, or a manager, can change it');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{subject: string, body: string, outcome: string, direction: string, duration_minutes: ?int, booking_id: ?int, taskaat_task_ref: ?string}
     */
    private function fields(int $tenantId, array $data, string $kind): array
    {
        $subject = $data['subject'] ?? '';
        if (!is_string($subject) || mb_strlen($subject) > 200) {
            throw CrmRejectedException::field('subject', 'subject is text of up to 200 characters', code: 'text_long', values: ['max' => 200]);
        }
        $body = $data['body'] ?? '';
        if (!is_string($body) || mb_strlen($body) > self::BODY_MAX) {
            throw CrmRejectedException::field('body', 'body is text of up to ' . self::BODY_MAX . ' characters', code: 'text_long', values: ['max' => self::BODY_MAX]);
        }
        if ($kind === 'note' && trim($body) === '') {
            throw CrmRejectedException::field('body', 'Write the note', code: 'note_empty');
        }
        if ($kind !== 'note' && trim($subject) === '' && trim($body) === '') {
            throw CrmRejectedException::field('subject', 'Say what it is about', code: 'subject_empty');
        }
        $outcome = $data['outcome'] ?? '';
        if (!is_string($outcome) || !in_array($outcome, self::OUTCOMES, true)) {
            throw CrmRejectedException::field('outcome', 'outcome is reached, no_answer, left_message or busy');
        }
        $direction = $data['direction'] ?? '';
        if (!is_string($direction) || !in_array($direction, self::DIRECTIONS, true)) {
            throw CrmRejectedException::field('direction', 'direction is in or out');
        }
        $duration = $data['duration_minutes'] ?? null;
        if ($duration !== null && (!is_numeric($duration) || (int) $duration < 0 || (int) $duration > 1440)) {
            throw CrmRejectedException::field('duration_minutes', 'duration_minutes is 0 to 1440', code: 'duration_range');
        }
        $booking = $data['booking_id'] ?? null;
        if ($booking !== null) {
            if (!is_numeric($booking) || $this->db->one('SELECT id FROM calendar_bookings WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => (int) $booking]) === null) {
                throw CrmRejectedException::field('booking_id', 'booking_id is a booking of this workspace');
            }
        }
        $task = $data['taskaat_task_ref'] ?? null;
        if ($task !== null && (!is_string($task) || $task === '' || strlen($task) > 128)) {
            throw CrmRejectedException::field('taskaat_task_ref', 'taskaat_task_ref is the Taskaat task\'s id');
        }

        return [
            'subject' => trim($subject), 'body' => trim($body), 'outcome' => $outcome, 'direction' => $direction,
            'duration_minutes' => $duration === null ? null : (int) $duration, 'booking_id' => $booking === null ? null : (int) $booking,
            'taskaat_task_ref' => $task,
        ];
    }

    /** @return list<int> */
    private function mentions(int $tenantId, mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > 50) {
            throw CrmRejectedException::field('mentions', 'mentions is a list of people\'s profile ids');
        }
        $out = [];
        foreach ($raw as $id) {
            $out[$this->member($tenantId, $id, 'mentions')] = true;
        }

        return array_keys($out);
    }

    private function member(int $tenantId, mixed $profileId, string $field): int
    {
        if (!is_int($profileId) || $profileId <= 0 || $this->db->one(
            "SELECT 1 AS ok FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active' AND kind <> 'customer' LIMIT 1",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) === null) {
            throw CrmRejectedException::field($field, 'Choose a person in this workspace', code: 'choose_person');
        }

        return $profileId;
    }

    /**
     * In-app notes to the people mentioned and to a new assignee.
     *
     * @param array<string, mixed> $activity
     * @param list<int> $mentions
     */
    private function tell(int $tenantId, array $activity, ?int $actor, array $mentions, ?int $assignee): void
    {
        if ($this->notify === null) {
            return;
        }
        $what = $activity['deal_title'] ?? $activity['contact_name'] ?? '';
        $url = $activity['deal_id'] !== null ? '/sales/deals/' . $activity['deal_id'] : '/contacts/' . $activity['contact_id'];
        $author = $activity['author_name'] ?? '';
        try {
            foreach ($mentions as $profileId) {
                if ($profileId === $actor) {
                    continue;
                }
                ($this->notify)($tenantId, $profileId, 'crm.mention', [
                    'subject' => trim($author . ' mentioned you on ' . $what),
                    'subjectAr' => trim($author . ' أشار إليك في ' . $what),
                    'body' => mb_substr((string) $activity['body'], 0, 200),
                    'url' => $url,
                ]);
            }
            if ($assignee !== null) {
                ($this->notify)($tenantId, $assignee, 'crm.assigned', [
                    'subject' => 'Next step for you: ' . ($activity['subject'] !== '' ? $activity['subject'] : $what),
                    'subjectAr' => 'خطوة تالية لك: ' . ($activity['subject'] !== '' ? $activity['subject'] : $what),
                    'body' => $what,
                    'url' => $url,
                ]);
            }
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[crm] activity notification failed', $e);
        }
    }

    /** @param array<string, mixed> $activity */
    private function event(string $event, int $tenantId, array $activity, ?int $actor): void
    {
        $payload = [
            'tenant_id' => $tenantId, 'activity_id' => $activity['id'], 'kind' => $activity['kind'],
            'deal_id' => $activity['deal_id'], 'contact_id' => $activity['contact_id'], 'planned' => $activity['planned'],
            'due_at' => $activity['due_at'], 'assignee_profile_id' => $activity['assignee_profile_id'], 'acting_profile_id' => $actor,
        ];
        $this->hooks?->dispatch($event, $payload);
        try {
            $this->hooks?->dispatchAsync($event . '.async', $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[crm] ' . $event . '.async could not be queued', $e);
        }
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function present(array $r): array
    {
        $at = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;
        $deleted = $at($r['deleted_at']);

        return [
            'id' => (int) $r['id'],
            'kind' => (string) $r['kind'],
            'deal_id' => InventoryDb::int($r['deal_id']),
            'deal_title' => is_string($r['deal_title'] ?? null) ? $r['deal_title'] : null,
            'contact_id' => InventoryDb::int($r['contact_id']),
            'lead_id' => InventoryDb::int($r['lead_id'] ?? null),
            'contact_name' => is_string($r['contact_name'] ?? null) ? $r['contact_name'] : null,
            'subject' => $deleted === null ? (string) $r['subject'] : '',
            'body' => $deleted === null ? (string) $r['body'] : '',
            'outcome' => (string) $r['outcome'],
            'direction' => (string) $r['direction'],
            'duration_minutes' => InventoryDb::int($r['duration_minutes']),
            'occurred_at' => $at($r['occurred_at']),
            'due_at' => $at($r['due_at']),
            'done_at' => $at($r['done_at']),
            'planned' => $r['done_at'] === null && $r['due_at'] !== null,
            'assignee_profile_id' => InventoryDb::int($r['assignee_profile_id']),
            'assignee_name' => is_string($r['assignee_name'] ?? null) ? $r['assignee_name'] : null,
            'booking_id' => InventoryDb::int($r['booking_id']),
            'taskaat_task_ref' => is_string($r['taskaat_task_ref']) ? $r['taskaat_task_ref'] : null,
            'mentions' => array_values(array_map('intval', (array) json_decode((string) $r['mentions'], true))),
            'created_by_profile_id' => InventoryDb::int($r['created_by_profile_id']),
            'author_name' => is_string($r['author_name'] ?? null) ? $r['author_name'] : null,
            'agent_id' => InventoryDb::int($r['agent_id']),
            'on_behalf_of_profile_id' => InventoryDb::int($r['on_behalf_of_profile_id']),
            'owner_plugin' => is_string($r['owner_plugin']) ? $r['owner_plugin'] : null,
            'edited_at' => $at($r['edited_at']),
            'deleted_at' => $deleted,
            'created_at' => (string) $r['created_at'],
        ];
    }

    private function now(): string
    {
        return ($this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /** A moment as `YYYY-MM-DD HH:MM:SS` in UTC, from ISO 8601 with an offset or a plain UTC time. */
    private static function moment(mixed $value, string $field): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 40) {
            throw CrmRejectedException::field($field, "{$field} is a time such as 2026-12-03T10:00:00+03:00", code: 'choose_time');
        }
        try {
            $d = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw CrmRejectedException::field($field, "{$field} is a time such as 2026-12-03T10:00:00+03:00", code: 'choose_time');
        }

        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
