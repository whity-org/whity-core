<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use Throwable;
use Whity\Core\Setup\SetupChecks;
use Whity\Database\Database;

/**
 * `php bin/whity-cli doctor` (WHIT-1760): what to change on this installation,
 * the same list the admin Stats page shows. Run it in the app container, whose
 * settings it reads:
 *
 *   docker compose exec -u www-data frankenphp php bin/whity-cli doctor
 *
 * Exit codes, for a deploy script: 0 nothing to change, 1 something to change
 * (each with its fix), 2 it could not check.
 */
final class DoctorCommand implements CliCommand
{
    /** @param (\Closure(): SetupChecks)|null $checks Tests replace it. */
    public function __construct(private readonly ?\Closure $checks = null)
    {
    }

    /** @param array<int, string> $argv */
    public function execute(array $argv): int
    {
        if ($argv !== []) {
            fwrite(STDERR, "Usage: doctor\n");

            return 2;
        }
        try {
            $found = ($this->checks !== null ? ($this->checks)() : new SetupChecks(Database::connect()->getPdo()))->run();
        } catch (Throwable $e) {
            fwrite(STDERR, 'Could not check: ' . $e->getMessage() . "\n");

            return 2;
        }
        if ($found === []) {
            echo "Nothing to change.\n";

            return 0;
        }
        foreach ($found as $check) {
            echo "- {$check->problem}\n  Fix: {$check->fix}\n";
        }

        return 1;
    }
}
