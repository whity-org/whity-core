<?php

declare(strict_types=1);

namespace Tests\Core\Signup;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Signup\SignInSignUpHint;

/**
 * What "New here?" on the sign-in page may offer: "Create a workspace" only
 * when the server takes workspace sign-ups, else the join link of the one
 * workspace that takes customer sign-ups, else nothing.
 */
final class SignInSignUpHintRealEngineTest extends TestCase
{
    private PDO $pdo;
    private SettingsService $settings;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (4, 'Learnco', 'learnco'), (5, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (40, 'researcher', '', 4, datetime('now')), (50, 'shopper', '', 5, datetime('now'))");
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
    }

    /** @return array{workspace: bool, join_slug: string|null, domains: list<string>, email_code: bool} */
    private function hint(?int $hostTenantId = null): array
    {
        return (new SignInSignUpHint($this->pdo, $this->settings))->forSignInPage($hostTenantId);
    }

    private function openSignUp(int $tenantId, int $roleId, string $mode = 'open'): void
    {
        $this->settings->setTenant($tenantId, SettingsRegistry::SIGNUP_MODE, $mode);
        $this->settings->setTenant($tenantId, SettingsRegistry::SIGNUP_ROLE_ID, (string) $roleId);
    }

    public function testOffersWorkspaceSignUpOnlyWhenItIsOpen(): void
    {
        self::assertSame(['workspace' => false, 'join_slug' => null, 'domains' => [], 'email_code' => false], $this->hint());

        $this->settings->setGlobal(SettingsRegistry::SELF_REGISTRATION_ENABLED, 'true');
        $this->openSignUp(4, 40);

        self::assertSame(['workspace' => true, 'join_slug' => null, 'domains' => [], 'email_code' => false], $this->hint());
    }

    public function testPointsToTheOneWorkspaceTakingSignUps(): void
    {
        $this->openSignUp(4, 40, 'approval');

        self::assertSame(['workspace' => false, 'join_slug' => 'learnco', 'domains' => [], 'email_code' => false], $this->hint());
    }

    public function testOffersNoJoinLinkWhenTwoWorkspacesTakeSignUps(): void
    {
        $this->openSignUp(4, 40);
        $this->openSignUp(5, 50);

        self::assertSame(['workspace' => false, 'join_slug' => null, 'domains' => [], 'email_code' => false], $this->hint());
    }

    public function testOffersNoJoinLinkWhileNoRoleIsChosenOrSignUpIsOff(): void
    {
        $this->settings->setTenant(4, SettingsRegistry::SIGNUP_MODE, 'open');
        $this->openSignUp(5, 50, 'off');

        self::assertSame(['workspace' => false, 'join_slug' => null, 'domains' => [], 'email_code' => false], $this->hint());
    }

    public function testNamesOnlyThePublicDomainsOfTheSignInPagesWorkspace(): void
    {
        $this->openSignUp(5, 50);
        $this->settings->setTenant(5, SettingsRegistry::SIGNUP_ALLOWED_DOMAINS, '["learnco.example.edu"]');
        $this->settings->setTenant(5, SettingsRegistry::SIGNUP_UNLISTED_DOMAINS, '["staff.example.edu"]');

        self::assertSame(['learnco.example.edu'], $this->hint()['domains'], 'the only workspace taking sign-ups');
        self::assertSame(['learnco.example.edu'], $this->hint(5)['domains'], 'the host\'s workspace');
        self::assertSame(
            ['workspace' => false, 'join_slug' => null, 'domains' => [], 'email_code' => false],
            $this->hint(4),
            'another host\'s workspace, which takes no sign-ups, names nothing',
        );
    }

    public function testTheHostsWorkspaceWinsOverTheOnlyOpenOne(): void
    {
        $this->openSignUp(4, 40);
        $this->settings->setTenant(4, SettingsRegistry::SIGNUP_ALLOWED_DOMAINS, '["orbit.example.edu"]');
        $this->openSignUp(5, 50);
        $this->settings->setTenant(5, SettingsRegistry::SIGNUP_ALLOWED_DOMAINS, '["northwind.example.edu"]');

        self::assertSame([], $this->hint()['domains'], 'two take sign-ups: naming one would be a guess');
        self::assertSame(['northwind.example.edu'], $this->hint(5)['domains']);
        self::assertSame('example-bakery', $this->hint(5)['join_slug']);
    }

    public function testSaysAnEmailedCodeCreatesTheAccountOnlyWhenCodesAreOnAndTheWorkspaceTakesSignUps(): void
    {
        $this->openSignUp(5, 50);
        self::assertFalse($this->hint()['email_code'], 'codes are off');

        $this->settings->setGlobal(SettingsRegistry::EMAIL_CODE_SIGN_IN, 'true');
        self::assertTrue($this->hint()['email_code']);
        self::assertFalse($this->hint(4)['email_code'], 'the host\'s workspace takes no sign-ups');
    }
}
