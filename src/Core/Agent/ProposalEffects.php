<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * What one call of a list would do that a person must hear before anything else
 * (WHIT-2294): cost money, send a message, delete something.
 *
 * Each is yes, no, or not known, and "no" is a promise: it is said only for a call
 * in the short lists below, with arguments core knows. Everything else is not known,
 * and the screen says so. A wrong calm sentence is worse than a long list.
 *
 * Taskaat may tell other people or systems about a task by its own rules, which core
 * can't see, so whether a task sends a message is never "no" here.
 */
final class ProposalEffects
{
    public const YES     = 'yes';
    public const NO      = 'no';
    public const UNKNOWN = 'unknown';

    /** Permissions whose undoable calls never move money. */
    private const NO_MONEY = ['contacts', 'tags', 'fields'];

    /**
     * And those that tell nobody. Not contacts: a new or changed one goes to the
     * webhooks a workspace set up, and what those do core can't see.
     */
    private const TELL_NOBODY = ['tags', 'fields'];

    /** Taskaat's own tools => every argument core knows the meaning of. One it doesn't know makes the call not known. */
    private const TASKS = [
        'taskaat_create_task'        => ['project_id', 'text', 'detail', 'priority', 'due_date', 'section_id', 'milestones'],
        'taskaat_update_task'        => ['task_id', 'text', 'detail', 'priority', 'status', 'due_date', 'blocked_by', 'enforce_blocked_by'],
        'taskaat_complete_task'      => ['task_id'],
        'taskaat_uncomplete_task'    => ['task_id'],
        'taskaat_add_milestone'      => ['task_id', 'text'],
        'taskaat_complete_milestone' => ['task_id', 'index'],
        self::RULES                  => ['task_id', 'contract'],
    ];

    /** Sets the whole list of what "done" means, so rules somebody wrote may go: never "deletes nothing". */
    private const RULES = 'taskaat_set_output_contract';

    /**
     * @param string|null          $path        the route it runs, or null when it runs none
     * @param string|null          $method      the route's method
     * @param array<string, mixed> $arguments
     * @param list<string>         $permissions what the call needs
     * @return array{money: string, message: string, deletes: string}
     */
    public static function of(string $tool, ?string $path, ?string $method, array $arguments, array $permissions, ?int $undoWindowSeconds): array
    {
        if ($path === null) {
            // Taken back it starts nothing; given, a runner may start the task by itself, and what that costs core can't see.
            if (($arguments['agent_ready'] ?? null) === false) {
                unset($arguments['agent_ready']);
            }
            $known = isset(self::TASKS[$tool]) && array_diff(array_map('strval', array_keys($arguments)), self::TASKS[$tool]) === [];

            return ['money' => $known ? self::NO : self::UNKNOWN, 'message' => self::UNKNOWN, 'deletes' => $known && $tool !== self::RULES ? self::NO : self::UNKNOWN];
        }

        $kind     = ProposalKind::of($path, ProposalTier::of($permissions, $undoWindowSeconds));
        $deletes  = strtoupper((string) $method) === 'DELETE';
        $change   = $kind === ProposalKind::CHANGE && ($undoWindowSeconds ?? 0) > 0;
        $noMoney  = $change && self::allIn($permissions, self::NO_MONEY);
        // Archiving or merging takes something out of the lists under a plain POST.
        $removes  = preg_match('#/(archive|merge|remove|delete)(/|$)#', $path) === 1;

        return [
            'money'   => match (true) {
                in_array($kind, [ProposalKind::MONEY, ProposalKind::ORDER], true) => self::YES,
                $noMoney => self::NO,
                default => self::UNKNOWN,
            },
            'message' => match (true) {
                in_array($kind, [ProposalKind::ORDER, ProposalKind::LETTER, ProposalKind::MESSAGE], true) => self::YES,
                $change && self::allIn($permissions, self::TELL_NOBODY) => self::NO,
                default => self::UNKNOWN,
            },
            'deletes' => $deletes ? self::YES : ($noMoney && !$removes ? self::NO : self::UNKNOWN),
        ];
    }

    /**
     * @param list<string> $permissions
     * @param list<string> $areas
     */
    private static function allIn(array $permissions, array $areas): bool
    {
        return $permissions !== [] && array_filter($permissions, static fn (string $permission): bool => !in_array(explode(':', $permission, 2)[0], $areas, true)) === [];
    }

    /**
     * Whether a task is asked for as urgent: only where the field is Taskaat's own.
     *
     * @param array<string, mixed> $arguments
     */
    public static function isHighPriority(string $tool, array $arguments): bool
    {
        return isset(self::TASKS[$tool]) && in_array($arguments['priority'] ?? null, ['rush', 'high'], true);
    }
}
