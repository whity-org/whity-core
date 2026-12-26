<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\BackupCodesService;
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
use Whity\Core\Tenant\MemberSuspension;
use Whity\Core\Tenant\WorkspaceLeaving;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Sdk\Auth\ExternalIdentity;

/**
 * An account whoever runs the installation switched off stays off whatever
 * happens to it afterwards (WHIT-2093). That nothing else in the code writes
 * the switch is held by ProfileCredentialWriteSitesTest.
 */
final class AccountStaysOffRealEngineTest extends TestCase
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
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        $all = [
            'confirmation link', 'reset link', 'reset link with approval', 'invitation', 'provider', 'a linked provider',
            'code', 'second step recovery', 'added to a workspace', 'suspended and given back', 'leaving the workspace',
        ];

        return array_map(static fn (string $w): array => [$w], array_combine($all, $all));
    }

    #[DataProvider('ways')]
    public function testItStaysOff(string $way): void
    {
        $this->prepare($way);
        $this->pdo->exec("UPDATE profiles SET status = 'inactive', switched_off_at = '2026-12-01 08:00:00', switched_off_by = 99 WHERE id = {$this->person}");
        $before = $this->switch();

        $this->go($way);

        self::assertSame($before, $this->switch());
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = '" . self::EMAIL . "' AND profile_id = " . $this->person), 'no second account for the address');
    }

    private function prepare(string $way): void
    {
        if ($way === 'a linked provider') {
            (new ExternalIdentityRepository($this->pdo))->link($this->person, 'operator', 'https://id.example.test', 'emad', self::EMAIL);
        }
    }

    private function go(string $way): void
    {
        $resets = new PasswordResetService($this->pdo);
        switch ($way) {
            case 'confirmation link':
                $links = new EmailVerificationService($this->pdo);
                self::assertNotNull($links->confirm($links->issue((int) $this->scalar("SELECT id FROM profile_emails WHERE email = '" . self::EMAIL . "'"))));
                break;
            case 'reset link':
                self::assertNotNull($resets->confirm($resets->issue($this->person, email: self::EMAIL), 'a password of her own', false));
                break;
            case 'reset link with approval':
                $parked = $resets->confirm($resets->issue($this->person, email: self::EMAIL), 'a password of her own', true);
                self::assertNotNull($parked);
                self::assertIsArray($resets->approveForTenant($parked['request_id'], 0, 999));
                break;
            case 'invitation':
                $invitations = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo));
                $invite = $invitations->invite(self::OTHER, self::EMAIL, self::ROLE_USER);
                self::assertNotSame('', $invitations->accept($invite['token'], 'her own choice')['result']);
                break;
            case 'provider':
            case 'a linked provider':
                (new FederatedIdentityLinker(
                    $this->pdo,
                    new ExternalIdentityRepository($this->pdo),
                    new ProfileEmailRepository($this->pdo),
                    new MembershipRepository($this->pdo),
                    new TenantEmailDomainsRepository($this->pdo)
                ))->resolveForLogin(
                    new ExternalIdentity('https://id.example.test', 'emad', self::EMAIL, true, 'Emad Nasser', []),
                    new FederatedProviderContext(0, 'operator', 0),
                );
                break;
            case 'code':
                (new ProfileProvisioner($this->pdo))->addressShown($this->person, self::EMAIL, ProfileProvisioner::SHOWN_BY_CODE);
                break;
            case 'second step recovery':
                $this->recoverTheSecondStep($resets);
                break;
            case 'added to a workspace':
                self::assertSame($this->person, (new ProfileProvisioner($this->pdo))->findOrCreate(self::EMAIL, 'another-hash', 'Emad', self::OTHER));
                (new MembershipRepository($this->pdo))->insert($this->person, self::OTHER, self::ROLE_USER);
                break;
            case 'suspended and given back':
                $suspension = new MemberSuspension($this->pdo);
                self::assertTrue($suspension->suspend(self::HOME, $this->person));
                self::assertTrue($suspension->giveBack(self::HOME, $this->person));
                break;
            default:
                $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES (901, 'Owner', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
                (new MembershipRepository($this->pdo))->insert(901, self::HOME, self::ROLE_USER);
                $this->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (' . self::HOME . ', 901)');
                (new WorkspaceLeaving($this->pdo, new WorkspaceOwnership($this->pdo)))->leave(self::HOME, $this->person);
        }
    }

    private function recoverTheSecondStep(PasswordResetService $resets): void
    {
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
        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = TRUE, two_factor_secret = 'x' WHERE id = {$this->person}");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (901, 'First administrator', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP), (902, 'Second administrator', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $recovery = new TwoFactorRecoveryService($this->pdo, $resets, new BackupCodesService($db));
        $asked = $recovery->forceResetForTenant($this->person, self::HOME, 901, 'password');
        self::assertIsArray($asked);
        self::assertIsArray($recovery->approveForTenant((int) $asked['request_id'], self::HOME, 902, 'password'));
    }

    /** @return array<string, mixed> */
    private function switch(): array
    {
        $stmt = $this->pdo->query('SELECT status, switched_off_at, switched_off_by FROM profiles WHERE id = ' . $this->person);
        self::assertNotFalse($stmt);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('inactive', $row['status']);

        return $row;
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
