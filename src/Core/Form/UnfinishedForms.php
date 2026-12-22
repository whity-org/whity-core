<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;

/**
 * Who started a form and has not sent it (WHIT-1762), for the form's owners: how
 * many, and at which step they stopped. Numbers only. A draft stays its author's own,
 * so nothing here returns a name or an answer.
 */
final class UnfinishedForms
{
    public function __construct(
        private readonly PDO $db,
        private readonly FormFieldRepository $fields,
    ) {
    }

    /**
     * @param array<string, mixed> $form A normalized `forms` row.
     * @return array{total: int, steps: list<array{key: ?string, title: array<string, string>|null, count: int}>, review: int, can_remind: int}
     */
    public function summary(array $form): array
    {
        $tenantId = (int) $form['tenant_id'];
        $formId = (int) $form['id'];
        $fields = $this->fields->listForForm($tenantId, $formId);
        $sections = FormRenderer::sectionsOf($fields, FormRenderer::sectionMeta($form));
        $counts = array_fill(0, count($sections), 0);
        $review = 0;
        $total = 0;
        $canRemind = 0;

        foreach ($this->started($tenantId, $formId) as $row) {
            $total++;
            $canRemind += $row['can_remind'] ? 1 : 0;
            $at = self::stoppedAt($sections, $fields, $row['data'], $row['step']);
            if ($at['review']) {
                $review++;
            } elseif ($at['section'] !== null) {
                $counts[$at['section']]++;
            }
        }

        $steps = [];
        foreach ($sections as $index => $section) {
            $steps[] = ['key' => $section['key'], 'title' => $section['title'], 'count' => $counts[$index]];
        }

        return ['total' => $total, 'steps' => $steps, 'review' => $review, 'can_remind' => $canRemind];
    }

    /**
     * People with answers saved and nothing sent. `can_remind`: an active member who
     * has had no reminder about this form and has not stopped them.
     *
     * @return list<array{profile_id: int, data: array<string, mixed>, step: ?int, can_remind: bool}>
     */
    public function started(int $tenantId, int $formId): array
    {
        $stmt = $this->db->prepare(
            "SELECT d.profile_id, d.data, d.step,
                    CASE WHEN r.id IS NULL OR (r.sent_count = 0 AND r.stopped_at IS NULL) THEN 1 ELSE 0 END AS untouched,
                    CASE WHEN EXISTS (SELECT 1 FROM memberships m
                                       WHERE m.tenant_id = d.tenant_id AND m.profile_id = d.profile_id AND m.status = 'active')
                         THEN 1 ELSE 0 END AS member
               FROM form_drafts d
               LEFT JOIN form_draft_reminders r ON r.form_id = d.form_id AND r.profile_id = d.profile_id AND r.tenant_id = d.tenant_id
              WHERE d.tenant_id = :tenant_id AND d.form_id = :form_id
                AND NOT EXISTS (SELECT 1 FROM form_submissions s
                                 WHERE s.tenant_id = d.tenant_id AND s.form_id = d.form_id AND s.submitted_by_profile_id = d.profile_id)
              ORDER BY d.id"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $data = json_decode((string) $row['data'], true);
            if (!is_array($data) || $data === []) {
                continue; // Opened, with nothing answered.
            }
            $out[] = [
                'profile_id' => (int) $row['profile_id'],
                'data' => $data,
                'step' => $row['step'] === null ? null : (int) $row['step'],
                'can_remind' => (int) $row['untouched'] === 1 && (int) $row['member'] === 1,
            ];
        }

        return $out;
    }

    /**
     * Where a draft stopped, worked out as the page does (`form-fill.tsx`): a section
     * with nothing to ask this person is left out, and Review comes after the last.
     *
     * @param list<array{key: ?string, field_keys: list<string>, title: array<string, string>|null, description: array<string, string>|null}> $sections
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed>       $data
     * @return array{section: ?int, number: int, total: int, review: bool} `section` is the place in `$sections`; `total` is 1 for a form without steps.
     */
    public static function stoppedAt(array $sections, array $fields, array $data, ?int $step): array
    {
        $visible = FieldCondition::visibility($fields, $data);
        $shown = [];
        foreach ($sections as $index => $section) {
            foreach ($section['field_keys'] as $key) {
                if (($visible[$key] ?? true) !== false) {
                    $shown[] = $index;
                    break;
                }
            }
        }
        if (count($shown) <= 1) {
            return ['section' => $shown[0] ?? null, 'number' => 1, 'total' => 1, 'review' => false];
        }
        $at = min(max(0, $step ?? 0), count($shown));

        return ['section' => $shown[$at] ?? null, 'number' => $at + 1, 'total' => count($shown) + 1, 'review' => $at === count($shown)];
    }
}
