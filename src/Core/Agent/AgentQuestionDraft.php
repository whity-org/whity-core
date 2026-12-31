<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * One question as an assistant sent it (WHIT-2274), checked: a short question,
 * two to four different answers to choose from, and which one it suggests.
 *
 * Anything that doesn't fit is refused with a sentence the assistant can act on,
 * never cut: a question that lost its end could be answered wrongly.
 */
final class AgentQuestionDraft
{
    public const MAX_QUESTION = 200;
    public const MAX_TEXT = 500;
    public const MAX_OPTION = 80;
    public const MIN_OPTIONS = 2;
    public const MAX_OPTIONS = 4;
    public const MAX_LINK = 1000;

    /** @param list<string> $options */
    private function __construct(
        public readonly string $question,
        public readonly ?string $reason,
        public readonly array $options,
        /** Which of the options it suggests, counted from 0. */
        public readonly int $suggested,
        public readonly ?string $suggestedWhy,
        public readonly ?string $notChecked,
        public readonly ?string $against,
        public readonly ?string $link,
        /** UTC, `Y-m-d H:i:s`. */
        public readonly ?string $dueAt,
        public readonly bool $urgent,
    ) {
    }

    /**
     * @param array<string, mixed> $sent
     * @throws \InvalidArgumentException with what to put right
     */
    public static function from(array $sent, int $now): self
    {
        $question = self::text($sent, 'question', self::MAX_QUESTION)
            ?? throw new \InvalidArgumentException('question is missing: write what you want to know, in one sentence.');

        $options = is_array($sent['options'] ?? null) ? array_values($sent['options']) : [];
        if (count($options) < self::MIN_OPTIONS || count($options) > self::MAX_OPTIONS) {
            throw new \InvalidArgumentException('Give 2 to 4 options to choose from.');
        }
        $words = [];
        foreach ($options as $option) {
            $word = ProposalDoubts::line($option);
            if ($word === null || mb_strlen($word) > self::MAX_OPTION) {
                throw new \InvalidArgumentException('Each option is a short answer of at most ' . self::MAX_OPTION . ' characters.');
            }
            $words[] = $word;
        }
        if (count(array_unique(array_map(mb_strtolower(...), $words))) !== count($words)) {
            throw new \InvalidArgumentException('Two options say the same. Make each one different.');
        }

        $suggested = $sent['suggested'] ?? null;
        if (!is_int($suggested) || $suggested < 1 || $suggested > count($words)) {
            throw new \InvalidArgumentException('suggested is the number of the option you suggest, counted from 1.');
        }

        return new self(
            $question,
            self::text($sent, 'reason'),
            $words,
            $suggested - 1,
            self::text($sent, 'why'),
            self::text($sent, 'notChecked'),
            self::text($sent, 'against'),
            self::link($sent['link'] ?? null),
            self::due($sent['due'] ?? null, $now),
            ($sent['urgent'] ?? false) === true,
        );
    }

    /** @param array<string, mixed> $sent */
    private static function text(array $sent, string $field, int $most = self::MAX_TEXT): ?string
    {
        $value = $sent[$field] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException("{$field} must be text.");
        }
        $text = ProposalDoubts::line($value);
        if ($text !== null && mb_strlen($text) > $most) {
            throw new \InvalidArgumentException("{$field} is too long: at most {$most} characters.");
        }

        return $text;
    }

    /** A web address a person may open: https only, and never one that hides where it goes. */
    private static function link(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $parts = is_string($value) && strlen($value) <= self::MAX_LINK && preg_match('/^[\x21-\x7E]+$/', $value) === 1 && !str_contains($value, '\\')
            ? parse_url($value)
            : false;
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('link must be a full https:// address, with no name or password in it.');
        }

        return (string) $value;
    }

    private static function due(mixed $value, int $now): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $at = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1 ? strtotime($value) : false;
        if ($at === false || $at <= $now) {
            throw new \InvalidArgumentException('due must be a time to come with its time zone, such as 2027-01-15T16:00:00+03:00.');
        }

        return gmdate('Y-m-d H:i:s', $at);
    }
}
