<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use PDO;

/**
 * What staff see of practice (design 57, section 4): per learner and in
 * total, by topic value and skill, for the groups a teacher teaches.
 *
 *  - People see learners by name. AI apps, agents and plugins see a code
 *    instead (`L-` and eight letters, the same for a learner in one course,
 *    another in the next, from a keyed hash) unless the workspace turns
 *    names on. Codes in one answer never repeat: a rare clash gets a longer
 *    code. Their rows have no contact id and no group, and come in the
 *    order of the codes.
 *  - For AI apps and plugins, nothing is shown unless every group in what
 *    they asked for (learners with no group count as one group) has at least
 *    five learners. So two answers they may get never differ by a group
 *    under five: subtracting one from another can't single out a small one.
 *  - For them too, a topic value or skill answered by fewer than five
 *    learners is left out.
 *  - Only answers that count: not late, and not in a timed test still open.
 */
final class Results
{
    public const SMALLEST_GROUP = 5;

    public function __construct(private readonly PDO $db, private readonly string $secret)
    {
    }

    /**
     * @param list<string>|null $groups null for every group
     *
     * @return array{learners: int, shown: bool, overall: array{total: int, correct: int}, by_facet_value: list<array<string, int>>, by_skill: list<array<string, int>>, rows: list<array<string, mixed>>}
     */
    public function forCourse(int $tenantId, int $courseId, ?array $groups, bool $byMachine, bool $namesForMachines): array
    {
        // The workspace is written into each query below, so a reader sees it.
        $where = 'e.course_id = :c';
        $p = [':t' => $tenantId, ':c' => $courseId];
        if ($groups !== null) {
            if ($groups === []) {
                $where .= ' AND 1 = 0';
            } else {
                $marks = [];
                foreach ($groups as $i => $g) {
                    $marks[] = ':g' . $i;
                    $p[':g' . $i] = $g;
                }
                $where .= ' AND e.group_ref IN (' . implode(', ', $marks) . ')';
            }
        }
        $learners = $this->db->prepare("SELECT e.contact_id, e.group_ref, c.name FROM learn_enrolments e JOIN contacts c ON c.tenant_id = e.tenant_id AND c.id = e.contact_id WHERE e.tenant_id = :t AND {$where} ORDER BY e.contact_id");
        $learners->execute($p);
        $people = $learners->fetchAll(PDO::FETCH_ASSOC);
        $empty = ['total' => 0, 'correct' => 0];
        $sizes = [];
        foreach ($people as $person) {
            $g = $person['group_ref'] === null ? "\0none" : (string) $person['group_ref'];
            $sizes[$g] = ($sizes[$g] ?? 0) + 1;
        }
        if ($byMachine && ($people === [] || min($sizes) < self::SMALLEST_GROUP)) {
            return ['learners' => count($people), 'shown' => false, 'overall' => $empty, 'by_facet_value' => [], 'by_skill' => [], 'rows' => []];
        }
        $in = "SELECT e.contact_id FROM learn_enrolments e WHERE e.tenant_id = :t AND {$where}";
        $tally = function (string $join, string $key, bool $smallOut = false) use ($in, $p, $byMachine): array {
            $stmt = $this->db->prepare(
                "SELECT {$key} AS k, COUNT(*) AS total, SUM(CASE WHEN r.correct THEN 1 ELSE 0 END) AS correct, COUNT(DISTINCT r.contact_id) AS learners
                   FROM learn_responses r {$join}
                  WHERE r.tenant_id = :t AND r.course_id = :c AND r.contact_id IN ({$in}) AND " . Practice::COUNTED . "
                  GROUP BY {$key} ORDER BY {$key}"
            );
            $stmt->execute($p);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($byMachine && $smallOut) {
                $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['learners'] >= self::SMALLEST_GROUP));
            }

            return array_values(array_map(static fn (array $r): array => ['id' => (int) $r['k'], 'total' => (int) $r['total'], 'correct' => (int) $r['correct']], $rows));
        };
        $rows = [];
        foreach ($tally('', 'r.contact_id') as $r) {
            $rows[(int) $r['id']] = ['total' => $r['total'], 'correct' => $r['correct']];
        }
        // Who kept the time of each learner's handed-in timed tests, and how
        // many answers came late: teachers see "timed by the school" and
        // "timed on the phone" (started offline) apart.
        $timing = [];
        $stmt = $this->db->prepare(
            "SELECT s.contact_id AS k,
                    SUM(CASE WHEN s.timed_by = 'core' THEN 1 ELSE 0 END) AS by_school,
                    SUM(CASE WHEN s.timed_by = 'phone' THEN 1 ELSE 0 END) AS on_phone,
                    (SELECT COUNT(*) FROM learn_responses r WHERE r.tenant_id = s.tenant_id AND r.course_id = s.course_id AND r.contact_id = s.contact_id AND r.late) AS late
               FROM learn_sessions s
              WHERE s.tenant_id = :t AND s.course_id = :c AND s.mode = 'timed' AND s.state = 'submitted' AND s.contact_id IN ({$in})
              GROUP BY s.contact_id, s.tenant_id, s.course_id"
        );
        $stmt->execute($p);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $timing[(int) $t['k']] = ['by_school' => (int) $t['by_school'], 'on_phone' => (int) $t['on_phone'], 'late_answers' => (int) $t['late']];
        }
        $noTiming = ['by_school' => 0, 'on_phone' => 0, 'late_answers' => 0];
        foreach ($people as $person) {
            $id = (int) $person['contact_id'];
            $rows[$id] = ($rows[$id] ?? $empty) + ['timed_tests' => $timing[$id] ?? $noTiming];
        }
        $hidden = $byMachine && !$namesForMachines;
        $codes = $this->codes($tenantId, $courseId, array_values(array_map(static fn (array $person): int => (int) $person['contact_id'], $people)));
        $overall = ['total' => array_sum(array_column($rows, 'total')), 'correct' => array_sum(array_column($rows, 'correct'))];

        return [
            'learners' => count($people),
            'shown' => true,
            'overall' => $overall,
            'by_facet_value' => $tally('JOIN learn_item_facet_values f ON f.tenant_id = r.tenant_id AND f.item_id = r.item_id', 'f.facet_value_id', true),
            'by_skill' => $tally('JOIN learn_item_skills s ON s.tenant_id = r.tenant_id AND s.item_id = r.item_id', 's.skill_id', true),
            'rows' => $hidden ? self::byCode(array_values(array_map(fn (array $person): array => [
                // No contact id, no group, and in the order of the codes: neither
                // a list of customers nor moving one learner to another group
                // tells which code is whose.
                'learner' => $codes[(int) $person['contact_id']],
                'contact_id' => null,
            ] + ($rows[(int) $person['contact_id']] ?? $empty), $people))) : array_values(array_map(fn (array $person): array => [
                'learner' => (string) $person['name'],
                'contact_id' => (int) $person['contact_id'],
                'group' => $person['group_ref'] === null ? null : (string) $person['group_ref'],
            ] + ($rows[(int) $person['contact_id']] ?? $empty), $people)),
        ];
    }

    /**
     * Codes for the learners of one answer, never two the same: the few that
     * clash get a longer code (at 1,000 learners, eight letters clash about
     * once in two million courses).
     *
     * @param list<int> $contactIds
     *
     * @return array<int, string>
     */
    private function codes(int $tenantId, int $courseId, array $contactIds): array
    {
        $codes = [];
        foreach ($contactIds as $id) {
            $codes[$id] = $this->code($tenantId, $courseId, $id);
        }
        $counts = array_count_values($codes);
        foreach ($codes as $id => $code) {
            if ($counts[$code] > 1) {
                $codes[$id] = $this->code($tenantId, $courseId, $id, 16);
            }
        }

        return $codes;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private static function byCode(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['learner'], (string) $b['learner']));

        return $rows;
    }

    /** The same learner in the same course gets the same code; nobody can turn it back. */
    public function code(int $tenantId, int $courseId, int $contactId, int $length = 8): string
    {
        $h = hash_hmac('sha256', 'learn-code|' . $tenantId . '|' . $courseId . '|' . $contactId, $this->secret);
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $letters[hexdec(substr($h, $i * 2, 2)) % 32];
        }

        return 'L-' . $out;
    }
}
