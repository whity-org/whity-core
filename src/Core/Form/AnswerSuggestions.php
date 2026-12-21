<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;

/**
 * What a form's author sets up for one question in the guided way (WHIT-1710), on
 * `form_fields.suggestions` (migration 464):
 *
 *   {"suggest": [RULE, ...], "quick": [QUICK, ...], "own_answer": true}
 *
 * A RULE fills the question in, marked as a suggestion the person may change. The
 * first rule that applies and has something to say is used. Each says where the
 * answer comes from, with exactly one of:
 *
 *   {"value": "no"}                                     this answer
 *   {"date": {"from": "today", "days": 30}}             a date after today
 *   {"date": {"from": "start_date", "years": 1}}        a date after another answer
 *   {"account": "profile.email"}                        a {@see PrefillSource}
 *   {"answer": "contact_name"}                          another answer in the form
 *   {"last_submission": true}                           what they sent last time
 *
 * and may add `"when"`: one {@see FieldCondition}, or a list that must all hold.
 *
 * A QUICK answer is only ever put in by a tap: `{"text": {"en": ..., "ar": ...}}`, with
 * an optional short `label`, or `{"date": {...}}` on a date question. A text with three
 * underscores in a row is a starter with blanks, and is refused until they are filled
 * in ({@see hasBlankLeft()}).
 *
 * NEVER SUGGESTED: files, signatures, tick boxes (a declaration or a consent is the
 * person's own act), and any question marked `own_answer`. That is refused when it is
 * set up and left out again when the form is drawn.
 *
 * The browser works the rules out, because they follow the answers as they are typed
 * (`web/components/forms/suggestions.ts`). What it can't know, the person's account and
 * last submission, is turned into plain values first ({@see SuggestionResolver}).
 *
 * Stateless, worker-safe.
 */
final class AnswerSuggestions
{
    /** Kinds of question that may be suggested an answer. */
    public const TYPES = [
        FieldType::TEXT, FieldType::TEXTAREA, FieldType::NUMBER, FieldType::DATE, FieldType::SELECT, FieldType::MULTISELECT,
    ];

    private const SOURCES = ['value', 'date', 'account', 'answer', 'last_submission'];
    private const RULES_MAX = 10;
    private const CONDITIONS_MAX = 10;
    private const QUICK_MAX = 8;
    private const TEXT_MAX = 2000;
    private const LABEL_MAX = 80;
    /** A hundred years, in any unit. */
    private const OFFSET_MAX = ['years' => 100, 'months' => 1200, 'days' => 36600];
    private const BLANK = '/_{3,}/';

    private function __construct()
    {
    }

    /**
     * One question's suggestions from a request, as they are stored. Null when there is
     * nothing in them.
     *
     * @return array<string, mixed>|null
     *
     * @throws FormRejectedException When the shape is wrong.
     */
    public static function parse(mixed $raw, string $at = 'suggestions'): ?array
    {
        if ($raw === null || $raw === []) {
            return null;
        }
        if (!is_array($raw) || array_is_list($raw)) {
            throw new FormRejectedException("{$at} must be an object or null");
        }
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['suggest', 'quick', 'own_answer'], true)) {
                throw new FormRejectedException("{$at}.{$key} is not known. Use suggest, quick or own_answer");
            }
        }

        $suggest = [];
        foreach (self::listOf($raw['suggest'] ?? [], "{$at}.suggest", self::RULES_MAX) as $i => $rule) {
            $suggest[] = self::rule($rule, "{$at}.suggest[{$i}]");
        }
        $quick = [];
        foreach (self::listOf($raw['quick'] ?? [], "{$at}.quick", self::QUICK_MAX) as $i => $one) {
            $quick[] = self::quick($one, "{$at}.quick[{$i}]");
        }
        $own = $raw['own_answer'] ?? false;
        if (!is_bool($own)) {
            throw new FormRejectedException("{$at}.own_answer must be true or false");
        }

        $out = ($suggest === [] ? [] : ['suggest' => $suggest])
            + ($quick === [] ? [] : ['quick' => $quick])
            + ($own ? ['own_answer' => true] : []);

        return $out === [] ? null : $out;
    }

    /**
     * Refuse suggestions this form could not use: on a question that is never
     * suggested, naming a question it doesn't have, an answer the question would not
     * take, or two questions that wait for each other.
     *
     * @param list<array<string, mixed>> $fields The whole field set, each with `suggestions`.
     * @param list<string>|null $only Check these questions; null checks them all.
     *
     * @throws FormRejectedException Naming the first offending question.
     */
    public static function assertAuthorable(array $fields, ?array $only = null): void
    {
        $byKey = array_column($fields, null, 'field_key');
        foreach ($byKey as $key => $field) {
            $set = $field['suggestions'] ?? null;
            if (!is_array($set) || ($only !== null && !in_array($key, $only, true))) {
                continue;
            }
            $problem = self::problem($field, $set, $byKey);
            if ($problem !== null) {
                throw new FormRejectedException("Field '{$key}': {$problem}", '', null, null, (string) $key);
            }
            self::assertNoLoop((string) $key, $byKey);
        }
    }

    /**
     * A form's questions with these suggestions in place of the ones they had.
     *
     * @param list<array<string, mixed>> $fields
     * @param mixed $byKey One question's suggestions by its key, as a request or a file gives them.
     * @return list<array<string, mixed>>
     *
     * @throws FormRejectedException When a key is not on the form, or its suggestions don't fit.
     */
    public static function forForm(array $fields, mixed $byKey): array
    {
        if (!is_array($byKey) || ($byKey !== [] && array_is_list($byKey))) {
            throw new FormRejectedException('fields must be an object of suggestions keyed by field key');
        }
        $unknown = array_diff(array_map('strval', array_keys($byKey)), array_column($fields, 'field_key'));
        if ($unknown !== []) {
            throw new FormRejectedException('Not on this form: ' . implode(', ', $unknown));
        }
        $after = array_map(
            static fn (array $field): array => ['suggestions' => self::parse($byKey[$field['field_key']] ?? null, (string) $field['field_key'])] + $field,
            $fields,
        );
        self::assertAuthorable($after);

        return $after;
    }

    /**
     * What a page needs to suggest answers, by question key: `rules` with every
     * personal one already a plain value, and `quick`. A rule that no longer fits the
     * form (its question was removed, its choice renamed) is left out, not an error.
     *
     * @param list<array<string, mixed>> $fields The questions this person is asked.
     * @param callable(string $source): ?string $account
     * @param callable(): array<string, mixed>  $last What they sent last time, by question key.
     * @return array<string, array{rules: list<array<string, mixed>>, quick: list<array<string, mixed>>}>
     */
    public static function forPage(array $fields, callable $account, callable $last): array
    {
        $byKey = array_column($fields, null, 'field_key');
        $out = [];
        foreach ($byKey as $key => $field) {
            $set = $field['suggestions'] ?? null;
            if (!is_array($set) || self::neverSuggested($field, $set) !== null) {
                continue;
            }
            $rules = [];
            foreach ($set['suggest'] ?? [] as $rule) {
                if (self::ruleProblem($field, $rule, $byKey) !== null) {
                    continue;
                }
                $value = match (true) {
                    isset($rule['account']) => $account((string) $rule['account']),
                    isset($rule['last_submission']) => $last()[$key] ?? null,
                    default => $rule['value'] ?? null,
                };
                if (isset($rule['date']) || isset($rule['answer'])) {
                    $rules[] = $rule;
                } elseif ($value !== null && ($taken = self::taken($field, $value)) !== null) {
                    $rules[] = (isset($rule['when']) ? ['when' => $rule['when']] : []) + ['value' => $taken];
                }
            }
            $quick = array_values(array_filter(
                $set['quick'] ?? [],
                static fn (array $one): bool => self::quickProblem($field, $one, $byKey) === null,
            ));
            if ($rules !== [] || $quick !== []) {
                $out[(string) $key] = ['rules' => $rules, 'quick' => $quick];
            }
        }

        return $out;
    }

    /**
     * Suggestions that would, untouched, leave required questions unasked: worth a
     * second look, since the person may never learn they were there. `value` is null
     * when the answer isn't known until somebody fills the form in.
     *
     * @param list<array<string, mixed>> $fields The whole field set, each with `suggestions`.
     * @return list<array{field_key: string, value: mixed, hides: list<string>}>
     */
    public static function warnings(array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $key = (string) $field['field_key'];
            foreach ($field['suggestions']['suggest'] ?? [] as $rule) {
                $value = $rule['value'] ?? null;
                $hides = self::hiddenBy($fields, $key, $value);
                $warning = ['field_key' => $key, 'value' => $value, 'hides' => $hides];
                // Two rules may suggest the same answer.
                if ($hides !== [] && !in_array($warning, $out, true)) {
                    $out[] = $warning;
                }
            }
        }

        return $out;
    }

    /**
     * Whether an answer still has a blank from the starter text it was given.
     *
     * @param array<string, mixed> $field
     */
    public static function hasBlankLeft(array $field, string $answer): bool
    {
        if (preg_match(self::BLANK, $answer) !== 1) {
            return false;
        }
        foreach ($field['suggestions']['quick'] ?? [] as $one) {
            if (preg_match(self::BLANK, implode(' ', $one['text'] ?? [])) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private static function rule(mixed $raw, string $at): array
    {
        if (!is_array($raw)) {
            throw new FormRejectedException("{$at} must be an object");
        }
        $given = array_values(array_filter(self::SOURCES, static fn (string $s): bool => array_key_exists($s, $raw)));
        if (count($given) !== 1 || array_diff(array_keys($raw), [...self::SOURCES, 'when']) !== []) {
            throw new FormRejectedException("{$at} needs exactly one of " . implode(', ', self::SOURCES) . ', and may have when');
        }
        $source = $given[0];
        $value = $raw[$source];
        $rule = match ($source) {
            'date' => ['date' => self::offset($value, "{$at}.date")],
            'account' => is_string($value) && PrefillSource::isBacked($value)
                ? ['account' => $value]
                : throw new FormRejectedException("{$at}.account must be one of: " . implode(', ', PrefillSource::backed())),
            'answer' => ['answer' => self::key($value, "{$at}.answer")],
            'last_submission' => $value === true
                ? ['last_submission' => true]
                : throw new FormRejectedException("{$at}.last_submission must be true"),
            default => $value !== null && $value !== '' && $value !== []
                ? ['value' => $value]
                : throw new FormRejectedException("{$at}.value is empty"),
        };

        $when = $raw['when'] ?? null;
        if ($when === null || $when === []) {
            return $rule;
        }
        $conditions = [];
        foreach (self::listOf(is_array($when) && !array_is_list($when) ? [$when] : $when, "{$at}.when", self::CONDITIONS_MAX) as $i => $one) {
            $conditions[] = FieldCondition::parse($one) ?? throw new FormRejectedException("{$at}.when[{$i}] is empty");
        }

        return ['when' => $conditions] + $rule;
    }

    /** @return array<string, mixed> */
    private static function quick(mixed $raw, string $at): array
    {
        if (!is_array($raw) || isset($raw['text']) === isset($raw['date']) || array_diff(array_keys($raw), ['text', 'date', 'label']) !== []) {
            throw new FormRejectedException("{$at} needs a text or a date, and may have a label");
        }
        try {
            $label = ($raw['label'] ?? null) === null ? null : LocalizedText::label($raw['label'], "{$at}.label");
            $text = isset($raw['text']) ? LocalizedText::label($raw['text'], "{$at}.text") : null;
        } catch (LocalizedTextRejected $e) {
            throw new FormRejectedException($e->clientMessage, '', $e);
        }
        foreach ([[$label, self::LABEL_MAX, 'label'], [$text, self::TEXT_MAX, 'text']] as [$words, $most, $name]) {
            foreach ($words ?? [] as $one) {
                if (mb_strlen($one) > $most) {
                    throw new FormRejectedException("{$at}.{$name} must be {$most} characters or fewer");
                }
            }
        }

        return ($label === null ? [] : ['label' => $label])
            + ($text !== null ? ['text' => $text] : ['date' => self::offset($raw['date'], "{$at}.date")]);
    }

    /** @return array<string, int|string> */
    private static function offset(mixed $raw, string $at): array
    {
        if (!is_array($raw) || array_diff(array_keys($raw), ['from', 'years', 'months', 'days']) !== []) {
            throw new FormRejectedException("{$at} may have from, years, months and days");
        }
        $out = ['from' => self::key($raw['from'] ?? 'today', "{$at}.from")];
        foreach (self::OFFSET_MAX as $unit => $most) {
            $count = $raw[$unit] ?? 0;
            if (!is_int($count) || abs($count) > $most) {
                throw new FormRejectedException("{$at}.{$unit} must be a whole number, {$most} at most");
            }
            if ($count !== 0) {
                $out[$unit] = $count;
            }
        }

        return $out;
    }

    private static function key(mixed $raw, string $at): string
    {
        return is_string($raw) && preg_match(FormFieldRepository::KEY_PATTERN, $raw) === 1
            ? $raw
            : throw new FormRejectedException("{$at} must name a question on this form");
    }

    /** @return list<mixed> */
    private static function listOf(mixed $raw, string $at, int $most): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > $most) {
            throw new FormRejectedException("{$at} must be a list of {$most} at most");
        }

        return $raw;
    }

    /**
     * Why nothing may be put into this question, or null.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $set
     */
    private static function neverSuggested(array $field, array $set): ?string
    {
        if (!in_array($field['field_type'] ?? null, self::TYPES, true)) {
            return "a {$field['field_type']} question is never suggested an answer";
        }

        return ($set['own_answer'] ?? false) === true ? 'the person must answer this themselves, so it takes no suggestions' : null;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $set
     * @param array<string, array<string, mixed>> $byKey
     */
    private static function problem(array $field, array $set, array $byKey): ?string
    {
        if (!isset($set['suggest']) && !isset($set['quick'])) {
            return null;
        }
        $never = self::neverSuggested($field, $set);
        if ($never !== null) {
            return $never;
        }
        foreach ($set['suggest'] ?? [] as $rule) {
            if (($problem = self::ruleProblem($field, $rule, $byKey)) !== null) {
                return $problem;
            }
        }
        foreach ($set['quick'] ?? [] as $one) {
            if (($problem = self::quickProblem($field, $one, $byKey)) !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $rule
     * @param array<string, array<string, mixed>> $byKey
     */
    private static function ruleProblem(array $field, array $rule, array $byKey): ?string
    {
        $type = (string) $field['field_type'];
        foreach ($rule['when'] ?? [] as $condition) {
            $named = (string) $condition['field'];
            if (!isset($byKey[$named])) {
                return "its suggestion depends on '{$named}', which is not on this form";
            }
            if ($named === $field['field_key']) {
                return 'its suggestion cannot depend on its own answer';
            }
        }
        if (isset($rule['date'])) {
            return self::dateProblem($field, $rule['date'], $byKey);
        }
        if (isset($rule['answer'])) {
            $source = $byKey[$rule['answer']] ?? null;
            if ($source === null || $rule['answer'] === $field['field_key']) {
                return "its suggestion copies '{$rule['answer']}', which is not another question on this form";
            }
            $from = (string) $source['field_type'];
            $fits = $from === $type
                || ($type === FieldType::TEXT && in_array($from, [FieldType::NUMBER, FieldType::DATE], true))
                || ($type === FieldType::TEXTAREA && in_array($from, [FieldType::TEXT, FieldType::NUMBER, FieldType::DATE], true));

            return $fits ? null : "a {$from} answer cannot be copied into a {$type} question";
        }
        if (isset($rule['account']) && !in_array($type, [FieldType::TEXT, FieldType::TEXTAREA], true)) {
            return 'a detail from the account needs a text question';
        }
        if (array_key_exists('value', $rule) && self::taken($field, $rule['value']) === null) {
            return 'it would not accept the answer suggested for it';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $one
     * @param array<string, array<string, mixed>> $byKey
     */
    private static function quickProblem(array $field, array $one, array $byKey): ?string
    {
        if (isset($one['date'])) {
            return self::dateProblem($field, $one['date'], $byKey);
        }

        return in_array($field['field_type'], [FieldType::TEXT, FieldType::TEXTAREA], true) ? null : 'a quick text needs a text question';
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $date
     * @param array<string, array<string, mixed>> $byKey
     */
    private static function dateProblem(array $field, array $date, array $byKey): ?string
    {
        if ($field['field_type'] !== FieldType::DATE) {
            return 'a date can only be suggested on a date question';
        }
        $from = $date['from'];

        return $from === 'today' || ($from !== $field['field_key'] && ($byKey[$from]['field_type'] ?? null) === FieldType::DATE)
            ? null
            : "its date counts from '{$from}', which is not another date question on this form";
    }

    /**
     * The answer as the question would store it, or null when it would refuse it.
     *
     * @param array<string, mixed> $field
     */
    private static function taken(array $field, mixed $value): mixed
    {
        $key = (string) $field['field_key'];
        try {
            $checked = SubmissionValidator::validate([['visible_when' => null, 'is_required' => false] + $field], [$key => $value]);
        } catch (FormRejectedException) {
            return null;
        }

        return $checked['values'][$key] ?? null;
    }

    /**
     * The questions a question's suggestions wait for.
     *
     * @param array<string, mixed> $field
     * @return list<string>
     */
    private static function waitsFor(array $field): array
    {
        $keys = [];
        foreach ($field['suggestions']['suggest'] ?? [] as $rule) {
            $keys = [...$keys, ...array_column($rule['when'] ?? [], 'field'), $rule['answer'] ?? 'today', $rule['date']['from'] ?? 'today'];
        }

        return array_values(array_unique(array_diff($keys, ['today'])));
    }

    /** @param array<string, array<string, mixed>> $byKey */
    private static function assertNoLoop(string $start, array $byKey): void
    {
        $seen = [];
        $next = self::waitsFor($byKey[$start]);
        while ($next !== []) {
            $key = array_pop($next);
            if ($key === $start) {
                throw new FormRejectedException("Field '{$start}': its suggestion waits for a question that waits for it", '', null, null, $start);
            }
            if (!isset($seen[$key]) && isset($byKey[$key])) {
                $seen[$key] = true;
                $next = [...$next, ...self::waitsFor($byKey[$key])];
            }
        }
    }

    /**
     * Required questions left unasked when `$key` is answered `$value`, or that could be
     * when the value isn't known.
     *
     * @param list<array<string, mixed>> $fields
     * @return list<string>
     */
    private static function hiddenBy(array $fields, string $key, mixed $value): array
    {
        $answered = is_int($value) || is_float($value) ? (string) $value : $value;
        $hidden = [];
        do {
            $before = count($hidden);
            foreach ($fields as $field) {
                $rule = $field['visible_when'] ?? null;
                $of = $rule['field'] ?? null;
                if ($of === null || isset($hidden[$field['field_key']])) {
                    continue;
                }
                if (isset($hidden[$of])) {
                    $hidden[$field['field_key']] = $field;
                } elseif ($of === $key && !isset($rule['answered'])) {
                    // Just the two of them, as if the first is asked.
                    $asked = $value !== null && FieldCondition::visibility(
                        [['visible_when' => null] + array_column($fields, null, 'field_key')[$key], $field],
                        [$key => $answered],
                    )[$field['field_key']];
                    if (!$asked) {
                        $hidden[$field['field_key']] = $field;
                    }
                }
            }
        } while (count($hidden) > $before);

        return array_keys(array_filter($hidden, static fn (array $field): bool => ($field['is_required'] ?? false) === true));
    }
}
