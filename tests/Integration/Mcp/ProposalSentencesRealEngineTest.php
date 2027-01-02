<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Agent\ProposalSentences;

/**
 * WHIT-2341: a request about a person says who it is about and which role, in
 * English and Arabic, and only from what the proposal's own workspace knows.
 */
final class ProposalSentencesRealEngineTest extends TestCase
{
    private const HERE = 1;
    private const ROUTES = [
        'post_api_invitations'           => ['POST', '/api/invitations'],
        'post_api_invitations_id_resend' => ['POST', '/api/v1/invitations/{id:\d+}/resend'],
        'delete_api_invitations_id'      => ['DELETE', '/api/invitations/{id:\d+}'],
        'post_api_users_id_make_staff'   => ['POST', '/api/users/{id:\d+}/make-staff'],
        'post_api_users_id_memberships'  => ['POST', '/api/users/{id:\d+}/memberships'],
        'get_api_invitations'            => ['GET', '/api/invitations'],
    ];

    private PDO $pdo;
    private ProposalSentences $sentences;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Mill', 'mill')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
            (200, 'shift_lead', '', 1, CURRENT_TIMESTAMP), (201, 'reviewer', '', 1, CURRENT_TIMESTAMP), (300, 'miller', '', 2, CURRENT_TIMESTAMP)");
        foreach ([101 => ['Awss Haddad', 1], 202 => ['Emad Nasser', 2]] as $id => [$name, $tenant]) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$id}, {$tenant}, 1, 'active', CURRENT_TIMESTAMP)");
        }
        $this->sentences = new ProposalSentences(
            $this->pdo,
            static fn (string $tool): ?string => self::ROUTES[$tool][1] ?? null,
            static fn (string $tool): ?string => self::ROUTES[$tool][0] ?? null,
            static fn (string $role, string $language): string => $language === 'ar' && $role === 'reviewer' ? 'مُراجِع' : ($role === 'reviewer' ? 'Reviewer' : $role),
        );
    }

    public function testAnInvitationSaysWhoAndWhichRoleInBothLanguages(): void
    {
        self::assertSame(
            ['en' => 'Invite sara@example.com as Reviewer', 'ar' => "دعوة \u{2068}sara@example.com\u{2069} بدور \u{2068}مُراجِع\u{2069}"],
            $this->of('post_api_invitations', ['email' => ' sara@example.com ', 'role_id' => 201]),
        );
        self::assertSame('Invite sara@example.com as Shift lead', $this->of('post_api_invitations', ['email' => 'sara@example.com', 'role' => 'shift_lead'])['en'] ?? null);
    }

    public function testMakingSomebodyStaffAndOneMoreRoleReadDifferently(): void
    {
        self::assertSame('Make Awss Haddad staff as Reviewer', $this->of('post_api_users_id_make_staff', ['id' => 101, 'role_id' => 201])['en'] ?? null);
        self::assertSame('Also give Awss Haddad the role Reviewer', $this->of('post_api_users_id_memberships', ['id' => 101, 'role_id' => 201])['en'] ?? null);
    }

    /** The person who decides reads the name; an app that asks about a number learns nothing. */
    public function testAConnectedAppIsNotToldAPrivatePersonsName(): void
    {
        $this->pdo->exec('UPDATE roles SET private_set_by = \'owner\' WHERE id = 200');
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (103, 'Sara Learner', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (103, 1, 200, 'active', CURRENT_TIMESTAMP)");
        $ask = fn (): ?array => $this->of('post_api_users_id_make_staff', ['id' => 103, 'role_id' => 201]);

        self::assertSame('Make Sara Learner staff as Reviewer', $ask()['en'] ?? null);
        self::assertNull(\Whity\Mcp\Auth\McpCallerScope::runAs((object) ['profile_id' => 101], $ask));
    }

    public function testWhatCantBeSaidInFullKeepsTheOperationsName(): void
    {
        self::assertNull($this->of('post_api_invitations', ['email' => 'sara@example.com', 'role_id' => 300]), 'another workspace\'s role');
        self::assertNull($this->of('post_api_users_id_make_staff', ['id' => 202, 'role_id' => 201]), 'somebody of another workspace');
        self::assertNull($this->of('post_api_invitations', ['email' => 'not an address', 'role_id' => 201]));
        self::assertNull($this->of('post_api_invitations', ['email' => 'sara@example.com', 'replaces' => 4]));
        self::assertNull($this->of('get_api_invitations', []));
        self::assertNull($this->of('something_else', ['email' => 'sara@example.com']));
    }

    public function testTheCardCarriesItWhereEveryAppReadsTheName(): void
    {
        $proposal = ['tool' => 'post_api_invitations', 'arguments' => ['email' => 'sara@example.com', 'role_id' => 201]];
        $card = $this->sentences->onto(['id' => 4, 'summary' => 'Invite somebody', 'toolInfo' => ['plainName' => 'Invite somebody', 'plainNameAr' => 'دعوة شخص', 'area' => 'people']], self::HERE, $proposal);

        self::assertSame('Invite sara@example.com as Reviewer', $card['summary']);
        self::assertSame('Invite sara@example.com as Reviewer', $card['toolInfo']['plainName']);
        self::assertStringContainsString('sara@example.com', $card['toolInfo']['plainNameAr']);
        self::assertSame('people', $card['toolInfo']['area']);
    }

    public function testTheRowsNameTheRoleAndHideNothingThatIsSent(): void
    {
        self::assertSame(
            [
                ['label' => 'email', 'after' => 'sara@example.com'],
                ['label' => 'role', 'after' => 'reviewer'],
                ['label' => 'ou', 'after' => 'Ovens'],
                ['label' => 'only_new', 'after' => true],
            ],
            $this->sentences->invitationRows(self::HERE, ['email' => 'sara@example.com', 'role_id' => 201, 'ou_id' => $this->unit('Ovens'), 'only_new' => true]),
        );
        self::assertSame([['label' => 'role_id', 'after' => 300]], $this->sentences->invitationRows(self::HERE, ['role_id' => 300]), 'an unknown role stays its number');
    }

    private function unit(string $name): int
    {
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug, created_at) VALUES (71, 1, '{$name}', 'ovens', CURRENT_TIMESTAMP)");

        return 71;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{en: string, ar: string}|null
     */
    private function of(string $tool, array $arguments): ?array
    {
        return $this->sentences->of(self::HERE, ['tool' => $tool, 'arguments' => $arguments]);
    }
}
