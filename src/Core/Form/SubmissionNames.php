<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;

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
