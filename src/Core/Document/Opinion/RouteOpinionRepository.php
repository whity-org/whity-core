<?php

declare(strict_types=1);

namespace Whity\Core\Document\Opinion;

use PDO;
use Whity\Core\Document\Routing\RouteRecipientRepository;

/**
 * Data-access for `route_opinions` and `route_opinion_notes` (WHIT-1712).
 *
 * A request is one row that is closed once. Its notes are INSERT-ONLY: this
 * class has no way to change or delete one, so what the reviewer wrote, and
 * who kept, edited or removed it and when, always stays. The newest row says
 * how the note stands.
 *
 * TENANT-OWNED. Every statement binds a literal `tenant_id` predicate, except
 * the sweep's one cross-workspace read, which says so.
 */
final class RouteOpinionRepository
{
    public const ANSWERED = 'answered';
    public const CANCELLED = 'cancelled';
    public const MOVED_ON = 'moved_on';

    public const NOTE_ORIGINAL = 'original';
    public const NOTE_KEPT = 'kept';
    public const NOTE_EDITED = 'edited';
    public const NOTE_REMOVED = 'removed';

    private const COLUMNS = 'o.id, o.tenant_id, o.route_id, o.step_id, o.reviewer_profile_id, o.requested_by,
                    o.message, o.requested_at, o.due_at, o.reminded_at, o.late_told_at, o.answered_at,
                    o.subject_version, o.closed_at, o.closed_reason, o.closed_by, o.used_event_id, o.overall';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Ask one person. Null when they already have an open request on the route.
     */
    public function create(
        int $tenantId,
        int $routeId,
        int $stepId,
        int $reviewerId,
        int $requestedBy,
        ?string $message,
        string $now,
        string $dueAt,
    ): ?int {
        $stmt = $this->db->prepare(
            'INSERT INTO route_opinions
                 (tenant_id, route_id, step_id, reviewer_profile_id, requested_by, message, requested_at, due_at)
             VALUES (:tenant_id, :route_id, :step_id, :reviewer, :requested_by, :message, :now, :due_at)
             ON CONFLICT (tenant_id, route_id, reviewer_profile_id) WHERE closed_at IS NULL DO NOTHING
             RETURNING id'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':step_id' => $stepId,
            ':reviewer' => $reviewerId,
            ':requested_by' => $requestedBy,
            ':message' => $message,
            ':now' => $now,
            ':due_at' => $dueAt,
        ]);
        $id = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $id === false ? null : (int) $id;
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id, int $tenantId): ?array
    {
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM route_opinions o WHERE o.id = :id AND o.tenant_id = :tenant_id',
            [':id' => $id, ':tenant_id' => $tenantId]
        );

        return $rows[0] ?? null;
    }

    /** @return list<array<string, mixed>> Oldest first. */
    public function listForRoute(int $routeId, int $tenantId): array
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM route_opinions o
              WHERE o.tenant_id = :tenant_id AND o.route_id = :route_id ORDER BY o.id ASC',
            [':tenant_id' => $tenantId, ':route_id' => $routeId]
        );
    }

    /**
     * The newest request to one person about one subject, however it ended.
     *
     * @return array<string, mixed>|null
     */
    public function lastForReviewer(int $tenantId, string $subjectType, int $subjectId, int $reviewerId): ?array
    {
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM route_opinions o
               JOIN document_routes dr ON dr.id = o.route_id AND dr.tenant_id = :tenant_id
              WHERE o.tenant_id = :tenant_id AND o.reviewer_profile_id = :reviewer
                AND dr.subject_type = :subject_type AND dr.subject_id = :subject_id
              ORDER BY o.id DESC LIMIT 1',
            [':tenant_id' => $tenantId, ':reviewer' => $reviewerId, ':subject_type' => $subjectType, ':subject_id' => $subjectId]
        );

        return $rows[0] ?? null;
    }

    /**
     * What one person was asked about one subject and may still read: open
     * requests, and those they answered. A request taken back or overtaken
     * before they answered is not theirs any more.
     *
     * @return list<array<string, mixed>> Newest first.
     */
    public function listForReviewer(int $tenantId, string $subjectType, int $subjectId, int $reviewerId): array
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM route_opinions o
               JOIN document_routes dr ON dr.id = o.route_id AND dr.tenant_id = :tenant_id
              WHERE o.tenant_id = :tenant_id AND o.reviewer_profile_id = :reviewer
                AND dr.subject_type = :subject_type AND dr.subject_id = :subject_id
                AND (o.closed_at IS NULL OR o.answered_at IS NOT NULL)
              ORDER BY o.id DESC',
            [
                ':tenant_id' => $tenantId,
                ':reviewer' => $reviewerId,
                ':subject_type' => $subjectType,
                ':subject_id' => $subjectId,
            ]
        );
    }

    /**
     * End a request. False when it had already ended, so two callers never both
     * believe they ended it.
     */
    public function close(int $tenantId, int $id, string $reason, ?int $by, string $now, ?int $subjectVersion = null, ?string $overall = null): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_opinions
                SET closed_at = :now, closed_reason = :reason, closed_by = :closed_by,
                    answered_at = :answered_at, subject_version = :subject_version, overall = :overall
              WHERE id = :id AND tenant_id = :tenant_id AND closed_at IS NULL'
        );
        $stmt->execute([
            ':now' => $now,
            ':reason' => $reason,
            ':closed_by' => $by,
            ':answered_at' => $reason === self::ANSWERED ? $now : null,
            ':subject_version' => $subjectVersion,
            ':overall' => $overall,
            ':id' => $id,
            ':tenant_id' => $tenantId,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * End every open request whose step nobody holds any more: the item was
     * passed on, sent back, withdrawn or decided. Called in the transaction of
     * the act that closed the items, so a request never outlives them.
     */
    public function closeOvertaken(int $tenantId, int $routeId, int $eventId): int
    {
        $stmt = $this->db->prepare(
            "UPDATE route_opinions
                SET closed_at = :now, closed_reason = 'moved_on',
                    closed_by = (SELECT e.actor_profile_id FROM document_route_events e
                                  WHERE e.id = :event_id AND e.tenant_id = :tenant_id)
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND closed_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM document_route_recipients r
                                 WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id
                                   AND r.step_id = route_opinions.step_id
                                   AND r.role = 'step' AND r.closed_by_event_id IS NULL)"
        );
        $stmt->execute([
            ':now' => gmdate('Y-m-d H:i:s'),
            ':event_id' => $eventId,
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
        ]);

        return $stmt->rowCount();
    }

    /** The send-back that carried a step's answered opinions, so they don't fill the next one's note. */
    public function markUsed(int $tenantId, int $routeId, int $stepId, int $eventId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE route_opinions SET used_event_id = :event_id
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND step_id = :step_id
                AND answered_at IS NOT NULL AND used_event_id IS NULL'
        );
        $stmt->execute([':event_id' => $eventId, ':tenant_id' => $tenantId, ':route_id' => $routeId, ':step_id' => $stepId]);
    }

    /**
     * @param ?string $part the section it is about, {@see OpinionParts::WHOLE}, or null for the whole opinion
     * @param array<string, string>|null $title the section's title as it is now: the form may change later
     */
    public function addNote(int $tenantId, int $opinionId, string $kind, ?string $body, int $by, string $now, ?string $part = null, ?array $title = null): void
    {
        $this->db->prepare(
            'INSERT INTO route_opinion_notes (tenant_id, opinion_id, kind, body, by_profile_id, created_at, part, part_title)
             VALUES (:tenant_id, :opinion_id, :kind, :body, :by_profile, :now, :part, :part_title)'
        )->execute([
            ':tenant_id' => $tenantId,
            ':opinion_id' => $opinionId,
            ':kind' => $kind,
            ':body' => $body,
            ':by_profile' => $by,
            ':now' => $now,
            ':part' => $part,
            ':part_title' => $title === null ? null : json_encode($title, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * Every note of a route's opinions, oldest first, by opinion.
     *
     * @return array<int, list<array{id: int, kind: string, body: ?string, by: ?int, at: string, part: ?string, title: array<string, string>|null}>>
     */
    public function notesForRoute(int $routeId, int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT n.id, n.opinion_id, n.kind, n.body, n.by_profile_id, n.created_at, n.part, n.part_title
               FROM route_opinion_notes n
               JOIN route_opinions o ON o.id = n.opinion_id AND o.tenant_id = :tenant_id
              WHERE n.tenant_id = :tenant_id AND o.route_id = :route_id
              ORDER BY n.id ASC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $title = $row['part_title'] !== null ? json_decode((string) $row['part_title'], true) : null;
            $out[(int) $row['opinion_id']][] = [
                'id' => (int) $row['id'],
                'kind' => (string) $row['kind'],
                'body' => $row['body'] !== null ? (string) $row['body'] : null,
                'by' => $row['by_profile_id'] !== null ? (int) $row['by_profile_id'] : null,
                'at' => (string) $row['created_at'],
                'part' => $row['part'] !== null ? (string) $row['part'] : null,
                'title' => is_array($title) ? array_map(strval(...), array_filter($title, is_scalar(...))) : null,
            ];
        }

        return $out;
    }

    /**
     * Whether a person holds or held an item at a step of this route that
     * collects opinions: the only people who read them.
     */
    public function heldOpinionStep(int $tenantId, int $routeId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients r
               JOIN document_route_steps s ON s.id = r.step_id AND s.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id AND r.profile_id = :profile_id
                AND r.role = :role AND s.opinion_role_id IS NOT NULL
              LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':profile_id' => $profileId,
            ':role' => RouteRecipientRepository::ROLE_STEP,
        ]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    /**
     * The people holding an open item at a step.
     *
     * @return list<int>
     */
    public function openHolders(int $tenantId, int $routeId, int $stepId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.profile_id FROM document_route_recipients r
               JOIN memberships m ON m.profile_id = r.profile_id AND m.tenant_id = :tenant_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id AND r.step_id = :step_id
                AND r.role = :role AND r.closed_by_event_id IS NULL AND m.status = :active
              ORDER BY r.id ASC'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':step_id' => $stepId,
            ':role' => RouteRecipientRepository::ROLE_STEP,
            ':active' => 'active',
        ]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Active holders of a role in this workspace, by name.
     *
     * @return array<int, string>
     */
    public function holdersOfRole(int $tenantId, int $roleId): array
    {
        $stmt = $this->db->prepare(
            'SELECT p.id, p.display_name FROM memberships m
               JOIN profiles p ON p.id = m.profile_id
              WHERE m.tenant_id = :tenant_id AND m.role_id = :role_id AND m.status = :active' . \Whity\Core\Privacy\PrivatePeople::leaveOut('m.profile_id', 'm.tenant_id') . '
              ORDER BY p.display_name ASC, p.id ASC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':role_id' => $roleId, ':active' => 'active']);

        return self::byId($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The addresses invited to a role that nobody has accepted yet (WHIT-1856).
     *
     * @return list<string>
     */
    public function invitedToRole(int $tenantId, int $roleId, string $now): array
    {
        $stmt = $this->db->prepare(
            "SELECT email FROM invitations
              WHERE tenant_id = :tenant_id AND role_id = :role_id AND status = 'pending' AND expires_at > :now
              ORDER BY email ASC"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':role_id' => $roleId, ':now' => $now]);

        return array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function roleName(int $tenantId, int $roleId): ?string
    {
        $stmt = $this->db->prepare('SELECT name FROM roles WHERE id = :id AND (tenant_id = :tenant_id OR tenant_id IS NULL OR tenant_id = 0)');
        $stmt->execute([':id' => $roleId, ':tenant_id' => $tenantId]);
        $name = $stmt->fetchColumn();

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * Display names of this workspace's people, past members included.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function names(int $tenantId, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT p.id, p.display_name FROM profiles p
              WHERE p.id IN ({$marks})
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = ?)"
        );
        $stmt->execute([...$ids, $tenantId]);

        return self::byId($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The same names for whoever is reading (WHIT-1735). A notice uses names().
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function namesShown(int $tenantId, array $ids): array
    {
        return \Whity\Core\Privacy\PrivatePeople::names($this->db, $this->names($tenantId, $ids), $tenantId);
    }

    /**
     * Who has not answered yet on each route, how many have, and the first day
     * an answer is due (WHIT-2355). Only the round that is open now.
     *
     * @param list<int> $routeIds
     * @return array<int, array{people: list<string>, answered: int, due_at: string}> by route, those with somebody still asked
     */
    public function waitedFor(int $tenantId, array $routeIds): array
    {
        $out = [];
        foreach (array_unique($routeIds) as $routeId) {
            $rows = $this->listForRoute($routeId, $tenantId);
            $open = array_values(array_filter($rows, static fn (array $row): bool => $row['closed_at'] === null));
            if ($open === []) {
                continue;
            }
            $step = $open[0]['step_id'];
            $answered = array_filter($rows, static fn (array $row): bool => $row['step_id'] === $step && $row['answered_at'] !== null && $row['used_event_id'] === null);
            $names = $this->namesShown($tenantId, array_column($open, 'reviewer_profile_id'));
            $out[$routeId] = [
                'people' => array_values(array_filter(array_map(static fn (array $row): string => $names[$row['reviewer_profile_id']] ?? '', $open), static fn (string $name): bool => $name !== '')),
                'answered' => count($answered),
                'due_at' => substr(min(array_map(static fn (array $row): string => (string) $row['due_at'], $open)), 0, 19),
            ];
        }

        return $out;
    }

    /**
     * One person's requests for the Inbox, newest first: the open ones, or the
     * answered ones too.
     *
     * @return list<array<string, mixed>>
     */
    public function inbox(int $tenantId, int $reviewerId, bool $openOnly, int $limit, int $offset): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ', dr.title AS route_title, dr.subject_type, dr.subject_id, p.display_name AS asked_by
               FROM route_opinions o
               JOIN document_routes dr ON dr.id = o.route_id AND dr.tenant_id = :tenant_id
               LEFT JOIN profiles p ON p.id = o.requested_by
              WHERE o.tenant_id = :tenant_id AND o.reviewer_profile_id = :reviewer
                AND (o.closed_at IS NULL OR (:open_only = 0 AND o.answered_at IS NOT NULL))
              ORDER BY o.id DESC LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':reviewer', $reviewerId, PDO::PARAM_INT);
        $stmt->bindValue(':open_only', $openOnly ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static fn (array $row): array => self::normalize($row) + [
            'route_title' => (string) $row['route_title'],
            'subject_type' => (string) $row['subject_type'],
            'subject_id' => (int) $row['subject_id'],
            'asked_by' => $row['asked_by'] !== null ? trim((string) $row['asked_by']) : null,
        ], \Whity\Core\Privacy\PrivatePeople::onRecords($this->db, array_values($stmt->fetchAll(PDO::FETCH_ASSOC)), $tenantId, ['asked_by' => 'requested_by']));
    }

    public function inboxCount(int $tenantId, int $reviewerId, bool $openOnly): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM route_opinions o
              WHERE o.tenant_id = :tenant_id AND o.reviewer_profile_id = :reviewer
                AND (o.closed_at IS NULL OR (:open_only = 0 AND o.answered_at IS NOT NULL))'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':reviewer', $reviewerId, PDO::PARAM_INT);
        $stmt->bindValue(':open_only', $openOnly ? 1 : 0, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * Open requests due before a time that still have a reminder or a late
     * notice to send, in every workspace.
     *
     * @return list<array<string, mixed>>
     */
    public function openDueBefore(string $before, string $now, int $limit): array
    {
        // @tenant-guard-ignore: the sweep looks across workspaces; each request found is then read and claimed with its own tenant_id bound
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM route_opinions o
              WHERE o.closed_at IS NULL AND o.due_at <= :before
                AND ((o.due_at > :now AND o.reminded_at IS NULL) OR (o.due_at <= :now AND o.late_told_at IS NULL))
              ORDER BY o.due_at ASC, o.id ASC LIMIT :limit'
        );
        $stmt->bindValue(':before', $before);
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_values(array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** Claim the one reminder. True for exactly one caller, and never once it was answered. */
    public function claimReminder(int $tenantId, int $id, string $now): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_opinions SET reminded_at = :now
              WHERE id = :id AND tenant_id = :tenant_id AND reminded_at IS NULL AND closed_at IS NULL'
        );
        $stmt->execute([':now' => $now, ':id' => $id, ':tenant_id' => $tenantId]);

        return $stmt->rowCount() === 1;
    }

    /** Claim the one late notice, the same way. */
    public function claimLateNotice(int $tenantId, int $id, string $now): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route_opinions SET late_told_at = :now
              WHERE id = :id AND tenant_id = :tenant_id AND late_told_at IS NULL AND closed_at IS NULL'
        );
        $stmt->execute([':now' => $now, ':id' => $id, ':tenant_id' => $tenantId]);

        return $stmt->rowCount() === 1;
    }

    /** Hold a route until the transaction ends, so asking and passing it on never overlap. */
    public function lockRoute(int $tenantId, int $routeId): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return;
        }
        $this->db->prepare('SELECT id FROM document_routes WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE')
            ->execute([':tenant_id' => $tenantId, ':id' => $routeId]);
    }

    /**
     * @param array<string, int|string> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return array_values(array_map(self::normalize(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string>
     */
    private static function byId(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = trim((string) ($row['display_name'] ?? ''));
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalize(array $row): array
    {
        $int = static fn (string $key): ?int => isset($row[$key]) ? (int) $row[$key] : null;
        $text = static fn (string $key): ?string => isset($row[$key]) ? (string) $row[$key] : null;

        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'route_id' => (int) $row['route_id'],
            'step_id' => (int) $row['step_id'],
            'reviewer_profile_id' => (int) $row['reviewer_profile_id'],
            'requested_by' => $int('requested_by'),
            'message' => $text('message'),
            'requested_at' => (string) $row['requested_at'],
            'due_at' => (string) $row['due_at'],
            'reminded_at' => $text('reminded_at'),
            'late_told_at' => $text('late_told_at'),
            'answered_at' => $text('answered_at'),
            'subject_version' => $int('subject_version'),
            'closed_at' => $text('closed_at'),
            'closed_reason' => $text('closed_reason'),
            'closed_by' => $int('closed_by'),
            'used_event_id' => $int('used_event_id'),
            'overall' => $text('overall'),
        ];
    }
}
