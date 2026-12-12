<?php

declare(strict_types=1);

namespace Tests\Integration\Notification\Push;

use Database\Migrations\HidePushContentInHealthWorkspaces;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Notification\Push\HealthPushDefault;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Workspace\Templates\TemplateApplier;
use Whity\Core\Workspace\Templates\TemplateRuns;
use Whity\Database\Database;
use Whity\Sdk\Setup\WorkspaceSetup;

/**
 * WHIT-1607 (owner, 12 Dec 2026): clinics and other health workspaces start
 * with phone push content off; everyone else keeps it on, and a value someone
 * chose is never overwritten.
 */
final class HealthPushDefaultTest extends TestCase
{
    private const KEY = SettingsRegistry::NOTIFICATIONS_PUSH_SHOW_CONTENT;

    private PDO $pdo;
    private Database $db;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $pdo = $this->pdo;
        $this->db = Database::withFactory(static fn (): PDO => $pdo);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Clinic', 'example-clinic'), (2, 'Example Bakery', 'example-bakery'), (3, 'Example Dental', 'example-dental')");
    }

    public function testOnlyHealthTemplatesCount(): void
    {
        self::assertTrue(HealthPushDefault::isHealthTemplate('clinic'));
        self::assertTrue(HealthPushDefault::isHealthTemplate('dental'));
        self::assertFalse(HealthPushDefault::isHealthTemplate('bakery'));
        self::assertFalse(HealthPushDefault::isHealthTemplate('salon'));
        self::assertFalse(HealthPushDefault::isHealthTemplate(''));
        self::assertSame('true', SettingsRegistry::defaultFor(self::KEY), 'every other workspace keeps it on');
    }

    public function testAWorkspaceWithoutAChoiceGetsItOffAndAChoiceStays(): void
    {
        self::assertTrue(HealthPushDefault::hideIfUnchosen($this->pdo, 1));
        self::assertSame('false', $this->value(1));
        self::assertFalse(HealthPushDefault::hideIfUnchosen($this->pdo, 1), 'idempotent');

        $this->set(3, 'true');
        self::assertFalse(HealthPushDefault::hideIfUnchosen($this->pdo, 3), 'an admin turned it on: it stays on');
        self::assertSame('true', $this->value(3));

        self::assertFalse(HealthPushDefault::hideIfUnchosen($this->pdo, 0), 'the system workspace has no override layer');
    }

    public function testTheMigrationTurnsItOffForWorkspacesThatAppliedAHealthTemplate(): void
    {
        $this->applied(1, 'clinic');
        $this->applied(2, 'bakery');
        $this->applied(3, 'dental');
        $this->set(3, 'true');

        HidePushContentInHealthWorkspaces::up($this->db);
        HidePushContentInHealthWorkspaces::up($this->db);

        self::assertSame('false', $this->value(1));
        self::assertNull($this->value(2), 'a bakery keeps the default');
        self::assertSame('true', $this->value(3), 'a value someone chose stays');

        HidePushContentInHealthWorkspaces::down($this->db);
        self::assertNull($this->value(1));
        self::assertSame('true', $this->value(3));
    }

    public function testApplyingATemplateTellsTheHook(): void
    {
        $told = [];
        $api = $this->createStub(WorkspaceSetup::class);
        $api->method('call')->willReturn(['status' => 200, 'body' => ['data' => []]]);
        $applier = new TemplateApplier(
            $api,
            new TemplateRuns($this->pdo),
            static fn (): bool => true,
            null,
            null,
            static function (int $tenantId, string $key) use (&$told): void {
                $told[] = [$tenantId, $key];
            },
        );
        $applier->apply(1, 0, ['key' => 'clinic', 'version' => 1, 'name' => ['en' => 'Clinic']], false);

        self::assertSame([[1, 'clinic']], $told);
    }

    private function applied(int $tenantId, string $templateKey): void
    {
        $this->pdo->prepare('INSERT INTO workspace_template_runs (tenant_id, template_key) VALUES (?, ?)')->execute([$tenantId, $templateKey]);
    }

    private function set(int $tenantId, string $value): void
    {
        $this->pdo->prepare('INSERT INTO tenant_settings (tenant_id, setting_key, value) VALUES (?, ?, ?)')->execute([$tenantId, self::KEY, $value]);
    }

    private function value(int $tenantId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM tenant_settings WHERE tenant_id = ? AND setting_key = ?');
        $stmt->execute([$tenantId, self::KEY]);
        $value = $stmt->fetchColumn();

        return is_string($value) ? $value : null;
    }
}
