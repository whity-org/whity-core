<?php

declare(strict_types=1);

namespace Tests\Integration;

use Database\Migrations\OneAccountPerEmail;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Cli\Commands\IdentityDuplicateEmailsCommand;
use Whity\Core\Identity\DuplicateProfileEmails;
use Whity\Database\Database;

/**
 * Migration 432 on an install that already holds the same address twice
 * (WHIT-1590): it must lower-case what it safely can, never merge or delete
 * an account, report what it left, still build the unique index, and be safe
 * to run again. The operator's command lists what was left and releases a row
 * once its address is no longer shared.
 */
final class OneAccountPerEmailMigrationRealEngineTest extends TestCase
{
    private PDO $pdo;
    private Database $db;
    private string $errorLog = '';
    private string $previousErrorLog = '';

    /** @var array<string, int> */
    private array $profiles = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->db = Database::withFactory(fn (): PDO => $this->pdo);

        // The table as an install before 432 has it.
        OneAccountPerEmail::down($this->db);

        foreach (['first', 'second', 'lone', 'same', 'spaced'] as $name) {
            $this->profiles[$name] = $this->insertProfile();
        }
        $this->addEmail('first', 'Dup@Example.test', true, true);
        $this->addEmail('second', 'dup@example.test', true, true);
        $this->addEmail('lone', 'Lone.Person@Example.TEST', true, true);
        $this->addEmail('same', 'Same@Example.test', true, true);
        $this->addEmail('same', 'same@example.test', false, false);
        $this->addEmail('spaced', ' spaced@example.test ', true, true);

        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'whit1590');
        $this->previousErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
        if ($this->errorLog !== '' && is_file($this->errorLog)) {
            unlink($this->errorLog);
        }
    }

    public function testItLowerCasesWhatItCanAndLeavesDuplicatesUntouched(): void
    {
        $output = $this->migrate();

        // Not shared: trimmed and lower-cased.
        self::assertSame(['lone.person@example.test'], $this->emailsOf('lone'));
        self::assertSame(['spaced@example.test'], $this->emailsOf('spaced'));

        // Shared: every row still there, exactly as it was, flagged.
        self::assertSame(['Dup@Example.test'], $this->emailsOf('first'));
        self::assertSame(['dup@example.test'], $this->emailsOf('second'));
        self::assertSame(['Same@Example.test', 'same@example.test'], $this->emailsOf('same'));
        self::assertSame(4, (int) $this->scalar('SELECT COUNT(*) FROM profile_emails WHERE email_conflict = TRUE'));
        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM profiles WHERE id IN (' . implode(', ', $this->profiles) . ')'));

        // Reported by ids, once per shared address, in the run's output and the log.
        self::assertSame(2, substr_count($output, 'WHIT-1590: one address is held by 2 rows'));
        self::assertStringContainsString('accounts ' . $this->profiles['first'] . ', ' . $this->profiles['second'], $output);
        self::assertStringContainsString('whity-cli identity:duplicate-emails', (string) file_get_contents($this->errorLog));
        self::assertStringNotContainsString('dup@example.test', $output, 'the report names ids, not addresses');
    }

    public function testTheUniqueIndexHoldsForEveryRowNotLeftForTheOperator(): void
    {
        $this->migrate();

        $this->expectException(\PDOException::class);
        $this->addEmail('first', 'LONE.person@example.test', false, false);
    }

    public function testRunningItAgainChangesNothing(): void
    {
        $this->migrate();
        $before = $this->rows('SELECT id, profile_id, email, email_conflict FROM profile_emails ORDER BY id');

        $this->migrate();

        self::assertSame($before, $this->rows('SELECT id, profile_id, email, email_conflict FROM profile_emails ORDER BY id'));
    }

    public function testTheCommandListsWhatWasLeftAndReleasesItOnceResolved(): void
    {
        $this->migrate();
        $command = new IdentityDuplicateEmailsCommand($this->pdo);

        ob_start();
        $exit = $command->execute(['--check'], 'identity:duplicate-emails');
        $listing = (string) ob_get_clean();

        self::assertSame(1, $exit);
        self::assertStringContainsString("dup@example.test: 2 rows, 2 accounts", $listing);
        self::assertStringContainsString("same@example.test: 2 rows, all on one account", $listing);
        self::assertStringContainsString('account ' . $this->profiles['first'] . '  "Dup@Example.test"  confirmed  main address', $listing);
        self::assertStringContainsString('2 shared address(es).', $listing);

        // The operator decides: the second account gives the address up.
        $this->pdo->exec('DELETE FROM profile_emails WHERE profile_id = ' . $this->profiles['second']);

        ob_start();
        $exit = $command->execute(['--release'], 'identity:duplicate-emails');
        $after = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('1 row(s) no longer shared', $after);
        self::assertStringContainsString('1 shared address(es).', $after);
        self::assertSame(['dup@example.test'], $this->emailsOf('first'));
        self::assertCount(1, (new DuplicateProfileEmails($this->pdo))->groups());

        // Released rows are under the index again.
        $this->expectException(\PDOException::class);
        $this->addEmail('second', 'DUP@example.test', true, true);
    }

    private function migrate(): string
    {
        ob_start();
        try {
            OneAccountPerEmail::up($this->db);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    /** @return list<string> */
    private function emailsOf(string $name): array
    {
        $stmt = $this->pdo->prepare('SELECT email FROM profile_emails WHERE profile_id = ? ORDER BY id');
        $stmt->execute([$this->profiles[$name]]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function addEmail(string $name, string $email, bool $verified, bool $primary): void
    {
        $this->pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, ?, ?, NOW())'
        )->execute([$this->profiles[$name], $email, $verified ? 1 : 0, $primary ? 1 : 0]);
    }

    private function insertProfile(): int
    {
        $this->pdo->exec(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled,
                two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('Someone', 'x', false, 0, 0, NOW(), NOW())"
        );

        return (int) $this->pdo->lastInsertId();
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
