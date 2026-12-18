<?php

declare(strict_types=1);

namespace Whity\Core\Assistant;

use Closure;
use Throwable;

/**
 * What needs the caller today, one short line per area (WHIT-1633, the Whity
 * app's morning briefing).
 *
 * Each area is a closure that answers for ONE person in ONE workspace:
 *
 *  - `null`: the person may not see this area, so the line is left out (a
 *    briefing never says "0 overdue invoices" to someone who can't read
 *    invoices);
 *  - an array: `count` plus the one or two facts that make the line useful
 *    (`oldest_days`, `first_at`, a few `items`);
 *  - a throw: the area is named in `unavailable` and the rest is still served,
 *    so the app says "invoices couldn't be checked", never "nothing to do"
 *    (the same rule as `/api/me/waiting`).
 *
 * The order of the areas is the order of the lines. Only facts, no wording:
 * the app writes the sentences in the person's language.
 */
final class Briefing
{
    public const APPROVALS = 'approvals';
    public const WAITING = 'waiting';
    public const OVERDUE_INVOICES = 'overdue_invoices';
    public const APPOINTMENTS_TODAY = 'appointments_today';
    public const CUSTOMERS_WAITING = 'customers_waiting';
    public const GOALS_OFF_TRACK = 'goals_off_track';

    /**
     * @param array<string, Closure(int, int): ?array<string, mixed>> $areas key => (tenantId, profileId) => section
     */
    public function __construct(private readonly array $areas)
    {
    }

    /**
     * @return array{sections: list<array<string, mixed>>, unavailable: list<string>}
     */
    public function for(int $tenantId, int $profileId): array
    {
        $sections = [];
        $unavailable = [];
        foreach ($this->areas as $key => $area) {
            try {
                $section = $area($tenantId, $profileId);
            } catch (Throwable $e) {
                \Whity\Core\Log\ScrubbedErrorLog::failure("[Briefing] {$key} failed", $e);
                $unavailable[] = $key;
                continue;
            }
            if ($section === null) {
                continue;
            }
            $sections[] = ['key' => $key] + $section + ['count' => 0];
        }

        return ['sections' => $sections, 'unavailable' => $unavailable];
    }

    /** Whole days from `$date` (Y-m-d) to `$today` (Y-m-d), never below zero. */
    public static function daysSince(string $date, string $today): int
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($today, 0, 10));
        if ($from === false || $to === false) {
            return 0;
        }

        return max(0, (int) $from->diff($to)->format('%r%a'));
    }
}
