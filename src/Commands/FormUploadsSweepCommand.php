<?php

declare(strict_types=1);

namespace Whity\Commands;

use Whity\Core\Form\FormUploadSweeper;
use Whity\Core\Form\UnsentUploadsSwitch;

/**
 * Cron command: sweep form uploads nobody ever submitted.
 *
 * A `file` answer's bytes are written BEFORE the submission exists — they have
 * to be, because a person attaches the file while they are still filling the
 * form in. Every abandoned form therefore leaves an object in a tenant's storage
 * that nothing will ever reference. {@see FormUploadSweeper} explains why a TTL
 * is the right answer and what the alternatives cost; this class is the way an
 * operator runs it.
 *
 * Usage:
 *   php public/index.php form-uploads:sweep [--ttl=86400] [--limit=500]
 *   php public/index.php form-uploads:sweep --dry-run    counts all of them, deletes nothing
 *   php public/index.php form-uploads:sweep --hourly=on --files=<that count>
 *   php public/index.php form-uploads:sweep --hourly=off
 *
 * Cron schedule (see docs/wiki/Cron-Operations.md):
 *   30 3 * * * php /var/www/whity/public/index.php form-uploads:sweep
 *
 * With `--hourly=on` the scheduler runs the same pass every hour (WHIT-1913), so
 * cron is only for a deployment without the scheduler and the queue worker. It is
 * off until somebody turns it on ({@see UnsentUploadsSwitch}).
 *
 * THE COUNTS ARE PRINTED, INCLUDING THE BAD ONE. `unreachable` is the number of
 * objects that could not be deleted or found; their rows stay and a later pass
 * tries again.
 *
 * The exit code is 0 even with unreachable objects — they are a storage-backend
 * problem to investigate, not a reason for a scheduler to treat the sweep as
 * having failed and alert on every run.
 */
final class FormUploadsSweepCommand
{
    public function __construct(
        private readonly FormUploadSweeper $sweeper,
        private readonly UnsentUploadsSwitch $switch,
    ) {
    }

    /**
     * @param list<string> $argv Arguments AFTER the command name.
     */
    public function execute(array $argv = []): int
    {
        $ttl = self::intOpt($argv, 'ttl', FormUploadSweeper::DEFAULT_TTL_SECONDS);
        $limit = self::intOpt($argv, 'limit', 500);

        // Anything that isn't known stops here: a mistyped --dry-run must not delete.
        foreach ($argv as $arg) {
            if ($arg !== '--dry-run' && preg_match('/^--(ttl|limit|hourly|files)=/', $arg) !== 1) {
                fwrite(STDERR, "Unknown option {$arg}. Nothing was deleted.\n");

                return 1;
            }
        }

        $hourly = preg_grep('/^--(hourly|files)=/', $argv) ?: [];
        if ($hourly !== []) {
            return $this->hourly(array_values($argv));
        }

        try {
            if (in_array('--dry-run', $argv, true)) {
                $found = $this->sweeper->count($ttl);
                echo ($found['complete'] ? '' : 'At least ') . "{$found['files']} unclaimed form uploads "
                    . "({$found['bytes']} bytes, TTL {$ttl}s) would be deleted; {$found['held']} are kept for a draft. "
                    . "Nothing was deleted\n";
                echo $this->switch->on()
                    ? "Deleting them once an hour is ON. To stop it: form-uploads:sweep --hourly=off\n"
                    : 'Deleting them once an hour is off. '
                        . ($ttl === FormUploadSweeper::DEFAULT_TTL_SECONDS ? "To turn it on: form-uploads:sweep --hourly=on --files={$found['files']}" : '') . "\n";

                return 0;
            }
            $result = $this->sweeper->sweep($ttl, $limit);
        } catch (\Throwable $e) {
            // Named, not swallowed: a sweep that cannot reach the database is an
            // operator problem, and a silent success would let storage grow
            // unbounded while the cron log said everything was fine.
            fwrite(STDERR, 'Form-upload sweep failed: ' . $e->getMessage() . "\n");

            return 1;
        }

        echo "Swept {$result['swept']} unclaimed form uploads "
            . "(TTL {$ttl}s); {$result['unreachable']} objects could not be deleted\n";

        return 0;
    }

    /**
     * Turns the hourly deletion on or off (WHIT-1913). On needs the number of files
     * it would delete, as `--dry-run` just said it, so nobody starts a deletion
     * without having read how much goes.
     *
     * @param list<string> $argv
     */
    private function hourly(array $argv): int
    {
        try {
            if ($argv === ['--hourly=off']) {
                $this->switch->set(false);
                echo "Deleting files of forms that were never sent, once an hour, is off now\n";

                return 0;
            }
            sort($argv);
            if (count($argv) !== 2 || $argv[1] !== '--hourly=on' || preg_match('/^--files=(\d{1,9})$/', $argv[0], $given) !== 1) {
                fwrite(STDERR, "Use --hourly=off, or --hourly=on --files=<the number --dry-run says>. Nothing was changed.\n");

                return 1;
            }
            $found = $this->sweeper->count();
            if ((int) $given[1] !== $found['files']) {
                fwrite(STDERR, "It would delete {$found['files']} files ({$found['bytes']} bytes) now, not {$given[1]}. Nothing was changed. Look with --dry-run first.\n");

                return 1;
            }
            $this->switch->set(true);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'Nothing was changed: ' . $e->getMessage() . "\n");

            return 1;
        }
        echo "On. The {$found['files']} files ({$found['bytes']} bytes) go within the next hours, up to 500 an hour, and later ones a day after they were added\n";

        return 0;
    }

    /**
     * @param list<string> $argv
     */
    private static function intOpt(array $argv, string $name, int $default): int
    {
        foreach ($argv as $arg) {
            if (str_starts_with($arg, "--{$name}=")) {
                $value = (int) substr($arg, strlen($name) + 3);

                return $value > 0 ? $value : $default;
            }
        }

        return $default;
    }
}
