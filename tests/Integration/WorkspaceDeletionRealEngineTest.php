<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SubscriptionApiHandler;
use Whity\Api\WorkspaceDeletionApiHandler;
use Whity\Api\WorkspaceFromPath;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Billing\External\NullBillingPortal;
use Whity\Core\Billing\External\PluginBillingPortals;
use Whity\Core\Billing\External\ResolvingBillingPortal;
use Whity\Core\Document\Signing\SigningChallengeRepository;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Plan\PlanRepository;
use Whity\Core\Plan\PlanService;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Security\IdentityCheck;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\Deletion\DeletionBlocks;
use Whity\Core\Tenant\Deletion\DeletionNoticeJob;
use Whity\Core\Tenant\Deletion\DeletionProgress;
use Whity\Core\Tenant\Deletion\DeletionNotifier;
use Whity\Core\Tenant\Deletion\DeletionRefused;
use Whity\Core\Tenant\Deletion\PurgeResult;
use Whity\Core\Tenant\Deletion\WorkspaceDeletion;
use Whity\Core\Tenant\Deletion\WorkspacePurge;
use Whity\Core\Tenant\Deletion\WorkspaceRenewal;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Database\Database;
use Whity\Sdk\Billing\AccessSnapshot;
use Whity\Sdk\Billing\BillingPortal;
use Whity\Sdk\Billing\BillingPortalException;
use Whity\Sdk\Billing\RenewalControl;
use Whity\Sdk\Billing\SubscriptionLine;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Http\Response;
use Whity\Storage\LocalStorageDriver;

/**
 * Asking to delete a workspace, keeping it, and who is told (WHIT-1368), on the
 * real schema. What deletes is in {@see WorkspacePurgeRealEngineTest}.
 *
 * Sara and Nour own Northwind; Sara also works at Orbit, which Omar owns.
 * Lina is suspended at Northwind, and Huda works there.
 */
final class WorkspaceDeletionRealEngineTest extends TestCase
{
    public const GOOD_CODE = '246810';

    private const YES = ['handle' => 'northwind', 'without_copy' => true, 'code' => self::GOOD_CODE];

    private PDO $pdo;
    private SettingsService $settings;
    private HookManager $hooks;
    private PluginBillingPortals $portals;
    private WorkspaceDeletion $deletion;
    private WorkspaceDeletionApiHandler $api;
    private DeletionNotifier $notifier;

    /** @var \ArrayObject<int, array{to: string, subject: string, body: string}> */
    private \ArrayObject $sent;

    /** @var list<array<string, mixed>> */
    private array $events = [];
    private int $northwind;
    private int $orbit;
    private int $sara;
    private int $nour;
    private int $omar;
    private int $lina;
    private int $huda;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->northwind = $this->tenant('Northwind');
        $this->orbit = $this->tenant('Orbit');
        $this->sara = $this->profile('Sara Haddad', 'sara@northwind.example');
        $this->nour = $this->profile('Nour Khalil', 'nour@northwind.example');
        $this->omar = $this->profile('Omar Nasser', 'omar@orbit.example');
        $this->lina = $this->profile('Lina Odeh', 'lina@example.test');
        $this->huda = $this->profile('Huda Salem', 'huda@northwind.example');
        $this->join($this->sara, $this->northwind, 'admin');
        $this->join($this->sara, $this->orbit, 'admin');
        $this->join($this->nour, $this->northwind, 'admin');
        $this->join($this->omar, $this->orbit, 'admin');
        $this->join($this->lina, $this->northwind, 'admin', 'suspended');
        $this->join($this->huda, $this->northwind, 'admin');
        $owners = new WorkspaceOwners($this->pdo);
        $owners->add($this->northwind, $this->sara, $this->sara);
        $owners->add($this->northwind, $this->nour, $this->sara);
        $owners->add($this->orbit, $this->omar, $this->omar);

        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_DELETE, 'on');
        $this->hooks = new HookManager();
        foreach ([Events::WORKSPACE_DELETION_SCHEDULED, Events::WORKSPACE_DELETION_CANCELLED] as $event) {
            $this->hooks->listen($event, function (array $data) use ($event): array {
                $this->events[] = ['event' => $event] + $data;

                return $data;
            });
        }
        $this->portals = new PluginBillingPortals();
        $this->deletion = new WorkspaceDeletion(
            $this->pdo,
            $this->settings,
            new QueueService(new JobRepository($this->pdo)),
            $this->hooks,
            new AuditLogger($this->pdo, new NullLogger()),
            new WorkspaceRenewal(new ResolvingBillingPortal(new NullBillingPortal(), $this->portals)),
        );
        $this->sent = new \ArrayObject();
        $mailer = new class ($this->sent) implements Mailer {
            /** @param \ArrayObject<int, array{to: string, subject: string, body: string}> $sent */
            public function __construct(private readonly \ArrayObject $sent)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                $this->sent->append(['to' => $toEmail, 'subject' => $subject, 'body' => $textBody]);
            }
        };
        $this->notifier = new DeletionNotifier(
            $this->pdo,
            new BrandedEmailSender($mailer, new EmailLayout(), $this->settings),
            new ProfileEmailRepository($this->pdo),
            $this->settings,
            new FrontendUrls(['FRONTEND_URL' => 'https://app.example.test']),
        );
        $identity = new class ($this->pdo) extends IdentityCheck {
            public function __construct(PDO $pdo)
            {
                parent::__construct($pdo, new SigningChallengeRepository($pdo));
            }

            /** @return array{method: string, email_hint: ?string} */
            public function start(int $tenantId, int $profileId, string $purpose, string $what): array
            {
                return ['method' => self::TOTP, 'email_hint' => null];
            }

            public function verify(int $tenantId, int $profileId, string $purpose, ?string $code): ?string
            {
                return $code === WorkspaceDeletionRealEngineTest::GOOD_CODE ? self::TOTP : null;
            }
        };
        $this->api = new WorkspaceDeletionApiHandler(
            $this->pdo,
            new WorkspaceFromPath($this->pdo),
            $this->deletion,
            static fn (int $tenantId): array => ['Stock'],
            new GatedApproval($identity),
        );
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    public function testOnlyItsOwnersReachItAndNobodyLearnsThatItExists(): void
    {
        $actions = ['show' => 'GET', 'identityCheck' => 'POST', 'start' => 'POST', 'keep' => 'DELETE'];
        foreach ($actions as $action => $method) {
            foreach ([$this->omar, $this->lina] as $stranger) {
                $other = $this->api->{$action}($this->as($stranger, $method, self::YES), $this->in());
                $none = $this->api->{$action}($this->as($stranger, $method, self::YES), $this->in(987654));
                self::assertSame(404, $other->getStatusCode(), $action);
                self::assertSame($none->getBody(), $other->getBody(), "{$action} says the same as for a workspace that does not exist");
            }
            self::assertSame(403, $this->api->{$action}($this->as($this->huda, $method, self::YES), $this->in())->getStatusCode());
            // An owner of Northwind is only a member of Orbit.
            self::assertSame(403, $this->api->{$action}($this->as($this->sara, $method, ['handle' => 'orbit'] + self::YES), $this->in($this->orbit))->getStatusCode());
        }
        self::assertSame(['active', 'active'], [$this->lifecycle(), $this->lifecycle($this->orbit)]);
        self::assertSame([], $this->events);
    }

    public function testItIsOffUnlessPeopleCanCreateWorkspacesOrTheOperatorSaysSo(): void
    {
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_DELETE, 'auto');
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_CREATE_ENABLED, 'false');
        self::assertFalse($this->state()['available']);
        $this->assertRefused(403, DeletionRefused::NOT_AVAILABLE, $this->start());
        $this->assertRefused(403, DeletionRefused::NOT_AVAILABLE, $this->api->identityCheck($this->as($this->sara, 'POST', self::YES), $this->in()));

        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_CREATE_ENABLED, 'true');
        self::assertTrue($this->state()['available']);
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_DELETE, 'off');
        self::assertFalse($this->state()['available']);
        self::assertSame('active', $this->lifecycle());
    }

    public function testItTakesTheHandleACopyOrNoneAndAnIdentityCheck(): void
    {
        self::assertSame('northwind', $this->state()['type_to_confirm']);
        self::assertSame(['Stock'], $this->state()['plugins_without_copy']);
        $this->assertRefused(422, DeletionRefused::WRONG_HANDLE, $this->start(['handle' => 'orbit'] + self::YES));
        $this->assertRefused(422, DeletionRefused::WRONG_HANDLE, $this->start(['handle' => ''] + self::YES));
        $this->assertRefused(422, DeletionRefused::COPY_FIRST, $this->start(['without_copy' => false] + self::YES));
        self::assertSame(200, $this->api->identityCheck($this->as($this->sara, 'POST', self::YES), $this->in())->getStatusCode());
        self::assertSame(403, $this->start(['code' => '000000'] + self::YES)->getStatusCode());
        self::assertSame('active', $this->lifecycle());

        $started = $this->start(['handle' => ' @Northwind '] + self::YES);
        self::assertSame(200, $started->getStatusCode(), $started->getBody());
        $closing = json_decode($started->getBody(), true)['data']['closing'];
        self::assertSame('Sara Haddad', $closing['requested_by']);
        self::assertFalse($closing['is_late']);
        self::assertEqualsWithDelta(time() + 14 * 86400, strtotime($closing['purge_at']), 60);
        self::assertSame(['closing', 'active'], [$this->lifecycle(), $this->lifecycle($this->orbit)]);
        self::assertSame(1, $this->audited(WorkspaceDeletion::AUDIT_REQUESTED));
        self::assertSame([Events::WORKSPACE_DELETION_SCHEDULED, $this->northwind], [$this->events[0]['event'], $this->events[0]['tenant_id']]);
        // The other owner sees it, and a second request changes nothing.
        $this->assertRefused(409, DeletionRefused::ALREADY_CLOSING, $this->start(self::YES, $this->nour));
        self::assertSame(1, $this->audited(WorkspaceDeletion::AUDIT_REQUESTED));
    }

    public function testAnyOwnerKeepsItUntilTheDeletionBegins(): void
    {
        $this->assertRefused(409, DeletionRefused::NOT_CLOSING, $this->keep($this->nour));
        $this->start();
        $this->pdo->exec("UPDATE tenants SET deletion_purge_at = '" . gmdate('Y-m-d H:i:s', time() - 90000) . "' WHERE id = {$this->northwind}");
        self::assertTrue($this->state()['closing']['is_late']);
        $kept = $this->keep($this->nour);
        self::assertSame(['renewal' => 'untouched'], json_decode($kept->getBody(), true)['data']);
        self::assertSame('active', $this->lifecycle());
        self::assertNull($this->state()['closing']);
        self::assertSame(1, $this->audited(WorkspaceDeletion::AUDIT_KEPT));
        self::assertSame(Events::WORKSPACE_DELETION_CANCELLED, $this->events[1]['event']);

        $this->start();
        $this->pdo->exec("UPDATE tenants SET deletion_purge_at = '" . gmdate('Y-m-d H:i:s', time() - 90000) . "' WHERE id = {$this->northwind}");
        $this->pdo->exec("UPDATE tenants SET lifecycle = 'purging' WHERE id = {$this->northwind}");
        self::assertGreaterThanOrEqual(400, $this->keep($this->sara)->getStatusCode());
        self::assertSame('purging', $this->lifecycle());
    }

    public function testRoutinesThatWereDueWhileItWasClosedCarryOnFromTheirNextTime(): void
    {
        $add = "INSERT INTO scheduled_jobs (tenant_id, name, cron_expression, next_run_at) VALUES (%d, '%s', '0 3 * * *', '%s')";
        $this->pdo->exec(sprintf($add, $this->northwind, 'due', '2026-01-01 03:00:00'));
        $this->pdo->exec(sprintf($add, $this->northwind, 'later', '2099-01-01 03:00:00'));
        $this->pdo->exec(sprintf($add, $this->orbit, 'due', '2026-01-01 03:00:00'));
        $this->start();
        $this->keep($this->sara);
        $next = function (int $t): array {
            $stmt = $this->pdo->prepare('SELECT next_run_at FROM scheduled_jobs WHERE tenant_id = ? ORDER BY id');
            $stmt->execute([$t]);

            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        };
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), $next($this->northwind)[0]);
        self::assertSame('2099-01-01 03:00:00', $next($this->northwind)[1]);
        self::assertSame(['2026-01-01 03:00:00'], $next($this->orbit));
    }

    public function testRenewalStopsWithItAndStartsAgainWhenItIsKept(): void
    {
        $asked = [];
        $portal = $this->portal(true);
        $portal->method('stopRenewal')->willReturnCallback(function (string $subject) use (&$asked): void {
            $asked[] = "stop {$subject}";
        });
        $portal->method('resumeRenewal')->willReturnCallback(function (string $subject) use (&$asked): bool {
            $asked[] = "resume {$subject}";

            return count($asked) < 3;
        });
        $this->portals->offer('Payments', $portal);

        self::assertSame(200, $this->start()->getStatusCode());
        self::assertSame(['renewal' => 'on'], json_decode($this->keep($this->sara)->getBody(), true)['data']);
        self::assertSame(["stop tenant-{$this->northwind}", "resume tenant-{$this->northwind}"], $asked);
        // The paid period ended meanwhile: it is kept, and they subscribe again.
        $this->start();
        self::assertSame(['renewal' => 'off'], json_decode($this->keep($this->sara)->getBody(), true)['data']);
        self::assertSame('active', $this->lifecycle());
    }

    public function testNothingChangesWhenTheRenewalCanNotBeStopped(): void
    {
        $portal = $this->portal(true);
        $portal->method('stopRenewal')->willThrowException(BillingPortalException::unreachable('down'));
        $this->portals->offer('Payments', $portal);
        $this->assertRefused(503, DeletionRefused::BILLING, $this->start());
        self::assertSame('active', $this->lifecycle());
        self::assertSame([], $this->events);
    }

    public function testAPaymentPluginThatIsNotSetUpChangesNothing(): void
    {
        $portal = $this->createStubForIntersectionOfInterfaces([BillingPortal::class, RenewalControl::class]);
        self::assertInstanceOf(BillingPortal::class, $portal);
        $portal->method('isConfigured')->willReturn(false);
        $portal->method('stopRenewal')->willThrowException(BillingPortalException::notConfigured('no provider'));
        $this->portals->offer('Payments', $portal);
        self::assertSame(200, $this->start()->getStatusCode());
        self::assertSame(['renewal' => 'untouched'], json_decode($this->keep($this->sara)->getBody(), true)['data']);
    }

    /** Its add-ons are stopped and started; the owner had cancelled the plan and isn't told that it renews. */
    public function testAPlanItsOwnerHadCancelledStaysCancelled(): void
    {
        $asked = [];
        $portal = $this->portal(false);
        $portal->method('stopRenewal')->willReturnCallback(static function () use (&$asked): void {
            $asked[] = 'stop';
        });
        $portal->method('resumeRenewal')->willReturnCallback(static function () use (&$asked): bool {
            $asked[] = 'resume';

            return true;
        });
        $this->portals->offer('Payments', $portal);
        $this->start();
        self::assertSame(['renewal' => 'untouched'], json_decode($this->keep($this->sara)->getBody(), true)['data']);
        self::assertSame(['stop', 'resume'], $asked);
    }

    public function testAPaymentPluginThatCanNotStopARenewalMeansTheOwnerEndsItFirst(): void
    {
        $portal = $this->createStub(BillingPortal::class);
        $portal->method('isConfigured')->willReturn(true);
        $portal->method('accessFor')->willReturn(new AccessSnapshot('tenant-1', true, 'team', 'active', subscriptionRef: 'sub_1'));
        $this->portals->offer('Payments', $portal);
        self::assertSame([DeletionBlocks::RENEWAL], $this->state()['blocks']);
        $refused = $this->start();
        $this->assertRefused(409, DeletionRefused::BLOCKED, $refused);
        self::assertSame([DeletionBlocks::RENEWAL], json_decode($refused->getBody(), true)['details']['blocks']);
        self::assertSame('active', $this->lifecycle());
    }

    /** The plan is cancelled, and an add-on may still be charged: nobody pays for a workspace that is gone. */
    public function testAnAddOnThatPluginCanNotStopIsInTheWayToo(): void
    {
        $lines = [new SubscriptionLine('sub_1', 'price_team', 'active', true), new SubscriptionLine('sub_old', 'price_x', 'canceled', false)];
        $portal = $this->createStub(BillingPortal::class);
        $portal->method('isConfigured')->willReturn(true);
        $portal->method('accessFor')->willReturn(new AccessSnapshot('tenant-1', true, 'team', 'active', cancelAtPeriodEnd: true, subscriptionRef: 'sub_1'));
        $portal->method('subscriptionsFor')->willReturnCallback(static function () use (&$lines): array {
            return $lines;
        });
        $this->portals->offer('Payments', $portal);
        self::assertSame([], $this->state()['blocks']);

        $lines[] = new SubscriptionLine('sub_2', 'price_addon', 'active', true);
        self::assertSame([DeletionBlocks::RENEWAL], $this->state()['blocks']);
        $this->assertRefused(409, DeletionRefused::BLOCKED, $this->start());
        self::assertSame('active', $this->lifecycle());
    }

    /** Turned back on at the payment provider while it was closing: nobody is charged for a workspace that is gone. */
    public function testARenewalTurnedOnAgainHoldsItWhenItsDaysAreOver(): void
    {
        /** @var \ArrayObject<string, AccessSnapshot> $says empty when it is down */
        $says = new \ArrayObject(['now' => new AccessSnapshot('tenant-1', true, 'team', 'active', cancelAtPeriodEnd: true, subscriptionRef: 'sub_1')]);
        $portal = $this->createStub(BillingPortal::class);
        $portal->method('isConfigured')->willReturn(true);
        $portal->method('accessFor')->willReturnCallback(static function () use ($says): AccessSnapshot {
            return $says['now'] ?? throw BillingPortalException::unreachable('down');
        });
        $this->portals->offer('Payments', $portal);
        self::assertSame(200, $this->start()->getStatusCode());
        self::assertSame([], $this->purge()->heldBy($this->northwind));

        $says['now'] = new AccessSnapshot('tenant-1', true, 'team', 'active', subscriptionRef: 'sub_1');
        self::assertStringContainsString('charged again', implode($this->purge()->heldBy($this->northwind)));
        $says->exchangeArray([]);
        self::assertSame('The payment service does not answer.', implode(' ', $this->purge()->heldBy($this->northwind)));
    }

    /** An update turns the payment plugin off. Nobody goes on paying for a workspace that was deleted meanwhile (WHIT-2130). */
    public function testASubscriptionNobodyCanAskAboutKeepsItFromClosing(): void
    {
        $this->subscribed('active');
        $this->assertRefused(409, DeletionRefused::BILLING_OFF, $this->start());
        self::assertSame('active', $this->lifecycle());

        $this->subscribed('canceled');
        self::assertSame(200, $this->start()->getStatusCode());
    }

    public function testASubscriptionNobodyCanAskAboutHoldsItWhenItsDaysAreOver(): void
    {
        self::assertSame(200, $this->start()->getStatusCode());
        self::assertSame([], $this->purge()->heldBy($this->northwind));
        // Subscribed while it was closing, and the plugin has been off since.
        $this->subscribed('active');
        self::assertSame(['subscription'], array_column($this->purge()->heldBy($this->northwind), 'code'));
        self::assertSame([], $this->purge()->heldBy($this->orbit), 'and no other workspace');

        // It is on again, and says that the owner had cancelled it.
        $this->portals->offer('Payments', $this->portal(false));
        self::assertSame([], $this->purge()->heldBy($this->northwind));
    }

    public function testARenewalWhityStoppedDoesNotHoldItWhenThePluginIsOffLater(): void
    {
        $this->subscribed('active');
        $portal = $this->portal(true);
        $this->portals->offer('Payments', $portal);
        self::assertSame(200, $this->start()->getStatusCode());
        $purge = new WorkspacePurge($this->pdo, new LocalStorageDriver(sys_get_temp_dir() . '/no-files-here'), static fn (): array => [], $this->hooks, null, null, 0, $this->notifier, new WorkspaceRenewal(new ResolvingBillingPortal(new NullBillingPortal(), new PluginBillingPortals())));
        self::assertSame([], $purge->heldBy($this->northwind));
    }

    /** The payment plugin is gone for good: nothing waits for ever. */
    public function testTheOperatorSaysThatItWasEndedAtTheProvider(): void
    {
        self::assertSame(200, $this->start()->getStatusCode());
        $this->subscribed('active');
        $this->pdo->exec("UPDATE tenants SET deletion_purge_at = '" . gmdate('Y-m-d H:i:s', time() - 36 * 3600) . "' WHERE id = {$this->northwind}");
        $progress = DeletionProgress::of($this->pdo, $this->northwind);
        $progress->waitsFor($this->purge()->heldBy($this->northwind));
        $progress->save($this->pdo, $this->northwind);
        self::assertTrue($this->closing()['waits_for_subscription'], 'the owner reads why');

        $this->join($this->lina, 0, 'admin');
        $db = Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400);
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $handler = new SubscriptionApiHandler(
            new SubscriptionService(new SubscriptionRepository($this->pdo), $this->settings),
            new PlanService(new PlanRepository($this->pdo), new EntitlementService(new TenantEntitlementRepository($this->pdo)), $this->pdo),
            new RoleChecker($db, $permissions),
            $this->pdo,
        );
        $handler->useRenewal(new WorkspaceRenewal(new ResolvingBillingPortal(new NullBillingPortal(), $this->portals)), new AuditLogger($this->pdo, new NullLogger()));
        $says = function (int $by, int $from, int $about) use ($handler): Response {
            TenantContext::reset();
            TenantContext::setTenantId($from);
            try {
                return $handler->endedElsewhere($this->as($by, 'POST'), ['id' => (string) $about]);
            } finally {
                TenantContext::reset();
            }
        };
        self::assertSame(403, $says($this->sara, $this->northwind, $this->northwind)->getStatusCode(), 'an owner may not');
        self::assertSame(409, $says($this->lina, 0, $this->orbit)->getStatusCode(), 'it has none');

        $this->portals->offer('Payments', $this->portal(true));
        self::assertSame(409, $says($this->lina, 0, $this->northwind)->getStatusCode(), 'the payment plugin tells about it itself');
        $this->portals = new PluginBillingPortals();
        $handler->useRenewal(new WorkspaceRenewal(new ResolvingBillingPortal(new NullBillingPortal(), $this->portals)), new AuditLogger($this->pdo, new NullLogger()));

        $said = $says($this->lina, 0, $this->northwind);
        self::assertSame(200, $said->getStatusCode(), $said->getBody());
        self::assertSame(['canceled', 'sub_1', false], array_values(array_intersect_key(json_decode($said->getBody(), true)['data'], ['status' => 1, 'external_ref' => 1, 'out_of_reach' => 1])));
        self::assertSame([], $this->purge()->heldBy($this->northwind));
        $log = $this->pdo->prepare("SELECT tenant_id, actor_user_id, target_id FROM audit_log WHERE action = 'subscription.ended_elsewhere'");
        $log->execute();
        self::assertSame([[0, $this->lina, $this->northwind]], array_map(static fn (array $row): array => array_map('intval', $row), $log->fetchAll(PDO::FETCH_NUM)));
    }

    /** @return array<string, mixed> */
    private function closing(): array
    {
        return json_decode($this->api->show($this->as($this->sara, 'GET'), $this->in())->getBody(), true)['data']['closing'];
    }

    private function subscribed(string $status): void
    {
        $this->pdo->prepare('DELETE FROM tenant_plan WHERE tenant_id = ?')->execute([$this->northwind]);
        $this->pdo->prepare("INSERT INTO tenant_plan (tenant_id, plan_id, status, external_ref) VALUES (?, (SELECT MIN(id) FROM plans), ?, 'sub_1')")->execute([$this->northwind, $status]);
    }

    /** It closes, and the operator has 14 days to see to the table. */
    public function testATableNobodyHasDescribedIsNoticedWhenItCloses(): void
    {
        $this->pdo->exec('CREATE TABLE acme_orders (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL)');
        $this->pdo->exec("INSERT INTO acme_orders (id, tenant_id) VALUES (1, {$this->northwind})");
        /** @var list<string> $described */
        $described = [];
        $deletion = new WorkspaceDeletion(
            $this->pdo,
            $this->settings,
            new QueueService(new JobRepository($this->pdo)),
            $this->hooks,
            described: static function () use (&$described): array {
                return $described;
            },
        );

        $deletion->start($this->northwind, $this->sara);
        $waiting = DeletionProgress::waiting($this->pdo);
        self::assertSame([$this->northwind], array_column($waiting, 'id'));
        self::assertTrue($waiting[0]['waits']['ahead']);
        self::assertSame([['code' => 'plugin_table', 'details' => ['acme_orders'], 'more' => 0]], $waiting[0]['waits']['reasons']);
        $deletion->keep($this->northwind, $this->sara);
        self::assertSame([], DeletionProgress::waiting($this->pdo));

        $described = ['acme_orders'];
        $deletion->start($this->northwind, $this->sara);
        self::assertSame([], DeletionProgress::waiting($this->pdo));
    }

    public function testItsPeopleAreToldAndNobodyElse(): void
    {
        $this->start();
        $this->tellThem();
        self::assertSame(['huda@northwind.example', 'nour@northwind.example', 'sara@northwind.example'], $this->toldTo());
        foreach ($this->sent as $mail) {
            // A member may be a customer or a learner: no names for them.
            self::assertSame($mail['to'] !== 'huda@northwind.example', str_contains($mail['body'], 'Sara Haddad'), $mail['body']);
        }
        $this->sent->exchangeArray([]);
        $this->keep($this->nour);
        $this->tellThem();
        self::assertSame(['huda@northwind.example', 'nour@northwind.example', 'sara@northwind.example'], $this->toldTo());
        self::assertStringContainsString('is open again', $this->sent[0]['subject'] ?? '');
    }

    public function testEachReadsItInTheirOwnLanguageOrElseTheWorkspaces(): void
    {
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = {$this->nour}");
        $this->pdo->exec("UPDATE profiles SET language_code = NULL WHERE id <> {$this->nour}");
        $this->start();
        $this->tellThem();
        $this->assertArabicFor(['nour@northwind.example']);

        // The operator asked: "who" is said in the reader's language too.
        $this->sent->exchangeArray([]);
        $this->notifier->scheduled($this->northwind, null);
        foreach ($this->sent as $mail) {
            if ($mail['to'] !== 'huda@northwind.example') {
                self::assertStringContainsString($mail['to'] === 'nour@northwind.example' ? 'مشغّل المنصة' : 'Whoever runs this installation', $mail['body']);
            }
        }

        $this->sent->exchangeArray([]);
        $this->pdo->exec("UPDATE tenants SET deletion_purge_at = '" . gmdate('Y-m-d H:i:s', time() - 90000) . "' WHERE id = {$this->northwind}");
        $result = $this->purge()->run($this->northwind);
        self::assertSame(PurgeResult::DELETED, $result->state, implode(' ', $result->reasons));
        self::assertSame(['nour@northwind.example', 'sara@northwind.example'], $this->toldTo());
        $this->assertArabicFor(['nour@northwind.example']);
    }

    /** @param list<string> $people */
    private function assertArabicFor(array $people): void
    {
        foreach ($this->sent as $mail) {
            self::assertSame(in_array($mail['to'], $people, true), preg_match('/\p{Arabic}/u', $mail['subject']) === 1, $mail['to'] . ': ' . $mail['subject']);
        }
    }

    public function testANoticeThatCameTooLateIsNotSent(): void
    {
        $this->start();
        $late = $this->notices()[0];
        $this->keep($this->sara);
        self::assertSame(['skipped' => true], (new DeletionNoticeJob($this->pdo, $this->notifier))->handle($late));
        self::assertCount(0, $this->sent);
    }

    public function testOwnersAreRemindedOnceThreeDaysBefore(): void
    {
        $this->start();
        $purge = $this->purge();
        self::assertSame(0, $purge->remind());
        $this->pdo->exec("UPDATE tenants SET deletion_purge_at = '" . gmdate('Y-m-d H:i:s', time() + 2 * 86400) . "' WHERE id = {$this->northwind}");
        self::assertSame(1, $purge->remind());
        self::assertSame(0, $purge->remind());
        self::assertSame(['nour@northwind.example', 'sara@northwind.example'], $this->toldTo());
    }

    public function testCustomersWithABookingToComeAreToldOnceWhenItIsDeletedAndItsOwnersAtTheEnd(): void
    {
        $service = $this->insert("INSERT INTO calendar_services (tenant_id, name, duration_minutes) VALUES (?, '{\"en\":\"Haircut\",\"ar\":\"قص شعر\"}', 30)", [$this->northwind]);
        $in = static fn (int $days): string => gmdate('Y-m-d H:i:s', time() + $days * 86400);
        foreach ([['Rana', 'rana@example.test', 3, 'confirmed'], ['Rana', 'Rana@example.test', 20, 'confirmed'], ['Ziad', 'ziad@example.test', -3, 'confirmed'], ['Mona', 'mona@example.test', 5, 'cancelled']] as [$name, $email, $days, $status]) {
            $this->booking($service, $name, $email, $in($days), $status);
        }
        $state = $this->state();
        self::assertSame(2, $state['counts']['bookings']);
        self::assertSame(1, $state['bookings']['count'], 'the one after the 14 days is not theirs to handle before it closes');
        self::assertSame('Rana', $state['bookings']['first'][0]['customer_name']);
        self::assertEquals(['en' => 'Haircut', 'ar' => 'قص شعر'], $state['bookings']['first'][0]['service_name']);
        self::assertNull($state['backup_days'], 'no number that nobody has set');
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_BACKUP_DAYS, '36');
        self::assertSame(36, $this->state()['backup_days']);

        $this->start();
        self::assertCount(0, $this->sent, 'customers hear nothing while it can still be kept');
        $this->pdo->exec("UPDATE tenants SET deletion_purge_at = '" . gmdate('Y-m-d H:i:s', time() - 90000) . "' WHERE id = {$this->northwind}");
        $result = $this->purge()->run($this->northwind);
        self::assertSame(PurgeResult::DELETED, $result->state, implode(' ', $result->reasons));
        self::assertSame(['nour@northwind.example', 'rana@example.test', 'sara@northwind.example'], $this->toldTo());
        foreach ($this->sent as $mail) {
            self::assertSame($mail['to'] !== 'rana@example.test', str_contains($mail['body'], 'within 36 days'), $mail['body']);
        }
        self::assertSame('active', $this->lifecycle($this->orbit));
    }

    public function testTheOperatorEndsTheDaysOfOneThatIsClosing(): void
    {
        $this->expectNoChange(fn () => $this->deletion->now($this->northwind, null), DeletionRefused::NOT_CLOSING);
        $this->expectNoChange(fn () => $this->deletion->startAsOperator(0, null), DeletionRefused::NOT_AVAILABLE);
        // The operator's own list works where owners can't delete.
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_DELETE, 'off');
        $this->deletion->startAsOperator($this->northwind, null);
        self::assertSame([], $this->purge()->due());
        $this->deletion->now($this->northwind, null);
        self::assertSame([$this->northwind], $this->purge()->due());
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM audit_log WHERE action = ? AND tenant_id = 0', WorkspaceDeletion::AUDIT_NOW));
    }

    private function expectNoChange(\Closure $do, string $reason): void
    {
        try {
            $do();
            self::fail('not refused');
        } catch (DeletionRefused $e) {
            self::assertSame($reason, $e->reason);
        }
        self::assertSame('active', $this->lifecycle());
    }

    private function portal(bool $renews): \PHPUnit\Framework\MockObject\Stub&BillingPortal&RenewalControl
    {
        $portal = $this->createStubForIntersectionOfInterfaces([BillingPortal::class, RenewalControl::class]);
        self::assertInstanceOf(BillingPortal::class, $portal);
        self::assertInstanceOf(RenewalControl::class, $portal);
        $portal->method('isConfigured')->willReturn(true);
        $portal->method('accessFor')->willReturn(new AccessSnapshot('tenant-1', true, 'team', 'active', cancelAtPeriodEnd: !$renews, subscriptionRef: 'sub_1'));

        return $portal;
    }

    private function purge(): WorkspacePurge
    {
        return new WorkspacePurge($this->pdo, new LocalStorageDriver(sys_get_temp_dir() . '/no-files-here'), static fn (): array => [], $this->hooks, null, null, 0, $this->notifier, new WorkspaceRenewal(new ResolvingBillingPortal(new NullBillingPortal(), $this->portals)));
    }

    /** @param array<string, mixed> $body */
    private function start(array $body = self::YES, ?int $by = null): Response
    {
        return $this->api->start($this->as($by ?? $this->sara, 'POST', $body), $this->in());
    }

    private function keep(int $by): Response
    {
        return $this->api->keep($this->as($by, 'DELETE'), $this->in());
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $response = $this->api->show($this->as($this->sara, 'GET'), $this->in());
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    /** @return list<array<string, mixed>> */
    private function notices(): array
    {
        $stmt = $this->pdo->prepare("SELECT payload FROM jobs WHERE name = ? AND tenant_id = 0 AND status = 'pending' ORDER BY id");
        $stmt->execute([DeletionNoticeJob::NAME]);

        return array_values(array_map(static fn ($p): array => json_decode((string) $p, true), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function tellThem(): void
    {
        foreach ($this->notices() as $payload) {
            (new DeletionNoticeJob($this->pdo, $this->notifier))->handle($payload);
        }
    }

    /** @return list<string> */
    private function toldTo(): array
    {
        $to = array_column($this->sent->getArrayCopy(), 'to');
        sort($to);

        return $to;
    }

    private function lifecycle(?int $tenantId = null): string
    {
        return (string) $this->value('SELECT lifecycle FROM tenants WHERE id = ?', $tenantId ?? $this->northwind);
    }

    private function audited(string $action): int
    {
        return (int) $this->value('SELECT COUNT(*) FROM audit_log WHERE action = ? AND tenant_id = ?', $action, $this->northwind);
    }

    private function booking(int $service, string $name, string $email, string $at, string $status): void
    {
        $this->pdo->prepare('INSERT INTO calendar_bookings (tenant_id, service_id, profile_id, customer_name, customer_email, starts_at, ends_at, blocks_from, blocks_until, source, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'page\', ?)')
            ->execute([$this->northwind, $service, $this->huda, $name, $email, $at, $at, $at, $at, $status]);
    }

    private function assertRefused(int $status, string $code, Response $response): void
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());
        self::assertSame($code, json_decode($response->getBody(), true)['details']['code'] ?? null);
    }

    /** @return array<string, string> */
    private function in(?int $tenantId = null): array
    {
        return [WorkspaceFromPath::PARAM => (string) ($tenantId ?? $this->northwind)];
    }

    /** @param array<string, mixed> $body */
    private function as(int $profileId, string $method, array $body = []): Request
    {
        $request = new Request($method, '/api/v1/me/workspaces', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private function value(string $sql, mixed ...$params): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($params));

        return $stmt->fetchColumn();
    }

    private function tenant(string $name): int
    {
        return $this->insert('INSERT INTO tenants (name, slug) VALUES (?, ?)', [$name, strtolower($name)]);
    }

    private function join(int $profileId, int $tenantId, string $role, string $status = 'active'): void
    {
        $roleId = (int) $this->value('SELECT id FROM roles WHERE tenant_id IS NULL AND name = ?', $role);
        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, kind, created_at)
             VALUES (?, ?, ?, NULL, true, ?, 'member', NOW())"
        )->execute([$profileId, $tenantId, $roleId, $status]);
        RoleChecker::clearCache();
    }

    private function profile(string $name, string $email): int
    {
        $id = $this->insert(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES (?, '', false, NULL, 0, 0, 'active', NOW(), NOW())",
            [$name]
        );
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())')
            ->execute([$id, $email]);

        return $id;
    }

    /** @param list<mixed> $params */
    private function insert(string $sql, array $params): int
    {
        $stmt = $this->pdo->prepare($sql . ' RETURNING id');
        $stmt->execute($params);
        $id = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $id;
    }
}
