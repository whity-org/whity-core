<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Whity\Core\Document\DocumentPeople;

/**
 * Everything in a workspace that waits for somebody's approval, worst first
 * (WHIT-2133): what nobody can answer, then what is latest, then the oldest.
 *
 * One entry is one step of one route that waits, with everybody it waits for.
 * What was sent back to its sender waits for nobody's approval, and is listed only
 * when the sender is gone (WHIT-2132).
 *
 * A title is shown, and found by a search, only where `$readable` says the reader
 * may read the item. The cost doesn't grow with the rows: one read of what waits,
 * two for what is late, one for the names, and the readable check for one page.
 *
 * @phpstan-type Waiting array{route_id: int, step_id: int, subject_type: string, subject_id: int, has_document: bool, title: string, stage: ?string, stuck: bool, sent_back: bool, since: string, late_by: int, people: list<array{item_id: int, profile_id: int, name: string, since: string, late_by: int, can_answer: bool}>}
 */
final class WaitingApprovals
{
    public const PER_PAGE = 50;
    /** Titles checked for one search. Past it, the reader is asked to type more. */
    public const TITLES = 300;
    /** People written out on one entry; the rest are counted. */
    public const PEOPLE = 20;

    public function __construct(
        private readonly PDO $db,
        private readonly AnswerTime $time,
    ) {
    }

    /**
     * @param bool $forms whether the reader looks after forms
     * @param bool $documents and everything else
     * @param \Closure(string, int): bool $readable may the reader read this subject (type, id)
     * @return array{
     *     entries: list<array{route_id: int, step_id: int, subject_type: string, subject_id: int, has_document: bool, title: ?string, stage: ?string, stuck: bool, sent_back: bool, since: string, late_by: int, people: list<array{item_id: int, profile_id: int, name: string, since: string, late_by: int, can_answer: bool, stand_in: ?string}>, people_total: int}>,
     *     total: int, late: int, stuck: int, too_many: bool, holders: list<array{id: int, name: string}>
     * }
     */
    public function page(int $tenantId, bool $forms, bool $documents, \Closure $readable, string $search, bool $onlyLate, ?int $personId, int $page): array
    {
        $rows = $this->rows($tenantId, $forms, $documents);
        $late = $this->time->late($tenantId, array_values(array_filter($rows, static fn (array $row): bool => !$row['sent_back'])));
        $names = (new DocumentPeople($this->db))->names($tenantId, array_values(array_unique(array_column($rows, 'profile_id'))));

        $all = [];
        foreach ($rows as $row) {
            $key = $row['route_id'] . ':' . $row['step_id'] . ':' . $row['cohort'];
            $all[$key] ??= [
                'route_id' => $row['route_id'], 'step_id' => $row['step_id'], 'subject_type' => $row['subject_type'], 'subject_id' => $row['subject_id'],
                'has_document' => $row['has_document'], 'title' => $row['title'], 'stage' => $row['stage'], 'stuck' => true, 'sent_back' => $row['sent_back'],
                'since' => $row['created_at'], 'late_by' => 0, 'people' => [],
            ];
            $by = $late[$row['id']] ?? 0;
            $all[$key]['people'][] = [
                'item_id' => $row['id'], 'profile_id' => $row['profile_id'], 'name' => $names[$row['profile_id']] ?? '',
                'since' => $row['created_at'], 'late_by' => $by, 'can_answer' => $row['there'],
            ];
            $all[$key]['stuck'] = $all[$key]['stuck'] && !$row['there'];
            $all[$key]['since'] = min($all[$key]['since'], $row['created_at']);
            $all[$key]['late_by'] = max($all[$key]['late_by'], $by);
        }
        // Back with a sender who is there: they change it, and nobody approves anything.
        $all = array_values(array_filter($all, static fn (array $one): bool => !$one['sent_back'] || $one['stuck']));
        usort($all, static fn (array $a, array $b): int => [$b['stuck'], $b['late_by'], $a['since'], $a['route_id']] <=> [$a['stuck'], $a['late_by'], $b['since'], $b['route_id']]);

        $lateCount = count(array_filter($all, static fn (array $one): bool => $one['late_by'] > 0));
        $stuckCount = count(array_filter($all, static fn (array $one): bool => $one['stuck']));
        $holders = [];
        foreach ($all as $one) {
            foreach ($one['people'] as $person) {
                $holders[$person['profile_id']] = $person['name'];
            }
        }
        asort($holders, SORT_NATURAL | SORT_FLAG_CASE);

        $found = array_values(array_filter($all, static fn (array $one): bool => (!$onlyLate || $one['late_by'] > 0)
            && ($personId === null || in_array($personId, array_column($one['people'], 'profile_id'), true))));
        [$found, $tooMany] = $this->search($found, $search, $readable);
        $entries = [];
        foreach (array_slice($found, (max(1, $page) - 1) * self::PER_PAGE, self::PER_PAGE) as $one) {
            $one['title'] = $one['title'] !== '' && $readable($one['subject_type'], $one['subject_id']) ? $one['title'] : null;
            $one['people_total'] = count($one['people']);
            usort($one['people'], static fn (array $a, array $b): int => [$b['late_by'], $a['name']] <=> [$a['late_by'], $b['name']]);
            $one['people'] = array_slice($one['people'], 0, self::PEOPLE);
            $entries[] = $one;
        }
        $standIns = $this->standIns($tenantId, $entries);
        $entries = array_map(static fn (array $one): array => [
            'people' => array_map(static fn (array $person): array => $person + ['stand_in' => $standIns[$person['item_id']] ?? null], $one['people']),
        ] + $one, $entries);

        return [
            'entries' => $entries,
            'total' => count($found),
            'late' => $lateCount,
            'stuck' => $stuckCount,
            'too_many' => $tooMany,
            'holders' => array_map(static fn (int $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($holders), array_values($holders)),
        ];
    }

    /**
     * Who answers for the people on this page while they are away (WHIT-2134).
     *
     * @param list<array{route_id: int, step_id: int, sent_back: bool, people: list<array{item_id: int, profile_id: int, can_answer: bool, ...}>, ...}> $entries
     * @return array<int, string> name by item
     */
    private function standIns(int $tenantId, array $entries): array
    {
        $items = [];
        foreach ($entries as $one) {
            foreach ($one['sent_back'] ? [] : $one['people'] as $person) {
                if ($person['can_answer']) {
                    $items[] = ['id' => $person['item_id'], 'route_id' => $one['route_id'], 'step_id' => $one['step_id'], 'profile_id' => $person['profile_id']];
                }
            }
        }
        $instead = (new RouteRecipientRepository($this->db))->heardByStandIn($tenantId, $items);
        $names = (new DocumentPeople($this->db))->names($tenantId, array_values(array_unique($instead)));
        return array_filter(array_map(static fn (int $id): string => $names[$id] ?? '', $instead), static fn (string $name): bool => $name !== '');
    }

    /**
     * By a person's name, or by a title the reader may read. A title they may not
     * read finds nothing, so a search can't tell what a hidden item is called.
     *
     * @param list<Waiting> $entries
     * @param \Closure(string, int): bool $readable
     * @return array{0: list<Waiting>, 1: bool}
     */
    private function search(array $entries, string $search, \Closure $readable): array
    {
        $words = mb_strtolower(trim($search));
        if ($words === '') {
            return [$entries, false];
        }
        $checked = 0;
        $found = [];
        foreach ($entries as $one) {
            foreach ($one['people'] as $person) {
                if (str_contains(mb_strtolower($person['name']), $words)) {
                    $found[] = $one;
                    continue 2;
                }
            }
            if (str_contains(mb_strtolower($one['title']), $words) && ++$checked <= self::TITLES && $readable($one['subject_type'], $one['subject_id'])) {
                $found[] = $one;
            }
        }

        // Not said when nothing was found: that would tell of titles the reader may not read.
        return [$found, $checked > self::TITLES && $found !== []];
    }

    /**
     * @return list<array{id: int, route_id: int, step_id: int, cohort: int, profile_id: int, created_at: string, answer_days: ?int, sent_back: bool, there: bool, stage: ?string, subject_type: string, subject_id: int, has_document: bool, title: string}>
     */
    private function rows(int $tenantId, bool $forms, bool $documents): array
    {
        if (!$forms && !$documents) {
            return [];
        }
        $only = $forms && $documents ? '' : ($forms ? "AND dr.subject_type = 'form_submission'" : "AND dr.subject_type <> 'form_submission'");
        $stmt = $this->db->prepare(
            "SELECT r.id, r.route_id, r.step_id, r.created_by_event_id, r.profile_id, r.created_at, r.role, r.document_id,
                    st.answer_days, st.label, dr.subject_type, dr.subject_id, dr.title,
                    CASE WHEN EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                                       WHERE m.tenant_id = r.tenant_id AND m.profile_id = r.profile_id AND m.status = 'active')
                         THEN 1 ELSE 0 END AS there
               FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = r.tenant_id
               JOIN document_route_steps st ON st.id = r.step_id AND st.tenant_id = r.tenant_id
               LEFT JOIN documents d ON d.id = r.document_id AND d.tenant_id = r.tenant_id
               LEFT JOIN form_submissions fs ON dr.subject_type = 'form_submission' AND fs.id = dr.subject_id AND fs.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.closed_by_event_id IS NULL
                AND dr.superseded_by_route_id IS NULL AND d.withdrawn_at IS NULL AND fs.withdrawn_at IS NULL {$only}
              ORDER BY r.id ASC"
        );
        $stmt->execute([':tenant_id' => $tenantId]);

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'route_id' => (int) $row['route_id'],
            'step_id' => (int) $row['step_id'],
            'cohort' => (int) $row['created_by_event_id'],
            'profile_id' => (int) $row['profile_id'],
            'created_at' => (string) $row['created_at'],
            'answer_days' => $row['answer_days'] === null ? null : (int) $row['answer_days'],
            'sent_back' => $row['role'] === RouteRecipientRepository::ROLE_AUTHOR,
            'there' => (int) $row['there'] === 1,
            'stage' => trim((string) ($row['label'] ?? '')) !== '' ? trim((string) $row['label']) : null,
            'subject_type' => (string) $row['subject_type'],
            'subject_id' => (int) $row['subject_id'],
            'has_document' => $row['document_id'] !== null,
            'title' => trim((string) $row['title']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }
}
