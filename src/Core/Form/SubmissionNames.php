<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;
use Whity\Core\i18n\LocalizedText;

/**
 * What tells one submission of a form from the next (WHIT-1856): the title its
 * sender gave it, such as a study's, and who sent it.
 *
 * For notices to people who may open the submission and see who sent it. The
 * caller decides that; this only reads.
 *
 * THE TITLE is found by {@see SubmissionHeadline}. Without one, the reference
 * stands in.
 */
final class SubmissionNames
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The forms' names by language, for lists and notices that would otherwise
     * say them in one language (WHIT-1869).
     *
     * @param list<int> $submissionIds
     * @return array<int, array<string, string>> by submission
     */
    public function forms(int $tenantId, array $submissionIds): array
    {
        $ids = array_values(array_unique(array_filter($submissionIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT s.id, f.name FROM form_submissions s
               JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = ? AND s.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute([$tenantId, ...$ids]);
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(int) $row['id']] = LocalizedText::decode($row['name'], languages: LocalizedText::BILINGUAL);
        }

        return $names;
    }

    /**
     * When each was first sent (WHIT-2151). Sending one again after changes
     * doesn't move it.
     *
     * @param list<int> $submissionIds
     * @return array<int, string> by submission
     */
    public function sentAt(int $tenantId, array $submissionIds): array
    {
        $ids = array_values(array_unique(array_filter($submissionIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT id, submitted_at FROM form_submissions
              WHERE tenant_id = ? AND id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute([$tenantId, ...$ids]);
        $sent = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sent[(int) $row['id']] = (string) $row['submitted_at'];
        }

        return $sent;
    }

    /**
     * A route's title in Arabic when it is only the form's name, else the title
     * itself: a title somebody chose stays as they wrote it.
     *
     * @param array<string, string> $names the form's, by language
     */
    public static function inArabic(string $title, array $names): string
    {
        return in_array($title, $names, true) ? ($names['ar'] ?? $title) : $title;
    }

    /** @return array{title: ?string, applicant: ?string} */
    public function of(int $tenantId, int $submissionId): array
    {
        $stmt = $this->db->prepare(
            'SELECT s.form_id, s.data, s.reference, p.display_name FROM form_submissions s
               LEFT JOIN profiles p ON p.id = s.submitted_by_profile_id
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = :tenant_id)
              WHERE s.tenant_id = :tenant_id AND s.id = :id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $submissionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return ['title' => null, 'applicant' => null];
        }
        $fields = (new FormFieldRepository($this->db))->listForForm($tenantId, (int) $row['form_id']);
        $answers = is_string($row['data'] ?? null) ? json_decode($row['data'], true) : null;

        return [
            'title' => SubmissionHeadline::of($fields, $answers) ?? SubmissionHeadline::line($row['reference']),
            'applicant' => SubmissionHeadline::line($row['display_name']),
        ];
    }
}
