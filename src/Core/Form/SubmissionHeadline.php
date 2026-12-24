<?php

declare(strict_types=1);

namespace Whity\Core\Form;

/**
 * What one submission is about, in its sender's own words (WHIT-1858).
 *
 * Every application to one form carries the form's name, so a list of eleven of
 * them, or an email about one, would not say which. The title is the answer of
 * the question that asks for one: by its key, as the approval certificate finds
 * it, or by its label. Short text answers only, on one line, so nothing else a
 * person wrote ends up in a list or an email. Null when the form asks for none,
 * or while that answer is empty.
 */
final class SubmissionHeadline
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

    private function __construct()
    {
    }

    /**
     * @param list<array<string, mixed>> $fields the form's, in order
     * @param mixed $data the answers
     */
    public static function of(array $fields, mixed $data): ?string
    {
        if (!is_array($data)) {
            return null;
        }
        $byKey = [];
        $byLabel = null;
        foreach ($fields as $field) {
            if (!in_array($field['field_type'] ?? null, [FieldType::TEXT, FieldType::TEXTAREA], true)) {
                continue;
            }
            $key = (string) ($field['field_key'] ?? '');
            $answer = self::line($data[$key] ?? null);
            if ($answer === null) {
                continue;
            }
            $byKey[$key] = $answer;
            if ($byLabel === null && self::asksForATitle($field['label'] ?? null)) {
                $byLabel = $answer;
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
    public static function line(mixed $value): ?string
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

    private static function asksForATitle(mixed $labels): bool
    {
        foreach (is_array($labels) ? $labels : [] as $label) {
            foreach (self::LABELS as $pattern) {
                if (is_string($label) && preg_match($pattern, $label) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
