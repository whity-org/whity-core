<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Document\Routing\AnswerTime;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteAdministrators;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteReminder;
use Whity\Core\Document\Routing\WaitingApprovals;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * Everything that waits for an approval, for whoever looks after it (WHIT-2133).
 *
 *   GET  /api/v1/routes/waiting                  what waits, with whom, since when, worst first
 *   POST /api/v1/routes/{routeId}/remind         remind one person of one item
 *
 * WHO. The workspace's owners, whoever manages forms (forms only) and whoever
 * changes the workspace's settings (everything else): {@see RouteAdministrators}.
 * Looking after an item is not reading it, so a title is given only to somebody
 * who may read the item ({@see RoutesApiHandler::mayRead()}).
 *
 * An AI app or an API key may read the list where its person may, and only that:
 * reminding, moving and ending are a signed-in person's.
 */
final class WaitingApprovalsApiHandler
{
    private const MAX_SEARCH = 200;
    /** One reminder of an item a day, whoever sends it. */
    private const DAY = 86400;

    public function __construct(
        private readonly PDO $db,
        private readonly RoleChecker $roles,
        private readonly RoutesApiHandler $routes,
        private readonly DocumentRouter $router,
        private readonly SettingsService $settings,
        private readonly RouteReminder $reminder,
        private readonly SharedStoreInterface $store,
    ) {
    }

    /** GET /api/v1/routes/waiting?q=…&late=1&person=…&page=… */
    public function list(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        $me = is_object($request->user) && is_int($request->user->profile_id ?? null) ? $request->user->profile_id : null;
        if ($tenantId === null || $me === null) {
            return $tenantId === null ? Response::error('Tenant context is required', 400) : Response::error('Authentication required', 401);
        }
        $user = $request->user ?? McpCallerScope::active();
        $looksAfter = fn (bool $form): bool => RouteAdministrators::isOne($this->db, $this->roles, $tenantId, $me, $form)
            && McpCallerScope::permits($user, RouteAdministrators::permission($form), true);
        $forms = $looksAfter(true);
        $documents = $looksAfter(false);
        if (!$forms && !$documents) {
            return Response::error('Only an administrator can see what waits for everybody.', 403);
        }

        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $query += $_GET;
        $search = is_string($query['q'] ?? null) ? mb_substr($query['q'], 0, self::MAX_SEARCH) : '';
        $person = is_numeric($query['person'] ?? null) ? (int) $query['person'] : null;
        $page = is_numeric($query['page'] ?? null) ? max(1, (int) $query['page']) : 1;
        $read = [];
        $readable = function (string $type, int $id) use ($tenantId, $me, $user, &$read): bool {
            return $read[$type . ':' . $id] ??= (RouteAdministrators::isForm($type) || McpCallerScope::permits($user, CorePermissions::DOCUMENTS_READ, true))
                && $this->routes->mayRead($tenantId, $me, $type, $id, $user);
        };
        $found = (new WaitingApprovals($this->db, new AnswerTime($this->db, $this->settings)))
            ->page($tenantId, $forms, $documents, $readable, $search, in_array($query['late'] ?? null, ['1', 'true'], true), $person, $page);
        $acts = GivenPermissionsApiHandler::isSignedInPerson($request);

        return Response::json([
            'data' => array_map(fn (array $one): array => $this->entry($tenantId, $me, $acts, $one), $found['entries']),
            'pagination' => ['page' => $page, 'per_page' => WaitingApprovals::PER_PAGE, 'total' => $found['total']],
            'late' => $found['late'],
            'stuck' => $found['stuck'],
            'too_many' => $found['too_many'],
            'holders' => $found['holders'],
        ]);
    }

    /**
     * @param array{route_id: int, step_id: int, subject_type: string, subject_id: int, has_document: bool, title: ?string, stage: ?string, stuck: bool, sent_back: bool, since: string, late_by: int, people: list<array{item_id: int, profile_id: int, name: string, since: string, late_by: int, can_answer: bool, stand_in: ?string}>, people_total: int} $one
     * @return array<string, mixed>
     */
    private function entry(int $tenantId, int $me, bool $acts, array $one): array
    {
        $route = ['id' => $one['route_id'], 'document_id' => $one['has_document'] ? $one['subject_id'] : null, 'subject_type' => $one['subject_type'], 'subject_id' => $one['subject_id']];

        return [
            'route_id' => $one['route_id'],
            'step_id' => $one['step_id'],
            'subject_type' => $one['subject_type'],
            // Opens the item, so only for somebody who may.
            'subject_id' => $one['title'] === null ? null : $one['subject_id'],
            'title' => $one['title'],
            'stage' => $one['stage'],
            'since' => $one['since'],
            'late_by' => $one['late_by'],
            'stuck' => $one['stuck'],
            'sent_back' => $one['sent_back'],
            // As the item's own page says it ({@see RoutesApiHandler::where()}).
            'can_move' => $acts && $one['stuck'] && (!$one['sent_back'] || !$one['has_document']),
            'can_end' => $acts && $one['stuck'] && $one['sent_back'] && $this->router->mayEndSentBack($tenantId, $route),
            'people' => array_map(static fn (array $person): array => $person + [
                // Reminding oneself is no use; moving one's own to somebody else is.
                'can_remind' => $acts && $person['can_answer'] && !$one['sent_back'] && $person['profile_id'] !== $me,
                'can_hand_over' => $acts && !$one['stuck'] && !$one['sent_back'],
            ], $one['people']),
            'people_total' => $one['people_total'],
        ];
    }

    /**
     * POST /api/v1/routes/{routeId}/remind {item_id}
     *
     * @param array<string, string> $params
     */
    public function remind(Request $request, array $params): Response
    {
        $resolved = $this->routes->lookedAfter($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, $me, $route] = $resolved;
        $body = json_decode($request->getBody(), true);
        $itemId = is_array($body) ? ($body['item_id'] ?? null) : null;
        if (!is_int($itemId)) {
            return Response::error("'item_id' must be a number.", 422, ['field' => 'item_id']);
        }
        $item = (new RouteRecipientRepository($this->db))->findById($itemId, $tenantId);
        if ($item === null || (int) $item['route_id'] !== (int) $route['id'] || $item['role'] !== RouteRecipientRepository::ROLE_STEP) {
            return Response::error('That is not on this route.', 404);
        }
        if ($item['closed_by_event_id'] !== null || ($route['superseded_by_route_id'] ?? null) !== null) {
            return Response::error('It was answered or moved just now.', 409, ['code' => 'answered']);
        }
        $hears = $this->reminder->whoHears($tenantId, $item);
        if ($hears === null) {
            return Response::error('They have no access any more. Move it to somebody else.', 422, ['code' => 'gone']);
        }
        if ($hears['id'] === $me) {
            return Response::error('It waits for you.', 422, ['code' => 'yours']);
        }
        $key = "route-reminder:{$tenantId}:{$itemId}";
        if ($this->store->increment($key, self::DAY) > 1) {
            return Response::error('They were reminded of this in the last day.', 409, ['code' => 'reminded']);
        }
        if (!$this->reminder->send($tenantId, $me, $route, $hears['id'])) {
            // Nobody heard, so today's reminder is still to be had.
            $this->store->delete($key);

            return Response::error('The reminder could not be sent. Try again.', 503);
        }

        return Response::json(['data' => ['item_id' => $itemId, 'name' => $hears['name'], 'stands_in' => $hears['id'] !== (int) $item['profile_id']]]);
    }
}
