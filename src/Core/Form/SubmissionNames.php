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
 * THE TITLE is the answer of the question that asks for one: by its key, as the
 * approval certificate finds it, or by its label. Short answers only, so nothing
 * else a person wrote ends up in an email. Without one, the reference stands in.
 */
final class SubmissionNames
{
    private const MAX = 120;

    private const KEYS = [
        'project_title', 'title', 'subject', 'study_title', 'research_title', 'application_title',
        'proposal_title', 'thesis_title', 'paper_title',
    ];

    /** Never a bare "title", which may ask for Dr or Ms, nor a bare "عنوان", which may ask for an address. */
    private const LABELS = [
        '/\b(project|study|research|application|proposal|thesis|paper) title\b|\btitle of (the|your)\b/iu',
        '/عنوان (المشروع|البحث|الدراسة|الطلب|المقترح|الرسالة|الأطروحة|الورقة)/u',
    ];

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
        $answers = is_string($row['data'] ?? null) ? json_decode($row['data'], true) : null;

        return [
            'title' => $this->title($tenantId, (int) $row['form_id'], is_array($answers) ? $answers : []) ?? self::line($row['reference']),
            'applicant' => self::line($row['display_name']),
        ];
    }

    /** @param array<array-key, mixed> $answers */
    private function title(int $tenantId, int $formId, array $answers): ?string
    {
        $byKey = [];
        $byLabel = null;
        foreach ((new FormFieldRepository($this->db))->listForForm($tenantId, $formId) as $field) {
            if (!in_array($field['field_type'], [FieldType::TEXT, FieldType::TEXTAREA], true)) {
                continue;
            }
            $key = (string) $field['field_key'];
            $answer = self::line($answers[$key] ?? null);
            if ($answer === null) {
                continue;
            }
            $byKey[$key] = $answer;
            foreach (is_array($field['label'] ?? null) ? $field['label'] : [] as $label) {
                foreach (self::LABELS as $pattern) {
                    if ($byLabel === null && is_string($label) && preg_match($pattern, $label) === 1) {
                        $byLabel = $answer;
                    }
                }
            }
        }
        foreach (self::KEYS as $key) {
            if (isset($byKey[$key])) {
                return $byKey[$key];
            }
        }

        return $byLabel;
    }

    /** One line of plain text, cut to a length a subject line holds. */
    private static function line(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value));
        if ($value === '') {
            return null;
        }

        return mb_strlen($value) > self::MAX ? rtrim(mb_substr($value, 0, self::MAX - 1)) . '…' : $value;
    }
}
