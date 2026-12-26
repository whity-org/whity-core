<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\RouteCertificateRepository;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\DocumentRouteSubject;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteContentSheet;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteFinalDocumentFile;
use Whity\Core\Document\Routing\RouteFinalisationRepository;
use Whity\Core\Document\Routing\RouteFinaliseService;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteSatisfaction;
use Whity\Core\Document\Routing\RouteStepExclusions;
use Whity\Core\Document\Routing\RouteStepKind;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectChanges;
use Whity\Core\Document\Routing\RouteSubjectContentInterface;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Document\Routing\RouteWhereabouts;
use Whity\Core\Document\Routing\RoutingPresenter;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\ScopedPermissionSet;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Routing\ResolvedRecipient;

/**
 * Routes read and acted on by their SUBJECT (WHIT-920, #1724; scope moved here
 * from #1722).
 *
 *   GET  /api/v1/routes?subject_type=…&subject_id=…   the subject, its routes,
 *                                                      their trails and items
 *   POST /api/v1/routes/{routeId}/actions              act on a route
 *   GET  /api/v1/routes/{routeId}/where                who gets it next, who has
 *                                                      it now, taking it back (WHIT-1856)
 *   GET  /api/v1/routes/{routeId}/files/{fileId}       a file on the subject
 *   GET  /api/v1/routes/{routeId}/final-document       the PDF its finalise step made (WHIT-921)
 *   POST /api/v1/routes/{routeId}/final-document/retry another try at it
 *
 * A route on a form submission has no document, so the document routes
 * (`/api/v1/documents/{id}/routes/…`) cannot reach it. These do, for any
 * subject; the document routes stay as they are.
 *
 * WHO MAY READ. Session-gated with no permission, like the document routes: being
 * reached by the route IS the authorization (migration 113). So a caller reads a
 * subject when they have held a step item on any of its routes, or:
 *  - a document: they may see the document ({@see DocumentVisibilityPolicy});
 *  - a form submission: they hold `forms:read`, which reads every submission.
 * The author's item (a send-back) does not count: the person who sent a form
 * reads it through My submissions, which shows stages and not reviewers (A9).
 * Everybody else gets the same 404 as for a subject that does not exist.
 *
 * Acting needs nothing more than reading: the engine refuses anybody without an
 * open item on the route.
 */
final class RoutesApiHandler
{
    public function __construct(
        private readonly PDO $db,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteEventRepository $events,
        private readonly RouteRecipientRepository $recipients,
        private readonly RouteEdgeRepository $edges,
        private readonly DocumentRouter $router,
        private readonly RouteSubjectRegistry $subjects,
        private readonly RouteSubjectVersionRepository $versions,
        private readonly DocumentRepository $documents,
        private readonly DocumentVisibilityPolicy $visibility,
        private readonly RoleChecker $roleChecker,
        private readonly ?FormSubmissionsApiHandler $submissions = null,
        // WHIT-921: what each route's finalise step did, and its PDF.
        private readonly ?RouteFinalisationRepository $finalisations = null,
        private readonly ?RouteFinalDocumentFile $finalFile = null,
        private readonly ?RouteFinaliseService $finaliser = null,
        // WHIT-1712: people asked for an opinion read the submission, and only that.
        private readonly ?RouteOpinions $opinions = null,
        // WHIT-1857: whether a route is read on the easy review pages.
        private readonly ?GuidedReview $guided = null,
        // WHIT-1866: certificates signed by hand.
        private readonly ?RouteCertificates $certificate = null,
        // WHIT-2039: the words beside what a version recorded, in the reader's language.
        private readonly ?ServerLabels $labels = null,
    ) {
    }

    /**
     * GET /api/v1/routes?subject_type=…&subject_id=… — a subject and its routes.
     */
    public function bySubject(Request $request): Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $callerId] = $ctx;

        // The query string, from the server or from the path (as the other
        // handlers read it).
        $query = $_GET;
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            $query = $parsed + $query;
        }
        $type = $query['subject_type'] ?? null;
        $id = $query['subject_id'] ?? null;
        if (!is_string($type) || $type === '' || !is_string($id) || preg_match('/^\d+$/', $id) !== 1) {
            return Response::error("'subject_type' and 'subject_id' are required", 422);
        }
        $subjectId = (int) $id;

        // WHIT-1871: a reviewer whose request ended opens a page that says so.
        $ended = $this->opinions?->endedFor($tenantId, $type, $subjectId, $callerId);
        if (!$this->canView($tenantId, $callerId, $type, $subjectId, null, true)) {
            return $ended === null
                ? Response::error('Not found', 404)
                : Response::json(['error' => 'Your opinion is no longer needed.', 'opinion_ended' => $ended], 410);
        }
        // WHIT-1712: somebody only asked for an opinion reads the submission and
        // their own opinion: no trail, no other reviewer, nobody's name but the
        // person who asked, even when they may read every response.
        if ($this->opinions?->isOnlyReviewer($tenantId, $type, $subjectId, $callerId) === true) {
            $asked = $this->subjects->get($type);
            $version = $this->versions->latest($tenantId, $type, $subjectId)['version'] ?? null;

            return Response::json(['data' => [
                'subject' => [
                    'type' => $type,
                    'id' => $subjectId,
                    'title' => $asked?->title($tenantId, $subjectId),
                    ...($asked instanceof FormSubmissionRouteSubject ? ['names' => (object) $asked->names($tenantId, $subjectId)] : []),
                    'document_id' => null,
                    'version' => $version,
                    'content_hash' => null,
                    'can_send_back' => false,
                    'form' => $this->submissions?->contentForReviewer($tenantId, $subjectId),
                    'content' => $this->recordedContent($tenantId, $type, $subjectId, $version, $this->showsValue($tenantId, $type, $subjectId, $callerId, true))?->present(),
                ],
                'routes' => [],
                'people' => new \stdClass(),
                'my_opinions' => $this->myOpinions($tenantId, $type, $subjectId, $callerId),
            ]]);
        }

        $provider = $this->subjects->get($type);
        $defaultQuorum = $this->router->defaultQuorum($tenantId);
        $changes = new RouteSubjectChanges($this->versions, $this->events);
        $showsValue = $this->showsValue($tenantId, $type, $subjectId, $callerId, false);
        $people = [];

        $routes = [];
        foreach ($this->routes->listForSubject($type, $subjectId, $tenantId) as $route) {
            $routeId = (int) $route['id'];
            // First: what is read after it can only be newer.
            $state = $this->router->state($tenantId, $routeId);
            $trail = $this->events->listForRoute($routeId, $tenantId);
            $items = $this->recipients->listForRoute($routeId, $tenantId);
            foreach ($trail as $event) {
                if ($event['actor_profile_id'] !== null) {
                    $people[(int) $event['actor_profile_id']] = true;
                }
                if (($event['on_behalf_of_profile_id'] ?? null) !== null) {
                    $people[(int) $event['on_behalf_of_profile_id']] = true;
                }
            }
            foreach ($items as $item) {
                $people[(int) $item['profile_id']] = true;
            }
            $entered = $this->router->enteredValues($tenantId, $routeId);
            foreach ($entered as $value) {
                if ($value['entered_by'] !== null) {
                    $people[$value['entered_by']] = true;
                }
            }

            $steps = $this->steps->listForRoute($routeId, $tenantId);
            $edges = $this->edges->listForRoute($routeId, $tenantId);
            $routes[] = RoutingPresenter::route(
                $route,
                $steps,
                $edges,
                $defaultQuorum,
                $this->events->rejectionCountsByStep($routeId, $tenantId),
                $this->recipients->cohortCountsByStep($routeId, $tenantId),
            ) + [
                // WHIT-1856: an act on it sends this back as `seen`.
                'state' => $state,
                // WHIT-1857: this person's first page for it is the easy one.
                'guided' => $guided = $this->guided?->appliesTo($tenantId, $route, $steps, $edges) ?? false,
                // WHIT-1858: the item of theirs, or of somebody away they decide for, that is open on it.
                'my_item' => $guided ? $this->openItemOf($tenantId, $callerId, $routeId, $items) : null,
                'trail' => array_map(RoutingPresenter::event(...), $trail),
                'recipients' => array_map(RoutingPresenter::recipient(...), $items),
                // WHIT-1016: what people entered at the steps that ask for values.
                'values' => RoutingPresenter::values($entered),
                // What changed since the version the caller last acted on.
                'changes' => $this->changedSince($changes, $tenantId, $type, $subjectId, $route, $callerId, $showsValue),
                // Whether this route can send it back to anybody: a route with a
                // document sends back to the document's author, one without to
                // the subject's (nobody, for an anonymous submission).
                'can_send_back' => ($route['document_id'] !== null
                    ? $this->subjects->get(DocumentRouteSubject::TYPE)?->author($tenantId, (int) $route['document_id'])
                    : $provider?->author($tenantId, $subjectId)) !== null,
                // WHIT-921: what the finalise step did, the engine's own act.
                'finalisation' => self::withRetry(
                    RoutingPresenter::finalisation($this->finalisations?->findForRoute($tenantId, $routeId)),
                    $this->canManageFinal($tenantId, $callerId, $route),
                ),
                // WHIT-1866: the certificate somebody signs by hand, once it is approved.
                'certificate' => $certificate = $this->certificate?->onRoute($tenantId, $callerId, $route),
            ];
            if (($certificate['told_by'] ?? null) !== null) {
                $people[$certificate['told_by']] = true;
            }
        }

        $latest = $this->versions->latest($tenantId, $type, $subjectId);
        $subject = [
            'type' => $type,
            'id' => $subjectId,
            'title' => $provider?->title($tenantId, $subjectId),
            'document_id' => $provider?->documentId($tenantId, $subjectId),
            'version' => $latest['version'] ?? null,
            'content_hash' => $latest['content_hash'] ?? null,
            // Whether anybody can take it back for changes: false for an
            // anonymous submission, which has nobody to send it to.
            'can_send_back' => $provider?->author($tenantId, $subjectId) !== null,
            // WHIT-1858: who sent it, by the names below.
            'author_profile_id' => $author = $provider?->author($tenantId, $subjectId),
            'content' => $this->recordedContent($tenantId, $type, $subjectId, $latest['version'] ?? null, $showsValue)?->present(),
        ];
        if ($author !== null) {
            $people[$author] = true;
        }
        if ($type === FormSubmissionRouteSubject::TYPE && $this->submissions !== null) {
            $subject['form'] = $this->submissions->contentForReviewer($tenantId, $subjectId);
        }
        if ($provider instanceof FormSubmissionRouteSubject) {
            $subject['names'] = (object) $provider->names($tenantId, $subjectId);
        }

        $names = $this->names($tenantId, array_keys($people));

        return Response::json(['data' => [
            'subject' => $subject,
            'routes' => $routes,
            'people' => $names === [] ? new \stdClass() : $names,
            // WHIT-1712: what this person was asked themselves, beside the step they held.
            'my_opinions' => $this->myOpinions($tenantId, $type, $subjectId, $callerId),
            'opinion_ended' => $ended,
        ]]);
    }

    /**
     * What a version recorded, to read before deciding on it (WHIT-2039), or
     * null when this kind of subject or version has nothing to read.
     */
    private function recordedContent(int $tenantId, string $type, int $subjectId, ?int $version, bool $showsValue): ?RouteContentSheet
    {
        $provider = $this->subjects->get($type);
        if ($version === null || !$provider instanceof RouteSubjectContentInterface) {
            return null;
        }
        $recorded = $this->versions->find($tenantId, $type, $subjectId, $version)['data'] ?? null;
        if (!is_array($recorded)) {
            return null;
        }
        $sheet = new RouteContentSheet($this->labels, $showsValue);
        /** @var array<string, mixed> $recorded */
        $provider->describe($tenantId, $recorded, $sheet);

        return $sheet;
    }

    /**
     * Whether the caller sees what the stock or the purchase is worth: whoever
     * is or was asked to decide on it does, for themselves or for somebody
     * away; everybody else needs the permission that shows it elsewhere.
     */
    private function showsValue(int $tenantId, string $type, int $subjectId, int $callerId, bool $onlyReviewer): bool
    {
        $provider = $this->subjects->get($type);
        $permission = $provider instanceof RouteSubjectContentInterface ? $provider->valuePermission() : null;
        if ($permission === null) {
            return true;
        }
        if (!\Whity\Mcp\Auth\McpCallerScope::permits(\Whity\Mcp\Auth\McpCallerScope::active(), $permission, true)) {
            return false;
        }

        return $this->roleChecker->hasPermissionForProfile($callerId, $permission, $tenantId)
            || (!$onlyReviewer && $this->wasAskedToDecide($tenantId, $type, $subjectId, $callerId));
    }

    private function wasAskedToDecide(int $tenantId, string $type, int $subjectId, int $callerId): bool
    {
        foreach ($this->routes->listForSubject($type, $subjectId, $tenantId) as $route) {
            $routeId = (int) $route['id'];
            $deciding = [];
            foreach ($this->steps->listForRoute($routeId, $tenantId) as $step) {
                if ($step['decision'] === true || in_array($step['kind'], [RouteStepKind::DECIDE, RouteStepKind::SIGN, RouteStepKind::STAMP], true)) {
                    $deciding[(int) $step['id']] = true;
                }
            }
            foreach ($this->recipients->listForRoute($routeId, $tenantId) as $item) {
                if ((int) $item['profile_id'] === $callerId && $item['role'] === RouteRecipientRepository::ROLE_STEP && isset($deciding[(int) $item['step_id']])) {
                    return true;
                }
            }
            foreach ($this->recipients->coveredItems($tenantId, $routeId, $callerId) as $item) {
                if (isset($deciding[(int) $item['step_id']])) {
                    return true;
                }
            }
            foreach ($this->events->listForRoute($routeId, $tenantId) as $event) {
                if ($event['actor_profile_id'] === $callerId && $event['on_behalf_of_profile_id'] !== null && isset($deciding[(int) $event['step_id']])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What changed since the version the caller last acted on. A subject whose
     * content is read as a sheet answers with the sheet's own rows and lines.
     *
     * @param array<string, mixed> $route
     * @return array{seen_version: ?int, current_version: ?int, changes: list<array<string, mixed>>}
     */
    private function changedSince(RouteSubjectChanges $changes, int $tenantId, string $type, int $subjectId, array $route, int $callerId, bool $showsValue): array
    {
        $since = $changes->since($tenantId, $route, $callerId);
        if (!$this->subjects->get($type) instanceof RouteSubjectContentInterface) {
            return $since;
        }
        $before = $since['changes'] === [] ? null : $this->recordedContent($tenantId, $type, $subjectId, $since['seen_version'], $showsValue);
        $now = $before === null ? null : $this->recordedContent($tenantId, $type, $subjectId, $since['current_version'], $showsValue);

        return ['changes' => $before !== null && $now !== null ? $now->changesSince($before) : []] + $since;
    }

    /**
     * What the caller was asked themselves, and whether they answer it on the
     * easy pages (WHIT-1864): a reviewer gets no route to read that from.
     *
     * @return list<array<string, mixed>>
     */
    private function myOpinions(int $tenantId, string $type, int $subjectId, int $callerId): array
    {
        $guided = [];
        $mine = $this->opinions?->forReviewer($tenantId, $type, $subjectId, $callerId) ?? [];
        foreach (array_unique(array_column($mine, 'route_id')) as $routeId) {
            $route = $this->routes->findById($routeId, $tenantId);
            $guided[$routeId] = $route !== null
                && ($this->guided?->appliesTo($tenantId, $route, $this->steps->listForRoute($routeId, $tenantId), $this->edges->listForRoute($routeId, $tenantId)) ?? false);
        }

        return array_map(static fn (array $one): array => $one + ['guided' => $guided[$one['route_id']]], $mine);
    }

    /**
     * @param list<array<string, mixed>> $items the route's
     * @return array{step_id: int, on_behalf_of: string|null}|null
     */
    private function openItemOf(int $tenantId, int $callerId, int $routeId, array $items): ?array
    {
        $open = [];
        foreach ($items as $item) {
            if ($item['closed_by_event_id'] === null && $item['role'] === RouteRecipientRepository::ROLE_STEP) {
                $open[(int) $item['profile_id']] = (int) $item['step_id'];
            }
        }
        if (isset($open[$callerId])) {
            return ['step_id' => $open[$callerId], 'on_behalf_of' => null];
        }
        $covered = $open === [] ? null : ($this->recipients->coveredItems($tenantId, $routeId, $callerId)[0] ?? null);

        return $covered === null
            ? null
            : ['step_id' => (int) $covered['step_id'], 'on_behalf_of' => $this->recipients->memberName($tenantId, (int) $covered['profile_id'])];
    }

    /**
     * POST /api/v1/routes/{routeId}/actions — act on a route, whatever it
     * travels on. The body is the one the document action takes.
     *
     * @param array<string, string> $params
     */
    public function act(Request $request, array $params): Response
    {
        $resolved = $this->visibleRoute($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, $callerId, $route] = $resolved;

        $parsed = DocumentRoutingApiHandler::parseAct($request);
        if ($parsed instanceof Response) {
            return $parsed;
        }

        // A note FOR the person who sent a form reaches them, so on a route
        // with no document only somebody the route reached may write one.
        // Reading the submission (`forms:read`) is enough for an internal note.
        if ($parsed['action'] === RouteAction::NOTED
            && $parsed['to_author']
            && $route['document_id'] === null
            && !$this->recipients->hasStepItemOnRoute($tenantId, (int) $route['id'], $callerId)) {
            return Response::error(
                'Only the people this was sent to can write a note for the person who sent it. '
                . 'Add an internal note instead.',
                422
            );
        }

        try {
            $outcome = $this->router->act(
                $tenantId,
                $callerId,
                $route,
                $parsed['action'],
                $parsed['note'],
                $parsed['verdict'],
                $parsed['resume_from'],
                $parsed['to_author'],
                $parsed['values'],
                $parsed['seen'],
            );
        } catch (RoutingRejectedException $e) {
            return RoutingPresenter::refused($e);
        }

        return Response::json([
            'data' => RoutingPresenter::event($outcome['event']),
            'resolved' => $outcome['resolved'],
            'delivered' => $outcome['delivered'],
            'decided' => $outcome['decided'],
        ], 201);
    }

    /** People named before the reader is told how many more there are. */
    private const NEXT_NAMES = 20;

    /**
     * GET /api/v1/routes/{routeId}/where — for somebody who may read the route:
     * who gets it when they pass it on, who has it now, and whether they can
     * take back what they passed on (WHIT-1856).
     *
     * @param array<string, string> $params
     */
    public function where(Request $request, array $params): Response
    {
        $resolved = $this->visibleRoute($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, $callerId, $route] = $resolved;
        $routeId = (int) $route['id'];
        $whereabouts = $this->recipients->whereabouts();

        $returnsTo = $this->router->returnsTo($tenantId, $callerId, $route);
        $now = $whereabouts->now($tenantId, [$routeId])[$routeId] ?? null;
        $takeBack = $whereabouts->takeBack($tenantId, $callerId, $routeId);
        $sent = $whereabouts->sent($tenantId, $callerId, $routeId);
        $asked = $whereabouts->returnAsked($tenantId, $routeId);
        // Too late to take it back, and somebody at a stage has it: they can be asked.
        $mayAsk = $takeBack !== null && !$takeBack['can'] && $now !== null && $now['state'] === RouteWhereabouts::WAITING
            && !in_array($callerId, $this->recipients->holdersNow($tenantId, $routeId), true);

        return Response::json(['data' => [
            'next' => $this->next($tenantId, $callerId, $route),
            // Whoever a return goes to, by name.
            'return_to' => $returnsTo === null ? null : ($this->namesById($tenantId, [$returnsTo])[$returnsTo] ?? null),
            'now' => $now,
            'take_back' => $takeBack,
            // What the caller sent, for changing it or for sending it again.
            'sent' => $sent === null ? null : ['values' => (object) $sent['values']] + $sent,
            // The people who have it read when it was changed under them.
            'changed' => $whereabouts->changed($tenantId, $routeId),
            'return_asked' => $asked === null ? null : ['by' => $asked['by'], 'at' => $asked['at'], 'mine' => $asked['profile_id'] === $callerId],
            'can_ask_return' => $mayAsk && $whereabouts->returnAsked($tenantId, $routeId, $callerId) === null,
        ]]);
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function namesById(int $tenantId, array $ids): array
    {
        $byId = [];
        foreach ($this->names($tenantId, $ids) as $id => $name) {
            $byId[(int) $id] = $name;
        }

        return $byId;
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>|null
     */
    private function next(int $tenantId, int $callerId, array $route): ?array
    {
        $plan = $this->router->previewForward($tenantId, $callerId, $route);
        if ($plan === null) {
            return null;
        }
        $told = 0;
        $stage = null;
        $members = [];
        foreach ($plan['stops'] as $stop) {
            if (RouteSatisfaction::isDelivery($stop['step']['satisfied_by'] ?? null)) {
                $told += count($stop['members']);
                continue;
            }
            $stage = $stop['step'];
            $members = array_map(static fn (ResolvedRecipient $member): int => $member->profileId, $stop['members']);
        }
        $shown = array_slice($members, 0, self::NEXT_NAMES);
        $names = $this->namesById($tenantId, $shown);
        $label = trim((string) ($stage['label'] ?? ''));

        return [
            'stage' => $label !== '' ? $label : null,
            'position' => $stage !== null ? (int) $stage['position'] : null,
            // What they are asked to do. Null when nobody is: the route ends there.
            'asks' => match (true) {
                $stage === null => null,
                ($stage['decision'] ?? false) === true => 'decide',
                ($stage['kind'] ?? null) === RouteStepKind::SIGN => 'sign',
                ($stage['kind'] ?? null) === RouteStepKind::STAMP => 'stamp',
                $plan['last'] => 'confirm',
                default => 'pass_on',
            },
            'people' => array_map(static fn (int $id): array => ['profile_id' => $id, 'name' => $names[$id] ?? ''], $shown),
            'total' => count($members),
            // People who are only told on the way.
            'told' => $told,
            // The questions whose answer is left out of the people above: a person
            // named in one of them right now does not get it.
            'leaves_out' => $stage !== null ? RouteStepExclusions::decode($stage['exclude_named_in'] ?? null) : [],
            'final_document' => $plan['final_document'],
            'problem' => $plan['problem'],
        ];
    }

    /**
     * GET /api/v1/routes/{routeId}/files/{fileId} — a file attached to the
     * form submission a route travels on, for a reviewer who may read it.
     *
     * @param array<string, string> $params
     */
    public function file(Request $request, array $params): Response
    {
        $resolved = $this->visibleRoute($request, $params, true);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, , $route] = $resolved;

        if ($route['subject_type'] !== FormSubmissionRouteSubject::TYPE || $this->submissions === null) {
            return Response::error('File not found', 404);
        }

        return $this->submissions->fileForReviewer($tenantId, (int) $route['subject_id'], (int) ($params['fileId'] ?? 0));
    }

    /**
     * GET /api/v1/routes/{routeId}/final-document — the PDF the route's finalise
     * step made (WHIT-921), for somebody who may read the route. A 404 while it
     * is still waiting.
     *
     * @param array<string, string> $params
     */
    public function finalDocument(Request $request, array $params): Response
    {
        $resolved = $this->visibleRoute($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, $callerId, $route] = $resolved;

        if ($this->finalFile === null) {
            return Response::error('There is no final document yet', 404);
        }
        // The person who sent a form reads its final document only when the
        // form lets them, even if a stage of the route also reached them.
        if (!$this->applicantMayOpen($tenantId, $callerId, $route)) {
            return Response::error('There is no final document yet', 404);
        }

        return $this->finalFile->forRoute($tenantId, (int) $route['id'], (string) $route['title'], $request);
    }

    /**
     * POST /api/v1/routes/{routeId}/final-document/retry — another try at a
     * final document that failed or is still waiting (WHIT-921), for a person
     * who may manage the route: who started it, or who may route documents
     * (a document) or manage forms (a form submission). The queue makes it.
     *
     * @param array<string, string> $params
     */
    public function retryFinalDocument(Request $request, array $params): Response
    {
        $resolved = $this->visibleRoute($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, $callerId, $route] = $resolved;

        if ($this->finaliser === null || $this->finalisations === null) {
            return Response::error('There is no final document to try again', 404);
        }
        if (!$this->canManageFinal($tenantId, $callerId, $route)) {
            return Response::error('Only somebody who may manage this route can try again', 403);
        }
        if (!$this->finaliser->retry($tenantId, (int) $route['id'])) {
            return Response::error('There is no final document to try again', 409);
        }

        return Response::json([
            'data' => RoutingPresenter::finalisation($this->finalisations->findForRoute($tenantId, (int) $route['id'])),
        ], 202);
    }

    /**
     * @param array<string, mixed>|null $finalisation
     * @return array<string, mixed>|null
     */
    private static function withRetry(?array $finalisation, bool $canManage): ?array
    {
        if ($finalisation === null) {
            return null;
        }

        return $finalisation + ['can_retry' => $canManage && $finalisation['status'] !== 'done'];
    }

    /**
     * Who may ask for another try at a route's final document.
     *
     * @param array<string, mixed> $route
     */
    private function canManageFinal(int $tenantId, int $callerId, array $route): bool
    {
        if (($route['created_by'] ?? null) !== null && (int) $route['created_by'] === $callerId) {
            return true;
        }
        $permission = ($route['subject_type'] ?? null) === FormSubmissionRouteSubject::TYPE
            ? CorePermissions::FORMS_MANAGE
            : CorePermissions::DOCUMENTS_ROUTE;

        return $this->roleChecker->hasPermissionForProfile($callerId, $permission, $tenantId)
            && \Whity\Mcp\Auth\McpCallerScope::permits(\Whity\Mcp\Auth\McpCallerScope::active(), $permission, false);
    }

    /**
     * False only for the person who sent a form whose final document the form
     * keeps from its applicants.
     *
     * @param array<string, mixed> $route
     */
    private function applicantMayOpen(int $tenantId, int $callerId, array $route): bool
    {
        if (($route['subject_type'] ?? null) !== FormSubmissionRouteSubject::TYPE) {
            return true;
        }
        $stmt = $this->db->prepare(
            'SELECT s.submitted_by_profile_id, f.final_document_to_applicant
               FROM form_submissions s
               JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.id = :id AND s.tenant_id = :tenant_id'
        );
        $stmt->execute([':id' => (int) $route['subject_id'], ':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['submitted_by_profile_id'] === null || (int) $row['submitted_by_profile_id'] !== $callerId) {
            return true;
        }

        // WHIT-1866: not before they were told that the signed one is ready.
        $certificate = (new RouteCertificateRepository($this->db))->find($tenantId, (int) $route['id']);

        return DbBool::of($row['final_document_to_applicant'] ?? true) && ($certificate === null || $certificate['told_at'] !== null);
    }

    /**
     * @param array<string, string> $params
     * @param bool $asReviewer whether being asked for an opinion is enough (WHIT-1712)
     * @return array{0: int, 1: int, 2: array<string, mixed>}|Response
     */
    private function visibleRoute(Request $request, array $params, bool $asReviewer = false): array|Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $callerId] = $ctx;

        $routeId = (int) ($params['routeId'] ?? 0);
        $route = $routeId > 0 ? $this->routes->findById($routeId, $tenantId) : null;
        if ($route === null
            || !$this->canView($tenantId, $callerId, (string) $route['subject_type'], (int) $route['subject_id'], $request->user, $asReviewer)) {
            return Response::error('Route not found', 404);
        }

        return [$tenantId, $callerId, $route];
    }

    private function canView(int $tenantId, int $callerId, string $type, int $subjectId, mixed $mcpUser = null, bool $asReviewer = false): bool
    {
        $effectiveUser = $mcpUser ?? \Whity\Mcp\Auth\McpCallerScope::active();

        if ($type === DocumentRouteSubject::TYPE) {
            $document = $this->documents->findById($subjectId, $tenantId);

            return $document !== null && $this->visibility->canView(
                $document,
                $callerId,
                ScopedPermissionSet::forProfile($this->roleChecker, $callerId, $tenantId),
            );
        }

        $provider = $this->subjects->get($type);
        if ($provider === null || $provider->title($tenantId, $subjectId) === null) {
            return false;
        }

        if ($this->recipients->hasAnyOnSubject($tenantId, $type, $subjectId, $callerId)) {
            return true;
        }
        // Whatever else they may read: a person asked for an opinion sees no trail.
        if ($this->opinions?->isOnlyReviewer($tenantId, $type, $subjectId, $callerId) === true) {
            return $asReviewer;
        }

        return $type === FormSubmissionRouteSubject::TYPE
            && $this->roleChecker->hasPermissionForProfile($callerId, CorePermissions::FORMS_READ, $tenantId)
            && \Whity\Mcp\Auth\McpCallerScope::permits($effectiveUser, CorePermissions::FORMS_READ, true);
    }

    /**
     * Display names for the people on these routes, limited to this workspace's
     * members: a reviewer reads who did what, by name, never by id.
     *
     * @param list<int> $ids
     * @return array<string, string>
     */
    private function names(int $tenantId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            'SELECT p.id, p.display_name FROM profiles p
              WHERE p.id IN (' . $placeholders . ')
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = ?)'
        );
        $stmt->execute([...$ids, $tenantId]);

        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(string) $row['id']] = trim((string) ($row['display_name'] ?? ''));
        }

        return \Whity\Core\Privacy\PrivatePeople::names($this->db, $names, $tenantId);
    }

    /** @return array{0: int, 1: int}|Response */
    private function context(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }
        $actor = $request->user;
        $callerId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;
        if ($callerId === null) {
            return Response::error('Authentication required', 401);
        }

        return [$tenantId, $callerId];
    }
}
