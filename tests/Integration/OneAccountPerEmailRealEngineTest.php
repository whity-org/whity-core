<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Identity\EmailAddress;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Identity\FederatedIdentityLinker;
use Whity\Core\Identity\FederatedProviderContext;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Identity\TenantEmailDomainsRepository;
use Whity\Core\Identity\WhityIdEmails;
use Whity\Sdk\Auth\ExternalIdentity;

/**
 * WHIT-1590: one account per email address.
 *
 * A self-hosted install with customer sign-up on found people holding two
 * accounts under one address. `profile_emails.email` was UNIQUE, but that
 * check is case-sensitive (on PostgreSQL and on SQLite), some writers stored
 * the address as typed, and every "does this address have an account?"
 * lookup compared the exact spelling. So `Foo@x.test` and `foo@x.test` were
 * two addresses, and each path that finds-or-creates a profile created a
 * second one.
 */
final class OneAccountPerEmailRealEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'System'), (1, 'tenant-a')");
        $this->pdo->exec("INSERT OR IGNORE INTO roles (id, name) VALUES (1, 'admin'), (2, 'user')");
        SchemaFromMigrations::syncSequences($this->pdo);
    }

    /** @return iterable<string, array{0: string, 1: string}> stored spelling, spelling looked up */
    public static function spellings(): iterable
    {
        yield 'stored mixed, asked lower' => ['Foo.Bar@Example.test', 'foo.bar@example.test'];
        yield 'stored lower, asked mixed' => ['foo.bar@example.test', 'Foo.Bar@EXAMPLE.test'];
        yield 'asked with spaces' => ['foo.bar@example.test', '  foo.bar@example.test '];
    }

    public function testTheNormaliserTrimsAndLowerCases(): void
    {
        self::assertSame('foo.bar@example.test', EmailAddress::normalise("  Foo.Bar@EXAMPLE.test\n"));
    }

    #[DataProvider('spellings')]
    public function testFindOrCreateReusesTheProfileWhateverTheCase(string $stored, string $asked): void
    {
        $existing = $this->seedProfile($stored);
        $before = $this->profileCount();
        $provisioner = new ProfileProvisioner($this->pdo);

        self::assertSame($existing, $provisioner->verifiedOwner($asked));
        self::assertSame($existing, $provisioner->findOrCreate($asked, 'hash'));
        self::assertSame($before, $this->profileCount());
    }

    #[DataProvider('spellings')]
    public function testTheRepositoryFindsTheAddressWhateverTheCase(string $stored, string $asked): void
    {
        $existing = $this->seedProfile($stored);

        $row = (new ProfileEmailRepository($this->pdo))->findByEmail($asked);

        self::assertIsArray($row);
        self::assertSame($existing, $row['profile_id']);
    }

    public function testTheRepositoryStoresTheCanonicalForm(): void
    {
        $id = $this->seedProfile('someone@example.test');
        $rowId = (new ProfileEmailRepository($this->pdo))->insert($id, ' Second.Address@Example.TEST ');

        self::assertSame('second.address@example.test', (string) $this->scalar('SELECT email FROM profile_emails WHERE id = ' . $rowId));
    }

    public function testANewProfileIsStoredInTheCanonicalForm(): void
    {
        $id = (new ProfileProvisioner($this->pdo))->findOrCreate(' New.Person@Example.TEST', 'hash');

        self::assertSame('new.person@example.test', (string) $this->scalar('SELECT email FROM profile_emails WHERE profile_id = ' . $id));
    }

    public function testTheOperatorProviderSignsInTheExistingAccountNotANewOne(): void
    {
        $existing = $this->seedProfile('Person@Example.test');
        $before = $this->profileCount();

        $result = $this->linker()->resolveForLogin(
            new ExternalIdentity('https://id.example.test', 'person-subject', 'person@example.test', true, 'Person'),
            new FederatedProviderContext(0, 'whity-id', 0),
        );

        self::assertSame($existing, $result['profile_id'] ?? null);
        self::assertNotSame('provisioned', $result['status']);
        self::assertSame($before, $this->profileCount());
    }

    public function testWhityIdCannotAttachAnotherAccountsAddressInAnotherCase(): void
    {
        $owner = $this->seedProfile('Shared@Example.test');
        $other = $this->seedProfile('other@example.test');

        $outcome = (new WhityIdEmails($this->pdo))->sync($other, ['shared@example.test']);

        self::assertSame(['shared@example.test'], $outcome['skipped']);
        self::assertSame([], $outcome['added']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE LOWER(email) = 'shared@example.test'"));
        self::assertSame($owner, (int) $this->scalar("SELECT profile_id FROM profile_emails WHERE LOWER(email) = 'shared@example.test'"));
    }

    /**
     * The database guarantee: whatever a future writer forgets, the same
     * address in another case cannot be stored twice. This is also what stops
     * two sign-ups racing each other past the lookup.
     */
    public function testTheDatabaseRefusesTheSameAddressInAnotherCase(): void
    {
        $this->seedProfile('guarded@example.test');
        $second = $this->insertProfile();

        $this->expectException(\PDOException::class);
        $this->pdo->exec(
            "INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES ({$second}, 'Guarded@Example.TEST', true, true, NOW())"
        );
    }

    private function linker(): FederatedIdentityLinker
    {
        return new FederatedIdentityLinker(
            $this->pdo,
            new ExternalIdentityRepository($this->pdo),
            new ProfileEmailRepository($this->pdo),
            new MembershipRepository($this->pdo),
            new TenantEmailDomainsRepository($this->pdo),
        );
    }

    /** A profile whose sign-in address is stored exactly as given (as an older release could). */
    private function seedProfile(string $email): int
    {
        $id = $this->insertProfile();
        $this->pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES (?, ?, true, true, NOW())'
        )->execute([$id, $email]);

        return $id;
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

    private function profileCount(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM profiles');
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
