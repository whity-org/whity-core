<?php

declare(strict_types=1);

namespace Tests\Database;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Cli\Commands\SeedCommand;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\SubmissionProgress;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Database\Seeders\ReviewDemoSeeder;

/** The made-up workspace for trying easy review (WHIT-1868). */
final class ReviewDemoSeederRealEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'A Real Workspace', 'real')");
        SchemaFromMigrations::syncSequences($this->pdo);
        putenv(ReviewDemoSeeder::PASSWORD_ENV_VAR . '=only-for-this-test');
    }

    protected function tearDown(): void
    {
        putenv(ReviewDemoSeeder::PASSWORD_ENV_VAR);
    }

    public function testTwoApplicationsWaitForTheCoordinatorOnTheEasyPages(): void
    {
        $this->seed();
        $tenant = $this->int("SELECT id FROM tenants WHERE slug = 'review-demo'");
        $applicant = $this->profile(ReviewDemoSeeder::APPLICANT);
        $rows = (new FormSubmissionRepository($this->pdo))->listForTenant($tenant, null, $applicant, 50, 0);

        self::assertCount(2, $rows);
        $recipients = new RouteRecipientRepository($this->pdo);
        $routes = new RouteRepository($this->pdo);
        $progress = new SubmissionProgress(
            $this->pdo,
            $routes,
            new RouteStepRepository($this->pdo),
            new RouteEventRepository($this->pdo),
            $recipients,
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
        );
        foreach ($rows as $row) {
            $at = $progress->forSubmission($tenant, $row, $applicant);
            self::assertTrue($at['easy']);
            self::assertSame(['current', 'waiting', 'waiting'], array_column($at['stages'], 'status'));
        }
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM route_certificates'), 'Both end with a certificate signed by hand.');
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM document_route_recipients WHERE closed_by_event_id IS NULL AND profile_id = ' . $this->profile(ReviewDemoSeeder::COORDINATOR)));
        self::assertSame(3, $this->int("SELECT COUNT(*) FROM memberships WHERE tenant_id = {$tenant}"));
    }

    public function testNothingIsAddedToAnotherWorkspaceAndNobodyIsTold(): void
    {
        $this->seed();
        foreach (['memberships', 'forms', 'form_submissions', 'document_routes', 'roles'] as $table) {
            self::assertSame(0, $this->int("SELECT COUNT(*) FROM {$table} WHERE tenant_id = 1"), $table);
        }
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM notifications'));
    }

    public function testAgainSendsTwoMoreAndKeepsThePeople(): void
    {
        $this->seed();
        $before = $this->int('SELECT COUNT(*) FROM profiles');
        $this->seed();

        self::assertSame(4, $this->int('SELECT COUNT(*) FROM form_submissions'));
        self::assertSame([$before, 1, 1], [$this->int('SELECT COUNT(*) FROM profiles'), $this->int('SELECT COUNT(*) FROM forms'), $this->int('SELECT COUNT(*) FROM document_route_templates')]);
    }

    public function testWithoutARendererNothingIsMade(): void
    {
        try {
            (new ReviewDemoSeeder($this->pdo, static fn (): bool => false))->seed();
            self::fail('It has to say what is missing.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('--profile render', $e->getMessage());
        }
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM tenants WHERE slug = 'review-demo'"));
    }

    public function testItIsNeverMadeOnALiveInstall(): void
    {
        self::assertTrue(SeedCommand::mayTryOut('development', []));
        self::assertTrue(SeedCommand::mayTryOut('staging', [SeedCommand::TEST_COPY_FLAG]));
        self::assertFalse(SeedCommand::mayTryOut('staging', []));
        foreach (['production', '', 'live'] as $live) {
            self::assertFalse(SeedCommand::mayTryOut($live, [SeedCommand::TEST_COPY_FLAG]));
        }
    }

    private function seed(): void
    {
        (new ReviewDemoSeeder($this->pdo, static fn (): bool => true))->seed();
    }

    private function profile(string $email): int
    {
        return $this->int("SELECT profile_id FROM profile_emails WHERE email = '{$email}'");
    }

    private function int(string $sql): int
    {
        $stmt = $this->pdo->query($sql);

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }
}
