<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\i18n\LocalizedText;
use PDO;
use Whity\Core\Document\RouteTemplate\RouteCertificateRepository;

/**
 * Data-access layer for `form_submissions` (migration 127). All SQL touching the
 * table lives here so API handlers never issue raw queries (project convention).
 *
 * TENANT-OWNED, and the strictest case in this subsystem. A submission's `data`
 * column holds whatever a person typed into a form their organisation wrote, and
 * the row ALSO points at a `documents` row that carries its own tenant scoping.
 * Two scoping mechanisms that could disagree is exactly one too many, so every
 * statement here binds its OWN `tenant_id` and never infers one from the
 * document it names.
 *
 * NO DELETE, AND ONE UPDATE
 * -------------------------
 * WHIT-920: the one edit is {@see replaceValues()}, made by the author while
 * the route has sent the submission back to them, and recorded as a new
 * version on the route. What follows is still why nothing else is edited.
 *
 * A submission is what somebody declared, at a moment, under their own name.
 * Editing one after the fact is not a correction, it is a rewrite of evidence
 * that other people have already acted on — the document it produced may be
 * halfway through an approval, and `document_route_events` records approvals of
 * a thing that would no longer be what was approved.
 *
 * A person who got it wrong submits again. Two submissions with two timestamps
 * is a true account of what happened; one edited submission is not. This is the
 * same posture {@see \Whity\Api\TimeWindowsApiHandler} takes toward a closed
 * period and {@see \Whity\Core\Document\DocumentIssuer::appendArtifact()} takes
 * toward a corrected document: append, never overwrite.
 *
 * Stateless apart from the injected handle — worker-safe.
 */
final class FormSubmissionRepository
{
    private const COLUMNS = 's.id, s.tenant_id, s.form_id, s.form_version, s.submitted_by_profile_id,
                             s.document_id, s.data, s.reference, s.submitted_at, s.created_at, s.withdrawn_at,
                             p.display_name AS submitted_by_name';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * A fresh name lookup for the people a submission's answers name
     * (WHIT-1162), for printing and exporting them by name.
     */
    public function profileNames(): ProfileNames
    {
        return new ProfileNames($this->db);
    }

    /** The same lookup for whoever is reading (WHIT-1735), for an export. */
    public function profileNamesShown(int $tenantId): \Closure
    {
        $names = $this->profileNames();

        return function (int $profileId) use ($names, $tenantId): ?string {
            $name = $names($profileId);

            return $name === null ? null : \Whity\Core\Privacy\PrivatePeople::names($this->db, [$profileId => $name], $tenantId)[$profileId];
        };
    }

    /**
     * The people and units a submission's answers name, as whoever is reading
     * may see them (WHIT-1858): an answer that names somebody is kept as an id,
     * and no screen shows an id.
     *
     * @param list<array<string, mixed>> $fields
     * @return array{profile_ref: list<array{value: string, label: string}>, ou_ref: list<array{value: string, label: string}>}
     */
    public function answerNames(int $tenantId, array $fields, mixed $data): array
    {
        $ids = [FieldType::PROFILE_REF => [], FieldType::OU_REF => []];
        $take = static function (mixed $type, mixed $value) use (&$ids): void {
            foreach (is_array($value) ? $value : [$value] as $one) {
                if (is_string($type) && isset($ids[$type]) && (is_int($one) || (is_string($one) && ctype_digit($one)))) {
                    $ids[$type][(int) $one] = true;
                }
            }
        };
        foreach (is_array($data) ? $fields : [] as $field) {
            $answer = $data[(string) ($field['field_key'] ?? '')] ?? null;
            $take($field['field_type'] ?? null, $answer);
            if (($field['field_type'] ?? null) === FieldType::REPEATING && is_array($answer)) {
                foreach (FieldType::columnsOf($field) as $column) {
                    $take($column['type'], array_column(array_filter($answer, is_array(...)), $column['key']));
                }
            }
        }

        $people = $this->namesById(
            'SELECT p.id, p.display_name FROM profiles p
              WHERE EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = ?) AND p.id IN ',
            $tenantId,
            array_keys($ids[FieldType::PROFILE_REF]),
        );
        $units = $this->namesById('SELECT id, name FROM organizational_units WHERE tenant_id = ? AND id IN ', $tenantId, array_keys($ids[FieldType::OU_REF]));
        $options = static fn (array $names): array => array_map(
            static fn (int $id, string $name): array => ['value' => (string) $id, 'label' => $name],
            array_keys($names),
            array_values($names),
        );

        return [
            FieldType::PROFILE_REF => $options($people === [] ? [] : \Whity\Core\Privacy\PrivatePeople::names($this->db, $people, $tenantId)),
            FieldType::OU_REF => $options($units),
        ];
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function namesById(string $sql, int $tenantId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->prepare($sql . '(' . implode(', ', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$tenantId, ...$ids]);

        return array_filter(array_map(trim(...), array_map(strval(...), $stmt->fetchAll(PDO::FETCH_KEY_PAIR))), static fn (string $name): bool => $name !== '');
    }

    /**
     * Submissions as whoever is reading may see them (WHIT-1735). A printout
     * and the approved document read the rows as they are.
     *
     * @param list<array<string, mixed>> $submissions
     * @return list<array<string, mixed>>
     */
    public function shown(int $tenantId, array $submissions): array
    {
        return \Whity\Core\Privacy\PrivatePeople::onRecords($this->db, $submissions, $tenantId, ['submitted_by_name' => 'submitted_by_profile_id']);
    }

    /**
     * Insert a submission. Called only from inside
     * {@see SubmissionIssuer::submit()}'s transaction — a submission that exists
     * without the document it was supposed to produce is the one torn state this
     * subsystem must not leave behind.
     *
     * @param array<string, mixed> $values The validated, normalized answers.
     */
    /**
     * Where the paper is now, derived from the routing trail.
     *
     * WHIT-920: read through the routes on the SUBMISSION (and, for one sent
     * before migration 233 whose route stayed on a document, on its document).
     * `sent back` means it is waiting for its author's changes; `not approved`
     * means the route ended on a rejection.
     *
     * Derived and not stored: `documents` has no status column by design —
     * state lives in the append-only `document_route_events` — so a copy kept
     * here could only ever drift from it. `current_step` is the label of the
     * desk still holding it, which is the question somebody who submitted
     * actually has.
     *
     * #2204: the document it produced being withdrawn (`POST
     * /documents/{id}/withdraw`) withdraws the paper too. That closes the open
     * items with a verdict-less row, so without this the route would read as
     * finished and the submission as `completed` (and print as Approved).
     */
    private const ROUTE_STATE = ",
                       CASE
                         WHEN s.withdrawn_at IS NOT NULL THEN 'withdrawn'
                         WHEN s.document_id IS NOT NULL AND EXISTS (
                           SELECT 1 FROM documents wd
                            WHERE wd.id = s.document_id AND wd.tenant_id = s.tenant_id
                              AND wd.withdrawn_at IS NOT NULL
                         ) THEN 'withdrawn'
                         WHEN s.route_waits_since IS NOT NULL THEN 'waiting to start'
                         WHEN NOT EXISTS (
                           SELECT 1 FROM document_routes dr
                            WHERE dr.tenant_id = s.tenant_id
                              AND ((dr.subject_type = 'form_submission' AND dr.subject_id = s.id)
                                OR (COALESCE(dr.subject_type, 'document') = 'document' AND s.document_id IS NOT NULL AND dr.document_id = s.document_id))
                         ) THEN 'not routed'
                         WHEN EXISTS (
                           SELECT 1 FROM document_route_recipients rc
                             JOIN document_routes dr ON dr.id = rc.route_id AND dr.tenant_id = rc.tenant_id
                            WHERE rc.tenant_id = s.tenant_id AND rc.closed_by_event_id IS NULL AND rc.role = 'author'
                              AND ((dr.subject_type = 'form_submission' AND dr.subject_id = s.id)
                                OR (COALESCE(dr.subject_type, 'document') = 'document' AND s.document_id IS NOT NULL AND dr.document_id = s.document_id))
                         ) THEN 'sent back'
                         WHEN EXISTS (
                           SELECT 1 FROM document_route_recipients rc
                             JOIN document_routes dr ON dr.id = rc.route_id AND dr.tenant_id = rc.tenant_id
                            WHERE rc.tenant_id = s.tenant_id AND rc.closed_by_event_id IS NULL
                              AND ((dr.subject_type = 'form_submission' AND dr.subject_id = s.id)
                                OR (COALESCE(dr.subject_type, 'document') = 'document' AND s.document_id IS NOT NULL AND dr.document_id = s.document_id))
                         ) THEN 'in progress'
                         WHEN (
                           SELECT e.verdict FROM document_route_events e
                             JOIN document_routes dr ON dr.id = e.route_id AND dr.tenant_id = e.tenant_id
                            WHERE e.tenant_id = s.tenant_id AND e.verdict IS NOT NULL
                              AND dr.superseded_by_route_id IS NULL
                              AND ((dr.subject_type = 'form_submission' AND dr.subject_id = s.id)
                                OR (COALESCE(dr.subject_type, 'document') = 'document' AND s.document_id IS NOT NULL AND dr.document_id = s.document_id))
                            ORDER BY e.id DESC LIMIT 1
                         ) = 'rejected' THEN 'not approved'
                         ELSE 'completed'
                       END AS state,
                       (SELECT st.label
                          FROM document_route_recipients rc
                          JOIN document_route_steps st ON st.id = rc.step_id
                          JOIN document_routes dr ON dr.id = rc.route_id AND dr.tenant_id = rc.tenant_id
                         WHERE rc.tenant_id = s.tenant_id AND rc.closed_by_event_id IS NULL AND rc.role = 'step'
                           AND ((dr.subject_type = 'form_submission' AND dr.subject_id = s.id)
                                OR (COALESCE(dr.subject_type, 'document') = 'document' AND s.document_id IS NOT NULL AND dr.document_id = s.document_id))
                         ORDER BY rc.id DESC LIMIT 1) AS current_step";

    /**
     * @param array<string, mixed> $values The answers, keyed by field key.
     *                                     `mixed` is honest rather than lazy:
     *                                     a field yields a string, a list of
     *                                     strings for choose-several, a number,
     *                                     a bool, an upload reference or null,
     *                                     and which one is the field type's
     *                                     business — this repository stores the
     *                                     answer set, it does not interpret it.
     */
    public function create(
        int $tenantId,
        int $formId,
        int $formVersion,
        ?int $submittedByProfileId,
        ?int $documentId,
        array $values,
        ?string $reference = null,
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO form_submissions
                 (tenant_id, form_id, form_version, submitted_by_profile_id, document_id,
                  data, reference, submitted_at, created_at)
             VALUES
                 (:tenant_id, :form_id, :form_version, :submitted_by, :document_id,
                  :data, :reference, NOW(), NOW())'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':form_id' => $formId,
            ':form_version' => $formVersion,
            ':submitted_by' => $submittedByProfileId,
            ':document_id' => $documentId,
            // JSON_UNESCAPED_UNICODE, for the reason
            // DocumentRepository::create() gives: an Arabic answer would
            // otherwise be stored as escape sequences. They decode back
            // correctly, but the column stops being readable by the operator
            // running a query against it — and Arabic content is a first-class
            // requirement here, not an edge case.
            ':data' => self::encode($values),
            ':reference' => $reference,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Whether this tenant has already issued this reference. See
     * {@see SubmissionIssuer::referenceFor()} for how that can happen.
     */
    public function referenceExists(int $tenantId, string $reference): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM form_submissions WHERE tenant_id = :tenant_id AND reference = :reference LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':reference' => $reference]);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /**
     * A page of the tenant's submissions, newest first unless asked otherwise, optionally narrowed to
     * one form and/or one submitter.
     *
     * The join to `forms` is what lets a list render "which form was this?"
     * without a second round trip per row, and it binds `tenant_id` on BOTH
     * sides — a form row is only ever joined to a submission of the same tenant,
     * which is a statement the query makes rather than one it assumes.
     *
     * @param list<int>|null $onlyIds Only these; null for all.
     * @return list<array<string, mixed>>
     */
    public function listForTenant(
        int $tenantId,
        ?int $formId = null,
        ?int $submittedByProfileId = null,
        int $limit = 50,
        int $offset = 0,
        ?array $onlyIds = null,
        bool $oldestFirst = false,
    ): array {
        if ($onlyIds === []) {
            return [];
        }
        $sql = 'SELECT ' . self::COLUMNS . ', f.form_key, f.name AS form_name' . self::ROUTE_STATE . '
                  FROM form_submissions s
                  JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
                  LEFT JOIN profiles p ON p.id = s.submitted_by_profile_id
                 WHERE s.tenant_id = :tenant_id';
        $params = [':tenant_id' => $tenantId];

        if ($formId !== null) {
            $sql .= ' AND s.form_id = :form_id';
            $params[':form_id'] = $formId;
        }
        if ($submittedByProfileId !== null) {
            $sql .= ' AND s.submitted_by_profile_id = :submitted_by';
            $params[':submitted_by'] = $submittedByProfileId;
        }

        if ($onlyIds !== null) {
            $sql .= ' AND s.id IN (' . implode(', ', array_map(intval(...), $onlyIds)) . ')';
        }

        // `s.id DESC` beside the timestamp so two submissions in the same clock
        // tick cannot tie — a tie makes the boundary between two pages
        // non-deterministic, which shows up as a row appearing twice or not at
        // all while somebody pages through.
        $sql .= $oldestFirst
            ? ' ORDER BY s.submitted_at ASC, s.id ASC LIMIT :limit OFFSET :offset'
            : ' ORDER BY s.submitted_at DESC, s.id DESC LIMIT :limit OFFSET :offset';

        $stmt = $this->db->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        $stmt->bindValue(':limit', max(1, min($limit, 200)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $list = array_map([self::class, 'normalizeRow'], $rows);

        return $submittedByProfileId === null ? $list : $this->asTold($tenantId, $list);
    }

    /** WHIT-1866: its applicant hears of an approval only when the certificate is ready, and it isn't. */
    public function certificateWaits(int $tenantId, int $id): bool
    {
        return (new RouteCertificateRepository($this->db))->waitingFor($tenantId, [$id]) !== [];
    }

    /**
     * Submissions as the person who sent them hears of them (WHIT-1866): one that
     * was approved, and whose certificate somebody still has to sign, is in progress.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function asTold(int $tenantId, array $rows): array
    {
        $done = array_filter($rows, static fn (array $row): bool => $row['state'] === 'completed');
        $waiting = (new RouteCertificateRepository($this->db))->waitingFor($tenantId, array_map(intval(...), array_column($done, 'id')));

        return array_map(static fn (array $row): array => $row['state'] === 'completed' && isset($waiting[(int) $row['id']])
            ? ['state' => 'in progress', 'document_id' => null] + $row
            : $row, $rows);
    }

    /**
     * One submission, tenant-scoped.
     *
     * `$submittedByProfileId`, when given, narrows it further to that person's
     * own submission — which is how `GET /api/v1/me/form-submissions/{id}` can
     * be served without a second authorization decision inside the handler. An
     * id belonging to somebody else comes back as ABSENT rather than forbidden,
     * because a 403 on one id and a 404 on another is an oracle for which
     * submissions exist.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $tenantId, int $id, ?int $submittedByProfileId = null): ?array
    {
        $sql = 'SELECT ' . self::COLUMNS . ', f.form_key, f.name AS form_name' . self::ROUTE_STATE . '
                  FROM form_submissions s
                  JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
                  LEFT JOIN profiles p ON p.id = s.submitted_by_profile_id
                 WHERE s.tenant_id = :tenant_id AND s.id = :id';
        $params = [':tenant_id' => $tenantId, ':id' => $id];

        if ($submittedByProfileId !== null) {
            // WHIT-2132: or whoever an administrator gave it to, while it is theirs to change or once they did.
            $sql .= " AND (s.submitted_by_profile_id = :submitted_by
                      OR EXISTS (SELECT 1 FROM document_route_recipients rc
                                   JOIN document_routes dr ON dr.id = rc.route_id AND dr.tenant_id = rc.tenant_id
                                   LEFT JOIN document_route_events ev ON ev.id = rc.closed_by_event_id AND ev.tenant_id = rc.tenant_id
                                  WHERE rc.tenant_id = s.tenant_id AND rc.role = 'author' AND rc.profile_id = :given_to
                                    AND (rc.closed_by_event_id IS NULL OR ev.actor_profile_id = rc.profile_id)
                                    AND dr.subject_type = 'form_submission' AND dr.subject_id = s.id))";
            $params[':submitted_by'] = $submittedByProfileId;
            $params[':given_to'] = $submittedByProfileId;
        }
        $sql .= ' LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }
        $found = self::normalizeRow($row);

        return $submittedByProfileId === null ? $found : $this->asTold($tenantId, [$found])[0];
    }

    /**
     * Replace the answers of a sent-back submission (WHIT-920).
     *
     * The one edit this table allows, and only from
     * {@see SubmissionIssuer::resubmit()}, inside the transaction that also
     * records the new version on the route. The answers before the change are
     * not lost: each version the reviewers saw is kept, with its hash, in
     * `route_subject_versions`, and every act on the trail names the version it
     * was made on.
     *
     * @param array<string, mixed> $values The validated, normalized answers.
     */
    public function replaceValues(int $tenantId, int $id, array $values): void
    {
        $stmt = $this->db->prepare(
            'UPDATE form_submissions SET data = :data WHERE tenant_id = :tenant_id AND id = :id AND withdrawn_at IS NULL'
        );
        $stmt->execute([':data' => self::encode($values), ':tenant_id' => $tenantId, ':id' => $id]);
    }

    /**
     * Take back the author's own submission, unless somebody has already decided on it.
     *
     * One statement, so a review or the last approval can't land between the check and
     * the write. False means nothing changed; the row says why.
     */
    public function markWithdrawn(int $tenantId, int $id, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE form_submissions
                SET withdrawn_at = NOW(), withdrawn_by_profile_id = :withdrawn_by
              WHERE tenant_id = :tenant_id AND id = :id
                AND submitted_by_profile_id = :profile_id
                AND withdrawn_at IS NULL
                AND NOT (
                    EXISTS (
                        SELECT 1 FROM document_routes dr
                         WHERE dr.tenant_id = form_submissions.tenant_id
                           AND ((dr.subject_type = \'form_submission\' AND dr.subject_id = form_submissions.id)
                                OR (COALESCE(dr.subject_type, \'document\') = \'document\' AND form_submissions.document_id IS NOT NULL AND dr.document_id = form_submissions.document_id))
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM document_route_recipients rc
                          JOIN document_routes dr ON dr.id = rc.route_id AND dr.tenant_id = rc.tenant_id
                         WHERE rc.tenant_id = form_submissions.tenant_id AND rc.closed_by_event_id IS NULL
                           AND ((dr.subject_type = \'form_submission\' AND dr.subject_id = form_submissions.id)
                                OR (COALESCE(dr.subject_type, \'document\') = \'document\' AND form_submissions.document_id IS NOT NULL AND dr.document_id = form_submissions.document_id))
                    )
                )'
        );
        $stmt->execute([
            ':withdrawn_by' => $profileId,
            ':tenant_id' => $tenantId,
            ':id' => $id,
            ':profile_id' => $profileId,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * End one for the workspace, because nobody is left to change it (WHIT-2132). The
     * caller checks that, and holds the transaction. Changes nobody sent go with it.
     */
    public function markEnded(int $tenantId, int $id, int $endedBy): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE form_submissions SET withdrawn_at = NOW(), withdrawn_by_profile_id = :ended_by
              WHERE tenant_id = :tenant_id AND id = :id AND withdrawn_at IS NULL'
        );
        $stmt->execute([':ended_by' => $endedBy, ':tenant_id' => $tenantId, ':id' => $id]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        (new SubmissionChanges($this->db))->delete($tenantId, $id);

        return true;
    }

    /**
     * How many submissions a form has received.
     *
     * Asked by the builder so an author about to change a published form can see
     * that thirty people have already answered it — the cheapest possible way to
     * turn "I'll just rename this field" into a decision rather than a reflex.
     */
    /**
     * Response counts for several forms at once, so a list of forms doesn't ask once
     * per row. A form with none is absent from the map.
     *
     * @param list<int> $formIds
     * @return array<int, int> Form id to count.
     */
    public function countForForms(int $tenantId, array $formIds): array
    {
        if ($formIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($formIds), '?'));
        $stmt = $this->db->prepare(
            'SELECT form_id, COUNT(*) AS total FROM form_submissions
              WHERE tenant_id = ? AND form_id IN (' . $placeholders . ')
              GROUP BY form_id'
        );
        $stmt->execute([$tenantId, ...$formIds]);

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['form_id']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * How many {@see self::listForTenant()} would give without a page.
     *
     * @param list<int>|null $onlyIds
     */
    public function countFor(int $tenantId, ?int $formId, ?int $submittedByProfileId, ?array $onlyIds = null): int
    {
        if ($onlyIds === []) {
            return 0;
        }
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM form_submissions WHERE tenant_id = ?'
            . ($formId !== null ? ' AND form_id = ?' : '')
            . ($submittedByProfileId !== null ? ' AND submitted_by_profile_id = ?' : '')
            . ($onlyIds !== null ? ' AND id IN (' . implode(', ', array_map(intval(...), $onlyIds)) . ')' : '')
        );
        $stmt->execute(array_values(array_filter([$tenantId, $formId, $submittedByProfileId], static fn (?int $value): bool => $value !== null)));

        return (int) $stmt->fetchColumn();
    }

    public function countForForm(int $tenantId, int $formId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) AS total FROM form_submissions
              WHERE tenant_id = :tenant_id AND form_id = :form_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? 0 : (int) $row['total'];
    }

    /**
     * Answers that can't be written are refused, never kept as an empty response.
     *
     * @param array<string, mixed> $values
     *
     * @throws FormRejectedException
     */
    private static function encode(array $values): string
    {
        $json = json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new FormRejectedException('One of the answers has text that can’t be read. Type it again and send.');
        }

        return $json;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeRow(array $row): array
    {
        $data = [];
        if (isset($row['data']) && is_string($row['data'])) {
            $decoded = json_decode($row['data'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (is_string($key)) {
                        $data[$key] = $value;
                    }
                }
            }
        }

        $normalized = [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'form_id' => (int) $row['form_id'],
            'form_version' => (int) $row['form_version'],
            'submitted_by_profile_id' => $row['submitted_by_profile_id'] === null
                ? null
                : (int) $row['submitted_by_profile_id'],
            // Null is an ORDINARY value, not a failure: a submission to a form
            // with no route template attached never mints a document, and one
            // whose document was later deleted keeps the answers. See migration
            // 127 for both cases.
            'document_id' => $row['document_id'] === null ? null : (int) $row['document_id'],
            'reference' => ($row['reference'] ?? null) === null ? null : (string) $row['reference'],
            // Null with no submitter (a public link, a service principal) or when the
            // profile has since gone. A name, so a screen never has to show an id.
            'submitted_by_name' => ($row['submitted_by_name'] ?? null) === null ? null : (string) $row['submitted_by_name'],
            // `{}` rather than `[]` for a submission with no answers (every field
            // optional, none filled in). Same reason as
            // {@see FormFieldRepository}'s `validation`: PHP cannot tell an empty
            // map from an empty list, `json_encode` picks the list, and the
            // published schema declares an object.
            'data' => $data === [] ? new \stdClass() : $data,
            'submitted_at' => (string) $row['submitted_at'],
            'withdrawn_at' => $row['withdrawn_at'] ?? null,
            'created_at' => (string) $row['created_at'],
        ];

        // Same posture for the routing state: present only on the reads that
        // derive it. `current_step` is genuinely null once nothing holds the
        // document any more, which is why it is not folded into `state`.
        if (array_key_exists('state', $row)) {
            $normalized['state'] = (string) $row['state'];
            $normalized['current_step'] = $row['current_step'] === null
                ? null
                : (string) $row['current_step'];
        }

        // Present only on the reads that join `forms`. Absent means "not fetched
        // by this read", never "empty" — the same posture DocumentPresenter takes
        // toward `sections` and DocumentRepository toward `variable_data`.
        if (array_key_exists('form_key', $row)) {
            $normalized['form_key'] = (string) $row['form_key'];
            $normalized['form_name'] = LocalizedText::decode(
                isset($row['form_name']) ? (string) $row['form_name'] : null,
                languages: LocalizedText::BILINGUAL,
            );
        }

        return $normalized;
    }

    /** Nobody could do the first step of its route when it was sent (WHIT-1373). */
    public function waitsForRoute(int $tenantId, int $id): void
    {
        $this->db->prepare('UPDATE form_submissions SET route_waits_since = NOW() WHERE tenant_id = :tenant_id AND id = :id')
            ->execute([':tenant_id' => $tenantId, ':id' => $id]);
    }
}
