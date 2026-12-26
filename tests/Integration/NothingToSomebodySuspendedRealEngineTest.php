<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Agent\AgentStatsRepository;
use Whity\Core\Document\Opinion\OpinionNotifier;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Notification\Jobs\AgentDailySummaryJob;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;

/**
 * While somebody is suspended the workspace's news reaches neither their
 * mailbox nor their phone, and it does again once they are back (WHIT-2113).
 */
final class NothingToSomebodySuspendedRealEngineTest extends TestCase
{
    private PDO $pdo;
    private SettingsService $settings;
    private BrandedEmailSender $sender;

    /** @var list<string> */
    private array $mailed = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        foreach ([
            "INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')",
            "INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'Baker', '', 1, CURRENT_TIMESTAMP)",
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES (11, 'Emad Nasser', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
            "INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (11, 'emad@example.test', true, true, CURRENT_TIMESTAMP)",
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 901, 'active', 'member', CURRENT_TIMESTAMP)",
            "INSERT INTO agents (id, tenant_id, slug, name) VALUES (70, 1, 'stock', 'Stock assistant')",
            'INSERT INTO agent_assignments (id, tenant_id, agent_id, profile_id) VALUES (71, 1, 70, 11)',
            "INSERT INTO agent_proposals (tenant_id, agent_principal_id, on_behalf_of_profile_id, tool, expires_at) VALUES (1, 'agent:71', 11, 'x', '2099-01-01 00:00:00')",
        ] as $sql) {
            $this->pdo->exec($sql);
        }
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $mailer = new class (function (string $to): void {
            $this->mailed[] = $to;
        }) implements Mailer {
            /** @param \Closure(string): void $sink */
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->sink)($toEmail);
            }
        };
        $this->sender = new BrandedEmailSender($mailer, new EmailLayout(), $this->settings);
        $this->sender->useGate(new EmailGate($this->settings, $this->pdo));
    }

    public function testTheAgentsDailySummary(): void
    {
        $this->membership('suspended');
        self::assertSame(0, $this->summary());
        self::assertSame([], $this->mailed);

        $this->membership('active');
        self::assertSame(1, $this->summary());
        self::assertSame(['emad@example.test'], $this->mailed);
    }

    public function testAnOpinionsEmail(): void
    {
        $notifier = new OpinionNotifier(
            new NotificationDispatcher(new NotificationRepository($this->pdo), new TransportRegistry(), new QueueService(new JobRepository($this->pdo))),
            $this->settings,
            $this->sender,
            new ProfileEmailRepository($this->pdo),
            'https://app.example.test',
        );
        self::assertTrue($notifier->emailsReviewer(1, 11));
        // Being in the workspace is asked, not being staff: a customer or a guest who is asked hears of it too.
        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = 11");
        self::assertTrue($notifier->emailsReviewer(1, 11));
        $this->membership('suspended');
        self::assertFalse($notifier->emailsReviewer(1, 11));
    }

    /**
     * What the worker builds itself. Without the gate a notice goes to the
     * phone of somebody who is suspended or gone. The alert about an error is
     * for whoever runs the installation, not for a workspace's people.
     */
    public function testEveryNoticeTheWorkerSendsAsksWhetherTheyAreInTheWorkspace(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['src/Core/Queue/CoreJobs.php', 'src/Cli/Commands/QueueWorkCommand.php', 'src/Core/Document/Opinion/OpinionServices.php'] as $file) {
            $source = (string) file_get_contents($root . '/' . $file);
            $made = preg_split('/new (?:\\\\Whity\\\\Core\\\\Notification\\\\)?NotificationDispatcher\(/', $source);
            self::assertIsArray($made);
            self::assertGreaterThan(1, count($made), $file);
            foreach ($made as $n => $after) {
                if ($n === 0 || str_contains(substr($made[$n - 1], -400), 'new NotifyErrorGroupJob(')) {
                    continue;
                }
                self::assertMatchesRegularExpression('/NotificationPreferenceRepository\(\$pdo\)\),\s+(null|\$auditLogger),\s+(new \\\\Whity\\\\Core\\\\Mail\\\\EmailGate|\$\w*[sS]ender->gate\(\))/', substr($after, 0, 1400), "{$file}, dispatcher {$n}");
            }
        }
    }

    private function membership(string $status): void
    {
        $this->pdo->exec("UPDATE memberships SET status = '{$status}' WHERE profile_id = 11");
    }

    private function summary(): int
    {
        return (int) (new AgentDailySummaryJob(
            $this->pdo,
            $this->settings,
            new AgentStatsRepository($this->pdo),
            new ProfileEmailRepository($this->pdo),
            new ArraySharedStore(),
            $this->sender,
            'https://app.example.test',
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-20 18:05:00', new \DateTimeZone('UTC')),
        ))->handle([])['sent'];
    }
}
