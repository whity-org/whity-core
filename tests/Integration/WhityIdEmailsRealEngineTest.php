<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Identity\WhityIdEmails;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Signup\CustomerSignupService;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Database\Database;

/**
 * Several addresses on one Whity ID (WHIT-1547, WID-60).
 *
 * Ibrahim signs in with ibrahim@example.test and has also proved
 * ibrahim@uni.example.test on his Whity ID. Example Bakery takes customers
 * from uni.example.test only. Emad holds addresses of his own.
 */
final class WhityIdEmailsRealEngineTest extends TestCase
{
    private const AMRO = 10;
    private const IBRAHIM = 13;
    private const EMAD = 14;

    private PDO $pdo;
    private int $tenant;
    private int $customers;
    private WorkspaceSignupSettings $settings;
    private CustomerSignupService $signups;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $audited = [];

    protected function setUp(): void
    {
        // The permission cache is the worker's: another test's roles must not answer for these.
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->settings = new WorkspaceSignupSettings($this->pdo);
        $this->signups = new CustomerSignupService($this->pdo, $this->settings, CustomerSafeRole::make($this->pdo));
    }

    // ------------------------------------------------------------------ the claim

    public function testTheClaimIsReadOnlyWhenPresentAndNeverRepeatsTheMainAddress(): void
    {
        self::assertNull(WhityIdEmails::fromClaims(['email' => 'ibrahim@example.test'], 'ibrahim@example.test'), 'no scope, no change');
        self::assertNull(WhityIdEmails::fromClaims(['whity_emails' => 'x@y.test'], null), 'not a list');

        self::assertSame(
            ['ibrahim@uni.example.test'],
            WhityIdEmails::fromClaims(['whity_emails' => [' Ibrahim@Uni.Example.test ', 'IBRAHIM@example.test', 'not an address', 42, 'ibrahim@uni.example.test']], 'ibrahim@example.test'),
        );
        self::assertSame([], WhityIdEmails::fromClaims(['whity_emails' => []], 'ibrahim@example.test'), 'an empty list removes everything');
    }

    // ------------------------------------------------------------------ sync and the takeover rules

    public function testANewProvedAddressIsAddedVerifiedAndMarkedAsFromWhityId(): void
    {
        $out = $this->emails()->sync(self::IBRAHIM, ['ibrahim@uni.example.test']);

        self::assertSame(['ibrahim@uni.example.test'], $out['added']);
        self::assertSame([self::IBRAHIM, true, false, WhityIdEmails::SOURCE], $this->address('ibrahim@uni.example.test'));
    }

    public function testAnAddressAnotherProfileHoldsConfirmedIsNeverMoved(): void
    {
        $this->hold(self::EMAD, 'shared@uni.example.test', true);

        $out = $this->emails()->sync(self::IBRAHIM, ['shared@uni.example.test']);

        self::assertSame(['shared@uni.example.test'], $out['skipped']);
        self::assertSame(self::EMAD, $this->held('shared@uni.example.test')[0], 'still Emad\'s');
    }

    public function testAnUnconfirmedClaimOnAnotherProfileIsReleasedToThePersonWhoProvedIt(): void
    {
        $this->hold(self::EMAD, 'ibrahim@uni.example.test', false);

        $out = $this->emails()->sync(self::IBRAHIM, ['ibrahim@uni.example.test']);

        self::assertSame(['ibrahim@uni.example.test'], $out['added']);
        self::assertSame([self::IBRAHIM, true, false, WhityIdEmails::SOURCE], $this->address('ibrahim@uni.example.test'));
    }

    public function testAnotherAccountsUnconfirmedSignInAddressIsSkippedNotTaken(): void
    {
        $this->pdo->exec("UPDATE profile_emails SET verified = FALSE WHERE profile_id = " . self::EMAD . " AND is_primary = TRUE");

        $out = $this->emails()->sync(self::IBRAHIM, ['emad@example.test']);

        self::assertSame(['emad@example.test'], $out['skipped']);
        self::assertSame(self::EMAD, $this->held('emad@example.test')[0]);
    }

    public function testAnAddressThisProfileHeldUnconfirmedIsConfirmed(): void
    {
        $this->hold(self::IBRAHIM, 'ibrahim@uni.example.test', false);

        $this->emails()->sync(self::IBRAHIM, ['ibrahim@uni.example.test']);

        self::assertTrue($this->held('ibrahim@uni.example.test')[1]);
    }

    public function testAnExtraAddressNeverChangesWhoTheMainAddressBelongsTo(): void
    {
        // The claim lists Emad's main address: Ibrahim gains nothing, Emad loses nothing.
        $out = $this->emails()->sync(self::IBRAHIM, ['emad@example.test']);

        self::assertSame(['emad@example.test'], $out['skipped']);
        self::assertSame([self::EMAD, true, true, null], $this->address('emad@example.test'));
    }

    public function testRemovedFromWhityIdLeavesCoreAddressesAndThePrimaryAlone(): void
    {
        $this->emails()->sync(self::IBRAHIM, ['ibrahim@uni.example.test', 'ibrahim@two.example.test']);
        $this->hold(self::IBRAHIM, 'ibrahim@core.example.test', true); // confirmed in core itself

        $out = $this->emails()->sync(self::IBRAHIM, ['ibrahim@two.example.test']);

        self::assertSame(['ibrahim@uni.example.test'], $out['removed']);
        self::assertNull($this->address('ibrahim@uni.example.test'));
        self::assertNotNull($this->address('ibrahim@two.example.test'));
        self::assertNotNull($this->address('ibrahim@core.example.test'), 'an address added in core is not Whity ID\'s to remove');
        self::assertNotNull($this->address('ibrahim@example.test'), 'the primary stays');

        $this->emails()->sync(self::IBRAHIM, []);
        self::assertNull($this->address('ibrahim@two.example.test'));
        self::assertNotNull($this->address('ibrahim@core.example.test'));
    }

    // ------------------------------------------------------------------ joining by domain

    /**
     * WHIT-1549: made the main address in Whity ID, it leaves the claim's list
     * of OTHER addresses, but the person still holds it.
     */
    public function testAnAddressMadeMainInWhityIdIsKept(): void
    {
        $this->emails()->sync(self::IBRAHIM, ['ibrahim@uni.example.test'], 'ibrahim@example.test');

        $out = $this->emails()->sync(self::IBRAHIM, ['ibrahim@example.test'], 'Ibrahim@uni.example.test');
        self::assertSame([], $out['removed']);

        $out = $this->emails()->sync(self::IBRAHIM, [], 'ibrahim@example.test');
        self::assertSame(['ibrahim@uni.example.test'], $out['removed']);
    }

    public function testAnyProvedAddressMatchesTheWorkspacesDomainsAndBecomesTheOneItKnows(): void
    {
        $this->openTo(['uni.example.test']);
        $this->emails()->sync(self::IBRAHIM, ['ibrahim@uni.example.test']);

        $result = $this->signups->joinVerified($this->tenant, self::IBRAHIM, 'ibrahim@example.test', 'Ibrahim Mansour');

        self::assertSame(CustomerSignupService::CONFIRM_JOINED, $result['result']);
        self::assertSame('ibrahim@uni.example.test', $this->q('SELECT email FROM customer_signups WHERE profile_id = ' . self::IBRAHIM)->fetchColumn());
        self::assertSame('ibrahim@uni.example.test', $this->contactEmail(self::IBRAHIM));
        self::assertSame(['ibrahim@uni.example.test'], $this->recipients()->holding($this->tenant, 'forms:submit'), 'the workspace mails the matched address');
    }

    public function testNoMatchingProvedAddressIsStillRefused(): void
    {
        $this->openTo(['uni.example.test']);
        $this->hold(self::IBRAHIM, 'ibrahim@uni.example.test', false); // typed, never proved

        $result = $this->signups->joinVerified($this->tenant, self::IBRAHIM, 'ibrahim@example.test', 'Ibrahim Mansour');

        self::assertSame(CustomerSignupService::CONFIRM_DOMAIN, $result['result']);
        self::assertSame(0, (int) $this->q('SELECT COUNT(*) FROM memberships WHERE profile_id = ' . self::IBRAHIM)->fetchColumn());
    }

    public function testSigningInWithTheMatchingAddressKeepsTheMainOneForEverythingElse(): void
    {
        $this->openTo(['example.test']);

        $result = $this->signups->joinVerified($this->tenant, self::IBRAHIM, 'ibrahim@example.test', 'Ibrahim Mansour');

        self::assertSame(CustomerSignupService::CONFIRM_JOINED, $result['result']);
        self::assertNull($this->contactEmail(self::IBRAHIM), 'the main address needs no copy');
    }

    public function testRemovingTheMatchedAddressKeepsTheMembershipAndTellsTheWorkspace(): void
    {
        $this->openTo(['uni.example.test']);
        $this->emails()->sync(self::IBRAHIM, ['ibrahim@uni.example.test']);
        $this->signups->joinVerified($this->tenant, self::IBRAHIM, 'ibrahim@example.test', 'Ibrahim Mansour');

        $this->emails()->sync(self::IBRAHIM, []);

        self::assertSame('active', $this->q('SELECT status FROM memberships WHERE profile_id = ' . self::IBRAHIM)->fetchColumn());
        self::assertNull($this->contactEmail(self::IBRAHIM), 'back to the main address');
        self::assertSame(['ibrahim@example.test'], $this->recipients()->holding($this->tenant, 'forms:submit'));
        self::assertCount(1, $this->audited);
        self::assertSame('membership.contact_email.removed', $this->audited[0][0]);
        self::assertSame($this->tenant, $this->audited[0][1]['tenant_id']);
    }

    // ------------------------------------------------------------------ helpers

    private function emails(): WhityIdEmails
    {
        $audit = new class (function (string $action, array $options): void {
            $this->audited[] = [$action, $options];
        }) implements AuditLoggerInterface {
            /** @param \Closure(string, array<string, mixed>): void $write */
            public function __construct(private readonly \Closure $write)
            {
            }

            public function record(string $action, array $options = []): void
            {
                ($this->write)($action, $options);
            }
        };

        return new WhityIdEmails($this->pdo, null, $audit);
    }

    private function recipients(): WorkspaceRecipients
    {
        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $database->setMaxLifetimeSeconds(86400);
        $database->setPingIntervalSeconds(86400);
        $database->forceConnect();

        return new WorkspaceRecipients($this->pdo, new RoleChecker($database, new PermissionRegistry()));
    }

    /** @param list<string> $domains */
    private function openTo(array $domains): void
    {
        $this->settings->save($this->tenant, WorkspaceSignupSettings::MODE_OPEN, $this->customers, $domains, self::AMRO);
    }

    private function hold(int $profileId, string $email, bool $verified): void
    {
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, ?, FALSE, CURRENT_TIMESTAMP)')
            ->execute([$profileId, $email, $verified ? 1 : 0]);
    }

    /** @return array{0: int, 1: bool, 2: bool, 3: ?string}|null */
    private function address(string $email): ?array
    {
        $stmt = $this->pdo->prepare('SELECT profile_id, verified, is_primary, source FROM profile_emails WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : [(int) $row['profile_id'], (bool) $row['verified'], (bool) $row['is_primary'], $row['source'] !== null ? (string) $row['source'] : null];
    }

    /** @return array{0: int, 1: bool, 2: bool, 3: ?string} */
    private function held(string $email): array
    {
        $row = $this->address($email);
        self::assertNotNull($row, "{$email} is held");

        return $row;
    }

    private function contactEmail(int $profileId): ?string
    {
        $value = $this->q("SELECT contact_email FROM memberships WHERE profile_id = {$profileId} AND tenant_id = {$this->tenant}")->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function q(string $sql): \PDOStatement
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt;
    }

    private function seed(): void
    {
        $this->pdo->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Example Bakery', 'bakery', CURRENT_TIMESTAMP)");
        $this->tenant = (int) $this->q("SELECT id FROM tenants WHERE slug = 'bakery'")->fetchColumn();

        $this->pdo->prepare('INSERT INTO roles (name, description, tenant_id, created_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)')->execute(['customers', '', $this->tenant]);
        $this->customers = (int) $this->q("SELECT id FROM roles WHERE name = 'customers' AND tenant_id = {$this->tenant}")->fetchColumn();
        $perm = (int) $this->q("SELECT id FROM permissions WHERE name = 'forms:submit'")->fetchColumn();
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES ({$this->customers}, {$perm}, CURRENT_TIMESTAMP)");

        foreach ([self::AMRO => ['Amro Saleh', 'amro@example.test'], self::IBRAHIM => ['Ibrahim Mansour', 'ibrahim@example.test'], self::EMAD => ['Emad Nasser', 'emad@example.test']] as $id => [$name, $email]) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES ({$id}, '{$email}', true, true, CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($this->pdo);
    }
}
