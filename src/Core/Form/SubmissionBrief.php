<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\i18n\LocalizedText;

/**
 * A response in few words, for an AI app (WHIT-2354).
 *
 * The full answer carries every question's definition and every stroke of a
 * drawn signature: 146,000 characters for one real-sized application, and a list
 * of them more than an assistant can read. This says what a person would read:
 * the question, the answer, and who and when.
 *
 * Stateless: worker-safe.
 */
final class SubmissionBrief
{
    /** One response aims to stay under this many characters. */
    public const AIM = 12_000;

    /** How long one text answer may be, tried in turn until the response is short enough. */
    private const CUTS = [1500, 600, 200];

    /** The most rows of a table answer. */
    private const MAX_ROWS = 50;

    /** How long one text answer may be in a list. */
    public const LIST_CUT = 200;

    /** The most responses a short list holds when nobody says. */
    public const LIST_LIMIT = 20;

    /**
     * One line of a list: what it is, where it stands, who sent it.
     *
     * @param array<string, mixed>       $row
     * @param list<array<string, mixed>> $answers the answers asked for
     * @return array<string, mixed>
     */
    public static function row(array $row, string $language, array $answers = []): array
    {
        return array_filter([
            'id'           => $row['id'],
            'reference'    => $row['reference'] ?? null,
            'form_id'      => $row['form_id'],
            'form'         => self::text($row['form_name'] ?? null, $language),
            'state'        => $row['state'] ?? null,
            'current_step' => $row['current_step'] ?? null,
            'late'         => ($row['late'] ?? false) === true ? true : null,
            'sent_by'      => $row['submitted_by_name'] ?? null,
            'sent_at'      => $row['submitted_at'] ?? null,
            'withdrawn_at' => $row['withdrawn_at'] ?? null,
            'document_id'  => $row['document_id'] ?? null,
            'answers'      => $answers === [] ? null : $answers,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * One response with its answers, each beside its question.
     *
     * With $only, just those questions, and their texts in full.
     *
     * @param array<string, mixed>       $row
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, mixed>> $files  this response's files
     * @param array<string, list<array{value: string, label: string}>> $names {@see FormSubmissionRepository::answerNames()}
     * @param list<string>               $only
     * @return array<string, mixed>
     */
    public static function one(array $row, array $fields, array $files, array $names, string $language, array $only = []): array
    {
        $brief = self::row($row, $language);
        foreach ($only === [] ? self::CUTS : [PHP_INT_MAX] as $cut) {
            $read             = self::answers($row['data'] ?? null, $fields, $files, $names, $language, $only, $cut);
            $brief['answers'] = $read['answers'];
            if ($read['empty'] !== []) {
                $brief['not_answered'] = $read['empty'];
            }
            if (mb_strlen((string) json_encode($brief, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= self::AIM) {
                break;
            }
        }

        return $brief;
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, mixed>> $files
     * @param array<string, list<array{value: string, label: string}>> $names
     * @param list<string>               $only
     * @return array{answers: list<array{key: string, question: string, answer: mixed}>, empty: list<string>}
     */
    public static function answers(mixed $data, array $fields, array $files, array $names, string $language, array $only, int $cut): array
    {
        $data    = is_array($data) ? $data : [];
        $people  = [];
        foreach ($names as $type => $options) {
            $people[$type] = array_column($options, 'label', 'value');
        }
        $answers = $empty = [];
        foreach ($fields as $field) {
            $key = (string) ($field['field_key'] ?? '');
            if ($only !== [] && !in_array($key, $only, true)) {
                continue;
            }
            $type  = (string) ($field['field_type'] ?? '');
            $value = $type === FieldType::FILE
                ? self::files($key, $files)
                : self::value($type, $data[$key] ?? null, $field, $people, $language, $cut, $key);
            if ($value === null || $value === '' || $value === []) {
                $empty[] = $key;
                continue;
            }
            $answers[] = ['key' => $key, 'question' => self::text($field['label'] ?? null, $language) ?? $key, 'answer' => $value];
        }

        return ['answers' => $answers, 'empty' => $empty];
    }

    /**
     * @param array<string, mixed>                $field
     * @param array<string, array<string, string>> $people
     */
    private static function value(string $type, mixed $value, array $field, array $people, string $language, int $cut, string $key): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($type === FieldType::SIGNATURE) {
            // Never the drawing: hundreds of points nobody can read as text.
            return is_array($value) ? array_filter([
                'name'      => $value['name'] ?? null,
                'signed_at' => $value['signed_at'] ?? null,
                'drawn'     => isset($value['drawing']) ? true : null,
            ], static fn (mixed $part): bool => $part !== null && $part !== '') : $value;
        }
        if ($type === FieldType::REPEATING) {
            return is_array($value) ? self::table($value, $field, $people, $language, $cut, $key) : null;
        }
        if (is_array($value)) {
            return array_values(array_map(static fn (mixed $one): mixed => self::value($type, $one, $field, $people, $language, $cut, $key), $value));
        }
        if (isset($people[$type])) {
            // A person or unit this reader can't be told about stays unnamed.
            return $people[$type][(string) $value] ?? 'not shown';
        }
        if ($type === FieldType::SELECT || $type === FieldType::MULTISELECT) {
            return self::option($field['options'] ?? null, $value, $language);
        }
        if (is_string($value) && mb_strlen($value) > $cut) {
            return rtrim(mb_substr($value, 0, $cut)) . "… [cut at {$cut} of " . mb_strlen($value) . " characters; answers={$key} gives it in full]";
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed>              $rows
     * @param array<string, mixed>                 $field
     * @param array<string, array<string, string>> $people
     * @return list<mixed>
     */
    private static function table(array $rows, array $field, array $people, string $language, int $cut, string $key): array
    {
        $rules   = $field['validation'] ?? null;
        $rules   = $rules instanceof \stdClass ? get_object_vars($rules) : $rules;
        $columns = array_column(is_array($rules) && is_array($rules['columns'] ?? null) ? array_filter($rules['columns'], is_array(...)) : [], null, 'key');
        $read    = [];
        foreach (array_slice(array_values($rows), 0, $cut === PHP_INT_MAX ? null : self::MAX_ROWS) as $row) {
            $cells = [];
            foreach (is_array($row) ? $row : [] as $name => $cell) {
                $column = $columns[$name] ?? [];
                $shown  = self::value((string) ($column['type'] ?? FieldType::TEXT), $cell, $column, $people, $language, $cut, $key);
                if ($shown !== null && $shown !== '' && $shown !== []) {
                    $label = self::text($column['label'] ?? null, $language) ?? (string) $name;
                    $cells[isset($cells[$label]) ? (string) $name : $label] = $shown;
                }
            }
            if ($cells !== []) {
                $read[] = $cells;
            }
        }
        if (count($rows) > self::MAX_ROWS && $cut !== PHP_INT_MAX) {
            $read[] = '[' . (count($rows) - self::MAX_ROWS) . " more rows; answers={$key} gives them all]";
        }

        return $read;
    }

    /**
     * @param list<array<string, mixed>> $files
     * @return list<array{file_id: int, name: ?string}>
     */
    private static function files(string $key, array $files): array
    {
        $mine = array_filter($files, static fn (array $file): bool => ($file['field_key'] ?? null) === $key);

        return array_values(array_map(static fn (array $file): array => ['file_id' => (int) $file['id'], 'name' => $file['filename'] ?? null], $mine));
    }

    private static function option(mixed $options, mixed $value, string $language): mixed
    {
        foreach (is_array($options) ? $options : [] as $option) {
            if (is_array($option) && is_scalar($value) && is_scalar($option['value'] ?? null) && (string) $option['value'] === (string) $value) {
                return self::text($option['label'] ?? null, $language) ?? $value;
            }
        }

        return $value;
    }

    /** A text in the reader's language, or the one it has. */
    private static function text(mixed $text, string $language): ?string
    {
        if (is_string($text)) {
            $text = LocalizedText::decode($text);
        }
        if (!is_array($text)) {
            return null;
        }
        $filled = array_filter($text, static fn (mixed $one): bool => is_string($one) && trim($one) !== '');

        return $filled[$language] ?? $filled['en'] ?? (array_values($filled)[0] ?? null);
    }
}
