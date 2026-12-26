<?php

declare(strict_types=1);

namespace Tests\Integration;

use Database\Migrations\AddAddressAndMembershipOrigin;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\BackupCodesService;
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
use Whity\Core\Identity\TwoFactorRecoveryService;
use Whity\Core\Identity\WhityIdEmails;
use Whity\Core\Mail\AccountSecurityMailer;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Queue\Jobs\AccountFreshStartEmailJob;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Database\Database;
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

    /**
     * The first address somebody proves on an account whose own address was typed and never shown
     * starts it afresh too. The typed one stays as it was: it still resets the password, and once
     * it is shown the account starts afresh again, the added address included.
     *
     * @return array<string, array{bool}>
     */
    public static function addedHow(): array
    {
        return ['a link' => [false], 'Whity ID' => [true]];
    }

    #[DataProvider('addedHow')]
    public function testTheFirstProvenAddressBesideATypedOneStartsAfreshAndTheTypedOneStillCan(bool $byProvider): void
    {
        $this->pdo->exec("DELETE FROM profile_emails WHERE email = 'typist@example.test'");
        $this->addAddress('added@example.test', $byProvider);

        self::assertSame($byProvider ? ['mine', 'added@example.test'] : ['added@example.test'], $this->whatWorks());
        self::assertSame('', $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->person));
        self::assertFalse((bool) $this->scalar('SELECT two_factor_enabled FROM profiles WHERE id = ' . $this->person));
        self::assertStringContainsString('that you added', $this->notice());
        $accounts = new ProfileProvisioner($this->pdo);
        self::assertSame($this->person, $accounts->provenOwner(self::EMAIL, self::HOME), 'the typed address is as it was');
        self::assertNull($accounts->provenOwner(self::EMAIL, self::OTHER));
        self::assertSame(self::EMAIL, $this->scalar('SELECT email FROM profile_emails WHERE is_primary = TRUE AND profile_id = ' . $this->person));

        // Once: what is set up after it stays when another address is added.
        (new AuthMethod($this->pdo))->setPasswordHash($this->person, 'chosen since', override: true);
        $this->addAddress('third@example.test', false);
        self::assertSame('chosen since', $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->person));

        $this->showByResetLink();
        self::assertSame([], $this->whatWorks(), 'whoever holds the typed address has the account to themselves');
        self::assertSame($this->person, $accounts->provenOwner(self::EMAIL, self::OTHER));
    }

    /** The same after an administrator set a password in between: the added address is shown once more, the typed one stays. */
    public function testTheTypedAddressStaysWhenTheAddedOneIsShownAgain(): void
    {
        $this->pdo->exec("DELETE FROM profile_emails WHERE email = 'typist@example.test'");
        $this->addAddress('added@example.test', false);
        $this->administratorSets(password: true);
        $accounts = new ProfileProvisioner($this->pdo);

        self::assertNull($accounts->provenOwner('added@example.test'));
        self::assertTrue($accounts->addressShown($this->person, 'added@example.test', ProfileProvisioner::SHOWN_BY_CODE));
        self::assertSame('', $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->person));
        self::assertSame($this->person, $accounts->provenOwner(self::EMAIL, self::HOME));

        $this->administratorSets(password: true);
        $this->showByResetLink();
        self::assertSame([], $this->whatWorks());
    }

    /** The email about it goes to the address they proved, not to the one somebody else typed. */
    public function testTheAddedAddressIsToldWhy(): void
    {
        $this->pdo->exec("DELETE FROM profile_emails WHERE email = 'typist@example.test'");
        $this->addAddress('added@example.test', false);

        [$to, , $text] = $this->mailed()[0];
        self::assertSame('added@example.test', $to);
        self::assertStringContainsString('an email address that you added', $text);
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

    /**
     * A person who had shown the address: their administrator then only sets a
     * password. Nobody gets past the second step with that, so it stays, and so
     * does what was there before. What was added since goes.
     */
    public function testAfterAPasswordOnlyWhatWasAddedSinceEnds(): void
    {
        $this->establish();
        $this->administratorSets(password: true);
        $this->addSince();
        $this->showByResetLink();

        self::assertSame(['old-key', 'old-feed', 'old-app', 'old-link', 'second@example.test'], $this->whatWorks());
        self::assertTrue((bool) $this->scalar('SELECT two_factor_enabled FROM profiles WHERE id = ' . $this->person));
        self::assertSame('own', $this->scalar('SELECT two_factor_secret FROM profiles WHERE id = ' . $this->person));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM backup_codes WHERE profile_id = ' . $this->person));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM sessions WHERE revoked_at IS NULL AND profile_id = ' . $this->person));
        self::assertNotSame('typed-hash', $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->person));
        $accounts = new ProfileProvisioner($this->pdo);
        self::assertSame($this->person, $accounts->provenOwner(self::EMAIL, self::OTHER));
        self::assertSame($this->person, $accounts->provenOwner('second@example.test', self::OTHER), 'their other address was shown too');
        self::assertStringContainsString('since then', $this->notice());
    }

    /** @return array<string, array{string}> */
    public static function zones(): array
    {
        return ['ahead of UTC' => ['Asia/Amman'], 'UTC' => ['UTC'], 'behind UTC' => ['America/New_York']];
    }

    /** Keys and apps are dated in UTC, the change by the database's clock: the same moment in any time zone. */
    #[DataProvider('zones')]
    public function testTheMomentIsTheSameWhateverTheDatabasesTimeZone(string $zone): void
    {
        $postgres = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        if ($postgres) {
            $this->pdo->exec("SET TIME ZONE '{$zone}'");
        }
        try {
            $this->establish();
            $this->pdo->exec("DELETE FROM external_identities WHERE profile_id = {$this->person}");
            $this->add('earlier', "'" . gmdate('Y-m-d H:i:s', time() - 3600) . "'");
            $this->administratorSets(password: true);
            $this->add('new', "'" . gmdate('Y-m-d H:i:s', time() + 1) . "'");
            $this->pdo->exec("DELETE FROM external_identities WHERE profile_id = {$this->person}");
            $this->showByResetLink();

            self::assertSame(['old-key', 'earlier-key', 'old-feed', 'earlier-feed', 'old-app', 'earlier-app', 'second@example.test'], $this->whatWorks());
        } finally {
            if ($postgres) {
                $this->pdo->exec('RESET TIME ZONE');
            }
        }
    }

    /** The second step from after the change may be anybody's. */
    public function testASecondStepTurnedOnSinceEnds(): void
    {
        $this->establish();
        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = FALSE, two_factor_secret = NULL WHERE id = {$this->person}");
        $this->administratorSets(password: true);
        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = TRUE, two_factor_secret = 'later' WHERE id = {$this->person}");
        $this->showByResetLink();

        self::assertFalse((bool) $this->scalar('SELECT two_factor_enabled FROM profiles WHERE id = ' . $this->person));
        self::assertSame(['old-key', 'old-feed', 'old-app', 'old-link', 'second@example.test'], $this->whatWorks());
    }

    /** A second password from the administrator doesn't move the moment. */
    public function testASecondChangeKeepsTheFirstMoment(): void
    {
        $this->establish();
        $this->administratorSets(password: true);
        $this->addSince();
        $this->pdo->exec("UPDATE profile_emails SET vouched_at = '2024-01-01 00:00:00' WHERE profile_id = {$this->person} AND vouched_at IS NOT NULL");
        foreach (['api_keys' => 'created_at', 'feed_keys' => 'created_at', 'external_identities' => 'created_at', 'mcp_connected_apps' => 'first_used_at', 'profile_emails' => 'created_at'] as $table => $made) {
            $this->pdo->exec("UPDATE {$table} SET {$made} = '2024-06-01 00:00:00' WHERE profile_id = {$this->person} AND {$made} > '2024-01-01 00:00:00'");
        }
        $this->administratorSets(password: true);
        $this->showByResetLink();

        self::assertSame(['old-key', 'old-feed', 'old-app', 'old-link', 'second@example.test'], $this->whatWorks());
    }

    public function testAfterATypedAddressEverythingEnds(): void
    {
        $this->establish();
        $this->administratorSets(password: true, address: true);
        $this->addSince();
        $this->showByResetLink();

        self::assertSame([], $this->whatWorks());
        self::assertFalse((bool) $this->scalar('SELECT two_factor_enabled FROM profiles WHERE id = ' . $this->person));
        self::assertStringNotContainsString('since then', $this->notice());
    }

    /** Two administrators who reset the second step can set the next password too, so it counts as a change. */
    public function testAfterAdministratorsResetTheSecondStepWhatWasAddedSinceEnds(): void
    {
        $this->establish();
        $resets = new PasswordResetService($this->pdo);
        $db = new class ($this->pdo) {
            public function __construct(private readonly PDO $pdo)
            {
            }

            /** @param array<int|string, mixed> $params */
            public function query(string $sql, array $params = []): \PDOStatement
            {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);

                return $stmt;
            }
        };
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (901, 'First administrator', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (902, 'Second administrator', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $recovery = new TwoFactorRecoveryService($this->pdo, $resets, new BackupCodesService($db));
        $asked = $recovery->forceResetForTenant($this->person, self::HOME, 901, 'password');
        self::assertIsArray($asked);
        $done = $recovery->approveForTenant((int) $asked['request_id'], self::HOME, 902, 'password');
        self::assertIsArray($done);
        self::assertNull((new ProfileProvisioner($this->pdo))->provenOwner(self::EMAIL, self::OTHER));
        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = TRUE, two_factor_secret = 'later' WHERE id = {$this->person}");
        $this->addSince();
        self::assertTrue($resets->confirm($done['reset_token'], 'a password of her own', false)['applied'] ?? null);

        self::assertSame(['old-key', 'old-feed', 'old-app', 'old-link', 'second@example.test'], $this->whatWorks());
        self::assertFalse((bool) $this->scalar('SELECT two_factor_enabled FROM profiles WHERE id = ' . $this->person));
    }

    /** The email goes once, in the person's language, and says why. */
    public function testThePersonIsToldByEmail(): void
    {
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = {$this->person}");
        $this->show('code');

        [$to, $subject, $text] = $this->mailed()[0];
        self::assertSame(self::EMAIL, $to);
        self::assertSame(AccountFreshStart::words(true, false)[0], $subject);
        self::assertStringContainsString('أكّدت أن هذا البريد لك', $text);
    }

    /** @return list<array{string, string, string}> what the one waiting job sends */
    private function mailed(): array
    {
        $jobs = $this->pdo->query("SELECT payload FROM jobs WHERE name = '" . AccountFreshStartEmailJob::NAME . "'");
        self::assertNotFalse($jobs);
        $payloads = $jobs->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(1, $payloads);
        $sent = new class () implements Mailer {
            /** @var list<array{string, string, string}> */
            public array $mails = [];

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                $this->mails[] = [$toEmail, $subject, $textBody];
            }
        };
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $job = new AccountFreshStartEmailJob(new AccountSecurityMailer(
            new BrandedEmailSender($sent, new EmailLayout(), $settings),
            new ProfileEmailRepository($this->pdo),
            $this->pdo,
            'https://app.example.test/settings',
        ));
        self::assertSame(['sent' => true], $job->handle((array) json_decode((string) $payloads[0], true)));

        return $sent->mails;
    }

    /** The request the person used stays on record as used, though their other open ones go. */
    public function testTheResetRequestThatWasUsedStaysUsed(): void
    {
        $resets = new PasswordResetService($this->pdo);
        $token = $resets->issue($this->person, email: self::EMAIL);
        $id = (int) $this->scalar('SELECT MAX(id) FROM password_resets');
        self::assertNotNull($resets->confirm($token, 'a password of her own', false));

        self::assertSame('applied', $this->scalar('SELECT status FROM password_resets WHERE id = ' . $id));
        self::assertNotNull($this->scalar('SELECT consumed_at FROM password_resets WHERE id = ' . $id));
        self::assertNull($resets->confirm($token, 'another one', false), 'a link works once');
    }

    /** Whity ID proves its main address with the same sign-in, so that one stays. */
    public function testTheMainAddressInWhityIdStays(): void
    {
        (new ProfileEmailRepository($this->pdo))->insert($this->person, 'emad@home.example.test', true, false, ProfileProvisioner::SHOWN_BY_PROVIDER);
        (new WhityIdEmails($this->pdo))->sync($this->person, [self::EMAIL], 'Emad@home.example.test');

        $accounts = new ProfileProvisioner($this->pdo);
        self::assertSame($this->person, $accounts->provenOwner(self::EMAIL));
        self::assertSame($this->person, $accounts->provenOwner('emad@home.example.test'));
        self::assertNull($accounts->verifiedOwner('typist@example.test'), 'any other that was added goes');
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
            // Running the migration again doesn't answer for it either.
            require_once __DIR__ . '/../../database/migrations/492_add_address_and_membership_origin.php';
            AddAddressAndMembershipOrigin::up(Database::withFactory(fn (): PDO => $this->pdo));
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

    private function addAddress(string $email, bool $byProvider): void
    {
        if ($byProvider) {
            $link = (new ExternalIdentityRepository($this->pdo))->link($this->person, 'operator', 'https://id.example.test', 'mine', $email);
            (new WhityIdEmails($this->pdo))->sync($this->person, [$email], null, $link);

            return;
        }
        $links = new EmailVerificationService($this->pdo);
        self::assertNotNull($links->confirm($links->issue((new ProfileEmailRepository($this->pdo))->insert($this->person, $email))));
    }

    /** A person whose account has long been their own: two shown addresses, a second step, keys. */
    private function establish(): void
    {
        $p = $this->person;
        foreach (['sessions', 'backup_codes', 'api_keys', 'feed_keys', 'mcp_connected_apps', 'external_identities', 'password_resets', 'two_factor_recovery_requests', 'push_devices'] as $table) {
            $this->pdo->exec("DELETE FROM {$table} WHERE profile_id = {$p}");
        }
        $this->pdo->exec("DELETE FROM profile_emails WHERE profile_id = {$p} AND is_primary = FALSE");
        $this->pdo->exec("UPDATE profile_emails SET shown_by = 'link', vouched_by_tenant_id = NULL, created_at = '2020-01-01 00:00:00' WHERE profile_id = {$p}");
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at) VALUES ({$p}, 'second@example.test', TRUE, FALSE, 'link', '2020-01-01 00:00:00')");
        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = TRUE, two_factor_secret = 'own', two_factor_backup_codes_version = 1 WHERE id = {$p}");
        $this->pdo->exec("INSERT INTO backup_codes (profile_id, code, used, version, created_at) VALUES ({$p}, 'c', FALSE, 1, '2020-01-01 00:00:00')");
        $this->add('old', "'2020-01-01 00:00:00'");
    }

    private function addSince(): void
    {
        $this->add('new', 'CURRENT_TIMESTAMP');
        $this->pdo->exec("INSERT INTO sessions (profile_id, tenant_id, refresh_jti, access_jti, expires_at) VALUES ({$this->person}, " . self::HOME . ", 'r2', 'a2', '2099-01-01 00:00:00')");
        (new ProfileEmailRepository($this->pdo))->insert($this->person, 'new@example.test', true, false, ProfileProvisioner::SHOWN_BY_LINK);
    }

    private function add(string $age, string $at): void
    {
        $p = $this->person;
        $t = self::HOME;
        foreach ([
            "INSERT INTO api_keys (tenant_id, profile_id, name, key_hash, prefix, scopes, created_at) VALUES ({$t}, {$p}, '{$age}-key', '{$age}1', 'p', '[]', {$at})",
            "INSERT INTO feed_keys (tenant_id, profile_id, name, key_hash, prefix, created_at) VALUES ({$t}, {$p}, '{$age}-feed', '{$age}2', 'p', {$at})",
            "INSERT INTO mcp_connected_apps (tenant_id, profile_id, app_key, name, kind, first_used_at) VALUES ({$t}, {$p}, '{$age}', '{$age}-app', 'oauth', {$at})",
            "INSERT INTO external_identities (profile_id, provider_key, issuer, subject, email, created_at) VALUES ({$p}, 'operator', 'https://id.example.test', '{$age}-link', NULL, {$at})",
        ] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    private function administratorSets(bool $password = false, bool $address = false): void
    {
        if ($password) {
            (new AuthMethod($this->pdo))->setPasswordHash($this->person, 'typed-hash', override: true);
        }
        (new ProfileProvisioner($this->pdo))->typedByAdministrator($this->person, self::HOME, $address);
    }

    private function showByResetLink(): void
    {
        $resets = new PasswordResetService($this->pdo);
        self::assertTrue($resets->confirm($resets->issue($this->person, email: self::EMAIL), 'a password of her own', false)['applied'] ?? null);
    }

    /** @return list<string> the ways in that still work, besides the address itself */
    private function whatWorks(): array
    {
        $names = [];
        foreach ([
            'SELECT name FROM api_keys WHERE revoked_at IS NULL AND profile_id = ',
            'SELECT name FROM feed_keys WHERE revoked_at IS NULL AND profile_id = ',
            'SELECT name FROM mcp_connected_apps WHERE revoked_at IS NULL AND profile_id = ',
            'SELECT subject FROM external_identities WHERE profile_id = ',
            "SELECT email FROM profile_emails WHERE verified = TRUE AND email <> '" . self::EMAIL . "' AND profile_id = ",
        ] as $sql) {
            $stmt = $this->pdo->query($sql . $this->person);
            self::assertNotFalse($stmt);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    private function notice(): string
    {
        return (string) $this->scalar("SELECT body FROM notifications WHERE type = '" . AccountFreshStart::NOTICE . "' AND recipient_profile_id = " . $this->person);
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
