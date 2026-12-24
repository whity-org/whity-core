<?php

declare(strict_types=1);

namespace Whity\Core\Form;

/**
 * What one submission is about, in the applicant's own words (WHIT-1858).
 *
 * Every application to one form carries the form's name, so a list of eleven of
 * them would say the same thing eleven times. A form that asks for a title says
 * which one it is: the first text question whose key is `title` or ends in
 * `_title`, such as `project_title`. Null when it asks for none, or while that
 * answer is empty; the form's name is then all there is to say.
 */
final class SubmissionHeadline
{
    private const MAX = 200;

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
        foreach ($fields as $field) {
            $key = (string) ($field['field_key'] ?? '');
            if (!in_array($field['field_type'] ?? null, [FieldType::TEXT, FieldType::TEXTAREA], true)
                || ($key !== 'title' && !str_ends_with($key, '_title'))) {
                continue;
            }
            $answer = $data[$key] ?? null;
            if (is_string($answer) && ($text = trim((string) preg_replace('/\s+/u', ' ', $answer))) !== '') {
                return mb_strlen($text) > self::MAX ? mb_substr($text, 0, self::MAX - 1) . '…' : $text;
            }
        }

        return null;
    }
}
