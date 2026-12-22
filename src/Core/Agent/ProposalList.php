<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * The rules of one approval for a list of calls (WHIT-1766): one operation, up to
 * 50 items, one card in Approvals, and each item run and undone on its own.
 */
final class ProposalList
{
    /** Failures in a row after which the rest is not run. */
    public const STOP_AFTER = 5;

    public const WAITING  = 'waiting';
    public const DONE     = 'done';
    /** A check or the operation itself said no. */
    public const REFUSED  = 'refused';
    /** It broke. */
    public const FAILED   = 'failed';
    /** Approved, but the ones before it kept failing. */
    public const NOT_RUN  = 'not_run';
    /** The person unticked it. */
    public const LEFT_OUT = 'left_out';

    /**
     * THE SWITCH for decisions about people's applications: the `action` values
     * that may be asked for in a list. Empty: every one is decided on its own.
     * `['approve']` would let approvals, and only those, be asked for together.
     *
     * @var list<string>
     */
    private const DECISIONS_ALLOWED = [];

    /** Routes that decide somebody's application or request. */
    private const DECISION_ROUTES = '#/routes/\{\w+\}/actions$|/agenda/\{\w+\}/decision$#';

    /** Permissions that exist to decide on what people sent. */
    private const DECISION_PERMISSIONS = ['forms:review', 'convening:decide'];

    /** How much of an item's answer is kept. */
    private const MAX_MESSAGE = 1000;

    /** Arguments whose value the card never shows; the same words as the audit trail's. */
    private const HIDDEN = '/password|secret|token|code|hash/i';

    /**
     * Whether a call decides on somebody's application, and so can't be in a list.
     *
     * @param array<string, mixed> $arguments
     * @param list<string>         $allowed
     */
    public static function mustBeDecidedAlone(?string $path, ?string $permission, array $arguments, array $allowed = self::DECISIONS_ALLOWED): bool
    {
        $plain = (string) preg_replace('#\{(\w+):[^}]*\}#', '{$1}', (string) $path);
        if (preg_match(self::DECISION_ROUTES, $plain) !== 1 && !in_array($permission, self::DECISION_PERMISSIONS, true)) {
            return false;
        }

        return !in_array($arguments['action'] ?? null, $allowed, true);
    }

    /**
     * The name a plugin's preview gives an item: its first row, when that row says
     * what the item is (no `before`) rather than what changes.
     */
    public static function nameFrom(mixed $diff): ?string
    {
        $first = is_array($diff) ? ($diff[0] ?? null) : null;
        $name  = is_array($first) && !isset($first['before']) && is_string($first['after'] ?? null) ? trim($first['after']) : '';

        return $name === '' ? null : mb_substr($name, 0, 200);
    }

    /** What an item answered, short enough to keep. */
    public static function message(mixed $result): string
    {
        $text = is_array($result) ? ($result['content'][0]['text'] ?? '') : '';

        return mb_substr(is_string($text) ? $text : '', 0, self::MAX_MESSAGE);
    }

    /**
     * The items as a card, or the app that asked, reads them.
     *
     * @param array<string, mixed> $proposal
     * @param array<int, string>   $names    by position, from {@see ProposalSubjects}
     * @return list<array<string, mixed>>|null null for a proposal of one call
     */
    public static function present(array $proposal, array $names = []): ?array
    {
        if (!is_array($proposal['item_list'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($proposal['item_list']['items'] as $i => $item) {
            $status = (string) $item['status'];
            $out[]  = [
                'item'      => $i + 1,
                'name'      => $names[$i + 1] ?? $item['name'] ?? null,
                'arguments' => self::readable((array) $item['arguments']) ?: new \stdClass(),
                'diff'      => $item['diff'] ?? null,
                // Approved, and the run stopped before reaching it.
                'status'    => $status === self::WAITING && $proposal['status'] === AgentProposalRepository::APPROVED ? self::NOT_RUN : $status,
                'message'   => $item['message'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * The arguments with secret-looking values covered. Their names stay, so the
     * person sees that something is there.
     *
     * @param array<array-key, mixed> $arguments
     * @return array<array-key, mixed>
     */
    private static function readable(array $arguments): array
    {
        foreach ($arguments as $key => $value) {
            $arguments[$key] = match (true) {
                is_string($key) && preg_match(self::HIDDEN, $key) === 1 => '•••',
                is_array($value) => self::readable($value),
                default          => $value,
            };
        }

        return $arguments;
    }
}
