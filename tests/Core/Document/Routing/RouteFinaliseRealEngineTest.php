<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\EditorTemplateFixture;
use Tests\Support\FakeRenderServiceClient;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Document\DocumentArtifactRepository;
use Whity\Core\Document\DocumentArtifactStore;
use Whity\Core\Document\DocumentIssuer;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Document\Issuing\IssueRequest;
use Whity\Core\Document\Qr\DocumentQrScanRepository;
use Whity\Core\Document\Qr\DocumentQrService;
use Whity\Core\Document\Qr\DocumentQrTokenRepository;
use Whity\Core\Document\Render\FlowDocumentRenderer;
use Whity\Core\Document\RouteTemplate\RouteTemplateGraph;
use Whity\Core\Document\RouteTemplate\RouteTemplateRejectedException;
use Whity\Core\Document\Fields\RouteValueFieldProvider;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\DocumentRouteSubject;
use Whity\Core\Document\Routing\Jobs\FinaliseRouteJob;
use Whity\Core\Document\Routing\RoleBelowActorRuleResolver;
use Whity\Core\Document\Routing\RoleRuleResolver;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteFinalDocumentFile;
use Whity\Core\Document\Routing\RouteFinalisationRepository;
use Whity\Core\Document\Routing\RouteFinaliser;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepKind;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormReferenceAssign;
use Whity\Core\Form\FormRejectedException;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionFieldProvider;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\FormTemplateDraft;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Form\SubmissionProgress;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Api\DocumentRoutingApiHandler;
use Whity\Api\DocumentSourcesApiHandler;
use Whity\Api\RoutesApiHandler;
use Whity\Core\Document\DocumentAccessPolicy;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Ou\OuReachResolver;
use Whity\Core\Request;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\ResourceRoleAssignmentRepository;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Storage\LocalStorageDriver;

/**
 * WHIT-921 (#1725): a finalise step that produces the final PDF.
 *
 * Through the real engine, the real issuing service and a real storage driver
 * over a throwaway directory; only the render service is a double. Runs on
 * SQLite, and on PostgreSQL when PHPUNIT_PG_DSN is set.
 */
final class RouteFinaliseRealEngineTest extends TestCase
{
    use \Tests\Support\TwoConnections;

    private const TENANT = 1;
    private const APPLICANT = 10;
    private const CLERK = 11;
    /** WHIT-1018: two more committee members; the second supervises the project. */
    private const MEMBER = 12;
    private const SUPERVISOR = 13;

    private PDO $pdo;
    private SettingsService $settings;
    private FakeRenderServiceClient $render;
    private EditorTemplateFixture $editor;
    private DocumentRouter $router;
    private RouteRepository $routes;
    private RouteEventRepository $events;
    private RouteRecipientRepository $recipients;
    private RouteFinalisationRepository $finalisations;
    private RouteFinaliser $finaliser;
    private RouteTemplateRepository $routeTemplates;
    private FormRepository $forms;
    private FormFieldRepository $fields;
    private FormSubmissionRepository $submissions;
    private SubmissionIssuer $issuer;
    private SubmissionProgress $progress;
    private DocumentRepository $documents;
    private DocumentArtifactRepository $artifacts;
    private DocumentArtifactStore $store;
    private RoutingRuleRegistry $rules;
    private string $storageRoot;
    private int $letter;
    private HookManager $hooks;
    /** @var list<array<string, mixed>> */
    private array $numbered = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $fired = [];

    /** @var list<\Whity\Core\Mail\OutgoingEmail> */
    private array $mails = [];

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = $this->makeSchema();
        $this->storageRoot = sys_get_temp_dir() . '/whity-finalise-' . bin2hex(random_bytes(6));

        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setGlobal(SettingsRegistry::DOCUMENTS_RENDER_ENABLED, 'true');
        $this->settings->setTenant(self::TENANT, SettingsRegistry::DOCUMENTS_QR_ENABLED, 'true');

        $this->render = new FakeRenderServiceClient();
        $this->documents = new DocumentRepository($this->pdo);
        $this->artifacts = new DocumentArtifactRepository($this->pdo);
        $this->store = new DocumentArtifactStore(new LocalStorageDriver($this->storageRoot));
        $this->editor = new EditorTemplateFixture(
            $this->pdo,
            $this->settings,
            new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), new PermissionRegistry()),
            $this->render,
            new DocumentIssuer($this->pdo, $this->documents, $this->artifacts, $this->store),
            $this->documents,
            new DocumentVisibilityPolicy(
                new RouteRecipientRepository($this->pdo),
                new ResourceRoleAssignmentRepository($this->pdo, new ResourceTypeRegistry())
            ),
            new DocumentQrService(
                $this->pdo,
                new DocumentQrTokenRepository($this->pdo),
                new DocumentQrScanRepository($this->pdo),
                'https://docs.example.test'
            ),
        );

        $this->routes = new RouteRepository($this->pdo);
        $this->events = new RouteEventRepository($this->pdo);
        $this->recipients = new RouteRecipientRepository($this->pdo);
        $this->finalisations = new RouteFinalisationRepository($this->pdo);
        $versions = new RouteSubjectVersionRepository($this->pdo);
        $steps = new RouteStepRepository($this->pdo);

        $this->rules = new RoutingRuleRegistry();
        $registry = $this->rules;
        $this->rules->registerCoreRoutingRules(
            new RoleRuleResolver($this->pdo),
            new RoleBelowActorRuleResolver($this->pdo),
            new ExplicitRuleResolver(),
            new GroupRuleResolver(new GroupResolver(
                $this->pdo,
                new UserGroupRepository($this->pdo),
                static fn (): RoutingRuleRegistry => $registry
            ))
        );

        $subjects = new RouteSubjectRegistry();
        $subjects->register(new DocumentRouteSubject($this->pdo));
        $subjects->register(new FormSubmissionRouteSubject($this->pdo));

        $flow = new FlowDocumentRenderer($this->settings, $this->render);
        $this->hooks = new HookManager();
        $this->hooks->listen(Events::DOCUMENT_NUMBERED, function (array $event): array {
            $this->numbered[] = $event;

            return $event;
        });
        $this->recordOn($this->hooks, Events::DOCUMENT_FINALISED, Events::ROUTE_COMPLETED);
        $this->recordOn($this->editor->hooks, Events::DOCUMENT_ISSUING, Events::DOCUMENT_ISSUED);
        $this->finaliser = new RouteFinaliser(
            $this->pdo,
            $this->routes,
            $this->recipients,
            $this->events,
            $this->finalisations,
            $subjects,
            $versions,
            $this->editor->sourceRepo,
            $this->documents,
            $this->editor->issuing,
            RouteFinaliser::pdfsCanBeMade($flow, $this->settings),
            $this->editor->fields,
            new QueueService(new JobRepository($this->pdo)),
            $this->hooks,
        );

        $this->router = new DocumentRouter(
            $this->pdo,
            $this->routes,
            $steps,
            $this->events,
            $this->recipients,
            new RouteEdgeRepository($this->pdo),
            $this->rules,
            $this->settings,
            $this->hooks,
            $subjects,
            $versions,
            $this->finaliser,
        );

        $this->routeTemplates = new RouteTemplateRepository($this->pdo);
        $this->forms = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $this->submissions = new FormSubmissionRepository($this->pdo);
        $this->issuer = new SubmissionIssuer(
            $this->pdo,
            $this->submissions,
            $this->routeTemplates,
            $this->router,
            new FormUploadRepository($this->pdo),
            $this->routes,
            $this->recipients,
        );
        $this->progress = new SubmissionProgress(
            $this->pdo,
            $this->routes,
            $steps,
            $this->events,
            $this->recipients,
            $this->settings,
            $this->finalisations,
        );

        // The letter a supplier request ends in: it prints the answer and the
        // number, and numbers on final approval.
        $this->letter = $this->editor->published(self::TENANT, self::APPLICANT, 'Supplier approval', [
            $this->editor->para('Supplier: ', $this->editor->field('submission.supplier')),
            $this->editor->para('Number: ', $this->editor->field('issued_document.number')),
        ]);
        $this->editor->sourceRepo->updateNumbering($this->letter, self::TENANT, ['pattern' => 'SUP-{SEQ:3}', 'assign' => 'on_final_approval']);

        TenantContext::setTenantId(self::TENANT);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        if (is_dir($this->storageRoot)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storageRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->storageRoot);
        }
    }

    public function testASubmissionRouteReachingFinaliseRaisesTheDocumentRendersItNumbersItAndAddsTheQr(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $submission = $this->send($formId, ['supplier' => 'Example Mill']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM documents'), 'nothing is raised at submit');

        $route = $this->routeOf((int) $submission['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        $fresh = $this->submissions->find(self::TENANT, (int) $submission['id']);
        self::assertNotNull($fresh);
        self::assertSame('completed', $fresh['state'], 'the route completes');
        self::assertIsInt($fresh['document_id'], 'the finalise step raised the document');
        $document = $this->documents->findById($fresh['document_id'], self::TENANT);
        self::assertNotNull($document);
        self::assertSame('SUP-001', $document['number'], 'and handed out its number');
        self::assertNull($document['created_by'], 'made by the engine, not by a person');

        $finalisation = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertNotNull($finalisation);
        self::assertSame(RouteFinalisationRepository::DONE, $finalisation['status']);
        self::assertSame($fresh['document_id'], $finalisation['document_id']);
        self::assertSame($this->letter, $finalisation['template_id']);

        // One PDF, stored on that document, rendered from the approved version.
        $artifacts = $this->artifacts->listForDocument($fresh['document_id'], self::TENANT);
        self::assertCount(1, $artifacts);
        self::assertSame((int) $artifacts[0]['id'], $finalisation['artifact_id']);
        self::assertCount(1, $this->render->flowCalls);
        $texts = EditorTemplateFixture::texts($this->render->flowCalls[0]);
        self::assertContains('Supplier: Example Mill', $texts);
        self::assertContains('Number: SUP-001', $texts);
        $version = (new RouteSubjectVersionRepository($this->pdo))->latest(self::TENANT, FormSubmissionRouteSubject::TYPE, (int) $submission['id']);
        self::assertNotNull($version);
        self::assertSame($version['content_hash'], $finalisation['content_hash']);
        self::assertContains('Made from version 1 · SHA-256 ' . $version['content_hash'], $texts, 'the PDF prints the hash');
        self::assertCount(1, EditorTemplateFixture::qrBlocks($this->render->flowCalls[0]), 'and carries the QR');
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM document_qr_tokens WHERE document_id = ' . $fresh['document_id']));

        // Nobody acted at the finalise step: the trail has no entry for it and
        // nobody holds an item there.
        foreach ($this->events->listForRoute((int) $route['id'], self::TENANT) as $event) {
            self::assertNotSame($finalisation['step_id'], $event['step_id']);
        }
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM document_route_recipients WHERE step_id = ' . $finalisation['step_id']));

        // The applicant sees it ready and may open it; the file is served.
        $progress = $this->progress->forSubmission(self::TENANT, $fresh, self::APPLICANT);
        self::assertSame(['status' => 'ready', 'can_open' => true, 'to_applicant' => true], $progress['final_document']);
        $last = $progress['stages'][count($progress['stages']) - 1];
        self::assertSame(RouteStepKind::FINALISE, $last['kind']);
        self::assertSame('done', $last['status']);
        $file = (new RouteFinalDocumentFile($this->finalisations, $this->artifacts, $this->store))
            ->forRoute(self::TENANT, (int) $route['id'], 'Supplier request', new Request('GET', '/x'));
        self::assertSame(200, $file->getStatusCode());
        self::assertSame($this->render->pdfBytes, $file->getBody());
        self::assertSame('private, no-cache', $file->getHeaders()['cache-control'] ?? null, 'a copy is checked before each use');

        // A form that keeps the final document in the office says so.
        $this->forms->update(self::TENANT, $formId, ['final_document_to_applicant' => false]);
        self::assertFalse($this->progress->forSubmission(self::TENANT, $fresh, self::APPLICANT)['final_document']['can_open'] ?? true);
    }

    public function testATemplatesOwnFieldPrintsTheAnswerOfTheQuestionThatFitsIt(): void
    {
        $id = $this->editor->sourceRepo->create(self::TENANT, [
            'kind' => 'template',
            'title' => 'Starter letter',
            'lang' => 'en',
            'default_view' => 'page',
            'blocks' => [$this->editor->para('Vendor: ', $this->editor->field('template.vendor'))],
            'own_fields' => [['key' => 'vendor', 'label' => 'Supplier']],
            'scope' => 'tenant',
            'created_by' => self::APPLICANT,
        ]);
        $this->editor->publish(self::TENANT, $id, self::APPLICANT);

        $this->approve($this->form($this->clerkThenFinalise(null), $id), ['supplier' => 'Example Mill']);

        self::assertContains('Vendor: Example Mill', EditorTemplateFixture::texts($this->render->flowCalls[0]));
    }

    public function testAValueEnteredAtAStepPrintsOnTheFinalDocument(): void
    {
        // WHIT-1016: the clerk enters the committee meeting number while
        // approving, and the approval letter prints it.
        $id = $this->editor->sourceRepo->create(self::TENANT, [
            'kind' => 'template',
            'title' => 'Approval letter',
            'lang' => 'en',
            'default_view' => 'page',
            'blocks' => [$this->editor->para('Meeting: ', $this->editor->field(RouteValueFieldProvider::path('meeting_no')))],
            'scope' => 'tenant',
            'created_by' => self::APPLICANT,
        ]);
        $this->editor->publish(self::TENANT, $id, self::APPLICANT);

        $design = $this->clerkThenFinalise(null, [['key' => 'meeting_no', 'label' => 'Committee meeting number']]);
        $provider = new RouteValueFieldProvider($this->pdo);
        self::assertSame(
            [['group' => 'Entered during review', 'items' => [[
                'path' => 'route.value.meeting_no',
                'label' => 'Committee meeting number',
                'sample' => 'Committee meeting number',
            ]]]],
            $provider->groups(self::TENANT),
            'the template picker offers what the designs ask for',
        );
        self::assertSame([], $provider->groups(2), 'and only in their own workspace');

        $submission = $this->send($this->form($design, $id), ['supplier' => 'Example Mill']);
        $route = $this->routeOf((int) $submission['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, null, false, ['meeting_no' => '14']);

        self::assertContains('Meeting: 14', EditorTemplateFixture::texts($this->render->flowCalls[0]));
    }

    public function testAReferenceGivenOnApprovalPrintsTheAnswerAndTheMeetingAndIsOnTheFinalDocument(): void
    {
        // WHIT-1017: the Learnco IRB shape. The prefix follows an answer, the
        // middle part is the meeting number the clerk enters while approving,
        // and the year is the academic year starting in September.
        $id = $this->editor->sourceRepo->create(self::TENANT, [
            'kind' => 'template',
            'title' => 'Approval certificate',
            'lang' => 'en',
            'default_view' => 'page',
            'blocks' => [$this->editor->para('Approval No.: ', $this->editor->field(FormSubmissionFieldProvider::REFERENCE))],
            'scope' => 'tenant',
            'created_by' => self::APPLICANT,
        ]);
        $this->editor->publish(self::TENANT, $id, self::APPLICANT);

        $formId = $this->form($this->clerkThenFinalise(null, [['key' => 'meeting_no', 'label' => 'Committee meeting number']]), $id);
        $this->forms->update(self::TENANT, $formId, [
            'reference_format' => '{ANSWER:supplier|Example Mill=MILL|*=OTHER} {SEQ}/{STEP:meeting_no}/{AY:9}',
            'reference_assign' => FormReferenceAssign::APPROVAL,
        ]);
        self::assertSame(FormReferenceAssign::APPROVAL, $this->forms->find(self::TENANT, $formId)['reference_assign'] ?? null);

        $first = $this->send($formId, ['supplier' => 'Example Mill']);
        self::assertNull($first['reference'], 'nothing is given at submit');
        $route = $this->routeOf((int) $first['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, null, false, ['meeting_no' => '14']);

        $year = (int) gmdate('Y') - ((int) gmdate('n') < 9 ? 1 : 0);
        $expected = 'MILL 1/14/' . $year . '-' . ($year + 1);
        self::assertSame($expected, $this->submissions->find(self::TENANT, (int) $first['id'])['reference'] ?? null);
        self::assertContains('Approval No.: ' . $expected, EditorTemplateFixture::texts($this->render->flowCalls[0]));

        // Another answer counts on its own; the same answer carries on.
        $other = $this->send($formId, ['supplier' => 'Example Oven']);
        $this->router->act(self::TENANT, self::CLERK, $this->routeOf((int) $other['id']), RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, null, false, ['meeting_no' => '15']);
        self::assertStringStartsWith('OTHER 1/15/', (string) ($this->submissions->find(self::TENANT, (int) $other['id'])['reference'] ?? ''));
        $again = $this->send($formId, ['supplier' => 'Example Mill']);
        $this->router->act(self::TENANT, self::CLERK, $this->routeOf((int) $again['id']), RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, null, false, ['meeting_no' => '15']);
        self::assertStringStartsWith('MILL 2/15/', (string) ($this->submissions->find(self::TENANT, (int) $again['id'])['reference'] ?? ''));

        // A submission that is not approved takes no number.
        $refused = $this->send($formId, ['supplier' => 'Example Mill']);
        $this->router->act(self::TENANT, self::CLERK, $this->routeOf((int) $refused['id']), RouteAction::ACKNOWLEDGED, 'No.', RouteVerdict::REJECTED);
        self::assertNull($this->submissions->find(self::TENANT, (int) $refused['id'])['reference'] ?? null);
    }

    public function testTheSupervisorIsLeftOutOfTheCommitteeAndTheApprovalsPrintARowEach(): void
    {
        // WHIT-1018: the committee is three people; the applicant names one of
        // them as supervisor, so that one is never asked, never counted and
        // never printed.
        $cell = static fn (array ...$runs): array => $runs;
        $text = static fn (string $t): array => ['type' => 'text', 'text' => $t];
        $id = $this->editor->sourceRepo->create(self::TENANT, [
            'kind' => 'template',
            'title' => 'Approval certificate',
            'lang' => 'en',
            'default_view' => 'page',
            'blocks' => [[
                'id' => 't1',
                'type' => 'table',
                'headerRow' => true,
                'rows' => [
                    [$cell($text('Member')), $cell($text('Approved'))],
                    [$cell($this->editor->field('route.approvals.*.name')), $cell($this->editor->field('route.approvals.*.mark'))],
                    [$cell($text('Total')), $cell($this->editor->field('route.approvals.count'))],
                ],
            ]],
            'scope' => 'tenant',
            'created_by' => self::APPLICANT,
        ]);
        $this->editor->publish(self::TENANT, $id, self::APPLICANT);

        $design = $this->routeTemplates->create(self::TENANT, 'Ethics review', null, null);
        $this->routeTemplates->replaceGraph($design, self::TENANT, [
            [
                'position' => 1,
                'rule_kind' => 'explicit',
                'rule_config' => ['profile_ids' => [self::CLERK, self::MEMBER, self::SUPERVISOR]],
                'label' => 'Ethics committee',
                'decision' => true,
                'decision_quorum' => 'all',
                'satisfied_by' => 'act',
                'exclude_named_in' => ['supervisor', 'co_supervisor'],
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
            [
                'position' => 2,
                'rule_kind' => RouteStepKind::FINALISE_RULE,
                'rule_config' => [],
                'label' => 'Certificate',
                'decision' => false,
                'decision_quorum' => null,
                'satisfied_by' => 'act',
                'allow_send_back' => false,
                'kind' => RouteStepKind::FINALISE,
                'final_template_id' => null,
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
        ], []);
        self::assertSame(['supervisor', 'co_supervisor'], $this->routeTemplates->stepsFor($design, self::TENANT)[0]['exclude_named_in']);

        $formId = $this->form($design, $id);
        $this->fields->create(self::TENANT, $formId, 'supervisor', 'profile_ref', ['en' => 'Supervisor'], null, false, [], [], null, null, null);
        $submission = $this->send($formId, ['supplier' => 'Example Mill', 'supervisor' => self::SUPERVISOR]);
        $route = $this->routeOf((int) $submission['id']);

        self::assertNull($this->open((int) $route['id'], self::SUPERVISOR), 'the supervisor is not asked');
        self::assertNotNull($this->open((int) $route['id'], self::MEMBER));
        self::assertSame(['supervisor', 'co_supervisor'], (new RouteStepRepository($this->pdo))->listForRoute((int) $route['id'], self::TENANT)[0]['exclude_named_in']);

        $first = $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertNull($first['decided'], 'still waiting on the other member');
        $second = $this->router->act(self::TENANT, self::MEMBER, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('approved', $second['decided'], 'all who were asked approved; the supervisor does not count');

        $table = null;
        foreach ($this->render->flowCalls[0]['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'table') {
                $table = $block;
            }
        }
        self::assertNotNull($table);
        $today = gmdate('Y-m-d');
        self::assertSame(['Member', 'Approved'], $table['columns']);
        self::assertSame([
            ['Clerk Rana', 'Approved ' . $today],
            ['Awss Haddad', 'Approved ' . $today],
            ['Total', '2'],
        ], $table['rows']);

        // Design 3.4 (P1): the step records who it left out, for "Not counted".
        $left = (new \Whity\Core\Document\Routing\RouteLeftOut($this->pdo))->forRoute(self::TENANT, (int) $route['id']);
        self::assertSame([self::SUPERVISOR], array_column($left, 'profile_id'));
        self::assertSame('supervisor', $left[0]['key']);
    }

    /**
     * WHIT-1162: the other researchers are a table with a person column. A
     * step leaving out the people named in that table leaves out everyone in
     * its rows, and the printout's "Not counted" line lists them.
     */
    public function testAPersonNamedInATablesRowIsLeftOutOfTheCommitteeAndRecorded(): void
    {
        $design = $this->routeTemplates->create(self::TENANT, 'Ethics review', null, null);
        $this->routeTemplates->replaceGraph($design, self::TENANT, [
            [
                'position' => 1,
                'rule_kind' => 'explicit',
                'rule_config' => ['profile_ids' => [self::CLERK, self::MEMBER, self::SUPERVISOR]],
                'label' => 'Ethics committee',
                'decision' => true,
                'decision_quorum' => 'all',
                'satisfied_by' => 'act',
                'exclude_named_in' => ['researchers'],
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
            [
                'position' => 2,
                'rule_kind' => RouteStepKind::FINALISE_RULE,
                'rule_config' => [],
                'label' => 'Certificate',
                'decision' => false,
                'decision_quorum' => null,
                'satisfied_by' => 'act',
                'allow_send_back' => false,
                'kind' => RouteStepKind::FINALISE,
                'final_template_id' => null,
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
        ], []);

        $formId = $this->form($design, null);
        $this->fields->create(self::TENANT, $formId, 'researchers', 'repeating', ['en' => 'Other researchers'], null, false, [], ['columns' => [
            ['key' => 'role', 'type' => 'text', 'label' => ['en' => 'Role'], 'required' => false],
            ['key' => 'person', 'type' => 'profile_ref', 'label' => ['en' => 'Researcher'], 'required' => true],
        ]], null, null, null);

        // A person from another workspace is refused in a cell, as in a person question.
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (2, 'Example Mill') ON CONFLICT DO NOTHING");
        $now = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? "datetime('now')" : 'NOW()';
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (14, 'Emad Nasser', 'x', false, 0, 0, {$now}, {$now})"
        );
        $this->pdo->exec(
            "INSERT INTO memberships (id, profile_id, tenant_id, role_id, ou_id, is_primary, status, created_at) VALUES
                (1014, 14, 2, 100, NULL, true, 'active', {$now})"
        );
        try {
            $this->send($formId, ['supplier' => 'Example Mill', 'researchers' => [['role' => 'Analyst', 'person' => 14]]]);
            self::fail('a person from another workspace was accepted in a cell');
        } catch (\Whity\Core\Form\FormRejectedException $e) {
            self::assertSame('bad_reference', $e->reason);
            self::assertSame('researchers', $e->fieldKey);
            self::assertSame(['row' => 1, 'column' => 'person'], $e->params);
        }

        $submission = $this->send($formId, ['supplier' => 'Example Mill', 'researchers' => [
            ['role' => 'Co-researcher', 'person' => (string) self::SUPERVISOR],
        ]]);
        $route = $this->routeOf((int) $submission['id']);

        self::assertNull($this->open((int) $route['id'], self::SUPERVISOR), 'a researcher named in a row is not asked');
        self::assertNotNull($this->open((int) $route['id'], self::MEMBER));

        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $second = $this->router->act(self::TENANT, self::MEMBER, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('approved', $second['decided'], 'the researcher in the table does not count');

        $left = (new \Whity\Core\Document\Routing\RouteLeftOut($this->pdo))->forRoute(self::TENANT, (int) $route['id']);
        self::assertSame([['profile_id' => self::SUPERVISOR, 'name' => 'Ahmad Khalil', 'key' => 'researchers']], $left);
    }

    /**
     * Design 3.4 (FP.1): a form whose route makes a final document with no
     * template prints the response in the automatic layout, with the decision
     * and the approvals, instead of failing for want of a template.
     */
    public function testAFormWithNoTemplatePrintsTheResponseInTheAutomaticLayout(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), null);
        $submissionId = $this->approve($formId, ['supplier' => 'Example Mill']);

        $fresh = $this->submissions->find(self::TENANT, $submissionId);
        self::assertNotNull($fresh);
        self::assertIsInt($fresh['document_id'], 'a document with no template');
        $payload = $this->render->flowCalls[0];
        $types = array_column($payload['content'], 'type');
        self::assertContains('formTitle', $types);
        self::assertContains('decisionLine', $types);
        self::assertContains('decisionBlock', $types);
        $answer = null;
        foreach ($payload['content'] as $block) {
            if (($block['type'] ?? null) === 'formQuestion' && str_contains((string) json_encode($block), 'Example Mill')) {
                $answer = $block;
            }
            if (($block['type'] ?? null) === 'decisionBlock') {
                self::assertSame('approved', $block['status']);
            }
            if (($block['type'] ?? null) === 'approvals') {
                self::assertSame(['Clerk Rana'], array_column($block['rows'], 'name'));
            }
        }
        self::assertNotNull($answer, 'the answer is on the page');
        self::assertSame('Page {{page}} of {{pages}}', $payload['footer']['start'] === 'Page {{page}} of {{pages}}' ? $payload['footer']['start'] : substr($payload['footer']['start'], -strlen('Page {{page}} of {{pages}}')));
    }

    /**
     * The approval certificate: an approved response's final document opens on
     * a one-page certificate, set on the route template's final document
     * stage, and the printout follows with its own page numbers. Approval
     * times print in the workspace's time zone, not UTC.
     */
    public function testAnApprovedResponsePrintsACertificatePageInFrontOfThePrintout(): void
    {
        $this->settings->setTenant(self::TENANT, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $graph = new RouteTemplateGraph($this->rules, fn (int $tenantId): bool => $this->finaliser->isAvailable($tenantId));
        $this->assertDesignRefused('no option', fn () => $graph->validate([
            ['position' => 1, 'rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [self::CLERK]], 'canvas_x' => 0, 'canvas_y' => 0],
            ['position' => 2, 'kind' => 'finalise', 'rule_config' => ['certificate' => ['colour' => 'gold']], 'canvas_x' => 0, 'canvas_y' => 0],
        ], [], 10, self::TENANT));
        $valid = $graph->validate([
            ['position' => 1, 'rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [self::CLERK]], 'canvas_x' => 0, 'canvas_y' => 0],
            ['position' => 2, 'kind' => 'finalise', 'rule_config' => ['certificate' => [
                'title' => ['en' => 'Certificate of supplier approval'],
                'subject' => 'supplier',
                'signatures' => [['label' => 'Buyer', 'name' => 'Awss Haddad']],
            ]], 'canvas_x' => 0, 'canvas_y' => 0],
        ], [], 10, self::TENANT);
        self::assertSame(['certificate' => ['title' => ['en' => 'Certificate of supplier approval'], 'subject' => 'supplier', 'signatures' => [['label' => ['en' => 'Buyer'], 'name' => 'Awss Haddad']]]], $valid['steps'][1]['rule_config']);

        $formId = $this->form($this->clerkThenFinalise(null, [], $valid['steps'][1]['rule_config']), null);
        $this->approve($formId, ['supplier' => 'Example Mill']);

        $payload = $this->render->flowCalls[0];
        self::assertSame(1, $payload['coverPages']);
        $cover = [];
        foreach ($payload['content'] as $block) {
            if ($block['type'] === 'pageBreak') {
                break;
            }
            $cover[$block['type']][] = $block;
        }
        self::assertSame('Certificate of supplier approval', $cover['heading'][0]['text']);
        self::assertSame('Example Mill', $cover['heading'][1]['text'], 'the subject is the answer the stage names');
        self::assertArrayHasKey('qr', $cover['decisionBlock'][0], 'the workspace prints QR codes');
        $approval = $cover['approvals'][0]['rows'][0];
        self::assertSame(['Clerk check', 'Clerk Rana', 'Approved'], [$approval['role'], $approval['name'], $approval['word']]);
        $events = $this->pdo->query("SELECT occurred_at FROM document_route_events WHERE verdict = 'approved' ORDER BY id DESC LIMIT 1");
        self::assertNotFalse($events);
        $at = (string) $events->fetchColumn();
        $amman = (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Amman'));
        self::assertSame($amman->format('j M Y, H:i'), $approval['at'], 'in the workspace’s time');
        foreach (array_slice($payload['content'], (int) array_search('pageBreak', array_column($payload['content'], 'type'), true) + 1) as $block) {
            if ($block['type'] === 'approvals') {
                self::assertSame($amman->format('j M Y, H:i'), $block['rows'][0]['at'], 'the printout’s approvals too');
            }
        }
        self::assertSame(2, $payload['header']['fromPage'], 'the printout heads its pages as before');
    }

    /** WHIT-2345: what is issued starts no earlier than the approval, and what was answered stays as it was. */
    public function testAStartThatHadPassedPrintsAsTheDayOfTheApprovalAndTheAnswerStays(): void
    {
        $certificate = ['certificate' => ['valid_months' => 12, 'dates' => ['start' => 'from', 'end' => 'until']]];
        $formId = $this->form($this->clerkThenFinalise(null, [], $certificate), null);
        foreach (['from' => 'Starts', 'until' => 'Ends'] as $key => $label) {
            $this->fields->create(self::TENANT, $formId, $key, 'date', ['en' => $label], null, false, [], [], null, null, null);
        }

        $id = $this->approve($formId, ['supplier' => 'Example Mill', 'from' => '2020-02-03', 'until' => '2020-05-06']);

        $printed = (string) json_encode($this->render->flowCalls[0]['content']);
        self::assertStringContainsString('Starts', $printed);
        self::assertStringNotContainsString('Feb 2020', $printed);
        self::assertStringNotContainsString('May 2020', $printed);
        self::assertStringContainsString(gmdate('j M Y'), $printed);
        $stored = $this->pdo->query("SELECT data FROM form_submissions WHERE id = {$id}");
        self::assertNotFalse($stored);
        $data = json_decode((string) $stored->fetchColumn(), true);
        self::assertSame(['2020-02-03', '2020-05-06'], [$data['from'], $data['until']]);

        // The history says so, and staff read both days beside the certificate.
        $route = (int) $this->routeOf($id)['id'];
        $dates = (new \Whity\Core\Document\RouteTemplate\RouteCertificateRepository($this->pdo))->datesSet(self::TENANT, $id, $route);
        self::assertNotNull($dates);
        self::assertSame(['wrote' => '2020-02-03', 'printed' => gmdate('Y-m-d')], $dates['start']);
        self::assertSame('2020-05-06', $dates['end']['wrote'] ?? null);
        $actors = $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'forms.certificate_dates_set' AND target_id = {$id} AND actor_user_id IS NULL");
        self::assertNotFalse($actors);
        self::assertSame(1, (int) $actors->fetchColumn(), 'Whity did it, not the person who approved');

        $later = $this->approve($formId, ['supplier' => 'Example Mill', 'from' => '2090-02-03', 'until' => '2091-05-06']);
        self::assertNull((new \Whity\Core\Document\RouteTemplate\RouteCertificateRepository($this->pdo))->datesSet(self::TENANT, $later, (int) $this->routeOf($later)['id']));
    }

    public function testASupervisorTheOfficeNamesAtPreCheckIsLeftOutOfTheCommittee(): void
    {
        // WHIT-1028: a public form cannot ask the applicant to pick people, so
        // the supervisor is an office question the coordinator answers at
        // pre-check. The committee, reached after that, leaves them out.
        $cell = static fn (array ...$runs): array => $runs;
        $text = static fn (string $t): array => ['type' => 'text', 'text' => $t];
        $id = $this->editor->sourceRepo->create(self::TENANT, [
            'kind' => 'template',
            'title' => 'Approval certificate',
            'lang' => 'en',
            'default_view' => 'page',
            'blocks' => [[
                'id' => 't1',
                'type' => 'table',
                'headerRow' => true,
                'rows' => [
                    [$cell($text('Member')), $cell($text('Approved'))],
                    [$cell($this->editor->field('route.step.2.approvals.*.name')), $cell($this->editor->field('route.step.2.approvals.*.mark'))],
                ],
            ]],
            'scope' => 'tenant',
            'created_by' => self::APPLICANT,
        ]);
        $this->editor->publish(self::TENANT, $id, self::APPLICANT);

        $design = $this->routeTemplates->create(self::TENANT, 'Ethics review with pre-check', null, null);
        $this->routeTemplates->replaceGraph($design, self::TENANT, [
            [
                'position' => 1,
                'rule_kind' => 'explicit',
                'rule_config' => ['profile_ids' => [self::CLERK]],
                'label' => 'Pre-check',
                'decision' => true,
                'decision_quorum' => null,
                'satisfied_by' => 'act',
                // Merge map A3: the office names the supervisor at pre-check.
                'inputs' => [['key' => 'supervisor', 'label' => 'Supervisor', 'type' => 'person', 'required' => false]],
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
            [
                'position' => 2,
                'rule_kind' => 'explicit',
                'rule_config' => ['profile_ids' => [self::MEMBER, self::SUPERVISOR]],
                'label' => 'Ethics committee',
                'decision' => true,
                'decision_quorum' => 'all',
                'satisfied_by' => 'act',
                'exclude_named_in' => ['supervisor', 'co_supervisor'],
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
            [
                'position' => 3,
                'rule_kind' => RouteStepKind::FINALISE_RULE,
                'rule_config' => [],
                'label' => 'Certificate',
                'decision' => false,
                'decision_quorum' => null,
                'satisfied_by' => 'act',
                'allow_send_back' => false,
                'kind' => RouteStepKind::FINALISE,
                'final_template_id' => null,
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
        ], []);

        $formId = $this->form($design, $id);
        $submission = $this->send($formId, ['supplier' => 'Example Mill']);
        $route = $this->routeOf((int) $submission['id']);

        // The coordinator records the supervisor at pre-check, then passes it on.
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED, values: ['supervisor' => (string) self::SUPERVISOR]);

        $route = $this->routeOf((int) $submission['id']);
        self::assertNull($this->open((int) $route['id'], self::SUPERVISOR), 'the supervisor the office named is not asked');
        self::assertNotNull($this->open((int) $route['id'], self::MEMBER));

        $decided = $this->router->act(self::TENANT, self::MEMBER, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('approved', $decided['decided'], 'all who were asked approved; the supervisor does not count');

        $table = null;
        foreach ($this->render->flowCalls[0]['content'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'table') {
                $table = $block;
            }
        }
        self::assertNotNull($table);
        self::assertSame([['Awss Haddad', 'Approved ' . gmdate('Y-m-d')]], $table['rows'], 'the supervisor is not on the certificate');
    }

    public function testATemplateMadeFromTheFormIssuesACorrectDocumentFromARealSubmission(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), null);
        $form = $this->forms->find(self::TENANT, $formId);
        self::assertNotNull($form);
        $id = $this->editor->sourceRepo->create(self::TENANT, [
            'kind' => 'template',
            'title' => 'Supplier request',
            'lang' => 'en',
            'default_view' => 'page',
            'record_type' => 'form.supplier_request',
            'blocks' => FormTemplateDraft::blocks($form, $this->fields->listForForm(self::TENANT, $formId), 'en'),
            'scope' => 'tenant',
            'created_by' => self::APPLICANT,
        ]);
        $this->editor->publish(self::TENANT, $id, self::APPLICANT);
        $this->forms->update(self::TENANT, $formId, ['final_template_id' => $id]);

        $submissionId = $this->approve($formId, ['supplier' => 'Example Mill']);

        $fresh = $this->submissions->find(self::TENANT, $submissionId);
        self::assertNotNull($fresh);
        self::assertIsInt($fresh['document_id']);
        $printed = (string) json_encode($this->render->flowCalls[0], JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Supplier request', $printed);
        self::assertStringContainsString('Example Mill', $printed, 'the answer is on the page');
        self::assertStringContainsString(substr((string) $fresh['submitted_at'], 0, 10), $printed, 'and so is when it was sent');
    }

    public function testWithTheRenderServiceDownTheRouteCompletesTheStepWaitsAndTheJobMakesItLater(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $submission = $this->send($formId, ['supplier' => 'Example Mill']);
        $route = $this->routeOf((int) $submission['id']);

        $this->render->throwOnRender = true;
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        $fresh = $this->submissions->find(self::TENANT, (int) $submission['id']);
        self::assertNotNull($fresh);
        self::assertSame('completed', $fresh['state'], 'the approval stands');
        $finalisation = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertNotNull($finalisation);
        self::assertSame(RouteFinalisationRepository::WAITING, $finalisation['status']);
        self::assertSame(RouteFinaliser::REASON_RENDER_UNAVAILABLE, $finalisation['reason']);
        self::assertSame(['status' => 'waiting', 'can_open' => false, 'to_applicant' => true], $this->progress->forSubmission(self::TENANT, $fresh, self::APPLICANT)['final_document']);
        // WHIT-1613: a form that keeps its document says so while it is being made, so nobody is promised it.
        $this->forms->update(self::TENANT, (int) $fresh['form_id'], ['final_document_to_applicant' => false]);
        self::assertSame(['status' => 'waiting', 'can_open' => false, 'to_applicant' => false], $this->progress->forSubmission(self::TENANT, $fresh, self::APPLICANT)['final_document']);
        $this->forms->update(self::TENANT, (int) $fresh['form_id'], ['final_document_to_applicant' => true]);
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM jobs WHERE name = '" . FinaliseRouteJob::NAME . "' AND idempotency_key NOT LIKE '%:watch-%'"), 'a retry is queued');
        self::assertCount(1, $this->numbered, 'the number is announced as soon as it is handed out, PDF or not');
        self::assertSame('SUP-001', $this->numbered[0]['number']);

        $job = new FinaliseRouteJob(fn (): RouteFinaliser => $this->finaliser);

        // Still down: the job fails, so the queue tries again later.
        try {
            $job->handle(['route_id' => (int) $route['id']]);
            self::fail('a job that made nothing must fail so it is retried');
        } catch (\RuntimeException) {
        }

        // Back up: the job makes it, on the document the first attempt raised.
        $this->render->throwOnRender = false;
        self::assertSame(['outcome' => RouteFinaliser::DONE], $job->handle(['route_id' => (int) $route['id']]));
        $done = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertNotNull($done);
        self::assertSame(RouteFinalisationRepository::DONE, $done['status']);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM documents'), 'one document, however many attempts');
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM document_artifacts'));
        $document = $this->documents->findById((int) $done['document_id'], self::TENANT);
        self::assertSame('SUP-001', $document['number'] ?? null, 'one number, however many attempts');

        // Done is done: running it again changes nothing.
        self::assertSame(['outcome' => RouteFinaliser::DONE], $job->handle(['route_id' => (int) $route['id']]));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM document_artifacts'));
    }

    /**
     * WHIT-1072: the render service is down when the route reaches its final
     * document, so the first attempt makes nothing; the worker's retry makes
     * it. The person who sent the form gets the decision exactly once, from
     * the retry, with the final document's PDF attached.
     */
    public function testTheDecisionEmailGoesOnceWhenOnlyTheWorkersRetryMakesTheFinalDocument(): void
    {
        $this->pdo->exec(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES (' . self::APPLICANT . ", 'applicant@example.test', true, true, CURRENT_TIMESTAMP)"
        );
        /** @var list<\Whity\Core\Mail\OutgoingEmail> $mails */
        $mails = [];
        $mailer = new class (function (\Whity\Core\Mail\OutgoingEmail $e) use (&$mails): void {
            $mails[] = $e;
        }) implements \Whity\Core\Mail\Mailer, \Whity\Core\Mail\ThreadedMailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->sink)(new \Whity\Core\Mail\OutgoingEmail($toEmail, $subject, $textBody, $htmlBody));
            }

            public function sendThreaded(\Whity\Core\Mail\OutgoingEmail $email): void
            {
                ($this->sink)($email);
            }
        };
        // As both processes wire it: the request's and the worker's listener,
        // each with its own sender, sharing one store.
        $store = new \Whity\Core\Store\DatabaseSharedStore($this->pdo);
        foreach ([0, 1] as $process) {
            (new \Whity\Core\Form\FormDecisionEmail(
                $this->pdo,
                new \Whity\Core\Identity\ProfileEmailRepository($this->pdo),
                new \Whity\Core\Mail\BrandedEmailSender($mailer, new \Whity\Core\Mail\EmailLayout(), $this->settings),
                $this->settings,
                'https://app.example.test',
                $process === 0 ? $this->store : fn (): DocumentArtifactStore => $this->store,
                $store,
            ))->subscribe($this->hooks);
        }

        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $submission = $this->send($formId, ['supplier' => 'Example Mill']);
        $route = $this->routeOf((int) $submission['id']);

        $this->render->throwOnRender = true;
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertCount(0, $mails, 'the route completed, but its final document is still to come');

        $job = new FinaliseRouteJob(fn (): RouteFinaliser => $this->finaliser);
        $this->render->throwOnRender = false;
        self::assertSame(['outcome' => RouteFinaliser::DONE], $job->handle(['route_id' => (int) $route['id']]));

        self::assertCount(1, $mails, 'two listeners, one email');
        $mail = $mails[0];
        self::assertSame('applicant@example.test', $mail->to);
        self::assertStringStartsWith('Approved: ', $mail->subject);
        self::assertCount(1, $mail->attachments, 'the final document, attached');
        self::assertSame('approval.pdf', $mail->attachments[0]->filename);
        $done = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertNotNull($done);
        $artifact = $this->artifacts->findLatestForDocument((int) $done['document_id'], self::TENANT);
        self::assertNotNull($artifact);
        self::assertLessThanOrEqual(1_048_576, (int) $artifact['byte_size']);
        self::assertSame($this->store->get((string) $artifact['storage_key']), $mail->attachments[0]->content);

        // Running the job again, or the event arriving again, sends nothing more.
        $job->handle(['route_id' => (int) $route['id']]);
        $this->hooks->dispatch(Events::DOCUMENT_FINALISED, [
            'tenant_id' => self::TENANT, 'document_id' => (int) $done['document_id'], 'artifact_id' => (int) $artifact['id'],
            'route_id' => (int) $route['id'], 'subject_type' => FormSubmissionRouteSubject::TYPE, 'subject_id' => (int) $submission['id'],
        ]);
        self::assertCount(1, $mails);
    }

    /**
     * WHIT-1625: the render service never answers, so the final document
     * fails for good once the attempts run out. The person who sent the form
     * still gets the decision, once, with no file and a line saying the letter
     * follows; the people who may manage forms are told, once; and when a later
     * try makes the document, it follows once.
     */
    public function testAFinalDocumentThatFailsForGoodStillSendsTheDecisionAndTellsStaff(): void
    {
        $this->decisionMails();
        $staff = $this->formManager(self::SUPERVISOR);

        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $submission = $this->send($formId, ['supplier' => 'Example Mill']);
        $route = $this->routeOf((int) $submission['id']);
        $routeId = (int) $route['id'];

        $this->render->throwOnRender = true;
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $job = new FinaliseRouteJob(fn (): RouteFinaliser => $this->finaliser);
        for ($i = 2; $i < RouteFinaliser::MAX_ATTEMPTS; $i++) {
            self::assertSame(RouteFinaliser::WAITING, $this->finaliser->finalise(self::TENANT, $routeId));
        }
        self::assertCount(0, $this->mails, 'still waiting: nothing yet');
        self::assertSame(0, $this->notices($staff));

        self::assertSame(['outcome' => RouteFinaliser::FAILED], $job->handle(['route_id' => $routeId]), 'the last attempt gives up');
        self::assertSame(RouteFinaliser::REASON_GAVE_UP, $this->finalisations->findForRoute(self::TENANT, $routeId)['reason'] ?? null);

        self::assertCount(1, $this->mails, 'the decision, once');
        $mail = $this->mails[0];
        self::assertSame('applicant@example.test', $mail->to);
        self::assertStringStartsWith('Approved: ', $mail->subject);
        self::assertCount(0, $mail->attachments, 'no document to attach');
        self::assertStringContainsString('Your approval letter will follow; staff have been told.', $mail->textBody);
        self::assertSame(1, $this->notices($staff), 'the form manager, once');
        self::assertSame(0, $this->notices(self::APPLICANT), 'the applicant gets the email, not the staff notice');
        self::assertSame(0, $this->notices(self::CLERK), 'the clerk may not manage forms');

        // The job running again, or the event arriving again, changes nothing.
        self::assertSame(['outcome' => RouteFinaliser::FAILED], $job->handle(['route_id' => $routeId]));
        $this->hooks->dispatch(RouteFinaliser::FINALISE_FAILED, [
            'tenant_id' => self::TENANT, 'route_id' => $routeId, 'subject_type' => FormSubmissionRouteSubject::TYPE,
            'subject_id' => (int) $submission['id'], 'reason' => RouteFinaliser::REASON_GAVE_UP, 'document_id' => null,
        ]);
        self::assertCount(1, $this->mails, 'no second decision');

        // Somebody tries again once the render service is back: the document follows, once.
        $this->render->throwOnRender = false;
        self::assertTrue($this->finaliser->retry(self::TENANT, $routeId));
        self::assertSame(['outcome' => RouteFinaliser::DONE], $job->handle(['route_id' => $routeId]));
        self::assertCount(2, $this->mails, 'the document that was owed');
        $ready = $this->mails[1];
        self::assertStringStartsWith('Your document is ready: ', $ready->subject);
        self::assertCount(1, $ready->attachments);
        self::assertSame('approval.pdf', $ready->attachments[0]->filename);

        $job->handle(['route_id' => $routeId]);
        $done = $this->finalisations->findForRoute(self::TENANT, $routeId);
        self::assertNotNull($done);
        $this->hooks->dispatch(Events::DOCUMENT_FINALISED, [
            'tenant_id' => self::TENANT, 'document_id' => (int) $done['document_id'], 'artifact_id' => (int) $done['artifact_id'],
            'route_id' => $routeId, 'subject_type' => FormSubmissionRouteSubject::TYPE, 'subject_id' => (int) $submission['id'],
        ]);
        self::assertCount(2, $this->mails, 'and only once');
    }

    /**
     * A render refused at once (a cover that runs over) is the same case. A
     * form that keeps its final document from applicants sends the plain
     * decision, promises nothing, and sends nothing when a retry makes it.
     */
    public function testAFormThatKeepsItsDocumentFromApplicantsPromisesNoLetter(): void
    {
        $this->decisionMails();
        $staff = $this->formManager(self::SUPERVISOR);
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $this->pdo->exec('UPDATE forms SET final_document_to_applicant = false WHERE id = ' . $formId);
        $submission = $this->send($formId, ['supplier' => 'Example Mill']);
        $route = $this->routeOf((int) $submission['id']);
        $routeId = (int) $route['id'];

        $this->settings->setTenant(self::TENANT, SettingsRegistry::DOCUMENTS_PERSIST_ENABLED, 'false');
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame(RouteFinaliser::REASON_PDFS_OFF, $this->finalisations->findForRoute(self::TENANT, $routeId)['reason'] ?? null);

        self::assertCount(1, $this->mails);
        self::assertStringStartsWith('Approved: ', $this->mails[0]->subject);
        self::assertStringNotContainsString('will follow', $this->mails[0]->textBody);
        self::assertSame(1, $this->notices($staff));

        $this->settings->setTenant(self::TENANT, SettingsRegistry::DOCUMENTS_PERSIST_ENABLED, 'true');
        self::assertTrue($this->finaliser->retry(self::TENANT, $routeId));
        self::assertSame(['outcome' => RouteFinaliser::DONE], (new FinaliseRouteJob(fn (): RouteFinaliser => $this->finaliser))->handle(['route_id' => $routeId]));
        self::assertCount(1, $this->mails, 'nothing of theirs was owed');
    }

    /** The applicant's address, and both processes' decision listeners on one store, as deployed. */
    private function decisionMails(): void
    {
        $this->pdo->exec(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES (' . self::APPLICANT . ", 'applicant@example.test', true, true, CURRENT_TIMESTAMP)"
        );
        $sink = function (\Whity\Core\Mail\OutgoingEmail $email): void {
            $this->mails[] = $email;
        };
        $mailer = new class ($sink) implements \Whity\Core\Mail\Mailer, \Whity\Core\Mail\ThreadedMailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->sink)(new \Whity\Core\Mail\OutgoingEmail($toEmail, $subject, $textBody, $htmlBody));
            }

            public function sendThreaded(\Whity\Core\Mail\OutgoingEmail $email): void
            {
                ($this->sink)($email);
            }
        };
        $store = new \Whity\Core\Store\DatabaseSharedStore($this->pdo);
        foreach ([0, 1] as $process) {
            (new \Whity\Core\Form\FormDecisionEmail(
                $this->pdo,
                new \Whity\Core\Identity\ProfileEmailRepository($this->pdo),
                new \Whity\Core\Mail\BrandedEmailSender($mailer, new \Whity\Core\Mail\EmailLayout(), $this->settings),
                $this->settings,
                'https://app.example.test',
                $this->store,
                $store,
            ))->subscribe($this->hooks);
        }
    }

    /** Gives a member a role that may manage forms, and the staff notice listener. */
    private function formManager(int $profileId): int
    {
        $now = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? "datetime('now')" : 'NOW()';
        $this->pdo->exec("INSERT INTO permissions (name, description, created_at) VALUES ('forms:manage', '', {$now}) ON CONFLICT (name) DO NOTHING");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (101, 'forms desk', '', 1, {$now})");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT 101, id FROM permissions WHERE name = 'forms:manage'");
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM role_permissions WHERE role_id = 101'), 'the grant exists');
        $this->pdo->exec('UPDATE memberships SET role_id = 101 WHERE profile_id = ' . $profileId);
        RoleChecker::clearCache();

        (new \Whity\Core\Document\Routing\FinalDocumentFailedNotice(
            $this->pdo,
            new \Whity\Core\Notification\NotificationDispatcher(
                new \Whity\Core\Notification\NotificationRepository($this->pdo),
                \Whity\Core\Notification\CoreTransports::make(),
                new QueueService(new JobRepository($this->pdo)),
            ),
            new \Whity\Core\Mail\WorkspaceRecipients(
                $this->pdo,
                new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), new PermissionRegistry()),
            ),
        ))->subscribe($this->hooks);

        return $profileId;
    }

    private function notices(int $profileId): int
    {
        return $this->scalar(
            "SELECT COUNT(*) FROM notifications WHERE tenant_id = 1 AND type = '"
            . \Whity\Core\Document\Routing\FinalDocumentFailedNotice::TYPE . "' AND recipient_profile_id = " . $profileId
        );
    }

    public function testFinaliseIsRefusedWhenNotLastTwiceOrWithoutARenderService(): void
    {
        $document = $this->plainDocument();
        $clerk = ['rule_kind' => RoutingRuleRegistry::KIND_EXPLICIT, 'rule_config' => ['profile_ids' => [self::CLERK]]];
        $finalise = ['kind' => RouteStepKind::FINALISE, 'final_template_id' => $this->letter];

        $this->assertRefused('must be the last step', fn () => $this->router->issue(self::TENANT, self::APPLICANT, ['id' => $document], 'Letter', [$finalise, $clerk]));
        $this->assertRefused('only one final document step', fn () => $this->router->issue(self::TENANT, self::APPLICANT, ['id' => $document], 'Letter', [$clerk, $finalise, $finalise]));

        $this->render->configured = false;
        $this->assertRefused('PDFs can\'t be made on this install', fn () => $this->router->issue(self::TENANT, self::APPLICANT, ['id' => $document], 'Letter', [$clerk, $finalise]));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM document_routes'), 'nothing was written');

        // The designer refuses the same three.
        $graph = new RouteTemplateGraph($this->rules, fn (int $tenantId): bool => $this->finaliser->isAvailable($tenantId));
        $stage = static fn (int $position, array $more = []): array => $more + ['position' => $position, 'canvas_x' => 0, 'canvas_y' => 0];
        $clerkStage = static fn (int $position): array => $stage($position, ['rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [self::CLERK]]]);
        $finaliseStage = static fn (int $position): array => $stage($position, ['kind' => 'finalise']);

        $this->assertDesignRefused('PDFs can\'t be made on this install', fn () => $graph->validate([$clerkStage(1), $finaliseStage(2)], [], 10, self::TENANT));
        $this->render->configured = true;
        $this->assertDesignRefused('must be the last stage', fn () => $graph->validate([$finaliseStage(1), $clerkStage(2)], [], 10, self::TENANT));
        $this->assertDesignRefused('only one final document stage', fn () => $graph->validate([$clerkStage(1), $finaliseStage(2), $finaliseStage(3)], [], 10, self::TENANT));

        // And round-trips a good one, template and all.
        $valid = $graph->validate([$clerkStage(1), $stage(2, ['kind' => 'finalise', 'final_template_id' => $this->letter, 'label' => 'Approval letter'])], [], 10, self::TENANT);
        $templateId = $this->routeTemplates->create(self::TENANT, 'Letters', null, null);
        $this->routeTemplates->replaceGraph($templateId, self::TENANT, $valid['steps'], $valid['edges']);
        $stored = $this->routeTemplates->stepsFor($templateId, self::TENANT);
        self::assertSame(RouteStepKind::FINALISE, $stored[1]['kind']);
        self::assertSame($this->letter, $stored[1]['final_template_id']);
        self::assertNull($stored[0]['kind']);
    }

    /**
     * Design 3.4 (P1): staff open a response as it would print, and the theme's
     * Form printouts tab previews unsaved options; neither stores anything.
     */
    public function testTheResponseAndThemePreviewsRenderWithoutStoringAnything(): void
    {
        $printouts = new \Whity\Core\Form\Print\FormPrintoutService(
            $this->pdo,
            new \Whity\Core\Document\Print\SourceDocumentPrinter(new \Whity\Core\Document\Fields\DocumentFieldRegistry(), new \Whity\Core\Document\Embed\DocumentEmbedRegistry(), $this->settings),
            null,
            $this->settings,
        );
        $api = new \Whity\Api\FormPrintoutsApiHandler($this->pdo, $printouts, new FlowDocumentRenderer($this->settings, $this->render), null, static fn (): bool => true);

            $none = $api->themePreview(new \Whity\Core\Request('POST', '/x', [], '{}'));
            self::assertSame(404, $none->getStatusCode(), 'nothing to preview yet');

            $formId = $this->form($this->clerkThenFinalise(null), null);
            $submission = $this->send($formId, ['supplier' => 'Example Mill']);
            $documents = $this->scalar('SELECT COUNT(*) FROM documents');

            $response = $api->submission(new \Whity\Core\Request('GET', '/x?lang=ar'), ['id' => (string) $submission['id']]);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/pdf', array_change_key_case($response->getHeaders())['content-type'] ?? null);
            $payload = $this->render->flowCalls[count($this->render->flowCalls) - 1];
            self::assertSame('rtl', $payload['direction']);
            $types = array_column($payload['content'], 'type');
            self::assertContains('decisionLine', $types, 'waiting for a decision, on top');
            self::assertNotContains('decisionBlock', $types, 'no full block before a decision');

            $preview = $api->themePreview(new \Whity\Core\Request('POST', '/x', [], (string) json_encode(['form' => ['sectionStyle' => 'tab']])));
            self::assertSame(200, $preview->getStatusCode());
            $payload = $this->render->flowCalls[count($this->render->flowCalls) - 1];
            $sections = array_values(array_filter($payload['content'], static fn (array $b): bool => $b['type'] === 'formSection'));
            self::assertTrue($sections === [] || $sections[0]['style'] === 'tab', 'the unsaved option is used');

            $bad = $api->themePreview(new \Whity\Core\Request('POST', '/x', [], (string) json_encode(['form' => ['sectionStyle' => 'G']])));
            self::assertSame(422, $bad->getStatusCode());
            self::assertSame(404, $api->submission(new \Whity\Core\Request('GET', '/x'), ['id' => '999999'])->getStatusCode());
            self::assertSame($documents, $this->scalar('SELECT COUNT(*) FROM documents'), 'previews make no documents');

            // #2243: the preview prints a real response, so styling documents
            // alone (no forms:read) is not enough, with or without an id.
            $calls = count($this->render->flowCalls);
            $themesOnly = new \Whity\Api\FormPrintoutsApiHandler($this->pdo, $printouts, new FlowDocumentRenderer($this->settings, $this->render), null, static fn (): bool => false);
            foreach (['{}', (string) json_encode(['submissionId' => (int) $submission['id']])] as $body) {
                $refused = $themesOnly->themePreview(new \Whity\Core\Request('POST', '/x', [], $body));
                self::assertSame(403, $refused->getStatusCode());
            }
            $unwired = new \Whity\Api\FormPrintoutsApiHandler($this->pdo, $printouts, new FlowDocumentRenderer($this->settings, $this->render));
            self::assertSame(403, $unwired->themePreview(new \Whity\Core\Request('POST', '/x', [], '{}'))->getStatusCode(), 'an unwired check refuses');
            self::assertSame($calls, count($this->render->flowCalls), 'a refused preview renders nothing');
    }

    /**
     * WHIT-1708: a printout like the paper form shows every stage's own
     * questions, empty until somebody answers them, and its QR code opens the
     * response, which asks for a sign-in.
     */
    public function testAPaperPrintoutShowsTheStagesAndLinksToTheResponse(): void
    {
        $printouts = new \Whity\Core\Form\Print\FormPrintoutService(
            $this->pdo,
            new \Whity\Core\Document\Print\SourceDocumentPrinter(new \Whity\Core\Document\Fields\DocumentFieldRegistry(), new \Whity\Core\Document\Embed\DocumentEmbedRegistry(), $this->settings),
            null,
            $this->settings,
            'https://app.example/forms/responses/',
        );
        $formId = $this->form($this->clerkThenFinalise(null, [
            ['key' => 'meeting_no', 'label' => 'Committee meeting number'],
            ['key' => 'outcome', 'label' => 'Outcome', 'type' => 'choice', 'options' => [['value' => 'yes', 'label' => 'Accepted'], ['value' => 'no', 'label' => 'Refused']]],
        ]), null);
        $submission = $this->send($formId, ['supplier' => 'Northwind Trading']);

        $payload = $printouts->payload(self::TENANT, (int) $submission['id'], ['lang' => 'en', 'theme' => ['form' => ['questions' => 'paper', 'header' => 'official', 'footer' => ['qrEveryPage' => true]]]]);
        self::assertNotNull($payload);
        self::assertSame('https://app.example/forms/responses/' . $submission['id'], $payload['footer']['qr']['value']);
        $cells = array_merge(...array_map(static fn (array $b): array => $b['cells'] ?? [], $payload['content']));
        $texts = array_column($cells, 'text');
        self::assertContains('Clerk check', $texts);
        self::assertContains('Committee meeting number', $texts);
        $options = array_merge(...array_column($cells, 'options'));
        self::assertSame(['Accepted' => false, 'Refused' => false], array_column($options, 'chosen', 'text'));
    }

    public function testTheTemplateDefaultsToTheFormSettingAndIsRequiredSomewhere(): void
    {
        $other = $this->editor->published(self::TENANT, self::APPLICANT, 'Other letter', [
            $this->editor->para('Other: ', $this->editor->field('submission.supplier')),
        ]);

        // The stage names none: the form's setting is used.
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'A'])['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame($this->letter, $this->finalisations->findForRoute(self::TENANT, (int) $route['id'])['template_id'] ?? null);

        // The stage names one: it wins over the form's.
        $formId = $this->form($this->clerkThenFinalise($other), $this->letter, 'second');
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'B'])['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame($other, $this->finalisations->findForRoute(self::TENANT, (int) $route['id'])['template_id'] ?? null);
        self::assertContains('Other: B', EditorTemplateFixture::texts($this->render->flowCalls[1]));

        // Neither names one: since design 3.4 the response prints in the
        // automatic layout (FP.1), so the route starts.
        $formId = $this->form($this->clerkThenFinalise(null), null, 'third');
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'C'])['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertNull($this->finalisations->findForRoute(self::TENANT, (int) $route['id'])['template_id'] ?? null);
    }

    public function testAFormSubmissionsFinalDocumentFiresTheIssueEvents(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $submission = $this->send($formId, ['supplier' => 'Example Mill']);
        self::assertSame([], $this->firedOf(Events::DOCUMENT_ISSUED), 'nothing is issued at submit');

        $route = $this->routeOf((int) $submission['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        $fresh = $this->submissions->find(self::TENANT, (int) $submission['id']);
        self::assertNotNull($fresh);
        $documentId = $fresh['document_id'];
        self::assertIsInt($documentId);

        self::assertCount(1, $this->firedOf(Events::DOCUMENT_ISSUING), 'a listener can refuse it');
        self::assertSame('route', $this->firedOf(Events::DOCUMENT_ISSUING)[0]['origin']);
        $issued = $this->firedOf(Events::DOCUMENT_ISSUED);
        self::assertCount(1, $issued);
        self::assertSame($documentId, $issued[0]['id']);
        self::assertSame('route', $issued[0]['origin']);

        $finalised = $this->firedOf(Events::DOCUMENT_FINALISED);
        self::assertCount(1, $finalised);
        self::assertSame($documentId, $finalised[0]['id']);
        self::assertSame((int) $route['id'], $finalised[0]['route_id']);
        self::assertSame('form_submission', $finalised[0]['subject_type']);
        self::assertSame((int) $submission['id'], $finalised[0]['subject_id']);

        $completed = $this->firedOf(Events::ROUTE_COMPLETED);
        self::assertCount(1, $completed);
        self::assertSame(RouteVerdict::APPROVED, $completed[0]['outcome']);
    }

    public function testADocumentThatAlreadyExistsIsNotIssuedAgainByItsFinaliseStep(): void
    {
        $source = $this->editor->sourceRepo->findById($this->letter, self::TENANT);
        self::assertNotNull($source);
        $version = $this->editor->issuing->published(self::TENANT, $source);
        self::assertNotNull($version);
        $issued = $this->editor->issuing->issue(
            new IssueRequest($source, $version, ['submission.supplier' => 'Example Oven'], 'Oven letter', render: false),
            new ActingAs(self::TENANT, self::APPLICANT, static fn (string $p): bool => true),
        );
        $documentId = (int) $issued['document']['id'];
        self::assertCount(1, $this->firedOf(Events::DOCUMENT_ISSUED));

        $route = $this->router->issue(self::TENANT, self::APPLICANT, ['id' => $documentId], 'Oven letter', [
            ['rule_kind' => RoutingRuleRegistry::KIND_EXPLICIT, 'rule_config' => ['profile_ids' => [self::CLERK]], 'decision' => true],
            ['kind' => RouteStepKind::FINALISE],
        ])['route'];
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        self::assertCount(1, $this->firedOf(Events::DOCUMENT_ISSUED), 'still only its own issue');
        self::assertCount(1, $this->firedOf(Events::DOCUMENT_FINALISED));
        self::assertSame($documentId, $this->firedOf(Events::DOCUMENT_FINALISED)[0]['id']);
    }

    public function testADocumentRouteWithAFinaliseStepUsesTheExistingDocument(): void
    {
        $source = $this->editor->sourceRepo->findById($this->letter, self::TENANT);
        self::assertNotNull($source);
        $version = $this->editor->issuing->published(self::TENANT, $source);
        self::assertNotNull($version);
        $issued = $this->editor->issuing->issue(
            new IssueRequest($source, $version, ['submission.supplier' => 'Example Oven'], 'Oven letter', render: false),
            new ActingAs(self::TENANT, self::APPLICANT, static fn (string $p): bool => true),
        );
        $documentId = (int) $issued['document']['id'];

        $route = $this->router->issue(self::TENANT, self::APPLICANT, ['id' => $documentId], 'Oven letter', [
            ['rule_kind' => RoutingRuleRegistry::KIND_EXPLICIT, 'rule_config' => ['profile_ids' => [self::CLERK]], 'decision' => true],
            ['kind' => RouteStepKind::FINALISE],
        ])['route'];
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM documents'), 'no second document');
        $finalisation = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertNotNull($finalisation);
        self::assertSame(RouteFinalisationRepository::DONE, $finalisation['status']);
        self::assertSame($documentId, $finalisation['document_id']);
        self::assertSame($this->letter, $finalisation['template_id'], 'the document\'s own template');
        self::assertCount(1, $this->artifacts->listForDocument($documentId, self::TENANT));
        $texts = EditorTemplateFixture::texts($this->render->flowCalls[0]);
        self::assertContains('Supplier: Example Oven', $texts, 'printed with the values it was issued with');
        self::assertContains('Number: SUP-001', $texts);
    }

    /** WHIT-2118: one branch reached the final document, another waits for somebody without access, and the sender takes it back. */
    public function testARouteTakenBackUnfinishedNeverMakesItsFinalDocument(): void
    {
        $source = $this->editor->sourceRepo->findById($this->letter, self::TENANT);
        self::assertNotNull($source);
        $version = $this->editor->issuing->published(self::TENANT, $source);
        self::assertNotNull($version);
        $issued = $this->editor->issuing->issue(
            new IssueRequest($source, $version, ['submission.supplier' => 'Example Oven'], 'Oven letter', render: false),
            new ActingAs(self::TENANT, self::APPLICANT, static fn (string $p): bool => true),
        );
        $named = static fn (int ...$who): array => ['rule_kind' => RoutingRuleRegistry::KIND_EXPLICIT, 'rule_config' => ['profile_ids' => $who]];
        $route = $this->router->issue(self::TENANT, self::APPLICANT, ['id' => (int) $issued['document']['id']], 'Oven letter', [
            $named(self::CLERK, self::MEMBER),
            $named(self::CLERK) + ['decision' => true],
            ['kind' => RouteStepKind::FINALISE],
        ])['route'];
        $id = (int) $route['id'];
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::FORWARDED, null);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame(RouteFinalisationRepository::WAITING, $this->finalisations->findForRoute(self::TENANT, $id)['status'] ?? null);

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::MEMBER);
        $this->router->act(self::TENANT, self::APPLICANT, $route, RouteAction::TAKEN_BACK, null);
        $said = fn (): array => array_intersect_key($this->finalisations->findForRoute(self::TENANT, $id), ['status' => 1, 'reason' => 1]);
        self::assertSame(['status' => RouteFinalisationRepository::FAILED, 'reason' => RouteFinaliser::REASON_WITHDRAWN], $said());
        self::assertFalse($this->finaliser->retry(self::TENANT, $id), 'Nor by asking for another try.');
        // Even one that was put back to waiting some other way.
        $this->finalisations->reopen(self::TENANT, $id);
        self::assertSame(RouteFinaliser::FAILED, $this->finaliser->finalise(self::TENANT, $id));
        self::assertSame(['status' => RouteFinalisationRepository::FAILED, 'reason' => RouteFinaliser::REASON_WITHDRAWN], $said());
        self::assertSame([], $this->render->flowCalls);
    }

    /** The final document is issued by the workspace, so who may use its template is asked when it is chosen. */
    public function testAHandMadeRouteOnlyTakesAFinalTemplateItsSenderCanOpen(): void
    {
        $documentId = $this->plainDocument();
        $restricted = $this->editor->published(self::TENANT, self::CLERK, 'Certificate');
        $this->pdo->exec("UPDATE document_sources SET required_permission = 'documents:publish' WHERE id = {$restricted}");
        $roles = new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), new PermissionRegistry());
        $resources = new ResourceRoleAssignmentRepository($this->pdo, new ResourceTypeRegistry());
        $api = new DocumentRoutingApiHandler(
            $this->documents,
            $this->routes,
            new RouteStepRepository($this->pdo),
            $this->events,
            $this->recipients,
            new RouteEdgeRepository($this->pdo),
            $this->router,
            $this->rules,
            new DocumentVisibilityPolicy($this->recipients, $resources),
            $roles,
            $this->routeTemplates,
            new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter())),
            null,
            new DocumentSourcesApiHandler($this->editor->sourceRepo, new DocumentAccessPolicy(), $roles, new OuReachResolver($this->pdo, $resources)),
        );
        $send = function (int $templateId) use ($api, $documentId): int {
            $request = new Request('POST', '/x', [], (string) json_encode(['steps' => [
                ['rule_kind' => RoutingRuleRegistry::KIND_EXPLICIT, 'rule_config' => ['profile_ids' => [self::CLERK]], 'decision' => true],
                ['kind' => RouteStepKind::FINALISE, 'final_template_id' => $templateId],
            ]]));
            $request->user = (object) ['profile_id' => self::APPLICANT];

            return $api->create($request, ['id' => (string) $documentId])->getStatusCode();
        };

        self::assertSame(422, $send($restricted));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM document_routes'));
        self::assertSame(201, $send($this->letter), 'one they can open');
        $this->pdo->exec("UPDATE documents SET document_source_id = {$restricted} WHERE id = {$documentId}");
        self::assertSame(201, $send($restricted), "the document's own");
    }

    public function testARejectedSubmissionMakesNoFinalDocument(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'Example Mill'])['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, 'Not a supplier we use.', RouteVerdict::REJECTED);

        self::assertNull($this->finalisations->findForRoute(self::TENANT, (int) $route['id']));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM documents'));
        self::assertSame([], $this->render->flowCalls);
    }


    public function testAFinaliseReachedInsideACallersTransactionThatRollsBackLeavesNothing(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'Example Mill'])['id']);
        $jobsBefore = $this->scalar('SELECT COUNT(*) FROM jobs');

        $this->pdo->beginTransaction();
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame([], $this->render->flowCalls, 'nothing is rendered before the caller commits');
        self::assertSame([], $this->numbered, 'nothing is announced before the caller commits');
        $this->pdo->rollBack();

        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM documents'));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM document_artifacts'));
        self::assertNull($this->finalisations->findForRoute(self::TENANT, (int) $route['id']));
        self::assertSame($jobsBefore, $this->scalar('SELECT COUNT(*) FROM jobs'), 'the deferred request rolled back too');

        // Committed, the same act queues the request inside the transaction, and
        // the caller makes it after its commit.
        $this->pdo->beginTransaction();
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $this->pdo->commit();
        self::assertSame($jobsBefore + 1, $this->scalar('SELECT COUNT(*) FROM jobs'));
        $this->router->finalisePending(self::TENANT, (int) $route['id']);
        self::assertSame(RouteFinalisationRepository::DONE, $this->finalisations->findForRoute(self::TENANT, (int) $route['id'])['status'] ?? null);
    }

    public function testWhatARetryCannotMendFailsAtOnceAndAPersonCanTryAgain(): void
    {
        // PDFs turned off for the workspace after the route started.
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'A'])['id']);
        $this->settings->setTenant(self::TENANT, SettingsRegistry::DOCUMENTS_PERSIST_ENABLED, 'false');
        self::assertFalse($this->finaliser->isAvailable(self::TENANT), 'no PDFs stored, no final documents');
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $row = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertSame(RouteFinalisationRepository::FAILED, $row['status'] ?? null);
        self::assertSame(RouteFinaliser::REASON_PDFS_OFF, $row['reason'] ?? null);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM documents'), 'no document without its PDF');

        // Turned back on, somebody tries again: it goes to the queue, which makes it.
        $this->settings->setTenant(self::TENANT, SettingsRegistry::DOCUMENTS_PERSIST_ENABLED, 'true');
        self::assertTrue($this->finaliser->retry(self::TENANT, (int) $route['id']));
        self::assertSame(RouteFinalisationRepository::WAITING, $this->finalisations->findForRoute(self::TENANT, (int) $route['id'])['status'] ?? null);
        $job = new FinaliseRouteJob(fn (): RouteFinaliser => $this->finaliser);
        self::assertSame(['outcome' => RouteFinaliser::DONE], $job->handle(['route_id' => (int) $route['id']]));
        self::assertFalse($this->finaliser->retry(self::TENANT, (int) $route['id']), 'nothing to try again once made');

        // A plugin refusing the document is not something a retry changes.
        $this->editor->hooks->listen(Events::DOCUMENT_ISSUING, static function (array $event): array {
            throw new HookVetoException('Not today.');
        });
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter, 'second');
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'B'])['id']);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $row = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertSame(RouteFinalisationRepository::FAILED, $row['status'] ?? null);
        self::assertSame(RouteFinaliser::REASON_REFUSED_BY_PLUGIN, $row['reason'] ?? null);
    }

    public function testWaitingEndsAfterTheLastAttemptAndEachRetryGetsItsOwnJob(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'A'])['id']);
        $this->render->throwOnRender = true;
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        for ($i = 2; $i < RouteFinaliser::MAX_ATTEMPTS; $i++) {
            self::assertSame(RouteFinaliser::WAITING, $this->finaliser->finalise(self::TENANT, (int) $route['id']));
        }
        self::assertSame(RouteFinaliser::MAX_ATTEMPTS - 1, $this->scalar("SELECT COUNT(*) FROM jobs WHERE name = '" . FinaliseRouteJob::NAME . "' AND idempotency_key NOT LIKE '%:watch-%'"), 'a dead job never swallows the next retry');

        self::assertSame(RouteFinaliser::FAILED, $this->finaliser->finalise(self::TENANT, (int) $route['id']));
        $row = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertSame(RouteFinaliser::REASON_GAVE_UP, $row['reason'] ?? null);
    }

    /**
     * WHIT-2033: the process that makes the document is gone in the middle, at
     * each place it can be. The queue goes on later, and there is one document,
     * one number and one PDF.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cutOffPlaces')]
    public function testCutOffAnywhereItIsStillMadeOnce(string $place): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'Example Mill'])['id']);
        $routeId = (int) $route['id'];

        $cut = false;
        $here = static function (array $event = []) use (&$cut): array {
            if (!$cut) {
                $cut = true;
                \Fiber::suspend();
            }

            return $event;
        };
        match ($place) {
            'render' => $this->render->onFlow = static function () use ($here): void {
                $here();
            },
            Events::DOCUMENT_NUMBERED, Events::DOCUMENT_FINALISED => $this->hooks->listen($place, $here),
            default => $this->editor->hooks->listen($place, $here),
        };
        $fiber = new \Fiber(fn () => $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED));
        $fiber->start();
        self::assertTrue($fiber->isSuspended(), 'cut off at ' . $place);
        unset($fiber);
        gc_collect_cycles();
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        self::assertTrue($this->finaliser->wasCutOff(self::TENANT, $routeId));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM jobs WHERE idempotency_key LIKE 'route-finalise:{$routeId}:watch-%'"), 'the queue looks after it');
        $job = new FinaliseRouteJob(fn (): RouteFinaliser => $this->finaliser);
        try {
            $job->handle(['route_id' => $routeId, 'watch' => true]);
            self::fail('the first may still be at it');
        } catch (\RuntimeException) {
        }
        $this->pdo->exec("UPDATE route_finalisations SET attempt_started_at = '2026-12-25 20:00:00'");
        self::assertSame(['outcome' => RouteFinaliser::DONE], $job->handle(['route_id' => $routeId, 'watch' => true]));

        $row = $this->finalisations->findForRoute(self::TENANT, $routeId);
        self::assertSame([RouteFinalisationRepository::DONE, false, false], [$row['status'] ?? null, $row['tell_owed'] ?? null, $row['number_owed'] ?? null]);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM documents'));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM document_artifacts'));
        self::assertSame($this->scalar('SELECT id FROM document_artifacts'), $row['artifact_id'] ?? null);
        self::assertSame('SUP-001', $this->documents->findById((int) ($row['document_id'] ?? 0), self::TENANT)['number'] ?? null);
        self::assertCount($place === Events::DOCUMENT_NUMBERED ? 2 : 1, $this->numbered, 'the number is announced, again when nobody can know');
        self::assertCount($place === Events::DOCUMENT_FINALISED ? 2 : 1, $this->firedOf(Events::DOCUMENT_FINALISED));

        self::assertSame(['outcome' => 'looked'], $job->handle(['route_id' => $routeId, 'watch' => true]), 'and then nothing is left to do');
        self::assertCount($place === Events::DOCUMENT_FINALISED ? 2 : 1, $this->firedOf(Events::DOCUMENT_FINALISED));
    }

    /** A request whose transaction failed can't let go itself: what ends every request and job does. */
    public function testTheStepIsFreeAfterARequestThatFailedInItsTransaction(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Two connections need PostgreSQL.');
        }
        $db = \Whity\Database\Database::withFactory(fn (): PDO => $this->secondConnection($this->pdo));
        $request = new RouteFinalisationRepository($db->getPdo());
        $db->getPdo()->beginTransaction();
        self::assertTrue($request->hold(7));
        foreach ([fn () => $db->getPdo()->exec('SELECT no_such_column'), fn () => $request->letGo(7)] as $fails) {
            try {
                $fails();
                self::fail('The transaction has failed.');
            } catch (\PDOException) {
            }
        }
        self::assertFalse($this->finalisations->hold(7), 'still held');

        $db->resetSessionState();
        self::assertTrue($this->finalisations->hold(7));
        $still = $db->getPdo()->prepare('SELECT 1');
        $still->execute();
        self::assertSame('1', (string) $still->fetchColumn(), 'the same connection goes on');
        $this->finalisations->letGo(7);
        $db->disconnect();
    }

    /**
     * WHIT-2033: a PDF that takes longer than the few minutes after which the
     * queue looks. The first try is alive, so nothing else begins.
     */
    public function testTheLookAfterWaitsForASlowPdf(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Two connections need PostgreSQL.');
        }
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'Example Mill'])['id']);
        $routeId = (int) $route['id'];
        $job = new FinaliseRouteJob(fn (): RouteFinaliser => $this->finaliser);
        $elsewhere = new RouteFinalisationRepository($this->secondConnection($this->pdo));

        // A real try holds the step while its PDF is made, and lets go after it.
        $id = 0;
        $free = null;
        $this->render->onFlow = function () use ($elsewhere, $routeId, &$id, &$free): void {
            $id = (int) ($this->finalisations->findForRoute(self::TENANT, $routeId)['id'] ?? 0);
            $free = $elsewhere->hold($id);
            throw new \RuntimeException('Gone.');
        };
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertFalse($free, 'held while the PDF is made');
        self::assertTrue($elsewhere->hold($id), 'and free after it');

        // Now the other process is the first try, begun long ago and still busy.
        $this->render->onFlow = null;
        $calls = count($this->render->flowCalls);
        $this->pdo->exec("UPDATE route_finalisations SET attempt_started_at = '2026-12-25 20:00:00'");
        $before = $this->finalisations->findForRoute(self::TENANT, $routeId);
        self::assertTrue($this->finaliser->wasCutOff(self::TENANT, $routeId), 'it looks cut off');
        self::assertSame(RouteFinaliser::BUSY, $this->finaliser->finalise(self::TENANT, $routeId, false));
        try {
            $job->handle(['route_id' => $routeId, 'watch' => true]);
            self::fail('the first is still at it');
        } catch (\RuntimeException) {
        }
        self::assertCount($calls, $this->render->flowCalls);
        self::assertSame($before, $this->finalisations->findForRoute(self::TENANT, $routeId), 'nothing is taken from it');

        // It is gone: the database lets go, and the queue makes the document.
        unset($elsewhere);
        gc_collect_cycles();
        $outcome = null;
        for ($i = 0; $i < 50 && $outcome === null; $i++) {
            try {
                $outcome = $job->handle(['route_id' => $routeId, 'watch' => true]);
            } catch (\RuntimeException) {
                usleep(100_000);
            }
        }
        self::assertSame(['outcome' => RouteFinaliser::DONE], $outcome);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM document_artifacts'));
    }

    /** @return array<string, array{string}> */
    public static function cutOffPlaces(): array
    {
        return [
            'before the document' => [Events::DOCUMENT_ISSUING],
            'with a document, not yet on the response' => [Events::DOCUMENT_ISSUED],
            'with a number nobody heard of' => [Events::DOCUMENT_NUMBERED],
            'while the PDF is made' => ['render'],
            'with the PDF stored' => [Events::DOCUMENT_RENDERED],
            'done, and nobody was told' => [Events::DOCUMENT_FINALISED],
        ];
    }

    public function testAFailureNobodyWasToldOfIsToldLater(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'A'])['id']);
        $this->render->rejectWith = 'No.';
        $told = 0;
        $this->hooks->listen(RouteFinaliser::FINALISE_FAILED, static function (array $event) use (&$told): array {
            if (++$told === 1) {
                \Fiber::suspend();
            }

            return $event;
        });
        $fiber = new \Fiber(fn () => $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED));
        $fiber->start();
        unset($fiber);
        gc_collect_cycles();
        $this->pdo->exec("UPDATE route_finalisations SET attempt_started_at = '2026-12-25 20:00:00'");
        $outcomes = [];
        foreach ([1, 2] as $_) {
            $outcomes[] = $this->finaliser->finalise(self::TENANT, (int) $route['id'], false);
        }
        self::assertSame([RouteFinaliser::FAILED, RouteFinaliser::FAILED], $outcomes);
        self::assertSame(2, $told);
    }

    public function testReachingTwiceAtOnceAndAnOvertakenAttemptAreHarmless(): void
    {
        $formId = $this->form($this->clerkThenFinalise(null), $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'A'])['id']);
        $routeId = (int) $route['id'];
        $stepId = $this->scalar("SELECT id FROM document_route_steps WHERE route_id = {$routeId} AND kind = 'finalise'");

        $this->finalisations->reach(self::TENANT, $routeId, $stepId, FormSubmissionRouteSubject::TYPE, 1, null, 1, 'a');
        $this->finalisations->reach(self::TENANT, $routeId, $stepId, FormSubmissionRouteSubject::TYPE, 1, null, 2, 'b');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM route_finalisations WHERE route_id = {$routeId}"));
        $row = $this->finalisations->findForRoute(self::TENANT, $routeId);
        self::assertNotNull($row);
        self::assertSame('b', $row['content_hash']);

        $first = $this->finalisations->claim(self::TENANT, $row['id']);
        self::assertNotNull($first);
        $meanwhile = $this->finalisations->claim(self::TENANT, $row['id']);
        self::assertNull($meanwhile, 'one attempt at a time');
        // The claim goes stale and a second attempt takes over.
        $this->pdo->exec("UPDATE route_finalisations SET attempt_started_at = '2000-01-01 00:00:00' WHERE id = " . $row['id']);
        $second = $this->finalisations->claim(self::TENANT, $row['id']);
        self::assertNotNull($second);
        $artifact = $this->seedArtifact();
        self::assertFalse($this->finalisations->made(self::TENANT, $row['id'], $first, $artifact[0], $artifact[1]), 'nor is its PDF kept');
        self::assertFalse($this->finalisations->complete(self::TENANT, $row['id'], $first, $artifact[0], $artifact[1]), 'the overtaken attempt finishes nothing');
        $this->finalisations->release(self::TENANT, $row['id'], $first, 'error', null);
        self::assertSame(RouteFinalisationRepository::WAITING, $this->finalisations->findForRoute(self::TENANT, $routeId)['status'] ?? null);
        self::assertTrue($this->finalisations->complete(self::TENANT, $row['id'], $second, $artifact[0], $artifact[1]));
    }

    public function testADocumentRoutePrintsTheApprovedTemplateVersionAndStillPrintsItsNumberWhenFinalisingFails(): void
    {
        $issue = function (string $supplier): int {
            $source = $this->editor->sourceRepo->findById($this->letter, self::TENANT);
            self::assertNotNull($source);
            $version = $this->editor->issuing->published(self::TENANT, $source);
            self::assertNotNull($version);

            return (int) $this->editor->issuing->issue(
                new IssueRequest($source, $version, ['submission.supplier' => $supplier], 'Oven letter', render: false),
                new ActingAs(self::TENANT, self::APPLICANT, static fn (string $p): bool => true),
            )['document']['id'];
        };
        $documentId = $issue('Example Oven');

        // The template moves on after the document was issued.
        $this->editor->redraft(self::TENANT, $this->letter, ['blocks' => [
            $this->editor->para('Changed wording: ', $this->editor->field('submission.supplier')),
            $this->editor->para('Number: ', $this->editor->field('issued_document.number')),
        ]], self::APPLICANT);
        $this->editor->publish(self::TENANT, $this->letter, self::APPLICANT);

        $route = $this->router->issue(self::TENANT, self::APPLICANT, ['id' => $documentId], 'Oven letter', [
            ['rule_kind' => RoutingRuleRegistry::KIND_EXPLICIT, 'rule_config' => ['profile_ids' => [self::CLERK]], 'decision' => true],
            ['kind' => RouteStepKind::FINALISE],
        ])['route'];
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        $texts = EditorTemplateFixture::texts($this->render->flowCalls[0]);
        self::assertContains('Supplier: Example Oven', $texts, 'the version it was approved with');

        // A second document whose final stage names a template deleted since:
        // the stage fails, and the number is still printed on the document's own.
        $documentId = $issue('Example Mill');
        $other = $this->editor->published(self::TENANT, self::APPLICANT, 'Other letter');
        $route = $this->router->issue(self::TENANT, self::APPLICANT, ['id' => $documentId], 'Mill letter', [
            ['rule_kind' => RoutingRuleRegistry::KIND_EXPLICIT, 'rule_config' => ['profile_ids' => [self::CLERK]], 'decision' => true],
            ['kind' => RouteStepKind::FINALISE, 'final_template_id' => $other],
        ])['route'];
        $this->editor->sourceRepo->delete($other, self::TENANT);
        $calls = count($this->render->flowCalls);
        $this->router->act(self::TENANT, self::CLERK, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        $row = $this->finalisations->findForRoute(self::TENANT, (int) $route['id']);
        self::assertSame(RouteFinaliser::REASON_TEMPLATE_MISSING, $row['reason'] ?? null);
        self::assertCount($calls + 1, $this->render->flowCalls, 'the reprint the finalise step owed');
        self::assertContains('Number: SUP-002', EditorTemplateFixture::texts($this->render->flowCalls[$calls]));
        self::assertCount(1, $this->artifacts->listForDocument($documentId, self::TENANT));
    }

    public function testTheSenderReadsTheFinalDocumentOnlyWhenTheFormAllowsItEvenAsAReviewer(): void
    {
        // The applicant is also the stage's reviewer.
        $templateId = $this->routeTemplates->create(self::TENANT, 'Self check', null, null);
        $this->routeTemplates->replaceGraph($templateId, self::TENANT, [
            ['position' => 1, 'rule_kind' => 'explicit', 'rule_config' => ['profile_ids' => [self::APPLICANT]], 'label' => null,
             'decision' => true, 'decision_quorum' => null, 'satisfied_by' => 'act', 'canvas_x' => 0, 'canvas_y' => 0],
            ['position' => 2, 'rule_kind' => RouteStepKind::FINALISE_RULE, 'rule_config' => [], 'label' => null,
             'decision' => false, 'decision_quorum' => null, 'satisfied_by' => 'act', 'allow_send_back' => false,
             'kind' => RouteStepKind::FINALISE, 'final_template_id' => null, 'canvas_x' => 0, 'canvas_y' => 0],
        ], []);
        $formId = $this->form($templateId, $this->letter);
        $route = $this->routeOf((int) $this->send($formId, ['supplier' => 'A'])['id']);
        $this->router->act(self::TENANT, self::APPLICANT, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        $api = $this->routesApi();
        $request = new Request('GET', '/api/v1/routes/' . $route['id'] . '/final-document', [], '');
        $request->user = (object) ['profile_id' => self::APPLICANT];
        self::assertSame(200, $api->finalDocument($request, ['routeId' => (string) $route['id']])->getStatusCode());

        $this->forms->update(self::TENANT, $formId, ['final_document_to_applicant' => false]);
        self::assertSame(404, $api->finalDocument($request, ['routeId' => (string) $route['id']])->getStatusCode());
    }

    // -- helpers --------------------------------------------------------------

    private function routesApi(): RoutesApiHandler
    {
        $subjects = new RouteSubjectRegistry();
        $subjects->register(new DocumentRouteSubject($this->pdo));
        $subjects->register(new FormSubmissionRouteSubject($this->pdo));
        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(false);

        return new RoutesApiHandler(
            $this->pdo,
            $this->routes,
            new RouteStepRepository($this->pdo),
            $this->events,
            $this->recipients,
            new RouteEdgeRepository($this->pdo),
            $this->router,
            $subjects,
            new RouteSubjectVersionRepository($this->pdo),
            $this->documents,
            (new \ReflectionClass(DocumentVisibilityPolicy::class))->newInstanceWithoutConstructor(),
            $roles,
            null,
            $this->finalisations,
            new RouteFinalDocumentFile($this->finalisations, $this->artifacts, $this->store),
            $this->finaliser,
        );
    }

    /** @return array{0: int, 1: int} A document and an artifact on it. */
    private function seedArtifact(): array
    {
        $documentId = $this->plainDocument();
        $artifact = $this->artifacts->create(self::TENANT, [
            'document_id' => $documentId,
            'storage_key' => 'tenants/1/documents/x.pdf',
            'content_type' => 'application/pdf',
            'byte_size' => 1,
            'checksum_sha256' => str_repeat('a', 64),
            'rendered_by' => null,
        ]);

        return [$documentId, $artifact];
    }

    private function assertRefused(string $needle, \Closure $call): void
    {
        try {
            $call();
            self::fail("expected a refusal containing '{$needle}'");
        } catch (RoutingRejectedException $e) {
            self::assertStringContainsString($needle, $e->clientMessage);
        }
    }

    private function assertDesignRefused(string $needle, \Closure $call): void
    {
        try {
            $call();
            self::fail("expected a design refusal containing '{$needle}'");
        } catch (RouteTemplateRejectedException $e) {
            self::assertStringContainsString($needle, $e->clientMessage);
        }
    }

    /**
     * Stage 1: the clerk decides. Stage 2: the final document, with this template or none.
     *
     * @param list<array<string, mixed>> $clerkInputs
     * @param array<string, mixed> $finaliseConfig the final document stage's rule_config
     */
    private function clerkThenFinalise(?int $templateId, array $clerkInputs = [], array $finaliseConfig = []): int
    {
        $id = $this->routeTemplates->create(self::TENANT, 'Supplier approval ' . bin2hex(random_bytes(3)), null, null);
        $this->routeTemplates->replaceGraph($id, self::TENANT, [
            [
                'position' => 1,
                'rule_kind' => 'explicit',
                'rule_config' => ['profile_ids' => [self::CLERK]],
                'label' => 'Clerk check',
                'decision' => true,
                'decision_quorum' => null,
                'satisfied_by' => 'act',
                'inputs' => $clerkInputs,
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
            [
                'position' => 2,
                'rule_kind' => RouteStepKind::FINALISE_RULE,
                'rule_config' => $finaliseConfig,
                'label' => 'Approval letter',
                'decision' => false,
                'decision_quorum' => null,
                'satisfied_by' => 'act',
                'allow_send_back' => false,
                'kind' => RouteStepKind::FINALISE,
                'final_template_id' => $templateId,
                'canvas_x' => 0,
                'canvas_y' => 0,
            ],
        ], []);

        return $id;
    }

    private function form(int $routeTemplateId, ?int $finalTemplateId, string $key = 'supplier_request'): int
    {
        $id = $this->forms->create(self::TENANT, $key, ['en' => 'Supplier request'], null, $routeTemplateId, null);
        $this->fields->create(self::TENANT, $id, 'supplier', 'text', ['en' => 'Supplier'], null, true, [], [], null, null, null);
        $this->forms->update(self::TENANT, $id, ['final_template_id' => $finalTemplateId]);
        $this->forms->transition(self::TENANT, $id, 'draft', 'published');

        return $id;
    }

    /**
     * @param array<string, mixed> $answers
     * @return array<string, mixed>
     */
    private function send(int $formId, array $answers): array
    {
        $form = $this->forms->find(self::TENANT, $formId);
        self::assertNotNull($form);
        $fields = $this->fields->listForForm(self::TENANT, $formId);

        return $this->issuer->submit(self::TENANT, self::APPLICANT, $form, $fields, $answers)['submission'];
    }

    /**
     * Send the form and have the clerk approve it, which makes the final document.
     *
     * @param array<string, mixed> $answers
     */
    private function approve(int $formId, array $answers): int
    {
        $submission = $this->send($formId, $answers);
        $this->router->act(self::TENANT, self::CLERK, $this->routeOf((int) $submission['id']), RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        return (int) $submission['id'];
    }

    /** @return array<string, mixed> */
    private function routeOf(int $submissionId): array
    {
        $routes = $this->routes->listForSubject(FormSubmissionRouteSubject::TYPE, $submissionId, self::TENANT);
        self::assertCount(1, $routes);

        return $routes[0];
    }

    private function plainDocument(): int
    {
        $now = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? "datetime('now')" : 'NOW()';
        $this->pdo->exec(
            'INSERT INTO documents (tenant_id, document_template_id, template_name, title, origin_ou_id, created_by, created_at)
             VALUES (1, NULL, ' . $this->pdo->quote('Letter') . ', ' . $this->pdo->quote('Letter') . ', 20, ' . self::APPLICANT . ', ' . $now . ')'
        );

        return (int) $this->pdo->lastInsertId();
    }

    private function scalar(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make();
        $quote = static fn (string $v): string => $pdo->quote($v);
        $now = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? "datetime('now')" : 'NOW()';

        $pdo->exec('INSERT INTO tenants (id, name) VALUES (1, ' . $quote('Example Bakery') . ') ON CONFLICT DO NOTHING');
        $pdo->exec(
            'INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, created_at) VALUES
                (20, 1, NULL, ' . $quote('Kitchen') . ', ' . $quote('kitchen') . ', ' . $now . ')'
        );
        $pdo->exec(
            'INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
                (100, ' . $quote('member') . ', ' . $quote('') . ', 1, ' . $now . ')'
        );
        foreach ([[self::APPLICANT, 'Applicant Huda'], [self::CLERK, 'Clerk Rana'], [self::MEMBER, 'Awss Haddad'], [self::SUPERVISOR, 'Ahmad Khalil']] as [$id, $name]) {
            $pdo->exec(
                'INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled,
                                       two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES (' . $id . ', ' . $quote($name) . ', ' . $quote('x') . ', false, 0, 0, ' . $now . ', ' . $now . ')'
            );
            $pdo->exec(
                "INSERT INTO memberships (id, profile_id, tenant_id, role_id, ou_id, is_primary, status, created_at) VALUES
                    (" . (1000 + $id) . ", {$id}, 1, 100, 20, true, 'active', {$now})"
            );
        }

        return $pdo;
    }

    private function recordOn(HookManager $hooks, string ...$events): void
    {
        foreach ($events as $event) {
            $hooks->listen($event, function (array $payload) use ($event): array {
                $this->fired[] = [$event, $payload];

                return $payload;
            });
        }
    }

    /**
     * @phpstan-impure
     * @return list<array<string, mixed>>
     */
    private function firedOf(string $event): array
    {
        return array_values(array_map(
            static fn (array $f): array => $f[1],
            array_filter($this->fired, static fn (array $f): bool => $f[0] === $event)
        ));
    }

    /** @return array<string, mixed>|null */
    private function open(int $routeId, int $profileId): ?array
    {
        return $this->recipients->findOpenForProfile(self::TENANT, $routeId, $profileId);
    }
}
