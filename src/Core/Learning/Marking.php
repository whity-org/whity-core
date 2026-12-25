<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

/**
 * Marks one answer to one question version (design 57, section 3). Fixed
 * rules only; nothing here guesses. The phone marks the same way so tutor
 * mode works offline, and the server's mark is the one stored.
 *
 *  - one answer and true or false: exactly the one right choice;
 *  - several answers: exactly the right set, no more and no fewer;
 *  - a number: within the tolerance, inclusive.
 */
final class Marking
{
    /** The L1 types a question may be published with. */
    public const TYPES = ['mcq_single', 'mcq_multi', 'true_false', 'numeric'];

    /**
     * @param array<string, mixed> $answerKey the version's `answer_key`
     * @param array<string, mixed> $answer    the learner's answer: `{"choices": [...]}` or `{"value": n}`
     */
    public static function isCorrect(string $type, array $answerKey, array $answer): bool
    {
        return match ($type) {
            'mcq_single', 'true_false' => self::choices($answer) !== null
                && count(self::choices($answer)) === 1
                && self::choices($answer) === self::set($answerKey['correct'] ?? null),
            'mcq_multi' => self::choices($answer) !== null
                && self::choices($answer) !== []
                && self::choices($answer) === self::set($answerKey['correct'] ?? null),
            'numeric' => self::number($answer['value'] ?? null) !== null
                && self::number($answerKey['value'] ?? null) !== null
                && abs(self::number($answer['value']) - self::number($answerKey['value']))
                    <= max(0.0, self::number($answerKey['tolerance'] ?? 0) ?? 0.0) + 1e-9,
            default => throw new \InvalidArgumentException('Not a question type learning marks: ' . $type),
        };
    }

    /**
     * Whether an answer has the shape its type needs, before it is stored.
     *
     * @param array<mixed> $answer
     */
    public static function isWellFormed(string $type, array $answer): bool
    {
        return match ($type) {
            'mcq_single', 'true_false' => ($c = self::choices($answer)) !== null && count($c) === 1,
            'mcq_multi' => ($c = self::choices($answer)) !== null && $c !== [],
            'numeric' => self::number($answer['value'] ?? null) !== null,
            default => false,
        };
    }

    /**
     * Only the parts of an answer that are marked: `choices` for choice
     * questions, `value` for numbers. Anything else a phone sends is not
     * stored. Call after {@see self::isWellFormed()}.
     *
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed>
     */
    public static function stored(string $type, array $answer): array
    {
        return $type === 'numeric' ? ['value' => $answer['value']] : ['choices' => self::choices($answer) ?? []];
    }

    /**
     * @param array<mixed> $answer
     *
     * @return list<string>|null
     */
    private static function choices(array $answer): ?array
    {
        return self::set($answer['choices'] ?? null);
    }

    /** @return list<string>|null sorted, without repeats */
    private static function set(mixed $ids): ?array
    {
        if (!is_array($ids) || !array_is_list($ids)) {
            return null;
        }
        $out = [];
        foreach ($ids as $id) {
            if (!is_string($id) || $id === '' || strlen($id) > 64) {
                return null;
            }
            $out[$id] = true;
        }
        $out = array_keys($out);
        sort($out, SORT_STRING);

        return array_map('strval', $out);
    }

    private static function number(mixed $n): ?float
    {
        return is_int($n) || (is_float($n) && is_finite($n)) ? (float) $n : null;
    }
}
