<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use PDO;
use Whity\Core\Identity\DuplicateProfileEmails;
use Whity\Database\Database;

/**
 * Lists email addresses held by more than one row once case and spaces are
 * ignored (WHIT-1590). Migration 432 leaves them exactly as they were and
 * flags them; nothing here merges or deletes an account.
 *
 *   whity-cli identity:duplicate-emails [--check] [--release]
 *       Lists each shared address with its rows: account, spelling, confirmed,
 *       main address, added. With --check, exits 1 when any is left.
 *       With --release, after you resolved some (removed or changed the
 *       address on the account that should not have it), a flagged row whose
 *       address is no longer shared is lower-cased and goes back under the
 *       unique index.
 */
final class IdentityDuplicateEmailsCommand implements NamedSubcommand, CommandHelp
{
    public function __construct(private readonly ?PDO $pdo = null)
    {
    }

    public function printHelp(string $commandName): bool
    {
        $this->showHelp();

        return true;
    }

    /** @return list<string> */
    public function knownFlags(): array
    {
        return ['--check', '--release'];
    }

    /** @param list<string> $argv */
    public function execute(array $argv, string $commandName): int
    {
        $check = false;
        $release = false;
        foreach ($argv as $arg) {
            if ($arg === 'help' || $arg === '--help' || $arg === '-h') {
                $this->showHelp();

                return 0;
            }
            if ($arg === '--check') {
                $check = true;
            } elseif ($arg === '--release') {
                $release = true;
            } else {
                fwrite(STDERR, "Unknown option: {$arg}\n");
                $this->showHelp();

                return 2;
            }
        }

        $duplicates = new DuplicateProfileEmails($this->pdo ?? Database::connect()->getPdo());

        if ($release) {
            echo sprintf("%d row(s) no longer shared: lower-cased and back under the unique index.\n", $duplicates->release());
        }

        $groups = $duplicates->groups();
        foreach ($groups as $group) {
            $accounts = count(array_unique(array_map(static fn (array $row): int => $row['profile_id'], $group['rows'])));
            echo sprintf(
                "%s: %d rows, %s\n",
                $group['address'],
                count($group['rows']),
                $accounts === 1 ? 'all on one account' : $accounts . ' accounts',
            );
            foreach ($group['rows'] as $row) {
                echo sprintf(
                    "  row %d  account %d  \"%s\"  %s  %s  added %s\n",
                    $row['id'],
                    $row['profile_id'],
                    $row['email'],
                    $row['verified'] ? 'confirmed' : 'unconfirmed',
                    $row['is_primary'] ? 'main address' : 'other address',
                    $row['created_at'],
                );
            }
        }
        echo sprintf("%d shared address(es).\n", count($groups));
        if ($groups !== []) {
            echo "Nothing was merged or deleted. Decide which account keeps each address, remove or change it on the other,\n"
                . "then run: whity-cli identity:duplicate-emails --release\n";
        }

        return $check && $groups !== [] ? 1 : 0;
    }

    private function showHelp(): void
    {
        echo "Usage: whity-cli identity:duplicate-emails [--check] [--release]\n\n";
        echo "Lists email addresses held more than once (ignoring case and spaces). Merges and deletes nothing.\n";
        echo "  --check    exit 1 when any is left\n";
        echo "  --release  first lower-case the flagged rows whose address is no longer shared\n";
    }
}
