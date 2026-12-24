<?php

declare(strict_types=1);

namespace Whity\Database\Seeders;

use PDO;
use RuntimeException;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Document\Routing\DocumentRouteSubject;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RoleBelowActorRuleResolver;
use Whity\Core\Document\Routing\RoleRuleResolver;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteFinaliser;
use Whity\Core\Document\Routing\RouteFinaliseService;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Document\RouteTemplate\RouteTemplateGraph;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantProvisioner;
use Whity\Database\InitialPassword;

/**
 * A made-up workspace for trying easy review (WHIT-1868): three invented
 * people, one form whose route ends with a certificate signed by hand, and two
 * applications waiting for the coordinator.
 *
 * It makes its own workspace and touches no other. Running it again keeps the
 * workspace, its people and what they did, and sends two new applications.
 * Nothing is emailed from here. The three addresses are under example.com,
 * which belongs to nobody.
 */
final class ReviewDemoSeeder
{
    public const TENANT_NAME = 'Example Research Office (try-out)';
    public const TENANT_SLUG = 'review-demo';
    public const PASSWORD_ENV_VAR = 'REVIEW_DEMO_PASSWORD';

    public const APPLICANT = 'applicant@review.example.com';
    public const COORDINATOR = 'coordinator@review.example.com';
    public const HEAD = 'head@review.example.com';

    private const ROLES = ['applicant' => 'Researcher', 'coordinator' => 'Coordinator', 'head' => 'Committee head'];

    /** Address => name and role. The head is also the person asked for an opinion. */
    private const PEOPLE = [
        self::APPLICANT => ['Sara Nabil', 'applicant'],
        self::COORDINATOR => ['Omar Zaki', 'coordinator'],
        self::HEAD => ['Huda Karim', 'head'],
    ];

    private const FORM_KEY = 'research_application';

    /** @param \Closure(int): bool $canPrint Whether this workspace's certificate can be made. */
    public function __construct(private readonly PDO $db, private readonly \Closure $canPrint)
    {
    }

    /** @return list<string> What there is now, to print. */
    public function seed(): array
    {
        $found = $this->id('SELECT id FROM tenants WHERE slug = :slug', [':slug' => self::TENANT_SLUG]);
        // Asked before anything is written, so a refusal leaves nothing half made.
        if (!($this->canPrint)($found ?? 0)) {
            throw new RuntimeException('The certificate can\'t be made here yet. Start the document renderer (docker compose --profile render up -d), then run this again.');
        }
        $tenantId = $found ?? $this->workspace();
        $this->send($tenantId, $this->form($tenantId));

        $lines = [$found === null ? 'Review try-out: the workspace "' . self::TENANT_NAME . '" is ready.' : 'Review try-out: two new applications were sent. The passwords are as before.'];
        foreach (self::PEOPLE as $email => [$name, $role]) {
            $lines[] = "  {$name}, " . strtolower(self::ROLES[$role]) . ": {$email}";
        }

        return $lines;
    }

    /** The workspace and its people, all of it or none. */
    private function workspace(): int
    {
        $password = InitialPassword::resolvePlaintext(self::PASSWORD_ENV_VAR, 'the three people of the review try-out');
        $this->db->beginTransaction();
        try {
            $tenantId = $this->people($password);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $tenantId;
    }

    private function people(string $password): int
    {
        $tenantId = TenantProvisioner::withCoreSteps($this->db)->create(self::TENANT_NAME, self::TENANT_SLUG);
        $roles = [];
        foreach (self::ROLES as $key => $name) {
            $this->db->prepare('INSERT INTO roles (name, description, tenant_id, created_at) VALUES (:name, :description, :tenant_id, NOW())')
                ->execute([':name' => $name, ':description' => 'Made for trying easy review.', ':tenant_id' => $tenantId]);
            $roles[$key] = $this->role($tenantId, $key);
        }
        // The head may also open the route and the form, to see the switch.
        foreach ([CorePermissions::ROUTE_TEMPLATES_READ, CorePermissions::ROUTE_TEMPLATES_WRITE, CorePermissions::FORMS_READ, CorePermissions::FORMS_MANAGE, CorePermissions::ROLES_READ] as $permission) {
            $this->db->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT :role_id, id, NOW() FROM permissions WHERE name = :name')
                ->execute([':role_id' => $roles['head'], ':name' => $permission]);
        }
        $hash = password_hash($password, PASSWORD_BCRYPT);
        $profiles = new ProfileProvisioner($this->db);
        foreach (self::PEOPLE as $email => [$name, $role]) {
            $this->db->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (:profile_id, :tenant_id, :role_id, 'active', NOW())")
                ->execute([':profile_id' => $profiles->findOrCreate($email, $hash, $name), ':tenant_id' => $tenantId, ':role_id' => $roles[$role]]);
        }

        return $tenantId;
    }

    private function role(int $tenantId, string $key): int
    {
        return $this->id('SELECT id FROM roles WHERE tenant_id = :tenant_id AND name = :name', [':tenant_id' => $tenantId, ':name' => self::ROLES[$key]])
            ?? throw new RuntimeException('A role of the try-out is gone. Delete the try-out workspace and run this again.');
    }

    private function route(int $tenantId): int
    {
        [$coordinator, $head] = [$this->role($tenantId, 'coordinator'), $this->role($tenantId, 'head')];
        // Through the editor's own check, so it is a route the editor can save.
        $graph = (new RouteTemplateGraph($this->rules(), $this->canPrint))->validate([
            ['position' => 1, 'rule_kind' => 'role', 'rule_config' => ['role_id' => $coordinator], 'label' => 'Coordination',
                'opinion_role_id' => $head, 'opinion_days' => 7, 'first_act_closes' => true],
            ['position' => 2, 'rule_kind' => 'role', 'rule_config' => ['role_id' => $head], 'label' => 'Final decision', 'decision' => true, 'allow_send_back' => false],
            ['position' => 3, 'kind' => 'finalise', 'label' => 'Certificate',
                'rule_config' => ['certificate' => ['signatures' => [['label' => ['en' => 'Head of the committee', 'ar' => 'رئاسة اللجنة'], 'name' => self::PEOPLE[self::HEAD][0]]]]]],
        ], [], 10, $tenantId);
        $templates = new RouteTemplateRepository($this->db);
        $id = (int) ($templates->findByName('Research review', $tenantId)['id'] ?? 0)
            ?: $templates->create($tenantId, 'Research review', 'A coordinator reads it and asks for an opinion, then the head decides.', null);
        $templates->replaceGraph($id, $tenantId, $graph['steps'], $graph['edges']);
        $templates->update($id, $tenantId, 'Research review', 'A coordinator reads it and asks for an opinion, then the head decides.', true, true);

        return $id;
    }

    private function makeForm(int $tenantId, int $routeId): int
    {
        $forms = new FormRepository($this->db);
        $id = $forms->create($tenantId, self::FORM_KEY, ['en' => 'Research application', 'ar' => 'طلب بحث'], null, $routeId, null);
        $forms->update($tenantId, $id, ['sections' => [
            ['key' => 'project', 'title' => ['en' => 'About the project', 'ar' => 'عن المشروع']],
            ['key' => 'people', 'title' => ['en' => 'The people taking part', 'ar' => 'المشاركون']],
        ]]);
        $fields = new FormFieldRepository($this->db);
        foreach ([
            ['project_title', 'text', ['en' => 'Title of the project', 'ar' => 'عنوان المشروع'], 'project'],
            ['aim', 'textarea', ['en' => 'What do you want to find out?', 'ar' => 'ما الذي تريد معرفته؟'], 'project'],
            ['dates', 'text', ['en' => 'When does it start and end?', 'ar' => 'متى يبدأ ومتى ينتهي؟'], 'project'],
            ['who', 'textarea', ['en' => 'Who takes part, and how do you find them?', 'ar' => 'من يشارك، وكيف تصل إليهم؟'], 'people'],
            ['risks', 'textarea', ['en' => 'Can it harm or upset anybody?', 'ar' => 'هل يمكن أن يضر أحدًا أو يزعجه؟'], 'people'],
        ] as [$key, $type, $label, $section]) {
            $fields->create($tenantId, $id, $key, $type, $label, null, true, [], [], null, $section, null);
        }
        $forms->transition($tenantId, $id, 'draft', 'published');
        $forms->setOpenToMembers($tenantId, $id, true, null);

        return $id;
    }

    /** @return array<string, mixed> */
    private function form(int $tenantId): array
    {
        $id = $this->id('SELECT id FROM forms WHERE tenant_id = :tenant_id AND form_key = :form_key', [':tenant_id' => $tenantId, ':form_key' => self::FORM_KEY])
            ?? $this->makeForm($tenantId, $this->route($tenantId));

        return (new FormRepository($this->db))->find($tenantId, $id) ?? throw new RuntimeException('The try-out form could not be read.');
    }

    /** @param array<string, mixed> $form */
    private function send(int $tenantId, array $form): void
    {
        $applicant = $this->id(
            "SELECT m.profile_id FROM memberships m JOIN roles r ON r.id = m.role_id AND r.tenant_id = m.tenant_id
              WHERE m.tenant_id = :tenant_id AND r.name = :name AND m.status = 'active'",
            [':tenant_id' => $tenantId, ':name' => self::ROLES['applicant']]
        ) ?? throw new RuntimeException('The person who applies has left the try-out workspace.');
        $templates = new RouteTemplateRepository($this->db);
        $routes = new RouteRepository($this->db);
        $recipients = new RouteRecipientRepository($this->db);
        $subjects = new RouteSubjectRegistry();
        $subjects->register(new DocumentRouteSubject($this->db));
        $subjects->register(new FormSubmissionRouteSubject($this->db));
        $router = new DocumentRouter(
            $this->db,
            $routes,
            new RouteStepRepository($this->db),
            new RouteEventRepository($this->db),
            $recipients,
            new RouteEdgeRepository($this->db),
            $this->rules(),
            new SettingsService(new GlobalSettingsRepository($this->db), new TenantSettingsRepository($this->db)),
            // No hooks: sending these tells nobody anything.
            null,
            $subjects,
            new RouteSubjectVersionRepository($this->db),
            $this->finaliser(),
        );
        $issuer = new SubmissionIssuer($this->db, new FormSubmissionRepository($this->db), $templates, $router, new FormUploadRepository($this->db), $routes, $recipients);
        $questions = (new FormFieldRepository($this->db))->listForForm($tenantId, (int) $form['id']);
        foreach (self::applications() as $answers) {
            $issuer->submit($tenantId, $applicant, $form, $questions, $answers);
        }
    }

    /** @return list<array<string, string>> */
    private static function applications(): array
    {
        return [
            [
                'project_title' => 'Evenings and concentration in first-year students',
                'aim' => 'Whether screens in the evening change how well students concentrate the next morning.',
                'dates' => 'From 1 February to 30 May 2027.',
                'who' => 'Sixty first-year students. A notice in the library asks who would like to join.',
                'risks' => 'No. They write down their evening and answer ten questions. They can stop at any time.',
            ],
            [
                'project_title' => 'القراءة بصوت عالٍ مع كبار السن',
                'aim' => 'هل تحسّن القراءة المشتركة مزاج كبار السن وذاكرتهم؟',
                'dates' => 'في الربيع القادم.',
                'who' => 'عشرون شخصًا فوق السبعين، بدعوة من مركز نهاري.',
                'risks' => 'قد يتعب بعضهم، لذلك لا تزيد الجلسة على نصف ساعة.',
            ],
        ];
    }

    /** Says that the certificate can be made; sending an application never makes one. */
    private function finaliser(): RouteFinaliseService
    {
        return new class ($this->canPrint) implements RouteFinaliseService {
            /** @param \Closure(int): bool $canPrint */
            public function __construct(private readonly \Closure $canPrint)
            {
            }

            public function isAvailable(int $tenantId): bool
            {
                return ($this->canPrint)($tenantId);
            }

            public function finalise(int $tenantId, int $routeId, bool $scheduleRetry = true): string
            {
                // Asked after every step; nobody has decided anything here.
                return RouteFinaliser::NOT_YET;
            }

            public function defer(int $tenantId, int $routeId): void
            {
            }

            public function retry(int $tenantId, int $routeId): bool
            {
                return false;
            }
        };
    }

    private function rules(): RoutingRuleRegistry
    {
        $rules = new RoutingRuleRegistry();
        $rules->registerCoreRoutingRules(
            new RoleRuleResolver($this->db),
            new RoleBelowActorRuleResolver($this->db),
            new ExplicitRuleResolver(),
            new GroupRuleResolver(new GroupResolver($this->db, new UserGroupRepository($this->db), static fn (): RoutingRuleRegistry => $rules)),
        );

        return $rules;
    }

    /** @param array<string, int|string> $params */
    private function id(string $sql, array $params): ?int
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }
}
