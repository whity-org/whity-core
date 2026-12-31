<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

/**
 * A template's questions (WHIT-1488, design section 44 §12 P6): each has one
 * or several answers, and each answer adds options or takes them out. The
 * questions are checked when the template is saved; the answers when someone
 * gives them, against the questions as they are then.
 *
 * The options start as the template's own. The chosen answers are applied in
 * the questions' order, so a later answer wins. What another option needs
 * still comes with it ({@see Proposals::create()}).
 *
 * @phpstan-type Answer array{key: string, text: array<string, string>, hint: array<string, string>, add: list<string>, remove: list<string>}
 * @phpstan-type Question array{key: string, text: array<string, string>, hint: array<string, string>, kind: string, required: bool, animation: ?string, answers: list<Answer>}
 * @phpstan-type Answered array{key: string, text: array<string, string>, answers: list<array{key: string, text: array<string, string>}>}
 */
final class GuidedQuestions
{
    public const KINDS = ['one', 'several'];
    public const MAX_QUESTIONS = 20;
    public const MAX_ANSWERS = 12;

    /**
     * Questions as they are stored, from what was typed. A question or answer
     * without a key gets one; a key stays when its text changes.
     *
     * @param list<string> $optionKeys the catalog's options
     * @return list<Question>
     */
    public static function checked(mixed $raw, array $optionKeys): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_QUESTIONS) {
            throw ProposalsRejectedException::field('questions', 'questions is a list of up to ' . self::MAX_QUESTIONS . ' questions', code: 'questions_many', more: ['max' => self::MAX_QUESTIONS]);
        }
        $out = [];
        $keys = self::keys($raw, 'q', 'questions');
        foreach ($raw as $i => $q) {
            $at = 'questions.' . $i;
            $kind = $q['kind'] ?? 'one';
            if (!in_array($kind, self::KINDS, true)) {
                throw ProposalsRejectedException::field($at . '.kind', 'A question takes one answer or several');
            }
            $animation = $q['animation'] ?? null;
            if ($animation !== null && (!is_string($animation) || preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $animation) !== 1)) {
                throw ProposalsRejectedException::field($at . '.animation', 'Choose an animation from the list');
            }
            $answers = $q['answers'] ?? null;
            if (!is_array($answers) || !array_is_list($answers) || $answers === [] || count($answers) > self::MAX_ANSWERS) {
                throw ProposalsRejectedException::field($at . '.answers', 'A question has 1 to ' . self::MAX_ANSWERS . ' answers', code: 'answers_many', more: ['max' => self::MAX_ANSWERS]);
            }
            $answerKeys = self::keys($answers, 'a', $at . '.answers');
            $checked = [];
            foreach ($answers as $j => $a) {
                $where = $at . '.answers.' . $j;
                $add = self::options($a['add'] ?? [], $optionKeys, $where . '.add');
                $remove = self::options($a['remove'] ?? [], $optionKeys, $where . '.remove');
                if (array_intersect($add, $remove) !== []) {
                    throw ProposalsRejectedException::field($where . '.remove', 'An answer can\'t add an option and take it out', code: 'adds_and_removes');
                }
                $checked[] = [
                    'key' => $answerKeys[$j], 'text' => ProposalText::required($a['text'] ?? null, $where . '.text', 200),
                    'hint' => ProposalText::optional($a['hint'] ?? null, $where . '.hint', 500), 'add' => $add, 'remove' => $remove,
                ];
            }
            $out[] = [
                'key' => $keys[$i], 'text' => ProposalText::required($q['text'] ?? null, $at . '.text', 200),
                'hint' => ProposalText::optional($q['hint'] ?? null, $at . '.hint', 500), 'kind' => $kind,
                'required' => ($q['required'] ?? false) === true, 'animation' => $animation, 'answers' => $checked,
            ];
        }

        return $out;
    }

    /** @return list<Question> */
    public static function stored(mixed $json): array
    {
        $questions = is_string($json) && $json !== '' ? json_decode($json, true) : null;

        return is_array($questions) ? array_values($questions) : [];
    }

    /**
     * The answers given, worded as the questions are now.
     *
     * @param list<Question> $questions
     * @param mixed $raw question key => the keys of its chosen answers
     * @return list<Answered>
     */
    public static function answered(array $questions, mixed $raw): array
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw ProposalsRejectedException::field('answers', 'answers is the chosen answers of each question, by key');
        }
        if (array_diff(array_map('strval', array_keys($raw)), array_column($questions, 'key')) !== []) {
            throw self::changed();
        }
        $out = [];
        foreach ($questions as $q) {
            $chosen = $raw[$q['key']] ?? [];
            if (!is_array($chosen) || !array_is_list($chosen) || array_filter($chosen, static fn (mixed $v): bool => !is_string($v)) !== []) {
                throw ProposalsRejectedException::field('answers.' . $q['key'], 'Each question lists the keys of its chosen answers');
            }
            if (array_diff($chosen, array_column($q['answers'], 'key')) !== []) {
                throw self::changed();
            }
            $picked = array_values(array_filter($q['answers'], static fn (array $a): bool => in_array($a['key'], $chosen, true)));
            if ($q['kind'] === 'one' && count($picked) > 1) {
                throw ProposalsRejectedException::field('answers.' . $q['key'], 'This question takes one answer', code: 'one_answer');
            }
            if ($q['required'] && $picked === []) {
                throw ProposalsRejectedException::field('answers.' . $q['key'], 'This question needs an answer', code: 'needs_answer');
            }
            $out[] = ['key' => $q['key'], 'text' => $q['text'], 'answers' => array_map(static fn (array $a): array => ['key' => $a['key'], 'text' => $a['text']], $picked)];
        }

        return $out;
    }

    /**
     * The options to start from: the template's own, changed by the answers.
     *
     * @param list<array{key: string, minutes?: ?int}> $picks
     * @param list<Question> $questions
     * @param list<Answered> $answered
     * @return list<array{key: string, minutes?: ?int}>
     */
    public static function picks(array $picks, array $questions, array $answered): array
    {
        $byKey = array_column($picks, null, 'key');
        $chosen = array_map(static fn (array $a): array => array_column($a['answers'], 'key'), array_column($answered, null, 'key'));
        foreach ($questions as $q) {
            foreach ($q['answers'] as $a) {
                if (!in_array($a['key'], $chosen[$q['key']] ?? [], true)) {
                    continue;
                }
                foreach ($a['remove'] as $key) {
                    unset($byKey[$key]);
                }
                foreach ($a['add'] as $key) {
                    $byKey[$key] ??= ['key' => $key, 'minutes' => null];
                }
            }
        }

        return array_values($byKey);
    }

    /** @param list<Question> $questions changes whenever the questions do */
    public static function version(array $questions): string
    {
        return substr(hash('sha256', (string) json_encode($questions, JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    public static function changed(): ProposalsRejectedException
    {
        return ProposalsRejectedException::conflict('The questions have changed. Open them again to answer them as they are now', 'questions_changed');
    }

    /**
     * @param array<int, mixed> $rows
     * @return array<int, string>
     */
    private static function keys(array $rows, string $prefix, string $field): array
    {
        $used = [];
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                throw ProposalsRejectedException::field($field . '.' . $i, 'Each one has its text', code: 'text_empty');
            }
            $key = $row['key'] ?? null;
            if ($key === null || $key === '') {
                continue;
            }
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1 || in_array($key, $used, true)) {
                throw ProposalsRejectedException::field($field . '.' . $i . '.key', 'A key is small letters, digits and _, and is used once');
            }
            $used[$i] = $key;
        }
        $next = 1;
        foreach (array_keys($rows) as $i) {
            if (isset($used[$i])) {
                continue;
            }
            while (in_array($prefix . $next, $used, true)) {
                ++$next;
            }
            $used[$i] = $prefix . $next;
        }

        return $used;
    }

    /**
     * @param list<string> $optionKeys
     * @return list<string>
     */
    private static function options(mixed $raw, array $optionKeys, string $field): array
    {
        if (!is_array($raw) || !array_is_list($raw) || array_filter($raw, static fn (mixed $v): bool => !is_string($v) || !in_array($v, $optionKeys, true)) !== []) {
            throw ProposalsRejectedException::field($field, 'Each one is the key of an option in this catalog', code: 'option_gone');
        }

        return array_values(array_unique($raw));
    }
}
