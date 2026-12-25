<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Identity\AccountFreshStart;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Identity\EmailVerificationService;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Identity\FederatedIdentityLinker;
use Whity\Core\Identity\FederatedProviderContext;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Identity\PasswordResetService;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Identity\TenantEmailDomainsRepository;
use Whity\Core\Identity\WhityIdEmails;
use Whity\Sdk\Auth\ExternalIdentity;

/**
 * When a person first shows they hold an address somebody else typed, every
 * earlier way into the account ends, whichever way they showed it (WHIT-1910).
 */
final class AccountFreshStartRealEngineTest extends TestCase
{
    private const HOME = 1;
    private const OTHER = 2;
    private const ROLE_USER = 2;
    private const EMAIL = 'emad@example.test';

    private PDO $pdo;
    private int $person;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        foreach ([self::HOME => 'northwind', self::OTHER => 'sunrise'] as $id => $name) {
            $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES ({$id}, '{$name}', '{$name}')");
        }
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->person = (new ProfileProvisioner($this->pdo))->findOrCreate(self::EMAIL, 'typed-hash', 'Emad Nasser', self::HOME);
        (new MembershipRepository($this->pdo))->insert($this->person, self::HOME, self::ROLE_USER);
        $this->leaveEverythingBehind();
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        return array_map(static fn (string $w): array => [$w], array_combine(
            $all = ['confirmation link', 'reset link', 'reset link with approval', 'invitation', 'provider', 'code', 'other address from the provider'],
            $all,
        ));
    }

    #[DataProvider('ways')]
    public function testShowingATypedAddressEndsEveryEarlierWayIn(string $way): void
    {
        $epoch = (int) $this->scalar('SELECT token_epoch FROM profiles WHERE id = ' . $this->person);
        $chosen = $this->show($way);

        $accounts = new ProfileProvisioner($this->pdo);
        self::assertSame($this->person, $accounts->provenOwner(self::EMAIL, self::OTHER), 'the address counts everywhere now');
        self::assertGreaterThan($epoch, (int) $this->scalar('SELECT token_epoch FROM profiles WHERE id = ' . $this->person));
        $hash = (string) $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->person);
        self::assertNotSame('typed-hash', $hash);
        self::assertSame($chosen, $hash !== '', 'a password only when the person chose one on the way');
        self::assertFalse((bool) $this->scalar('SELECT two_factor_enabled FROM profiles WHERE id = ' . $this->person));
        self::assertNull($this->scalar('SELECT two_factor_secret FROM profiles WHERE id = ' . $this->person));

        $left = [
            'sessions' => 'SELECT COUNT(*) FROM sessions WHERE revoked_at IS NULL AND profile_id = ',
            'backup codes' => 'SELECT COUNT(*) FROM backup_codes WHERE profile_id = ',
            'keys' => 'SELECT COUNT(*) FROM api_keys WHERE revoked_at IS NULL AND profile_id = ',
            'feeds' => 'SELECT COUNT(*) FROM feed_keys WHERE revoked_at IS NULL AND profile_id = ',
            'apps' => 'SELECT COUNT(*) FROM mcp_connected_apps WHERE revoked_at IS NULL AND profile_id = ',
            'phones' => 'SELECT COUNT(*) FROM push_devices WHERE profile_id = ',
            'old linked sign-ins' => "SELECT COUNT(*) FROM external_identities WHERE subject = 'typist' AND profile_id = ",
            'recoveries' => "SELECT COUNT(*) FROM two_factor_recovery_requests WHERE status = 'pending' AND profile_id = ",
            'resets' => "SELECT COUNT(*) FROM password_resets WHERE status IN ('pending', 'awaiting_approval') AND profile_id = ",
            'added addresses' => "SELECT COUNT(*) FROM profile_emails WHERE email = 'typist@example.test' AND profile_id = ",
        ];
        self::assertSame(array_fill_keys(array_keys($left), 0), array_map(fn (string $sql): int => (int) $this->scalar($sql . $this->person), $left));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM notifications WHERE type = '" . AccountFreshStart::NOTICE . "' AND recipient_profile_id = {$this->person} AND tenant_id = " . self::HOME));
        self::assertSame(self::EMAIL, $this->scalar('SELECT email FROM profile_emails WHERE is_primary = TRUE AND profile_id = ' . $this->person));

        // Once. What the person sets up from here on is theirs.
        (new AuthMethod($this->pdo))->setPasswordHash($this->person, 'her own', override: true);
        self::assertFalse($accounts->addressShown($this->person, self::EMAIL, ProfileProvisioner::SHOWN_BY_CODE));
        self::assertSame('her own', $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->person));
    }

    public function testAnAddressThePersonAddedThemselvesEndsNothing(): void
    {
        $accounts = new ProfileProvisioner($this->pdo);
        $accounts->addressShown($this->person, self::EMAIL, ProfileProvisioner::SHOWN_BY_CODE);
        (new AuthMethod($this->pdo))->setPasswordHash($this->person, 'her own');
        $id = (new ProfileEmailRepository($this->pdo))->insert($this->person, 'second@example.test');
        $links = new EmailVerificationService($this->pdo);

        self::assertNotNull($links->confirm($links->issue($id)));
        self::assertSame('her own', $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->person));
        self::assertSame($this->person, $accounts->provenOwner('second@example.test'));
    }

    /** Setting a password makes the account the administrator's word again, until the person shows the address once more. */
    public function testAPasswordAnAdministratorSetsMakesTheAddressWaitAgain(): void
    {
        $accounts = new ProfileProvisioner($this->pdo);
        $accounts->addressShown($this->person, self::EMAIL, ProfileProvisioner::SHOWN_BY_CODE);
        $accounts->typedByAdministrator($this->person, self::HOME);

        self::assertSame($this->person, $accounts->verifiedOwner(self::EMAIL), 'they still sign in');
        self::assertSame($this->person, $accounts->provenOwner(self::EMAIL, self::HOME));
        self::assertNull($accounts->provenOwner(self::EMAIL, self::OTHER));
        self::assertTrue($accounts->addressShown($this->person, self::EMAIL, ProfileProvisioner::SHOWN_BY_CODE));
    }

    public function testAnAddressWhoseOriginNobodyWroteIsNotProven(): void
    {
        $id = (new ProfileEmailRepository($this->pdo))->insert($this->person, 'forgotten@example.test', true);
        self::assertNull($this->scalar('SELECT shown_by FROM profile_emails WHERE id = ' . $id));
        self::assertNull((new ProfileProvisioner($this->pdo))->provenOwner('forgotten@example.test'));

        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            // Any other writer that says nothing: the column has no default there.
            $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES ({$this->person}, 'raw@example.test', TRUE, FALSE)");
            self::assertNull($this->scalar("SELECT shown_by FROM profile_emails WHERE email = 'raw@example.test'"));
        }
    }

    /** @return bool whether the person chose a password on the way */
    private function show(string $way): bool
    {
        $emailId = (int) $this->scalar("SELECT id FROM profile_emails WHERE email = '" . self::EMAIL . "'");
        $resets = new PasswordResetService($this->pdo);
        switch ($way) {
            case 'confirmation link':
                $links = new EmailVerificationService($this->pdo);
                self::assertNotNull($links->confirm($links->issue($emailId)));

                return false;
            case 'reset link':
                self::assertTrue($resets->confirm($resets->issue($this->person, email: self::EMAIL), 'a password of her own', false)['applied'] ?? null);

                return true;
            case 'reset link with approval':
                $parked = $resets->confirm($resets->issue($this->person, email: self::EMAIL), 'a password of her own', true);
                self::assertNotNull($parked);
                self::assertNull((new ProfileProvisioner($this->pdo))->provenOwner(self::EMAIL), 'nothing changes before the approval');
                self::assertIsArray($resets->approveForTenant($parked['request_id'], 0, 999));

                return true;
            case 'invitation':
                $invitations = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo));
                $invite = $invitations->invite(self::OTHER, self::EMAIL, self::ROLE_USER);
                self::assertSame(InvitationService::ACCEPT_JOINED, $invitations->accept($invite['token'], 'her own choice')['result']);

                return true;
            case 'provider':
                $links = new ExternalIdentityRepository($this->pdo);
                $linker = new FederatedIdentityLinker($this->pdo, $links, new ProfileEmailRepository($this->pdo), new MembershipRepository($this->pdo), new TenantEmailDomainsRepository($this->pdo));
                $came = $linker->resolveForLogin(
                    new ExternalIdentity('https://id.example.test', 'emad', self::EMAIL, true, 'Emad Nasser', []),
                    new FederatedProviderContext(0, 'operator', 0),
                );
                self::assertSame($this->person, $came['profile_id'] ?? null);
                self::assertCount(1, $links->findByProfileId($this->person), 'the sign-in they used stays');

                return false;
            case 'other address from the provider':
                $links = new ExternalIdentityRepository($this->pdo);
                $used = $links->link($this->person, 'operator', 'https://id.example.test', 'emad', 'emad@home.example.test');
                (new WhityIdEmails($this->pdo))->sync($this->person, [self::EMAIL], 'emad@home.example.test', $used);
                self::assertSame([$used], array_map(static fn (array $l): int => (int) $l['id'], $links->findByProfileId($this->person)));

                return false;
            default:
                self::assertTrue((new ProfileProvisioner($this->pdo))->addressShown($this->person, self::EMAIL, ProfileProvisioner::SHOWN_BY_CODE));

                return false;
        }
    }

    private function leaveEverythingBehind(): void
    {
        $p = $this->person;
        $t = self::HOME;
        foreach ([
            "UPDATE profiles SET two_factor_enabled = TRUE, two_factor_secret = 'x', two_factor_backup_codes_version = 1 WHERE id = {$p}",
            "INSERT INTO backup_codes (profile_id, code, used, version, created_at) VALUES ({$p}, 'c', FALSE, 1, CURRENT_TIMESTAMP)",
            "INSERT INTO sessions (profile_id, tenant_id, refresh_jti, access_jti, expires_at) VALUES ({$p}, {$t}, 'r1', 'a1', '2099-01-01 00:00:00')",
            "INSERT INTO api_keys (tenant_id, profile_id, name, key_hash, prefix, scopes) VALUES ({$t}, {$p}, 'k', 'h1', 'p', '[]')",
            "INSERT INTO feed_keys (tenant_id, profile_id, name, key_hash, prefix) VALUES ({$t}, {$p}, 'k', 'h2', 'p')",
            "INSERT INTO mcp_connected_apps (tenant_id, profile_id, app_key, name, kind) VALUES ({$t}, {$p}, 'app', 'App', 'oauth')",
            "INSERT INTO push_devices (profile_id, provider, platform, token, token_hash) VALUES ({$p}, 'fcm', 'android', 'tok', '" . str_repeat('a', 64) . "')",
            "INSERT INTO two_factor_recovery_requests (profile_id, token_hash, status, expires_at) VALUES ({$p}, 'h3', 'pending', '2099-01-01 00:00:00')",
            "INSERT INTO password_resets (profile_id, token_hash, status, staged_password_hash, expires_at, consumed_at) VALUES ({$p}, 'h4', 'awaiting_approval', 'typist', '2099-01-01 00:00:00', CURRENT_TIMESTAMP)",
        ] as $sql) {
            $this->pdo->exec($sql);
        }
        (new ExternalIdentityRepository($this->pdo))->link($p, 'operator', 'https://id.example.test', 'typist', 'typist@example.test');
        (new ProfileEmailRepository($this->pdo))->insert($p, 'typist@example.test', true, false, ProfileProvisioner::SHOWN_BY_LINK);
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
