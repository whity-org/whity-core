<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use PDOException;
use Whity\Core\Db\DbBool;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;

/**
 * Data-access for `document_route_recipients` (#947 item 3) — THE INBOX.
 *
 * #947 says "recipients as the inbox", and this table is not something an inbox
 * is BUILT FROM; it IS the inbox. An open row is an item awaiting somebody, and
 * "awaiting me" — item 5's second derived folder — is one indexed predicate
 * over it.
 *
 * THE ROW HOLDS NO STATE OF ITS OWN
 * ---------------------------------
 * The obvious column, `status VARCHAR`, is exactly what migration 108 refused
 * one table over: a second copy of an answer the trail already gives, free to
 * disagree with it, and the copy is the one screens read.
 *
 * So the row carries two FOREIGN KEYS INTO THE TRAIL instead:
 *
 *   created_by_event_id — the event that put this in your inbox (NOT NULL)
 *   closed_by_event_id  — the event that took it out   (NULL = still open)
 *
 * Their values can only ever be trail row ids, so they cannot say anything the
 * trail does not also say. "Awaiting me" is `closed_by_event_id IS NULL`; the
 * item's status as an inbox renders it is the ACTION of the creating event —
 * read through the pointer, never stored again beside it.
 *
 * The rejected alternative was deriving open-ness with a correlated NOT EXISTS
 * against the trail on every read. Correct, and it is the hottest query in the
 * subsystem — it is the inbox — so it would be a trail scan per page view,
 * forever.
 *
 * WHY THIS ONE IS NOT APPEND-ONLY, AND WHY THAT IS NOT A HOLE
 * ----------------------------------------------------------
 * {@see close()} writes. That is the single mutation in the four routing
 * tables, it sets one column, and the value it sets is a trail row id — so the
 * mutation cannot introduce a claim the trail does not already make.
 *
 * This table is a PROJECTION and is not claimed otherwise. What it holds that
 * the trail cannot re-derive is WHICH PEOPLE a rule actually resolved to and
 * when: rules resolve against the organisation as it stood at that instant, and
 * replaying them later against today's org chart would answer a different
 * question. Everything else about the row is a pointer.
 *
 * FAN-OUT, AND THE PARTIAL UNIQUE INDEX
 * -------------------------------------
 * `parent_recipient_id` links each row to the recipient whose action produced
 * it, so the chains are independent and there is no step-level aggregate
 * anywhere that could hold the fast ones for the slow one.
 *
 * Two chains can legitimately reach the same person at the same step. They
 * should see ONE item, so {@see create()} tolerates the unique violation from
 * migration 112's partial index (`WHERE closed_by_event_id IS NULL`) and treats
 * it as "another chain got here first" — the trail still records both forwards
 * in full, because de-duplicating the inbox is not the same as editing history.
 *
 * The index is partial rather than a plain UNIQUE so that a `returned` document
 * can reappear in the predecessor's inbox as a NEW row: at most one OPEN item
 * per person per step, an unbounded history of closed ones.
 *
 * TENANT-OWNED. Every statement binds a literal `tenant_id` predicate, spelled
 * out in SQL so scripts/ci-tenant-predicate-guard.php can verify it by reading
 * this file.
 */
final class RouteRecipientRepository
{
    /** An item a route step opened (every item before WHIT-919). */
    public const ROLE_STEP = 'step';

    /** The one item a send-back opens for the subject's author (WHIT-919). */
    public const ROLE_AUTHOR = 'author';

    private readonly RouteSubjectRegistry $subjects;

    /**
     * @param ?RouteSubjectRegistry $subjects Who a subject names, for the people a
     *        step leaves out. Without it core's own subjects are used, so no
     *        construction can forget the rule.
     */
    public function __construct(private readonly PDO $db, ?RouteSubjectRegistry $subjects = null)
    {
        if ($subjects === null) {
            $subjects = new RouteSubjectRegistry();
            $subjects->register(new DocumentRouteSubject($db));
            $subjects->register(new FormSubmissionRouteSubject($db));
        }
        $this->subjects = $subjects;
    }

    /**
     * Open one inbox item, or return null when this person already has an open
     * item at this step.
     *
     * The null is not an error and is not silence either: {@see DocumentRouter}
     * counts what was actually opened and the trail event records the
     * distribution, so a de-duplicated recipient is visible as a difference
     * between "resolved" and "delivered" rather than as a missing row nobody
     * can account for.
     *
     * @param array{document_id: ?int, route_id: int, step_id: int, profile_id: int,
     *              ou_id?: ?int, parent_recipient_id?: ?int, created_by_event_id: int,
     *              asked_by_event_id?: ?int, role?: string} $rec
     *
     * @return int|null The new row's id, or null when an open row already existed.
     */
    public function create(int $tenantId, array $rec): ?int
    {
        // Checked first, then let the index be the backstop. The check answers
        // the ordinary case (two chains reaching the same person in two
        // separate requests) without an exception; the catch answers the
        // genuinely concurrent one, where two transactions both pass the check.
        // Doing only the check would be a race; doing only the catch would make
        // an ordinary, expected outcome arrive as an exception on the hot path.
        if ($this->hasOpen($tenantId, $rec['route_id'], $rec['step_id'], $rec['profile_id'])) {
            return null;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO document_route_recipients
                 (tenant_id, document_id, route_id, step_id, profile_id, ou_id,
                  parent_recipient_id, created_by_event_id, asked_by_event_id, role, created_at)
             VALUES (:tenant_id, :document_id, :route_id, :step_id, :profile_id, :ou_id,
                     :parent_recipient_id, :created_by_event_id, :asked_by_event_id, :role, NOW())'
        );

        $useSavepoint = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && $this->db->inTransaction();
        if ($useSavepoint) {
            $this->db->exec('SAVEPOINT whity_route_recipient_create');
        }

        try {
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':document_id' => $rec['document_id'],
                ':route_id' => $rec['route_id'],
                ':step_id' => $rec['step_id'],
                ':profile_id' => $rec['profile_id'],
                ':ou_id' => $rec['ou_id'] ?? null,
                ':parent_recipient_id' => $rec['parent_recipient_id'] ?? null,
                ':created_by_event_id' => $rec['created_by_event_id'],
                // WHIT-2118: the entry that gave them a step nobody could answer.
                ':asked_by_event_id' => $rec['asked_by_event_id'] ?? null,
                // WHIT-919: `author` only for the item a send-back opens.
                ':role' => $rec['role'] ?? self::ROLE_STEP,
            ]);
            if ($useSavepoint) {
                $this->db->exec('RELEASE SAVEPOINT whity_route_recipient_create');
            }
        } catch (PDOException $e) {
            if ($useSavepoint) {
                $this->db->exec('ROLLBACK TO SAVEPOINT whity_route_recipient_create');
                $this->db->exec('RELEASE SAVEPOINT whity_route_recipient_create');
            }
            // SQLSTATE 23505 on PostgreSQL, 23000 on SQLite: unique violation.
            // Only the open-item index can produce one on this statement — every
            // other column is either nullable or a foreign key, whose violation
            // is 23503/23000-with-different-text and would be a real bug worth
            // propagating.
            if (!self::isUniqueViolation($e)) {
                throw $e;
            }

            return null;
        }

        return (int) $this->db->lastInsertId();
    }

    /**
     * Close an inbox item by naming the trail event that closed it.
     *
     * The ONLY mutation in the routing tables, and it sets one column to a trail
     * row id — see the class docblock. Idempotent by predicate: closing an
     * already-closed row matches nothing and reports false, so a retried request
     * cannot rewrite which event closed it.
     *
     * @return bool Whether a row was actually closed.
     */
    public function close(int $tenantId, int $recipientId, int $eventId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE document_route_recipients
                SET closed_by_event_id = :event_id
              WHERE id = :id AND tenant_id = :tenant_id AND closed_by_event_id IS NULL'
        );
        $stmt->execute([':event_id' => $eventId, ':id' => $recipientId, ':tenant_id' => $tenantId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * One recipient row, tenant-scoped.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, tenant_id, document_id, route_id, step_id, profile_id, ou_id,
                    parent_recipient_id, created_by_event_id, closed_by_event_id, role, created_at
               FROM document_route_recipients
              WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? self::normalize($row) : null;
    }

    /**
     * A person's OPEN item on a route, or null when they have none.
     *
     * This is the authorization check for acting: being a recipient IS the
     * authorization (see migration 113), so "may this person forward?" is
     * exactly "do they hold an open row on this route?". Bound to the tenant and
     * the profile, so a guessed route id resolves to null rather than to
     * somebody else's assignment.
     *
     * @return array<string, mixed>|null
     */
    public function findOpenForProfile(int $tenantId, int $routeId, int $profileId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, tenant_id, document_id, route_id, step_id, profile_id, ou_id,
                    parent_recipient_id, created_by_event_id, closed_by_event_id, role, created_at
               FROM document_route_recipients
              WHERE tenant_id = :tenant_id
                AND route_id = :route_id
                AND profile_id = :profile_id
                AND closed_by_event_id IS NULL
              ORDER BY id ASC
              LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':profile_id' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? self::normalize($row) : null;
    }

    /**
     * THE COHORT: the rows one act opened at one step, with how each was closed.
     *
     * #1014's quorum is counted over exactly this set, and the set is identified
     * by `created_by_event_id` — the pointer migration 112 already made NOT NULL.
     * No new column, and, more importantly, no aggregate: two chains that reach
     * the same step each opened their own rows from their own event, so each
     * decides for itself and neither can hold the other up. That is migration
     * 112's semantic 2 preserved rather than traded away for approval.
     *
     * WHY THE COHORT IS FROZEN AND A USER GROUP IS NOT
     * ------------------------------------------------
     * A group (#999/#1003) resolves LIVE and has deliberately no membership
     * table, because a stored list goes stale the moment somebody is hired. So
     * the set a step reached can differ from the set the same rule would answer
     * with a minute later, and a quorum has to say which one it is counting.
     *
     * It counts THESE ROWS. Migration 112 already describes this table as the
     * projection of "which people a rule actually resolved to, and when, which
     * the trail cannot re-derive afterwards", and that is precisely the set a
     * decision was put to. An instructor hired after the step was reached was
     * never asked, has no open item, and cannot answer — counting them would
     * silently RAISE the bar on a decision already under way, under `all` to a
     * height that can never be met. Additions therefore cannot change a running
     * decision at all.
     *
     * DEPARTURES are the one live input, and they are applied by the caller
     * rather than here: {@see DocumentRouter} passes the still-open rows through
     * {@see \Whity\Core\Audience\ActiveMemberFilter}, which is the single
     * definition of "an active member of this tenant" in the codebase. So the
     * bar can only ever FALL, and only by removing people who are no longer able
     * to answer — never by counting a departure as an approval, which is why the
     * closing pointer on their row still records that nobody decided.
     *
     * `closing_action` and `closing_verdict` are read THROUGH `closed_by_event_id`
     * rather than stored beside it. The row holds no state of its own; that is
     * the whole construction this table is built on.
     *
     * @return list<array<string, mixed>>
     */
    public function listCohort(int $tenantId, int $routeId, int $stepId, int $cohortEventId): array
    {
        $stmt = $this->db->prepare(
            "SELECT r.id, r.tenant_id, r.document_id, r.route_id, r.step_id, r.profile_id, r.ou_id,
                    r.parent_recipient_id, r.created_by_event_id, r.closed_by_event_id, r.role, r.created_at,
                    r.asked_by_event_id, ce.action AS closing_action, ce.verdict AS closing_verdict,
                    ce.actor_profile_id AS closing_actor
               FROM document_route_recipients r
               LEFT JOIN document_route_events ce
                 ON ce.id = r.closed_by_event_id AND ce.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id
                AND r.route_id = :route_id
                AND r.step_id = :step_id
                AND r.created_by_event_id = :cohort_event_id
              ORDER BY r.id ASC"
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':step_id' => $stepId,
            ':cohort_event_id' => $cohortEventId,
        ]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn (array $row): array => self::normalize($row) + [
                'asked_by_event_id' => (int) ($row['asked_by_event_id'] ?? 0),
                'closing_actor' => isset($row['closing_actor']) ? (int) $row['closing_actor'] : null,
                'closing_action' => isset($row['closing_action'])
                    ? (string) $row['closing_action']
                    : null,
                'closing_verdict' => isset($row['closing_verdict'])
                    ? (string) $row['closing_verdict']
                    : null,
            ],
            $rows
        );
    }

    /**
     * Close every still-open row in a cohort, naming the event that decided it.
     *
     * Called ONLY when a decision step has resolved — the quorum was met, or
     * meeting it became impossible. Once that is true the remaining items are
     * asking a question that has been answered, and leaving them open would make
     * "awaiting me" list work nobody can usefully do and, worse, let a second
     * approval fire the same edge again and open the next step twice.
     *
     * This is not a hole in anything. It writes `closed_by_event_id`, the single
     * mutable column in the four routing tables (migration 112), and it sets it
     * to a REAL trail row id — so it cannot make a claim the trail does not
     * already make. What the trail then says about those people is exactly
     * right: they appear nowhere as actors, because they did not act.
     *
     * @return int How many rows were closed.
     */
    public function closeOutstandingCohort(
        int $tenantId,
        int $routeId,
        int $stepId,
        int $cohortEventId,
        int $eventId,
    ): int {
        $stmt = $this->db->prepare(
            'UPDATE document_route_recipients
                SET closed_by_event_id = :event_id
              WHERE tenant_id = :tenant_id
                AND route_id = :route_id
                AND step_id = :step_id
                AND created_by_event_id = :cohort_event_id
                AND closed_by_event_id IS NULL'
        );
        $stmt->execute([
            ':event_id' => $eventId,
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':step_id' => $stepId,
            ':cohort_event_id' => $cohortEventId,
        ]);

        return $stmt->rowCount();
    }

    /**
     * The routes of a document that still have an open item (S5).
     *
     * @return list<int>
     */
    public function routesWithOpenItems(int $documentId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT DISTINCT route_id
               FROM document_route_recipients
              WHERE tenant_id = :tenant_id
                AND document_id = :document_id
                AND closed_by_event_id IS NULL
              ORDER BY route_id ASC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':document_id' => $documentId]);

        /** @var list<mixed> $values */
        $values = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_map('intval', $values);
    }

    /**
     * Close every open item on a route, pointing at the trail row that did it.
     *
     * @return int How many rows were closed.
     */
    public function closeOpenOnRoute(int $tenantId, int $routeId, int $eventId): int
    {
        $stmt = $this->db->prepare(
            'UPDATE document_route_recipients
                SET closed_by_event_id = :event_id
              WHERE tenant_id = :tenant_id
                AND route_id = :route_id
                AND closed_by_event_id IS NULL'
        );
        $stmt->execute([':event_id' => $eventId, ':tenant_id' => $tenantId, ':route_id' => $routeId]);
        $closed = $stmt->rowCount();
        // WHIT-1712: nobody holds the step, so nobody is waiting for an opinion on it.
        (new RouteOpinionRepository($this->db))->closeOvertaken($tenantId, $routeId, $eventId);

        return $closed;
    }

    /**
     * How many COHORTS each step of a route has opened (#1140).
     *
     * A cohort is "the rows one act opened", keyed by `created_by_event_id`, so
     * this is a count of distinct opening events per step. One is the ordinary
     * answer. TWO OR MORE MEANS THE STEP SETTLED MORE THAN ONCE — and that is a
     * fact the trail has always held and nothing has ever reported.
     *
     * WHY THIS IS THE RIGHT MEASURE, rather than counting events or arrivals.
     * De-duplication at a step is over OPEN rows only: migration 112's unique
     * index is partial (`WHERE closed_by_event_id IS NULL`), so a second arrival
     * is absorbed into the first cohort *while that cohort is still open* and
     * opens a NEW one once it has closed. Counting cohorts therefore counts
     * settlements exactly, because a second cohort is what a second settlement
     * IS — not a proxy for it.
     *
     * That also makes this the general answer #1140 asks for. #1058 framed
     * double settlement as a property of actor-relative rules; it is really a
     * property of TIMING, reachable for any rule kind whenever the second
     * arrival lands after the first cohort closed — one recipient approving
     * straight into a merge stage while another travels the long way round
     * through a rework loop. No static picture of the graph can show which side
     * of that line a given document will fall on, which is exactly why it has to
     * be read back from what the document actually did.
     *
     * Derived, never stored. A counter beside the trail is a second source of
     * truth that can disagree with it, and the trail is the auditable one.
     *
     * @return array<int, int> step id => distinct cohorts opened there.
     */
    public function cohortCountsByStep(int $routeId, int $tenantId): array
    {
        $statement = $this->db->prepare(
            'SELECT step_id, COUNT(DISTINCT created_by_event_id) AS cohorts
               FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND route_id = :route_id
              GROUP BY step_id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'route_id' => $routeId]);

        $counts = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['step_id']] = (int) $row['cohorts'];
        }

        return $counts;
    }

    /**
     * Every recipient row on a document, oldest first — who a route reached and
     * what became of it.
     *
     * @return list<array<string, mixed>>
     */
    public function listForDocument(int $documentId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.id, r.tenant_id, r.document_id, r.route_id, r.step_id, r.profile_id, r.ou_id,
                    r.parent_recipient_id, r.created_by_event_id, r.closed_by_event_id, r.role, r.created_at,
                    e.withdrawal AS closed_by_withdrawal
               FROM document_route_recipients r
               LEFT JOIN document_route_events e
                 ON e.id = r.closed_by_event_id AND e.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id AND r.document_id = :document_id
              ORDER BY r.id ASC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':document_id' => $documentId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn (array $row): array => self::normalize($row)
                + ['closed_by_withdrawal' => DbBool::of($row['closed_by_withdrawal'] ?? false)],
            $rows
        );
    }

    /**
     * THE INBOX QUERY: a person's items, newest first.
     *
     * Joined to `documents` and to the creating trail event, because an inbox
     * row on its own says nothing a person can read — it is ids. The join is
     * what turns it into "Purchase order 4471, forwarded to you on Tuesday",
     * which is exactly the item shape the #868 `inbox` block declares and #881
     * aggregates. Doing it here rather than in the handler means the inbox and
     * item 5's "awaiting me" folder cannot drift into showing different columns
     * for the same rows.
     *
     * `$openOnly` defaults to the open set because that is what an inbox IS; the
     * closed set is history and is asked for explicitly.
     *
     * @return list<array<string, mixed>>
     */
    public function listForProfile(
        int $tenantId,
        int $profileId,
        bool $openOnly,
        int $limit,
        int $offset,
    ): array {
        // Two literal statements rather than one assembled from fragments: the
        // tenant predicate guard reads this source, and a WHERE clause built by
        // concatenation is one it cannot verify. The duplication is the join
        // list twice and buys a check that actually runs — the same trade
        // {@see \Whity\Core\Document\DocumentRepository::listForTenant()} makes.
        if ($openOnly) {
            $stmt = $this->db->prepare(
                'SELECT r.id, r.tenant_id, r.document_id, r.route_id, r.step_id, r.profile_id, r.ou_id,
                        r.parent_recipient_id, r.created_by_event_id, r.closed_by_event_id, r.role, r.created_at,
                        d.title AS document_title, d.template_name AS document_template_name,
                        COALESCE(d.withdrawn_at, (
                            SELECT fs.withdrawn_at FROM form_submissions fs
                             WHERE fs.tenant_id = :tenant_id AND fs.id = dr.subject_id
                               AND dr.subject_type = :submission_type
                        )) AS document_withdrawn_at,
                        dr.title AS route_title, dr.subject_type AS subject_type, dr.subject_id AS subject_id,
                        e.action AS arrived_by, e.actor_profile_id AS arrived_from,
                        s.decision AS step_decision, s.satisfied_by AS step_satisfied_by,
                        ce.action AS closed_by_action, ce.verdict AS closed_by_verdict,
                        ce.actor_profile_id AS closed_by_profile,
                        sp.id AS sender_profile_id, sp.display_name AS sender_display_name,
                        COALESCE((SELECT cm.contact_email FROM memberships cm
                                   WHERE cm.tenant_id = :tenant_id AND cm.profile_id = e.actor_profile_id AND cm.contact_email IS NOT NULL
                                   ORDER BY cm.id LIMIT 1), spe.email) AS sender_email
                   FROM document_route_recipients r
                   JOIN document_routes dr
                     ON dr.id = r.route_id AND dr.tenant_id = :tenant_id
                   LEFT JOIN documents d
                     ON d.id = r.document_id AND d.tenant_id = :tenant_id
                   JOIN document_route_events e
                     ON e.id = r.created_by_event_id AND e.tenant_id = :tenant_id
                   JOIN document_route_steps s
                     ON s.id = r.step_id AND s.tenant_id = :tenant_id
                   LEFT JOIN document_route_events ce
                     ON ce.id = r.closed_by_event_id AND ce.tenant_id = :tenant_id
                   LEFT JOIN profiles sp
                     ON sp.id = e.actor_profile_id
                    AND EXISTS (SELECT 1 FROM memberships sm WHERE sm.profile_id = e.actor_profile_id AND sm.tenant_id = :tenant_id)
                   LEFT JOIN profile_emails spe
                     ON spe.profile_id = sp.id AND spe.is_primary = true
                  WHERE r.tenant_id = :tenant_id
                    AND r.profile_id = :profile_id
                    AND r.closed_by_event_id IS NULL
                  ORDER BY r.id DESC
                  LIMIT :limit OFFSET :offset'
            );
        } else {
            $stmt = $this->db->prepare(
                'SELECT r.id, r.tenant_id, r.document_id, r.route_id, r.step_id, r.profile_id, r.ou_id,
                        r.parent_recipient_id, r.created_by_event_id, r.closed_by_event_id, r.role, r.created_at,
                        d.title AS document_title, d.template_name AS document_template_name,
                        COALESCE(d.withdrawn_at, (
                            SELECT fs.withdrawn_at FROM form_submissions fs
                             WHERE fs.tenant_id = :tenant_id AND fs.id = dr.subject_id
                               AND dr.subject_type = :submission_type
                        )) AS document_withdrawn_at,
                        dr.title AS route_title, dr.subject_type AS subject_type, dr.subject_id AS subject_id,
                        e.action AS arrived_by, e.actor_profile_id AS arrived_from,
                        s.decision AS step_decision, s.satisfied_by AS step_satisfied_by,
                        ce.action AS closed_by_action, ce.verdict AS closed_by_verdict,
                        ce.actor_profile_id AS closed_by_profile,
                        sp.id AS sender_profile_id, sp.display_name AS sender_display_name,
                        COALESCE((SELECT cm.contact_email FROM memberships cm
                                   WHERE cm.tenant_id = :tenant_id AND cm.profile_id = e.actor_profile_id AND cm.contact_email IS NOT NULL
                                   ORDER BY cm.id LIMIT 1), spe.email) AS sender_email
                   FROM document_route_recipients r
                   JOIN document_routes dr
                     ON dr.id = r.route_id AND dr.tenant_id = :tenant_id
                   LEFT JOIN documents d
                     ON d.id = r.document_id AND d.tenant_id = :tenant_id
                   JOIN document_route_events e
                     ON e.id = r.created_by_event_id AND e.tenant_id = :tenant_id
                   JOIN document_route_steps s
                     ON s.id = r.step_id AND s.tenant_id = :tenant_id
                   LEFT JOIN document_route_events ce
                     ON ce.id = r.closed_by_event_id AND ce.tenant_id = :tenant_id
                   LEFT JOIN profiles sp
                     ON sp.id = e.actor_profile_id
                    AND EXISTS (SELECT 1 FROM memberships sm WHERE sm.profile_id = e.actor_profile_id AND sm.tenant_id = :tenant_id)
                   LEFT JOIN profile_emails spe
                     ON spe.profile_id = sp.id AND spe.is_primary = true
                  WHERE r.tenant_id = :tenant_id
                    AND (r.profile_id = :profile_id
                         -- WHIT-1856: and what they dealt with for somebody who was away.
                         OR (ce.actor_profile_id = :profile_id AND ce.on_behalf_of_profile_id = r.profile_id))
                  ORDER BY r.id DESC
                  LIMIT :limit OFFSET :offset'
            );
        }

        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':profile_id', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->bindValue(':submission_type', 'form_submission');
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = \Whity\Core\Privacy\PrivatePeople::onRecords(
            $this->db,
            $rows,
            $tenantId,
            ['sender_display_name' => 'sender_profile_id'],
            ['sender_email' => 'sender_profile_id'],
        );

        return array_map(self::normalizeInboxRow(...), $rows);
    }

    /**
     * The open items that wait for somebody's opinion rather than for whoever
     * holds them (WHIT-2355): a reviewer was asked at that step, and nobody who
     * was asked is late. Once every one has answered, or one is late, the item
     * is the holder's to do again.
     *
     * The one rule for the Inbox, the easy review pages and the morning email.
     *
     * @param string $now UTC, `Y-m-d H:i:s`
     * @param int $profileId one holder, or 0 for everybody's in the workspace
     * @return array<int, int> item id => route id
     */
    public function withReviewers(int $tenantId, string $now, int $profileId = 0): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.id, r.route_id FROM document_route_recipients r
              WHERE r.tenant_id = :tenant_id AND r.role = :role AND r.closed_by_event_id IS NULL
                AND (:anybody = 1 OR r.profile_id = :profile_id)
                AND EXISTS (SELECT 1 FROM route_opinions o
                             WHERE o.tenant_id = :tenant_id AND o.route_id = r.route_id AND o.step_id = r.step_id AND o.closed_at IS NULL)
                AND NOT EXISTS (SELECT 1 FROM route_opinions late
                                 WHERE late.tenant_id = :tenant_id AND late.route_id = r.route_id AND late.step_id = r.step_id
                                   AND late.closed_at IS NULL AND late.due_at <= :now)'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':role', self::ROLE_STEP);
        $stmt->bindValue(':anybody', $profileId === 0 ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':profile_id', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':now', $now);
        $stmt->execute();
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[(int) $row['id']] = (int) $row['route_id'];
        }

        return $ids;
    }

    /**
     * How many items the same predicate as {@see listForProfile()} matches.
     *
     * The badge count, and the pagination total. Not derived from a fetched page
     * for the reason every other list in this codebase records: a post-filtered
     * total is one the caller cannot reach.
     */
    /** Merge map A2: a person's open step items, which a delegate decides while they are away. */
    public function countOpenStepItems(int $tenantId, int $profileId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND role = :role AND closed_by_event_id IS NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':role' => self::ROLE_STEP]);

        return (int) $stmt->fetchColumn();
    }

    public function countForProfile(int $tenantId, int $profileId, bool $openOnly): int
    {
        if ($openOnly) {
            $stmt = $this->db->prepare(
                'SELECT COUNT(*) FROM document_route_recipients
                  WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND closed_by_event_id IS NULL'
            );
        } else {
            $stmt = $this->db->prepare(
                'SELECT COUNT(*) FROM document_route_recipients r
                   LEFT JOIN document_route_events ce ON ce.id = r.closed_by_event_id AND ce.tenant_id = :tenant_id
                  WHERE r.tenant_id = :tenant_id
                    AND (r.profile_id = :profile_id
                         OR (ce.actor_profile_id = :profile_id AND ce.on_behalf_of_profile_id = r.profile_id))'
            );
        }
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Whether a profile has ever been a recipient of a document.
     *
     * The disjunct {@see \Whity\Core\Document\DocumentVisibilityPolicy} adds:
     * a document that reached you is a document you may read, and it stays
     * readable after you have acted — "I no longer have it in my inbox" is not
     * "I was never sent it", and a person who forwarded something last week must
     * still be able to open what they forwarded.
     */
    public function hasAnyForProfile(int $tenantId, int $documentId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND document_id = :document_id AND profile_id = :profile_id
              LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':document_id' => $documentId,
            ':profile_id' => $profileId,
        ]);

        return $stmt->fetchColumn() !== false || $this->delegateReachesDocument($tenantId, $documentId, $profileId);
    }

    /**
     * Merge map A2: a person deciding for someone who is away reads what they
     * decide. They reach a document while someone they cover holds an open item
     * on it, and keep reading it once they have acted on it for them.
     */
    private function delegateReachesDocument(int $tenantId, int $documentId, int $profileId): bool
    {
        $acted = $this->db->prepare(
            'SELECT 1 FROM document_route_events
              WHERE tenant_id = :tenant_id AND document_id = :document_id
                AND actor_profile_id = :profile_id AND on_behalf_of_profile_id IS NOT NULL
              LIMIT 1'
        );
        $acted->execute([':tenant_id' => $tenantId, ':document_id' => $documentId, ':profile_id' => $profileId]);
        if ($acted->fetchColumn() !== false) {
            return true;
        }
        $open = $this->db->prepare(
            'SELECT DISTINCT step_id FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND document_id = :document_id AND profile_id = :away_id
                AND role = :role AND closed_by_event_id IS NULL'
        );
        foreach ($this->coveredBy($tenantId, $profileId) as $awayId) {
            $open->execute([':tenant_id' => $tenantId, ':document_id' => $documentId, ':away_id' => $awayId, ':role' => self::ROLE_STEP]);
            foreach ($open->fetchAll(PDO::FETCH_COLUMN) as $stepId) {
                if (!$this->leavesOut($tenantId, (int) $stepId, $profileId)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Merge map A2: the subject-keyed twin of {@see delegateReachesDocument()}.
     */
    private function delegateReachesSubject(int $tenantId, string $subjectType, int $subjectId, int $profileId): bool
    {
        $acted = $this->db->prepare(
            'SELECT 1 FROM document_route_events e
               JOIN document_routes dr ON dr.id = e.route_id AND dr.tenant_id = :tenant_id
              WHERE e.tenant_id = :tenant_id AND e.actor_profile_id = :profile_id AND e.on_behalf_of_profile_id IS NOT NULL
                AND dr.subject_type = :subject_type AND dr.subject_id = :subject_id
              LIMIT 1'
        );
        $acted->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':subject_type' => $subjectType, ':subject_id' => $subjectId]);
        if ($acted->fetchColumn() !== false) {
            return true;
        }
        $open = $this->db->prepare(
            'SELECT DISTINCT r.step_id FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id AND r.profile_id = :away_id AND r.role = :role AND r.closed_by_event_id IS NULL
                AND dr.subject_type = :subject_type AND dr.subject_id = :subject_id'
        );
        foreach ($this->coveredBy($tenantId, $profileId) as $awayId) {
            $open->execute([':tenant_id' => $tenantId, ':away_id' => $awayId, ':role' => self::ROLE_STEP, ':subject_type' => $subjectType, ':subject_id' => $subjectId]);
            foreach ($open->fetchAll(PDO::FETCH_COLUMN) as $stepId) {
                if (!$this->leavesOut($tenantId, (int) $stepId, $profileId)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Merge map A2: a workspace member's name, for "for Amro Saleh" on an item
     * a delegate holds. Empty when they are not a member here.
     */
    public function memberName(int $tenantId, int $profileId): string
    {
        $stmt = $this->db->prepare(
            'SELECT p.display_name FROM profiles p
              WHERE p.id = :profile_id
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = :tenant_id)'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);
        $name = $stmt->fetchColumn();

        return is_string($name) ? \Whity\Core\Privacy\PrivatePeople::names($this->db, [$profileId => $name], $tenantId)[$profileId] : '';
    }

    /** WHIT-1856: where routes are now, and which this person can take back. */
    public function whereabouts(): RouteWhereabouts
    {
        return new RouteWhereabouts($this->db);
    }

    /**
     * The step items one act closed that another act had opened (WHIT-1856):
     * what the person who passed it on held, and their colleagues where the
     * first to act settles it for all.
     *
     * @return list<array<string, mixed>>
     */
    public function listClosedBy(int $tenantId, int $routeId, int $eventId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, tenant_id, document_id, route_id, step_id, profile_id, ou_id,
                    parent_recipient_id, created_by_event_id, closed_by_event_id, role, created_at
               FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND role = :role
                AND closed_by_event_id = :event_id AND created_by_event_id <> :event_id
              ORDER BY id ASC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':role' => self::ROLE_STEP, ':event_id' => $eventId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::normalize(...), $rows);
    }

    /**
     * The people who still have what one act opened for them (WHIT-1856).
     *
     * @return list<int>
     */
    public function holdersOpenedBy(int $tenantId, int $routeId, int $openedBy): array
    {
        $held = $this->db->prepare(
            'SELECT DISTINCT profile_id FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND created_by_event_id = :opened_by
                AND closed_by_event_id IS NULL
              ORDER BY profile_id ASC'
        );
        $held->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':opened_by' => $openedBy]);

        return array_values(array_map(intval(...), $held->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Close what one act opened and nobody has closed since (WHIT-1856).
     *
     * @return list<int> The people it was taken from.
     */
    public function closeOpenedBy(int $tenantId, int $routeId, int $openedBy, int $eventId): array
    {
        $people = $this->holdersOpenedBy($tenantId, $routeId, $openedBy);
        $this->db->prepare(
            'UPDATE document_route_recipients SET closed_by_event_id = :event_id
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND created_by_event_id = :opened_by
                AND closed_by_event_id IS NULL'
        )->execute([':event_id' => $eventId, ':tenant_id' => $tenantId, ':route_id' => $routeId, ':opened_by' => $openedBy]);

        return $people;
    }

    /**
     * The people a route waits for at a stage now, the person who sent the form
     * left out (WHIT-1856).
     *
     * @return list<int>
     */
    public function holdersNow(int $tenantId, int $routeId): array
    {
        $stmt = $this->db->prepare(
            'SELECT DISTINCT profile_id FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND role = :role AND closed_by_event_id IS NULL
              ORDER BY profile_id ASC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':role' => self::ROLE_STEP]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Whether the newest item a person had on a route was taken back from them (WHIT-1856). */
    public function wasTakenBackFrom(int $tenantId, int $routeId, int $profileId): bool
    {
        return $this->lastClosedWith($tenantId, $routeId, $profileId) === RouteAction::TAKEN_BACK;
    }

    /** Whether an administrator moved the newest item a person had on a route to somebody else (WHIT-2133). */
    public function wasMovedFrom(int $tenantId, int $routeId, int $profileId): bool
    {
        return $this->lastClosedWith($tenantId, $routeId, $profileId) === RouteAction::HANDED_ON;
    }

    private function lastClosedWith(int $tenantId, int $routeId, int $profileId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT e.action FROM document_route_recipients r
               LEFT JOIN document_route_events e ON e.id = r.closed_by_event_id AND e.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id AND r.profile_id = :profile_id
              ORDER BY r.id DESC LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':profile_id' => $profileId]);
        $action = $stmt->fetchColumn();
        $stmt->closeCursor();

        return is_string($action) ? $action : null;
    }

    /**
     * Merge map A2: the people this person decides approvals for today.
     *
     * @return list<int>
     */
    public function coveredBy(int $tenantId, int $profileId): array
    {
        return (new AwayService($this->db))->coveredBy($tenantId, $profileId, AwayService::FLOWS);
    }

    /**
     * Who hears of these items instead of the person who has them, because that
     * person is away (WHIT-2133). Never a stand-in the step leaves out
     * ({@see leavesOut()}): then the person who is away hears themselves.
     *
     * A few queries however many items there are, a few for each person who is
     * away, and more only for a step that leaves people out by name.
     *
     * @param list<array{id: int, route_id: int, step_id: int, profile_id: int}> $items
     * @param array<int, int> $known stand-ins already looked up, 0 for none; kept for the next page
     * @return array<int, int> item id => who hears, only where that is not the holder
     */
    public function heardByStandIn(int $tenantId, array $items, array &$known = []): array
    {
        $service = new AwayService($this->db);
        $asked = array_values(array_diff(array_unique(array_column($items, 'profile_id')), array_keys($known)));
        $away = $service->maybeAway($tenantId, $asked);
        foreach ($asked as $id) {
            $known[$id] = isset($away[$id]) ? ($service->standInFor($tenantId, $id, AwayService::FLOWS) ?? 0) : 0;
        }
        $items = array_values(array_filter($items, static fn (array $item): bool => $known[$item['profile_id']] !== 0));
        if ($items === []) {
            return [];
        }
        $senders = $this->sendersOf($tenantId, array_column($items, 'route_id'));
        $steps = array_values(array_unique(array_column($items, 'step_id')));
        $stmt = $this->db->prepare(
            'SELECT id FROM document_route_steps WHERE tenant_id = ? AND exclude_named_in IS NOT NULL AND id IN ('
            . implode(', ', array_fill(0, count($steps), '?')) . ')'
        );
        $stmt->execute([$tenantId, ...$steps]);
        $named = array_fill_keys(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
        $out = [];
        foreach ($items as $item) {
            $standIn = $known[$item['profile_id']];
            if (!in_array($standIn, $senders[$item['route_id']] ?? [], true)
                && !(isset($named[$item['step_id']]) && $this->leavesOut($tenantId, $item['step_id'], $standIn))) {
                $out[$item['id']] = $standIn;
            }
        }

        return $out;
    }

    /**
     * The open step items on a route this person answers for somebody who is
     * away. A step that leaves them out ({@see leavesOut()}) is not theirs to
     * answer for anybody else either, and neither is their own request. An item
     * sent back to an author stays with the author.
     *
     * @return list<array<string, mixed>>
     */
    public function coveredItems(int $tenantId, int $routeId, int $profileId): array
    {
        return array_values(array_filter(
            $this->heldByCovered($tenantId, $routeId, $profileId),
            fn (array $item): bool => !$this->leavesOut($tenantId, (int) $item['step_id'], $profileId),
        ));
    }

    /**
     * Who has this person's own request while they stand in for them, so a
     * screen can say why it waits (WHIT-2139). Null when that is not the case.
     */
    public function ownRequestHeldBy(int $tenantId, int $routeId, int $profileId): ?int
    {
        foreach ($this->heldByCovered($tenantId, $routeId, $profileId) as $item) {
            if ($this->sentBy($tenantId, $routeId, $profileId)) {
                return (int) $item['profile_id'];
            }
        }

        return null;
    }

    /**
     * The open step items on a route of everybody this person stands in for.
     *
     * @return list<array<string, mixed>>
     */
    private function heldByCovered(int $tenantId, int $routeId, int $profileId): array
    {
        $covered = $this->coveredBy($tenantId, $profileId);
        if ($covered === []) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT id, tenant_id, document_id, route_id, step_id, profile_id, ou_id,
                    parent_recipient_id, created_by_event_id, closed_by_event_id, role, created_at
               FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND profile_id = :away_id
                AND role = :role AND closed_by_event_id IS NULL
              ORDER BY id ASC'
        );
        $items = [];
        foreach ($covered as $awayId) {
            $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':away_id' => $awayId, ':role' => self::ROLE_STEP]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $items[] = self::normalize($row);
            }
        }

        return $items;
    }

    /**
     * Which of a person's open step items their stand-in is left out of, so an
     * inbox neither lists nor counts them.
     *
     * @return list<int> Recipient row ids.
     */
    public function itemsLeavingOut(int $tenantId, int $awayId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.id, r.step_id FROM document_route_recipients r
              WHERE r.tenant_id = :tenant_id AND r.profile_id = :away_id AND r.role = :role
                AND r.closed_by_event_id IS NULL
              ORDER BY r.id ASC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':away_id' => $awayId, ':role' => self::ROLE_STEP]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($this->leavesOut($tenantId, (int) $row['step_id'], $profileId)) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * Who finds this person's items at a step on their own list today (WHIT-2104):
     * the stand-in while they are away, unless the step leaves the stand-in out.
     * Nobody once the person has decided it, or it moved on: it is on no list then.
     */
    public function standInFor(int $tenantId, int $stepId, int $profileId): ?int
    {
        $standIn = (new AwayService($this->db))->standInFor($tenantId, $profileId, AwayService::FLOWS);
        if ($standIn === null || $this->leavesOut($tenantId, $stepId, $standIn)) {
            return null;
        }
        $open = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND step_id = :step_id AND profile_id = :profile_id
                AND role = :role AND closed_by_event_id IS NULL LIMIT 1'
        );
        $open->execute([':tenant_id' => $tenantId, ':step_id' => $stepId, ':profile_id' => $profileId, ':role' => self::ROLE_STEP]);

        return $open->fetchColumn() !== false ? $standIn : null;
    }

    /**
     * Whether a step leaves this person out when they stand in for somebody: it
     * is their own request (WHIT-2139), or its subject names them, as it reads
     * now, in one of the step's `exclude_named_in` questions
     * ({@see RouteStepExclusions}). Asked about standing in only: a sender the
     * route itself names answers their own item.
     */
    public function leavesOut(int $tenantId, int $stepId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT s.exclude_named_in, dr.id, dr.document_id, dr.created_by, dr.subject_type, dr.subject_id
               FROM document_route_steps s
               JOIN document_routes dr ON dr.id = s.route_id AND dr.tenant_id = :tenant_id
              WHERE s.tenant_id = :tenant_id AND s.id = :step_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':step_id' => $stepId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return false;
        }
        if (in_array($profileId, $this->senders($tenantId, $row), true)) {
            return true;
        }
        $keys = RouteStepExclusions::decode($row['exclude_named_in']);
        if ($keys === []) {
            return false;
        }
        $provider = $this->subjects->get((string) $row['subject_type']);

        return $provider instanceof RouteSubjectPeopleInterface
            && in_array($profileId, $provider->peopleNamedIn($tenantId, (int) $row['subject_id'], $keys), true);
    }

    private function sentBy(int $tenantId, int $routeId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT id, document_id, created_by, subject_type, subject_id FROM document_routes WHERE tenant_id = :tenant_id AND id = :route_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);
        $route = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($route) && in_array($profileId, $this->senders($tenantId, $route), true);
    }

    /**
     * Whoever sent it: the person who started the route, whoever it is from, and
     * whoever changed it and sent it again. The one answer for who may take a
     * step over (WHIT-2132) and who may stand in at one (WHIT-2139).
     *
     * @param array<string, mixed> $route its `id`
     * @return list<int>
     */
    public function senders(int $tenantId, array $route): array
    {
        return $this->sendersOf($tenantId, [(int) $route['id']])[(int) $route['id']] ?? [];
    }

    /**
     * {@see senders()} for many routes at once.
     *
     * @param list<int> $routeIds
     * @return array<int, list<int>> by route id
     */
    private function sendersOf(int $tenantId, array $routeIds): array
    {
        $routeIds = array_values(array_unique($routeIds));
        if ($routeIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($routeIds), '?'));
        // The two kinds there are thousands of are read here, any other from its own provider.
        $stmt = $this->db->prepare(
            "SELECT dr.id, dr.subject_type, dr.subject_id, dr.created_by, d.created_by AS document_by, fs.submitted_by_profile_id AS form_by
               FROM document_routes dr
               LEFT JOIN documents d ON d.id = dr.document_id AND d.tenant_id = dr.tenant_id
               LEFT JOIN form_submissions fs ON dr.subject_type = 'form_submission' AND fs.id = dr.subject_id AND fs.tenant_id = dr.tenant_id
              WHERE dr.tenant_id = ? AND dr.id IN ({$marks})"
        );
        $stmt->execute([$tenantId, ...$routeIds]);
        $people = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $type = (string) $row['subject_type'];
            $people[(int) $row['id']] = [
                $row['created_by'],
                $row['document_by'],
                $row['form_by'],
                in_array($type, [DocumentRouteSubject::TYPE, FormSubmissionRouteSubject::TYPE], true) || $row['subject_id'] === null
                    ? null
                    : $this->subjects->get($type)?->author($tenantId, (int) $row['subject_id']),
            ];
        }
        $stmt = $this->db->prepare(
            "SELECT DISTINCT route_id, actor_profile_id FROM document_route_events
              WHERE tenant_id = ? AND action = ? AND actor_profile_id IS NOT NULL AND route_id IN ({$marks})"
        );
        $stmt->execute([$tenantId, RouteAction::RESUBMITTED, ...$routeIds]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $people[(int) $row['route_id']][] = $row['actor_profile_id'];
        }

        return array_map(
            static fn (array $ids): array => array_values(array_unique(array_map(intval(...), array_filter($ids, static fn (mixed $id): bool => $id !== null)))),
            $people,
        );
    }

    /**
     * Whoever changed it and sent it again on this route, the newest first.
     *
     * @return list<int>
     */
    public function resubmittedBy(int $tenantId, int $routeId): array
    {
        $stmt = $this->db->prepare(
            'SELECT actor_profile_id FROM document_route_events
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND action = :action AND actor_profile_id IS NOT NULL
              ORDER BY id DESC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':action' => RouteAction::RESUBMITTED]);

        return array_values(array_unique(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * Whether a profile has ever held a STEP item on any route on one subject
     * (WHIT-920). The subject-keyed twin of {@see hasAnyForProfile()}: a reviewer
     * a submission reached may read it after they have acted. An item sent back
     * to the author does not count: the author reads their own submission
     * through its own view, which shows stages rather than reviewers.
     */
    public function hasAnyOnSubject(int $tenantId, string $subjectType, int $subjectId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id AND r.profile_id = :profile_id AND r.role = :role
                AND dr.subject_type = :subject_type AND dr.subject_id = :subject_id
              LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':profile_id' => $profileId,
            ':role' => self::ROLE_STEP,
            ':subject_type' => $subjectType,
            ':subject_id' => $subjectId,
        ]);

        return $stmt->fetchColumn() !== false || $this->delegateReachesSubject($tenantId, $subjectType, $subjectId, $profileId);
    }

    /**
     * Whether a profile holds or held a STEP item on one route (WHIT-920): the
     * people a route reached, as opposed to somebody who can merely read it.
     */
    public function hasStepItemOnRoute(int $tenantId, int $routeId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND profile_id = :profile_id AND role = :role
              LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':profile_id' => $profileId,
            ':role' => self::ROLE_STEP,
        ]);
        if ($stmt->fetchColumn() !== false) {
            return true;
        }
        // Merge map A2: someone deciding for a person who is away.
        return $this->coveredItems($tenantId, $routeId, $profileId) !== [];
    }

    /**
     * Every recipient row of one route, oldest first (WHIT-920): who the route
     * reached, read by route for a subject that has no document.
     *
     * @return list<array<string, mixed>>
     */
    public function listForRoute(int $routeId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.id, r.tenant_id, r.document_id, r.route_id, r.step_id, r.profile_id, r.ou_id,
                    r.parent_recipient_id, r.created_by_event_id, r.closed_by_event_id, r.role, r.created_at,
                    e.withdrawal AS closed_by_withdrawal
               FROM document_route_recipients r
               LEFT JOIN document_route_events e
                 ON e.id = r.closed_by_event_id AND e.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id
              ORDER BY r.id ASC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn (array $row): array => self::normalize($row)
                + ['closed_by_withdrawal' => DbBool::of($row['closed_by_withdrawal'] ?? false)],
            $rows
        );
    }

    /**
     * Whether this person dealt with a step of this route, for themselves or for
     * somebody they stand in for.
     */
    public function hasActedOnRoute(int $tenantId, int $routeId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients r
               JOIN document_route_events e ON e.id = r.closed_by_event_id AND e.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id AND r.role = :role AND e.actor_profile_id = :profile_id
                -- Moving it to somebody else is no answer (WHIT-2133).
                AND e.action <> :handed_on LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':role' => self::ROLE_STEP, ':profile_id' => $profileId, ':handed_on' => RouteAction::HANDED_ON]);
        $acted = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $acted;
    }

    /**
     * The steps this route waits at with nobody left who can answer (WHIT-2118),
     * each with the send that opened it.
     *
     * `sent_back` when it waits for whoever sent it, for changes (WHIT-2132).
     *
     * @return list<array{step_id: int, cohort_event_id: int, rule_kind: string, label: string, sent_back: bool}>
     */
    public function stuckSteps(int $tenantId, int $routeId): array
    {
        return array_values(array_map(
            static fn (array $one): array => [
                'step_id' => $one['step_id'],
                'cohort_event_id' => $one['cohort_event_id'],
                'rule_kind' => $one['rule_kind'],
                'label' => $one['label'],
                'sent_back' => $one['sent_back'],
            ],
            array_filter($this->openSteps($tenantId, $routeId), static fn (array $one): bool => !$one['waits']),
        ));
    }

    /** Whether the route is open and nobody anywhere on it can answer (WHIT-2118). */
    public function isStuck(int $tenantId, int $routeId): bool
    {
        $open = $this->openSteps($tenantId, $routeId);

        return $open !== [] && !in_array(true, array_column($open, 'waits'), true);
    }

    /**
     * Where the route is open, and whether an active person holds it there.
     *
     * @return array<string, array{step_id: int, cohort_event_id: int, rule_kind: string, label: string, sent_back: bool, waits: bool}>
     */
    private function openSteps(int $tenantId, int $routeId): array
    {
        $stmt = $this->db->prepare(
            "SELECT r.step_id, r.created_by_event_id, r.role, s.rule_kind, s.label,
                    CASE WHEN EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                                       WHERE m.tenant_id = r.tenant_id AND m.profile_id = r.profile_id AND m.status = 'active')
                         THEN 1 ELSE 0 END AS there
               FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = r.tenant_id AND dr.superseded_by_route_id IS NULL
               JOIN document_route_steps s ON s.id = r.step_id AND s.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id AND r.closed_by_event_id IS NULL
              ORDER BY s.position ASC, r.id ASC"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = $row['step_id'] . ':' . $row['created_by_event_id'];
            $out[$key] = [
                'step_id' => (int) $row['step_id'],
                'cohort_event_id' => (int) $row['created_by_event_id'],
                'rule_kind' => (string) $row['rule_kind'],
                'label' => trim((string) ($row['label'] ?? '')),
                'sent_back' => $row['role'] === self::ROLE_AUTHOR,
                'waits' => ($out[$key]['waits'] ?? false) || (int) $row['there'] === 1,
            ];
        }

        return $out;
    }

    /**
     * The send that first brought this one to its step: something taken back or
     * returned reopens the same step for whoever had it, and says nothing about
     * where the step's rule starts from (WHIT-2118).
     */
    public function openedStepAt(int $tenantId, int $routeId, int $stepId, int $cohortEventId): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT MAX(r.created_by_event_id) FROM document_route_recipients r
               JOIN document_route_events e ON e.id = r.created_by_event_id AND e.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id AND r.step_id = :step_id
                AND r.created_by_event_id <= :cohort AND e.action NOT IN ('taken_back', 'returned')"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':step_id' => $stepId, ':cohort' => $cohortEventId]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $id === false || $id === null ? null : (int) $id;
    }

    /** Whether anyone still has an open item on this route. */
    public function hasOpenOnRoute(int $tenantId, int $routeId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND closed_by_event_id IS NULL
              LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Whether a person already has an OPEN item at a step. See {@see create()}.
     */
    public function hasOpen(int $tenantId, int $routeId, int $stepId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients
              WHERE tenant_id = :tenant_id
                AND route_id = :route_id
                AND step_id = :step_id
                AND profile_id = :profile_id
                AND closed_by_event_id IS NULL
              LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':step_id' => $stepId,
            ':profile_id' => $profileId,
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * A unique-constraint violation, on either engine.
     *
     * PostgreSQL reports SQLSTATE 23505. SQLite reports the generic 23000 with a
     * driver message naming the constraint, so the text is the only
     * discriminator available there — which is why the check is anchored to the
     * word SQLite itself uses rather than to our index name (an `IF NOT EXISTS`
     * index created by an older migration run may carry a different one).
     */
    private static function isUniqueViolation(PDOException $e): bool
    {
        if ($e->getCode() === '23505') {
            return true;
        }

        return $e->getCode() === '23000' && stripos($e->getMessage(), 'UNIQUE constraint failed') !== false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalize(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            // WHIT-920: null on a route whose subject has no document yet.
            'document_id' => isset($row['document_id']) ? (int) $row['document_id'] : null,
            'route_id' => (int) $row['route_id'],
            'step_id' => (int) $row['step_id'],
            'profile_id' => (int) $row['profile_id'],
            'ou_id' => $row['ou_id'] !== null ? (int) $row['ou_id'] : null,
            'parent_recipient_id' => $row['parent_recipient_id'] !== null ? (int) $row['parent_recipient_id'] : null,
            'created_by_event_id' => (int) $row['created_by_event_id'],
            'closed_by_event_id' => $row['closed_by_event_id'] !== null ? (int) $row['closed_by_event_id'] : null,
            'role' => ($row['role'] ?? self::ROLE_STEP) === self::ROLE_AUTHOR ? self::ROLE_AUTHOR : self::ROLE_STEP,
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * The inbox shape: a recipient row plus the two facts that make it legible.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeInboxRow(array $row): array
    {
        return self::normalize($row) + [
            // WHIT-920: a route on a subject with no document yet is named by
            // the route's own title (a form's name) instead.
            'document_title' => (string) ($row['document_title'] ?? $row['route_title'] ?? ''),
            'document_template_name' => (string) ($row['document_template_name'] ?? ''),
            'subject_type' => isset($row['subject_type']) ? (string) $row['subject_type'] : DocumentRouteSubject::TYPE,
            'subject_id' => isset($row['subject_id']) ? (int) $row['subject_id'] : (int) ($row['document_id'] ?? 0),
            'document_withdrawn' => ($row['document_withdrawn_at'] ?? null) !== null,
            // The ACTION of the creating trail event — how this reached you.
            // Read through the pointer rather than stored beside it, so it can
            // never disagree with the trail.
            'arrived_by' => (string) $row['arrived_by'],
            'arrived_from' => $row['arrived_from'] !== null ? (int) $row['arrived_from'] : null,
            // #1014: whether the STEP this item sits on demands a verdict.
            // Joined rather than stored, for the same reason `arrived_by` is —
            // and carried here because an inbox that cannot tell an approval
            // apart from a circulation offers the wrong buttons, and the person
            // then discovers the difference from a 422 after clicking.
            'closed_by_action' => isset($row['closed_by_action']) ? (string) $row['closed_by_action'] : null,
            'closed_by_verdict' => isset($row['closed_by_verdict']) ? (string) $row['closed_by_verdict'] : null,
            'closed_by_profile' => isset($row['closed_by_profile']) ? (int) $row['closed_by_profile'] : null,
            'sender_profile_id' => isset($row['sender_profile_id']) ? (int) $row['sender_profile_id'] : null,
            'sender_display_name' => $row['sender_display_name'] ?? null,
            'sender_email' => $row['sender_email'] ?? null,
            'step_decision' => DbBool::of($row['step_decision'] ?? false),
            // #1054: WHAT SETTLED THIS ITEM. Joined from the step for the same
            // reason `arrived_by` is read through the creating event — the row
            // holds no state of its own — and it is the field that stops a
            // delivery item reading as work somebody finished.
            //
            // Every row at a delivery step is closed by the event that created
            // it, so without this the inbox would render hundreds of items as
            // "Done" and credit each person with an act they never made. The
            // authoritative answer is the STEP, not a comparison of the two
            // event pointers on the row: the pointers happen to agree today, and
            // a fact this legible should not depend on a reader noticing that.
            'step_satisfied_by' => isset($row['step_satisfied_by'])
                && RouteSatisfaction::isValid((string) $row['step_satisfied_by'])
                    ? (string) $row['step_satisfied_by']
                    : RouteSatisfaction::fallback(),
        ];
    }
}
