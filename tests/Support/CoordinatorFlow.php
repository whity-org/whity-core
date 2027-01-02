<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Api\RouteOpinionsApiHandler;
use Whity\Api\RoutesApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\Opinion\OpinionNotifier;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\DocumentRouteSubject;
use Whity\Core\Document\Routing\RoleBelowActorRuleResolver;
use Whity\Core\Document\Routing\RoleRuleResolver;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Form\SubmissionProgress;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\TransportRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * A coordinator-led review on the real engine (WHIT-1712): an applicant sends a
 * form, one of two coordinators asks reviewers for opinions and passes it on,
 * and the head decides. Two workspaces, so isolation can be shown.
 */
final class CoordinatorFlow
{
    public const TENANT = 1;
    public const OTHER = 2;

    public const ROLE_MEMBER = 100;
    public const ROLE_COORDINATOR = 101;
    public const ROLE_REVIEWER = 102;
    public const ROLE_HEAD = 103;

    public const APPLICANT = 10;
    public const COORDINATOR = 11;
    public const COORDINATOR_TWO = 12;
    public const REVIEWER = 13;
    public const REVIEWER_TWO = 14;
    public const HEAD = 15;
    public const MEMBER = 16;
    /** Holds the reviewer role in the other workspace only. */
    public const STRANGER = 20;

    public readonly PDO $pdo;
    public readonly DocumentRouter $router;
    public readonly RouteRepository $routes;
    public readonly RouteStepRepository $steps;
    public readonly RouteEventRepository $events;
    public readonly RouteRecipientRepository $recipients;
    public readonly RouteSubjectVersionRepository $versions;
    public readonly RouteSubjectRegistry $subjects;
    public readonly RouteTemplateRepository $templates;
    public readonly FormRepository $forms;
    public readonly FormFieldRepository $fields;
    public readonly FormSubmissionRepository $submissions;
    public readonly SubmissionIssuer $issuer;
    public readonly SubmissionProgress $progress;
    public readonly SettingsService $settings;
    public readonly HookManager $hooks;
    public readonly RouteOpinionRepository $opinionRows;
    public readonly RouteOpinions $opinions;
    public int $formId;

    /** The time the opinions service believes it is. */
    public DateTimeImmutable $now;

    public function __construct()
    {
        $this->now = new DateTimeImmutable('2026-12-21 09:00:00', new DateTimeZone('UTC'));
        $this->pdo = self::schema();
        $this->routes = new RouteRepository($this->pdo);
        $this->steps = new RouteStepRepository($this->pdo);
        $this->events = new RouteEventRepository($this->pdo);
        $this->recipients = new RouteRecipientRepository($this->pdo);
        $this->versions = new RouteSubjectVersionRepository($this->pdo);
        $this->templates = new RouteTemplateRepository($this->pdo);

        $this->subjects = new RouteSubjectRegistry();
        $this->subjects->register(new DocumentRouteSubject($this->pdo));
        $this->subjects->register(new FormSubmissionRouteSubject($this->pdo));
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->hooks = new HookManager();
        $this->router = $this->routerOn($this->pdo);
        $this->forms = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $this->submissions = new FormSubmissionRepository($this->pdo);
        $this->issuer = new SubmissionIssuer(
            $this->pdo,
            $this->submissions,
            $this->templates,
            $this->router,
            new FormUploadRepository($this->pdo),
            $this->routes,
            $this->recipients,
            $this->hooks,
        );
        $this->progress = new SubmissionProgress($this->pdo, $this->routes, $this->steps, $this->events, $this->recipients, $this->settings);
        $this->opinionRows = new RouteOpinionRepository($this->pdo);
        $this->opinions = new RouteOpinions(
            $this->pdo,
            $this->opinionRows,
            $this->routes,
            $this->steps,
            $this->recipients,
            $this->subjects,
            $this->versions,
            new OpinionNotifier($this->dispatcher(), $this->settings),
            new AuditLogger($this->pdo),
            fn (): DateTimeImmutable => $this->now,
        );
        $this->formId = $this->form($this->template());
    }

    /** The engine on a connection: the flow's own, or a second one to the same database. */
    public function routerOn(PDO $pdo): DocumentRouter
    {
        $rules = new RoutingRuleRegistry();
        $rules->registerCoreRoutingRules(
            new RoleRuleResolver($pdo),
            new RoleBelowActorRuleResolver($pdo),
            new ExplicitRuleResolver(),
            new GroupRuleResolver(new GroupResolver($pdo, new UserGroupRepository($pdo), static fn (): RoutingRuleRegistry => $rules))
        );

        return new DocumentRouter(
            $pdo,
            new RouteRepository($pdo),
            new RouteStepRepository($pdo),
            new RouteEventRepository($pdo),
            new RouteRecipientRepository($pdo),
            new RouteEdgeRepository($pdo),
            $rules,
            new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo)),
            $this->hooks,
            $this->subjects,
            new RouteSubjectVersionRepository($pdo),
        );
    }

    public function dispatcher(): NotificationDispatcher
    {
        return new NotificationDispatcher(
            new NotificationRepository($this->pdo),
            new TransportRegistry(),
            new QueueService(new JobRepository($this->pdo)),
        );
    }

    /**
     * Coordinators, then the head.
     *
     * @param array<string, mixed> $coordinator overrides for the coordinators' step
     * @param array<string, mixed> $head overrides for the head's
     */
    public function template(array $coordinator = [], string $name = 'Coordinator, then head', array $head = []): int
    {
        $id = $this->templates->create(self::TENANT, $name, null, null);
        $this->templates->replaceGraph($id, self::TENANT, [
            $coordinator + [
                'position' => 1,
                'rule_kind' => 'role',
                'rule_config' => ['role_id' => self::ROLE_COORDINATOR],
                'label' => 'Coordinator',
                'decision' => false,
                'decision_quorum' => null,
                'satisfied_by' => 'act',
                'opinion_role_id' => self::ROLE_REVIEWER,
                'opinion_days' => 7,
                'first_act_closes' => true,
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
            $head + [
                'position' => 2,
                'rule_kind' => 'role',
                'rule_config' => ['role_id' => self::ROLE_HEAD],
                'label' => 'Head',
                'decision' => true,
                'decision_quorum' => null,
                'satisfied_by' => 'act',
                'allow_send_back' => false,
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
        ], []);

        return $id;
    }

    public function form(int $routeTemplateId, string $key = 'grant_request'): int
    {
        $id = $this->forms->create(self::TENANT, $key, ['en' => 'Grant request'], null, $routeTemplateId, null);
        $this->fields->create(self::TENANT, $id, 'subject', 'text', ['en' => 'Subject'], null, true, [], [], null, null, null);
        $this->fields->create(self::TENANT, $id, 'budget', 'text', ['en' => 'Budget'], null, false, [], [], null, null, null);
        $this->forms->transition(self::TENANT, $id, 'draft', 'published');

        return $id;
    }

    /**
     * Send the form.
     *
     * @return array{0: int, 1: array<string, mixed>} The submission's id and its route.
     */
    public function send(int $by = self::APPLICANT): array
    {
        $form = $this->forms->find(self::TENANT, $this->formId) ?? throw new \LogicException('no form');
        $id = (int) $this->issuer->submit(
            self::TENANT,
            $by,
            $form,
            $this->fields->listForForm(self::TENANT, $this->formId),
            ['subject' => 'Orbit study', 'budget' => '100']
        )['submission']['id'];

        return [$id, $this->routeOf($id)];
    }

    public function resubmit(int $submissionId): void
    {
        $submission = $this->submissions->find(self::TENANT, $submissionId, self::APPLICANT) ?? throw new \LogicException('no submission');
        $this->issuer->resubmit(
            self::TENANT,
            self::APPLICANT,
            $submission,
            $this->fields->listForForm(self::TENANT, $this->formId),
            ['subject' => 'Orbit study', 'budget' => '120'],
            null
        );
    }

    /** @return array<string, mixed> The newest route on a submission. */
    public function routeOf(int $submissionId): array
    {
        $routes = $this->routes->listForSubject(FormSubmissionRouteSubject::TYPE, $submissionId, self::TENANT);
        usort($routes, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

        return $routes[0] ?? throw new \LogicException('no route');
    }

    /** @param array<string, mixed> $route */
    public function holds(array $route, int $profileId): bool
    {
        return $this->recipients->findOpenForProfile(self::TENANT, (int) $route['id'], $profileId) !== null;
    }

    public function routesApi(bool $readsForms = false, ?RoleChecker $roles = null, ?PDO $pdo = null, ?FormSubmissionsApiHandler $submissions = null): RoutesApiHandler
    {
        return new RoutesApiHandler(
            $pdo ?? $this->pdo,
            $this->routes,
            $this->steps,
            $this->events,
            $pdo === null ? $this->recipients : new RouteRecipientRepository($pdo),
            new RouteEdgeRepository($this->pdo),
            $this->router,
            $this->subjects,
            $this->versions,
            new DocumentRepository($this->pdo),
            // Only document subjects ask it, and these are submissions.
            (new \ReflectionClass(DocumentVisibilityPolicy::class))->newInstanceWithoutConstructor(),
            $roles ?? self::roles($readsForms),
            $submissions,
            opinions: $this->opinions,
            guided: new GuidedReview($this->templates),
        );
    }

    /** Everybody holds every permission, or nobody does. */
    public static function roles(bool $answer): RoleChecker
    {
        return new class ($answer) extends RoleChecker {
            public function __construct(private readonly bool $answer)
            {
            }

            public function hasPermissionForProfile(int $profileId, string $permission, int $tenantId, ?string $resourceType = null, ?int $resourceId = null): bool
            {
                return $this->answer;
            }
        };
    }

    public function opinionsApi(): RouteOpinionsApiHandler
    {
        return new RouteOpinionsApiHandler($this->opinions);
    }

    /** @param array<string, mixed>|null $body */
    public static function request(string $method, string $path, int $profileId, ?array $body = null): Request
    {
        $request = new Request($method, $path, [], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    /** @return array<string, mixed> */
    public static function body(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<array{type: string, to: int, subject: string, data: array<string, mixed>}> */
    public function notices(): array
    {
        $statement = $this->pdo->query('SELECT type, recipient_profile_id, subject, data FROM notifications ORDER BY id');
        assert($statement !== false);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return array_values(array_map(static fn (array $row): array => [
            'type' => (string) $row['type'],
            'to' => (int) $row['recipient_profile_id'],
            'subject' => (string) $row['subject'],
            'data' => (array) json_decode((string) $row['data'], true),
        ], $rows));
    }

    public function count(string $sql): int
    {
        $statement = $this->pdo->query($sql);
        assert($statement !== false);

        return (int) $statement->fetchColumn();
    }

    private static function schema(): PDO
    {
        $pdo = SchemaFromMigrations::make();
        $q = static fn (string $v): string => $pdo->quote($v);
        $now = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? "datetime('now')" : 'NOW()';

        $pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'Learnco'), (2, 'Northwind') ON CONFLICT DO NOTHING");
        $pdo->exec("INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, created_at) VALUES
            (20, 1, NULL, 'Research', 'research', {$now}), (21, 2, NULL, 'Research', 'research', {$now})");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
            (100, 'flow_member', '', 1, {$now}), (101, 'flow_coordinator', '', 1, {$now}),
            (102, 'flow_reviewer', '', 1, {$now}), (103, 'flow_head', '', 1, {$now})");
        $people = [
            [self::APPLICANT, 'Applicant Huda', 1, self::ROLE_MEMBER],
            [self::COORDINATOR, 'Coordinator Rana', 1, self::ROLE_COORDINATOR],
            [self::COORDINATOR_TWO, 'Coordinator Sami', 1, self::ROLE_COORDINATOR],
            [self::REVIEWER, 'Reviewer Omar', 1, self::ROLE_REVIEWER],
            [self::REVIEWER_TWO, 'Reviewer Dana', 1, self::ROLE_REVIEWER],
            [self::HEAD, 'Head Lina', 1, self::ROLE_HEAD],
            [self::MEMBER, 'Member Zaid', 1, self::ROLE_MEMBER],
            // The same role id in another workspace, so only the workspace keeps them apart.
            [self::STRANGER, 'Stranger Nour', 2, self::ROLE_REVIEWER],
        ];
        foreach ($people as [$id, $name, $tenant, $role]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                VALUES ({$id}, {$q($name)}, 'x', false, 0, 0, {$now}, {$now})");
            $pdo->exec("INSERT INTO memberships (id, profile_id, tenant_id, role_id, ou_id, is_primary, status, created_at)
                VALUES (" . (1000 + $id) . ", {$id}, {$tenant}, {$role}, " . (19 + $tenant) . ", true, 'active', {$now})");
        }

        return $pdo;
    }
}
