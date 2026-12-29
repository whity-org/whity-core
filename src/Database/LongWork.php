<?php

declare(strict_types=1);

namespace Whity\Database;

/**
 * Work a web request may do that rightly needs longer than one page's limit
 * (WHIT-2032). Each has a name and a higher limit; none has "no limit". Anything
 * longer than these belongs in a background job.
 */
enum LongWork: string
{
    /** A plugin's migrations when it is turned on: the command line's own limits. */
    case PluginMigrations = 'plugin migrations';

    /**
     * Writing down what a payment provider answered. The money has moved, so
     * the record waits longer for its turn than a page does.
     */
    case Payments = 'payments';

    /** Running or undoing an import: up to 5,000 rows in one transaction, lost as a whole when it gives up. */
    case Imports = 'imports';

    /** Milliseconds one statement may take. */
    public function queryMs(): int
    {
        return match ($this) {
            self::PluginMigrations => 1_800_000,
            self::Payments, self::Imports => 60_000,
        };
    }

    /** Milliseconds one statement may wait for a lock. */
    public function lockMs(): int
    {
        return match ($this) {
            self::PluginMigrations => 5_000,
            self::Payments, self::Imports => 30_000,
        };
    }
}
