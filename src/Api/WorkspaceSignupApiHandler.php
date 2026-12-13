<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Signup\CustomerSignupService;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\PaginationParams;

/**
 * The workspace admin's side of customer sign-up (WHIT-915): Settings → Sign-up
 * and the queue of people waiting to join.
 *
 *   GET  /api/v1/signup/settings
 *   PUT  /api/v1/signup/settings
 *   GET  /api/v1/signup/requests?status=pending|approved|rejected
 *   POST /api/v1/signup/requests/{id}/approve
 *   POST /api/v1/signup/requests/{id}/reject
 *
 * Every route needs `signup:manage` IN THE CALLER'S OWN WORKSPACE, and every
 * statement binds that workspace. This is the tenant-scoped counterpart of the
 * operator's {@see RegistrationsApiHandler}, which stays system-tenant only.
 */
final class WorkspaceSignupApiHandler
{
    private const REQUEST_STATUSES = [
        CustomerSignupService::STATUS_PENDING,
        CustomerSignupService::STATUS_APPROVED,
        CustomerSignupService::STATUS_REJECTED,
    ];

    private const ROLE_REFUSED =
        'Choose a starting role with no admin permissions. A role that can manage the workspace, its people or its settings cannot be given to customers.';

    public function __construct(
        private readonly PDO $db,
        private readonly RoleChecker $roleChecker,
        private readonly WorkspaceSignupSettings $settings,
        private readonly CustomerSafeRole $safeRoles,
        private readonly CustomerSignupService $service,
        private readonly AuditLogger $audit,
        private readonly ?BotCheck $bot = null,
        private readonly ?\Whity\Core\Signup\JoinProviders $joinProviders = null,
        // E2 `EmailJoining`: the person hears the decision.
        private readonly ?\Whity\Core\Signup\JoinDecisionMailer $joinMailer = null,
        // Merge map A4: join requests are decided on their route.
        private readonly ?\Whity\Core\Signup\CustomerSignupRoutes $routes = null,
        private readonly ?\Whity\Core\Document\Routing\DocumentRouter $router = null,
    ) {
    }

    public function getSettings(Request $request): Response
    {
        $ctx = $this->authorize($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        try {
            return Response::json(['data' => $this->view($ctx['tenantId'])], 200);
        } catch (\Throwable $e) {
            error_log('[customer-signup] settings read failed: ' . $e->getMessage());

            return Response::error('Failed to read sign-up settings', 500);
        }
    }

    public function updateSettings(Request $request): Response
    {
        $ctx = $this->authorize($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $tenantId = $ctx['tenantId'];

        $body = JsonBody::parsed($request);
        $current = $this->settings->get($tenantId);

        $mode = array_key_exists('mode', $body) ? $body['mode'] : $current['mode'];
        if (!is_string($mode) || !in_array($mode, WorkspaceSignupSettings::MODES, true)) {
            return Response::error('Validation failed', 422, [
                'mode' => 'Choose Off, Approval required or Open.',
                'code' => 'mode_invalid',
            ]);
        }

        $roleId = array_key_exists('role_id', $body) ? $body['role_id'] : $current['role_id'];
        if ($roleId !== null && (!is_int($roleId) || $roleId <= 0)) {
            return Response::error('Validation failed', 422, ['role_id' => 'Choose a role.', 'code' => 'role_required']);
        }
        if ($roleId === null && $mode !== WorkspaceSignupSettings::MODE_OFF) {
            return Response::error('Validation failed', 422, [
                'role_id' => 'Choose the role people get when they join.',
                'code' => 'role_required',
            ]);
        }
        if ($roleId !== null && !$this->safeRoles->isCustomerSafe($roleId, $tenantId)) {
            return Response::error('Validation failed', 422, ['role_id' => self::ROLE_REFUSED, 'code' => 'role_not_customer_safe']);
        }

        // A workspace with no slug has no sign-up page anyone can open, so
        // turning sign-up on there would promise something nobody can reach.
        if ($mode !== WorkspaceSignupSettings::MODE_OFF && $this->slugOf($tenantId) === null) {
            return Response::error('Validation failed', 422, [
                'mode' => 'Give this workspace a web address (slug) before turning sign-up on.',
                'code' => 'workspace_slug_missing',
            ]);
        }

        $domains = $this->domainList('allowed_domains', $body, $current['allowed_domains']);
        if ($domains instanceof Response) {
            return $domains;
        }
        // WHIT-1611: may sign up too, but only this settings API shows them.
        $unlisted = $this->domainList('unlisted_domains', $body, $current['unlisted_domains']);
        if ($unlisted instanceof Response) {
            return $unlisted;
        }

        // #1872: whether customers may invite their own team. Off by default.
        $customerInvites = array_key_exists('customer_invites', $body) ? $body['customer_invites'] : $current['customer_invites'];
        if (!is_bool($customerInvites)) {
            return Response::error('Validation failed', 422, [
                'customer_invites' => 'Choose on or off.',
                'code' => 'customer_invites_invalid',
            ]);
        }

        // WHIT-1043 (SC.11): how many people one customer may invite; 0 is no limit.
        $perCustomer = array_key_exists('invites_per_customer', $body) ? $body['invites_per_customer'] : $current['invites_per_customer'];
        if (!is_int($perCustomer) || $perCustomer < 0 || $perCustomer > 1000) {
            return Response::error('Validation failed', 422, [
                'invites_per_customer' => 'Enter a whole number from 0 to 1000 (0 is no limit).',
                'code' => 'invites_per_customer_invalid',
            ]);
        }

        // Merge map A4: the route template join requests travel on; null is
        // the default one step for everyone who can manage sign-ups.
        $routeTemplateId = array_key_exists('route_template_id', $body) ? $body['route_template_id'] : $current['route_template_id'];
        if ($routeTemplateId !== null && (!is_int($routeTemplateId) || $routeTemplateId <= 0 || !$this->templateExists($tenantId, $routeTemplateId))) {
            return Response::error('Validation failed', 422, [
                'route_template_id' => 'Choose one of this workspace\'s route templates, or the default.',
                'code' => 'route_template_invalid',
            ]);
        }

        try {
            $this->settings->save($tenantId, $mode, $roleId, $domains, $ctx['userId'], $customerInvites, $perCustomer, $unlisted);
            $this->settings->saveRouteTemplate($tenantId, $routeTemplateId);
        } catch (\Throwable $e) {
            error_log('[customer-signup] settings save failed: ' . $e->getMessage());

            return Response::error('Failed to save sign-up settings', 500);
        }

        $this->audit->record('tenant.signup.settings_updated', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $ctx['userId'],
            'target_type' => 'tenant',
            'target_id' => $tenantId,
            'metadata' => [
                'mode' => $mode,
                'role_id' => $roleId,
                'allowed_domains' => $domains,
                'unlisted_domains' => $unlisted,
                'customer_invites' => $customerInvites,
                'invites_per_customer' => $perCustomer,
                'route_template_id' => $routeTemplateId,
                'previous_mode' => $current['mode'],
            ],
        ]);

        return Response::json(['data' => $this->view($tenantId)], 200);
    }

    public function listRequests(Request $request): Response
    {
        $ctx = $this->authorize($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        $status = $this->queryParam($request, 'status') ?? CustomerSignupService::STATUS_PENDING;
        if (!in_array($status, self::REQUEST_STATUSES, true)) {
            return Response::error('Validation failed', 422, ['status' => 'Use pending, approved or rejected.']);
        }

        try {
            $p = PaginationParams::fromPath($request->getPath());
            $page = $this->service->listForTenant($ctx['tenantId'], $status, $p->perPage, $p->offset);

            return Response::json(['data' => $page['items'], 'pagination' => $p->meta($page['total'])], 200);
        } catch (\Throwable $e) {
            error_log('[customer-signup] list failed: ' . $e->getMessage());

            return Response::error('Failed to list sign-up requests', 500);
        }
    }

    /** @param array<string, mixed> $params */
    public function approve(Request $request, array $params = []): Response
    {
        return $this->decide($request, $params, true);
    }

    /** @param array<string, mixed> $params */
    public function reject(Request $request, array $params = []): Response
    {
        return $this->decide($request, $params, false);
    }

    // ── internals ────────────────────────────────────────────────────────────

    /**
     * Merge map A4: answer the caller's step on the request's route.
     *
     * @param array{tenantId: int, userId: int} $ctx
     * @param array<string, mixed> $route
     */
    private function decideOnRoute(array $ctx, int $id, array $route, bool $approve): Response
    {
        try {
            $this->router?->act(
                $ctx['tenantId'],
                $ctx['userId'],
                $route,
                \Whity\Core\Document\Routing\RouteAction::ACKNOWLEDGED,
                // A route with no document wants a reason with a rejection;
                // the person asking never sees it.
                $approve ? null : 'Turned away from Sign-up approvals.',
                $approve ? \Whity\Core\Document\Routing\RouteVerdict::APPROVED : \Whity\Core\Document\Routing\RouteVerdict::REJECTED,
            );
        } catch (\Whity\Core\Document\Routing\RoutingRejectedException $e) {
            return Response::error($e->clientMessage, 409, ['code' => 'route_refused']);
        }

        $status = $this->db->prepare('SELECT status FROM customer_signups WHERE id = :id AND tenant_id = :tid');
        $status->execute([':id' => $id, ':tid' => $ctx['tenantId']]);
        $now = (string) $status->fetchColumn();
        if ($now === CustomerSignupService::STATUS_PENDING) {
            // A route of the workspace's own with more to decide.
            return Response::json(['data' => ['id' => $id, 'status' => $now, 'waiting_for_others' => true]], 202);
        }
        $membership = $this->db->prepare(
            "SELECT id FROM memberships WHERE tenant_id = :tid AND profile_id = (SELECT profile_id FROM customer_signups WHERE id = :id AND tenant_id = :tid2) AND status = 'active' LIMIT 1"
        );
        $membership->execute([':tid' => $ctx['tenantId'], ':id' => $id, ':tid2' => $ctx['tenantId']]);
        $membershipId = $membership->fetchColumn();

        return $this->decided($ctx, $id, $approve, $approve && $membershipId !== false ? (int) $membershipId : null);
    }

    /** A request decided on its route: a polite 409 naming who answered, or null. */
    private function alreadyDecided(int $tenantId, int $id): ?Response
    {
        if ($this->routes === null) {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT s.status, p.display_name FROM customer_signups s
               LEFT JOIN profiles p ON p.id = s.decided_by
              WHERE s.id = :id AND s.tenant_id = :tid AND s.status IN ('approved', 'rejected')
                AND EXISTS (SELECT 1 FROM document_routes r WHERE r.tenant_id = s.tenant_id AND r.subject_type = :type AND r.subject_id = s.id)"
        );
        $stmt->execute([':id' => $id, ':tid' => $tenantId, ':type' => \Whity\Core\Signup\CustomerSignupRouteSubject::TYPE]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $who = (string) ($row['display_name'] ?? '');
        $what = $row['status'] === 'approved' ? 'let them in' : 'turned them away';

        return Response::error(
            $who !== '' ? "{$who} already {$what}, so nothing more is needed." : "Someone already {$what}, so nothing more is needed.",
            409,
            ['code' => 'already_decided', 'status' => (string) $row['status'], 'decided_by' => $who !== '' ? $who : null]
        );
    }

    /**
     * A domain list from the body, normalised, or what is saved when the body
     * leaves it out; a 422 naming the field when it can't be read.
     *
     * @param array<string, mixed> $body
     * @param list<string> $saved
     * @return list<string>|Response
     */
    private function domainList(string $field, array $body, array $saved): array|Response
    {
        $raw = array_key_exists($field, $body) ? $body[$field] : $saved;
        $domains = WorkspaceSignupSettings::normaliseDomains($raw);
        if ($domains !== null) {
            return $domains;
        }
        $bad = WorkspaceSignupSettings::firstInvalidDomain($raw);

        return Response::error('Validation failed', 422, $bad === null
            ? [
                $field => 'List at most ' . WorkspaceSignupSettings::MAX_DOMAINS . ' domains.',
                'code' => 'domains_too_many',
                'max' => WorkspaceSignupSettings::MAX_DOMAINS,
            ]
            : [
                $field => 'Enter domain names such as example.com. This one is not: ' . $bad,
                'code' => 'domain_invalid',
                'value' => $bad,
            ]);
    }

    private function templateExists(int $tenantId, int $templateId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM document_route_templates WHERE id = :id AND tenant_id = :tid');
        $stmt->execute([':id' => $templateId, ':tid' => $tenantId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $params */
    private function decide(Request $request, array $params, bool $approve): Response
    {
        $ctx = $this->authorize($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return Response::error('A valid request id is required', 422);
        }

        // Merge map A4: a request on a route is decided there, so the step,
        // "I'm away" and the trail all hold. The route's final verdict approves
        // or turns away the request ({@see CustomerSignupRouteSubject}).
        $route = $this->routes?->openRoute($ctx['tenantId'], $id);
        if ($route !== null && $this->router !== null) {
            return $this->decideOnRoute($ctx, $id, $route, $approve);
        }
        // Answered on its route already (the first answer decides): say so
        // rather than decide it again.
        $already = $this->alreadyDecided($ctx['tenantId'], $id);
        if ($already !== null) {
            return $already;
        }

        try {
            $result = $approve
                ? $this->service->approve($id, $ctx['tenantId'], $ctx['userId'])
                : $this->service->reject($id, $ctx['tenantId'], $ctx['userId']);
        } catch (\Throwable $e) {
            error_log('[customer-signup] decision failed: ' . $e->getMessage());

            return Response::error('Failed to update the request', 500);
        }

        return match ($result['result']) {
            CustomerSignupService::DECIDE_DONE => $this->decided($ctx, $id, $approve, $result['membership_id']),
            CustomerSignupService::DECIDE_ROLE_UNSAFE => Response::error(
                'The starting role in Sign-up settings is missing or has admin permissions. Choose a customer-safe role first.',
                409,
                ['code' => 'role_not_customer_safe']
            ),
            CustomerSignupService::DECIDE_CONFLICT => Response::error(
                'This person already has a suspended membership or an open invitation here. Resolve that in People first.',
                409,
                ['code' => 'membership_conflict']
            ),
            default => Response::error('No request waiting for a decision has that id', 404, ['code' => 'request_not_found']),
        };
    }

    /**
     * E2: email the person who asked to join, from the workspace. Best-effort:
     * the decision stands whether or not the email goes.
     */
    private function tellThePerson(int $tenantId, int $signupId, bool $approve): void
    {
        if ($this->joinMailer === null) {
            return;
        }
        try {
            $stmt = $this->db->prepare('SELECT email, display_name FROM customer_signups WHERE id = :id AND tenant_id = :tid');
            $stmt->execute([':id' => $signupId, ':tid' => $tenantId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row) || trim((string) $row['email']) === '') {
                return;
            }
            $name = (string) ($row['display_name'] ?? '');
            $approve
                ? $this->joinMailer->approved($tenantId, (string) $row['email'], $name)
                : $this->joinMailer->declined($tenantId, (string) $row['email'], $name);
        } catch (\Throwable $e) {
            error_log('[customer-signup] decision email failed: ' . $e->getMessage());
        }
    }

    /** @param array{tenantId: int, userId: int} $ctx */
    private function decided(array $ctx, int $id, bool $approve, ?int $membershipId): Response
    {
        $status = $approve ? CustomerSignupService::STATUS_APPROVED : CustomerSignupService::STATUS_REJECTED;

        $this->audit->record($approve ? 'tenant.signup.approved' : 'tenant.signup.rejected', [
            'tenant_id' => $ctx['tenantId'],
            'actor_user_id' => $ctx['userId'],
            'target_type' => 'customer_signup',
            'target_id' => $id,
            'metadata' => ['membership_id' => $membershipId],
        ]);
        $this->tellThePerson($ctx['tenantId'], $id, $approve);

        return Response::json(['data' => ['id' => $id, 'status' => $status]], 200);
    }

    /** @return array<string, mixed> */
    private function view(int $tenantId): array
    {
        $current = $this->settings->get($tenantId);
        $roles = $this->safeRoles->listForTenant($tenantId);

        $roleName = null;
        $roleSafe = false;
        if ($current['role_id'] !== null) {
            $roleSafe = $this->safeRoles->isCustomerSafe($current['role_id'], $tenantId);
            $stmt = $this->db->prepare('SELECT name FROM roles WHERE id = :id AND (tenant_id = :tid OR tenant_id IS NULL)');
            $stmt->execute([':id' => $current['role_id'], ':tid' => $tenantId]);
            $name = $stmt->fetchColumn();
            $roleName = $name === false ? null : (string) $name;
        }

        $slug = $this->slugOf($tenantId);

        return [
            'mode' => $current['mode'],
            'role_id' => $current['role_id'],
            'role_name' => $roleName,
            // False when the saved role has since gained admin permissions: sign-ups
            // are refused until an admin chooses again.
            'role_customer_safe' => $current['role_id'] === null ? null : $roleSafe,
            'allowed_domains' => $current['allowed_domains'],
            // WHIT-1611: accepted too, and shown only here, to the admins.
            'unlisted_domains' => $current['unlisted_domains'],
            // #1872: customers may invite colleagues into their own role.
            'customer_invites' => $current['customer_invites'],
            // WHIT-1043: 0 is no limit.
            'invites_per_customer' => $current['invites_per_customer'],
            // Merge map A4: null is the default one-step route.
            'route_template_id' => $current['route_template_id'],
            'eligible_roles' => $roles,
            'pending_count' => $this->service->pendingCount($tenantId),
            'workspace_slug' => $slug,
            'bot_check_ready' => $this->bot?->isReady() ?? false,
            // WHIT-917: whether the email form can work (a bot check is set up,
            // or the operator chose to go without), and what else people can
            // join with, so the page can warn before sign-up is turned on.
            'email_signup_ready' => $this->bot === null
                ? false
                : ($this->bot->isRequired() ? $this->bot->isReady() : $this->bot->allowsNoBotCheck()),
            'join_providers' => $this->joinProviders?->list() ?? [],
            'updated_at' => $current['updated_at'],
        ];
    }

    /** The workspace's slug, or null when it has none: its sign-up page lives at /join/<slug>. */
    private function slugOf(int $tenantId): ?string
    {
        // Tenants registry, the caller's own row by id
        $stmt = $this->db->prepare('SELECT slug FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $tenantId]);
        $slug = $stmt->fetchColumn();

        return is_string($slug) && trim($slug) !== '' ? $slug : null;
    }

    /** @return array{tenantId: int, userId: int}|Response */
    private function authorize(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return Response::error('Tenant context is required', 403);
        }

        $actor = $request->user;
        $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;

        if ($userId === null
            || !$this->roleChecker->hasPermissionForProfile($userId, CorePermissions::SIGNUP_MANAGE, $tenantId)
        ) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::SIGNUP_MANAGE]);
        }

        return ['tenantId' => $tenantId, 'userId' => $userId];
    }

    private function queryParam(Request $request, string $name): ?string
    {
        $query = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            $params = [];
            parse_str($query, $params);
            if (is_string($params[$name] ?? null)) {
                return $params[$name];
            }
        }

        return is_string($_GET[$name] ?? null) ? $_GET[$name] : null;
    }
}
