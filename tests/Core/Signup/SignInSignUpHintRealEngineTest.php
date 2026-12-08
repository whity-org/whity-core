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
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (4, 'AAU IRB', 'aau-irb'), (5, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (40, 'researcher', '', 4, datetime('now')), (50, 'shopper', '', 5, datetime('now'))");
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
    }

    /** @return array{workspace: bool, join_slug: string|null} */
    private function hint(): array
    {
        return (new SignInSignUpHint($this->pdo, $this->settings))->forSignInPage();
    }

    private function openSignUp(int $tenantId, int $roleId, string $mode = 'open'): void
    {
        $this->settings->setTenant($tenantId, SettingsRegistry::SIGNUP_MODE, $mode);
        $this->settings->setTenant($tenantId, SettingsRegistry::SIGNUP_ROLE_ID, (string) $roleId);
    }

    public function testOffersWorkspaceSignUpOnlyWhenItIsOpen(): void
    {
        self::assertSame(['workspace' => false, 'join_slug' => null], $this->hint());

        $this->settings->setGlobal(SettingsRegistry::SELF_REGISTRATION_ENABLED, 'true');
        $this->openSignUp(4, 40);

        self::assertSame(['workspace' => true, 'join_slug' => null], $this->hint());
    }

    public function testPointsToTheOneWorkspaceTakingSignUps(): void
    {
        $this->openSignUp(4, 40, 'approval');

        self::assertSame(['workspace' => false, 'join_slug' => 'aau-irb'], $this->hint());
    }

    public function testOffersNoJoinLinkWhenTwoWorkspacesTakeSignUps(): void
    {
        $this->openSignUp(4, 40);
        $this->openSignUp(5, 50);

        self::assertSame(['workspace' => false, 'join_slug' => null], $this->hint());
    }

    public function testOffersNoJoinLinkWhileNoRoleIsChosenOrSignUpIsOff(): void
    {
        $this->settings->setTenant(4, SettingsRegistry::SIGNUP_MODE, 'open');
        $this->openSignUp(5, 50, 'off');

        self::assertSame(['workspace' => false, 'join_slug' => null], $this->hint());
    }
}
