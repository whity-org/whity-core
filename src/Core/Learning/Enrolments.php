<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use PDO;

/**
 * Who learns and who teaches (design 57, sections 3, 4 and 8). A learner
 * reaches a course only through their own active enrolment; a teacher reads
 * only the courses, or the one group, they teach. Every query binds the
 * workspace.
 */
final class Enrolments
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function enrol(int $tenantId, int $courseId, int $contactId, ?string $group = null): void
    {
        $this->own($tenantId, 'contacts', $contactId, 'Customer');
        $this->own($tenantId, 'learn_courses', $courseId, 'Course');
        $now = Clock::at();
        $update = $this->db->prepare(
            "UPDATE learn_enrolments SET status = 'active', group_ref = :g, ended_at = NULL, updated_at = :at
              WHERE tenant_id = :t AND course_id = :c AND contact_id = :p"
        );
        $update->execute([':g' => $group, ':at' => $now, ':t' => $tenantId, ':c' => $courseId, ':p' => $contactId]);
        if ($update->rowCount() === 0) {
            $this->db->prepare(
                'INSERT INTO learn_enrolments (tenant_id, course_id, contact_id, group_ref, started_at) VALUES (:t, :c, :p, :g, :at)'
            )->execute([':t' => $tenantId, ':c' => $courseId, ':p' => $contactId, ':g' => $group, ':at' => $now]);
        }
    }

    /** Ends it; the data stays for the keeping time (section 5). */
    public function end(int $tenantId, int $courseId, int $contactId, ?\DateTimeImmutable $at = null): void
    {
        $this->db->prepare(
            "UPDATE learn_enrolments SET status = 'ended', ended_at = :at, updated_at = :at
              WHERE tenant_id = :t AND course_id = :c AND contact_id = :p AND status = 'active'"
        )->execute([':at' => Clock::at($at), ':t' => $tenantId, ':c' => $courseId, ':p' => $contactId]);
    }

    /**
     * The course ids the caller's contacts are actively enrolled in.
     *
     * @param list<int> $contactIds
     *
     * @return array<int, int> course id => the contact enrolled in it
     */
    public function activeCourses(int $tenantId, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($contactIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT e.course_id, e.contact_id FROM learn_enrolments e
               JOIN learn_courses c ON c.tenant_id = e.tenant_id AND c.id = e.course_id AND c.status = 'published'
              WHERE e.tenant_id = ? AND e.status = 'active' AND e.contact_id IN ({$in})
              ORDER BY e.course_id, e.contact_id"
        );
        $stmt->execute([$tenantId, ...$contactIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['course_id']] ??= (int) $row['contact_id'];
        }

        return $out;
    }

    /**
     * The contact through which the caller learns in this course; 404 when
     * none of their contacts is actively enrolled, so a course they aren't in
     * looks like no course at all.
     *
     * @param list<int> $contactIds
     */
    public function learnerIn(int $tenantId, int $courseId, array $contactIds): int
    {
        $courses = $this->activeCourses($tenantId, $contactIds);
        if (!isset($courses[$courseId])) {
            throw LearningRefused::notFound('Course');
        }

        return $courses[$courseId];
    }

    public function addTeacher(int $tenantId, int $courseId, int $profileId, ?string $group = null): void
    {
        $this->own($tenantId, 'learn_courses', $courseId, 'Course');
        $member = $this->db->prepare("SELECT 1 FROM memberships WHERE tenant_id = :t AND profile_id = :p AND status = 'active' AND kind <> 'customer'");
        $member->execute([':t' => $tenantId, ':p' => $profileId]);
        if ($member->fetchColumn() === false) {
            throw LearningRefused::notFound('Member of staff');
        }
        $exists = $this->db->prepare(
            "SELECT 1 FROM learn_teachers WHERE tenant_id = :t AND course_id = :c AND profile_id = :p AND COALESCE(group_ref, '') = :g"
        );
        $exists->execute([':t' => $tenantId, ':c' => $courseId, ':p' => $profileId, ':g' => $group ?? '']);
        if ($exists->fetchColumn() === false) {
            $this->db->prepare('INSERT INTO learn_teachers (tenant_id, course_id, profile_id, group_ref) VALUES (:t, :c, :p, :g)')
                ->execute([':t' => $tenantId, ':c' => $courseId, ':p' => $profileId, ':g' => $group]);
        }
    }

    public function removeTeacher(int $tenantId, int $courseId, int $profileId): void
    {
        $this->db->prepare('DELETE FROM learn_teachers WHERE tenant_id = :t AND course_id = :c AND profile_id = :p')
            ->execute([':t' => $tenantId, ':c' => $courseId, ':p' => $profileId]);
    }

    /**
     * What a teacher may read of a course: null when they don't teach it (the
     * caller answers 404), every group when they teach the whole course, or
     * the groups they teach.
     *
     * @return array{all: bool, groups: list<string>}|null
     */
    public function teaches(int $tenantId, int $courseId, int $profileId): ?array
    {
        $stmt = $this->db->prepare('SELECT group_ref FROM learn_teachers WHERE tenant_id = :t AND course_id = :c AND profile_id = :p');
        $stmt->execute([':t' => $tenantId, ':c' => $courseId, ':p' => $profileId]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($rows === []) {
            return null;
        }
        $all = in_array(null, $rows, true);

        return ['all' => $all, 'groups' => $all ? [] : array_values(array_map('strval', $rows))];
    }

    private function own(int $tenantId, string $table, int $id, string $what): void
    {
        $stmt = $this->db->prepare("SELECT 1 FROM {$table} WHERE tenant_id = :t AND id = :i");
        $stmt->execute([':t' => $tenantId, ':i' => $id]);
        if ($stmt->fetchColumn() === false) {
            throw LearningRefused::notFound($what);
        }
    }
}
