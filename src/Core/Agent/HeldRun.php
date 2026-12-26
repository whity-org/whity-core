<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * Says that what runs now has already waited after its approval (WHIT-2154),
 * so nothing in it waits a second time: an agent's message goes at the moment
 * the person was told, not five minutes later, and it offers no undo that
 * would no longer work.
 */
final class HeldRun
{
    private static bool $active = false;

    /**
     * @template T
     * @param \Closure(): T $run
     * @return T
     */
    public static function during(\Closure $run): mixed
    {
        $before = self::$active;
        self::$active = true;
        try {
            return $run();
        } finally {
            self::$active = $before;
        }
    }

    public static function active(): bool
    {
        return self::$active;
    }
}
