<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\DocumentPeople;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\RouteCertificateRepository;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\DocumentRouteSubject;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteAdministrators;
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
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionEvents;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\ScopedPermissionSet;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Text\SearchText;
use Whity\Sdk\Hooks\Events;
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
 *   GET  /api/v1/routes/{routeId}/move-to              who a step nobody can answer may go to (WHIT-2118)
 *   POST /api/v1/routes/{routeId}/move-to              an administrator gives it to one of them
 *   POST /api/v1/routes/{routeId}/end                  or ends what was sent back to somebody who is gone (WHIT-2132)
 *   GET  /api/v1/routes/{routeId}/files/{fileId}       a file on the subject, now or in an earlier version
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
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?HookManager $hooks = null,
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
        if (!$this->mayRead($tenantId, $callerId, $type, $subjectId, null, true)) {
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
                'can_send_back' => $this->router->sendsBackTo($tenantId, $route) !== null,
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
     * content is read as a sheet answers with the sheet's own rows and lines, and a
     * form's file questions with what happened to each file (WHIT-2337).
     *
     * @param array<string, mixed> $route
     * @return array{seen_version: ?int, seen_at?: string, current_version: ?int, changes: list<array<string, mixed>>}
     */
    private function changedSince(RouteSubjectChanges $changes, int $tenantId, string $type, int $subjectId, array $route, int $callerId, bool $showsValue): array
    {
        $since = $changes->since($tenantId, $route, $callerId);
        if ($type === FormSubmissionRouteSubject::TYPE && $this->submissions !== null && $since['changes'] !== []) {
            return [
                'seen_at' => $this->versions->recordedAt($tenantId, $type, $subjectId, (int) $since['seen_version']),
                'changes' => $this->submissions->changesForReviewer($tenantId, $subjectId, $since['changes'], $this->sentAnswers($tenantId, $subjectId)),
            ] + $since;
        }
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
                422,
                ['code' => 'not_with_you']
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

    /**
     * Why {@see self::act()} would refuse this before looking at the route's rules,
     * or null (WHIT-2357): a stranger, or a send-back with nothing to say. Nothing
     * is written, and acting checks everything.
     *
     * @param array<string, mixed> $params
     */
    public function actRefusal(Request $request, array $params): ?Response
    {
        $resolved = $this->visibleRoute($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        $parsed = DocumentRoutingApiHandler::parseAct($request);
        if ($parsed instanceof Response) {
            return $parsed;
        }

        return $parsed['action'] === RouteAction::SENT_BACK && trim((string) $parsed['note']) === ''
            ? Response::error('Say what needs to change. The note goes to the author with the item.', 422, ['code' => 'what_to_change'])
            : null;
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
        // The caller stands in for whoever has it, but sent it themselves.
        $ownRequestWith = $this->recipients->ownRequestHeldBy($tenantId, $routeId, $callerId);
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
            'stuck' => $this->stuck($request, $tenantId, $callerId, $route),
            'own_request_with' => $ownRequestWith === null ? null : $this->recipients->memberName($tenantId, $ownRequestWith),
        ]]);
    }

    /**
     * The step nobody can answer any more, and what the caller may do about it
     * (WHIT-2118). Null while somebody can.
     *
     * @param array<string, mixed> $route
     * @return array{step_id: int, stage: ?string, sent_back: bool, can_move: bool, can_take_back: bool, can_end: bool}|null
     */
    private function stuck(Request $request, int $tenantId, int $callerId, array $route): ?array
    {
        $step = $this->recipients->stuckSteps($tenantId, (int) $route['id'])[0] ?? null;

        if ($step === null) {
            return null;
        }
        $mayMove = $this->mayMove($request, $tenantId, $callerId, $route);

        return [
            'step_id' => $step['step_id'],
            'stage' => $step['label'] !== '' ? $step['label'] : null,
            // Back with whoever sent it, for changes (WHIT-2132). Only a form can be changed by somebody else.
            'sent_back' => $step['sent_back'],
            'can_move' => $mayMove && (!$step['sent_back'] || $route['document_id'] === null),
            'can_take_back' => $this->router->mayTakeBackStuck($tenantId, $callerId, $route),
            'can_end' => $mayMove && $this->router->mayEndSentBack($tenantId, $route),
        ];
    }

    /**
     * Whoever hears that nobody can do a step ({@see RouteAdministrators}): a
     * person signed in to Whity, never an AI app or an API key.
     *
     * @param array<string, mixed> $route
     */
    private function mayMove(Request $request, int $tenantId, int $callerId, array $route): bool
    {
        return GivenPermissionsApiHandler::isSignedInPerson($request)
            && RouteAdministrators::isOne($this->db, $this->roleChecker, $tenantId, $callerId, RouteAdministrators::isForm((string) $route['subject_type']));
    }

    /**
     * The route, for somebody who may move its step. They need not be allowed to
     * read what is on it (WHIT-2133): nothing here says what that is.
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: int, 2: array<string, mixed>}|Response
     */
    public function lookedAfter(Request $request, array $params): array|Response
    {
        $ctx = $this->context($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $route = $this->routes->findById((int) ($params['routeId'] ?? 0), $ctx[0]);
        $resolved = $route !== null && $this->mayMove($request, $ctx[0], $ctx[1], $route)
            ? [...$ctx, $route]
            : $this->visibleRoute($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        if (!GivenPermissionsApiHandler::isSignedInPerson($request)) {
            return Response::error('Only a person signed in to Whity can do this.', 403, ['code' => 'person_only']);
        }

        return $this->mayMove($request, ...$resolved)
            ? $resolved
            : Response::error('Only an administrator can move this to somebody.', 403, ['code' => 'administrator_only']);
    }

    /** People offered at once; a search narrows them. */
    private const MOVE_TO = 20;

    /** People looked at for one answer, however large the workspace: each takes several questions. */
    private const LOOKED_AT = 100;

    /**
     * GET /api/v1/routes/{routeId}/move-to?q=…&item_id=… — who a step nobody can
     * answer may go to; with `item_id`, who one person's item may go to (WHIT-2133).
     *
     * @param array<string, string> $params
     */
    public function moveChoices(Request $request, array $params): Response
    {
        $resolved = $this->lookedAfter($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, $callerId, $route] = $resolved;
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $itemId = $query['item_id'] ?? $_GET['item_id'] ?? null;
        $step = $itemId === null
            ? ($this->recipients->stuckSteps($tenantId, (int) $route['id'])[0] ?? null)
            : $this->stepOfItem($tenantId, (int) $route['id'], is_numeric($itemId) ? (int) $itemId : 0);
        $people = [];
        $more = false;
        if ($step !== null) {
            // From the path or from the server, as bySubject() reads it.
            $words = $query['q'] ?? $_GET['q'] ?? null;
            $q = SearchText::fold(is_string($words) ? $words : '');
            $ids = $this->membersNamed($tenantId, $q);
            $more = count($ids) > self::LOOKED_AT;
            $ids = array_slice($ids, 0, self::LOOKED_AT);
            $names = (new DocumentPeople($this->db))->names($tenantId, $ids);
            $deciders = $step['sent_back'] ? $this->router->askedToDecide($tenantId, $route) : [];
            foreach ($ids as $id) {
                $name = $names[$id] ?? null;
                // Matched once more on the name that is shown: a private person's own name finds nobody.
                if ($name === null || in_array($id, $deciders, true) || ($q !== '' && !str_contains(SearchText::fold($name), $q)) || !$this->router->mayBeGiven($tenantId, $route, $step['step_id'], $step['cohort_event_id'], $id)
                    || ($step['sent_back'] && !$this->mayOpenForm($tenantId, $route, $id))) {
                    continue;
                }
                if (count($people) === self::MOVE_TO) {
                    $more = true;
                    break;
                }
                $people[] = ['id' => $id, 'name' => $name];
            }
        }

        return Response::json(['data' => ['step_id' => $step['step_id'] ?? null, 'people' => $people, 'more' => $more]]);
    }

    /**
     * What an open item waits at, as {@see RouteRecipientRepository::stuckSteps()} gives it.
     *
     * @return array{step_id: int, cohort_event_id: int, sent_back: bool}|null
     */
    private function stepOfItem(int $tenantId, int $routeId, int $itemId): ?array
    {
        $item = $this->recipients->findById($itemId, $tenantId);

        return $item === null || (int) $item['route_id'] !== $routeId || $item['closed_by_event_id'] !== null
            || $item['role'] !== RouteRecipientRepository::ROLE_STEP
            ? null
            : ['step_id' => (int) $item['step_id'], 'cohort_event_id' => (int) $item['created_by_event_id'], 'sent_back' => false];
    }

    /**
     * Members in the order of their names, one more than are looked at. Whoever has
     * no name is found by their address, as {@see DocumentPeople::names()} shows it.
     *
     * @return list<int>
     */
    private function membersNamed(int $tenantId, string $folded): array
    {
        $name = "COALESCE(NULLIF(TRIM(p.display_name), ''), pe.email)";
        $match = $folded === '' ? '' : ' AND ' . SearchText::sqlFold($name) . " LIKE :pattern ESCAPE '\\'";
        $stmt = $this->db->prepare(
            "SELECT p.id FROM profiles p
               LEFT JOIN profile_emails pe ON pe.profile_id = p.id AND pe.is_primary = TRUE
              WHERE p.status <> 'inactive'
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = :tenant_id
                                                          AND m.status = 'active' AND m.kind = 'member'){$match}
              ORDER BY LOWER({$name}), p.id
              LIMIT " . (self::LOOKED_AT + 1)
        );
        $stmt->execute([':tenant_id' => $tenantId] + ($folded === '' ? [] : [':pattern' => SearchText::containsPattern($folded)]));

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * POST /api/v1/routes/{routeId}/move-to {step_id, profile_id, reason, item_id?}
     *
     * With `item_id`, it moves from one person who may still answer (WHIT-2133).
     *
     * @param array<string, string> $params
     */
    public function moveTo(Request $request, array $params): Response
    {
        $resolved = $this->lookedAfter($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, $callerId, $route] = $resolved;
        $body = json_decode($request->getBody(), true);
        $stepId = is_array($body) ? ($body['step_id'] ?? null) : null;
        $profileId = is_array($body) ? ($body['profile_id'] ?? null) : null;
        $reason = is_array($body) && is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        if (!is_int($stepId) || !is_int($profileId)) {
            return Response::error('Choose who it goes to.', 422, ['code' => 'choose_somebody', 'field' => 'profile_id']);
        }
        if (mb_strlen($reason) > DocumentRoutingApiHandler::MAX_NOTE_LENGTH) {
            return Response::error('The reason is too long.', 422, ['code' => 'reason_long', 'field' => 'reason']);
        }
        $itemId = $body['item_id'] ?? null;
        if ($itemId !== null && !is_int($itemId)) {
            return Response::error("'item_id' must be a number.", 422, ['field' => 'item_id']);
        }
        $item = $itemId === null ? null : $this->recipients->findById($itemId, $tenantId);
        $from = $item['profile_id'] ?? null;
        // What goes on record is the step the item is at, never a number that was sent along.
        if ($item !== null && (int) $item['step_id'] !== $stepId) {
            return Response::error('This is not at that step. Look at it again.', 422, ['code' => 'moved_on', 'field' => 'step_id']);
        }
        $step = $itemId === null ? ($this->recipients->stuckSteps($tenantId, (int) $route['id'])[0] ?? null) : null;
        if (($step['sent_back'] ?? false) && !$this->mayOpenForm($tenantId, $route, $profileId)) {
            return Response::error('They may not fill in this form, so they can’t change it. Choose somebody else.', 422, ['code' => 'can_not_fill_in', 'field' => 'profile_id']);
        }
        try {
            $itemId === null
                ? $this->router->moveTo($tenantId, $callerId, $route, $stepId, $profileId, $reason)
                : $this->router->handOver($tenantId, $callerId, $route, $itemId, $profileId, $reason);
        } catch (RoutingRejectedException $e) {
            return RoutingPresenter::refused($e);
        }
        // Who moved it, from whom and to whom. The reason is on the item's own record, for those who may read it.
        $this->audit?->record('document.route.handed_over', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $callerId,
            'target_type' => 'document_route',
            'target_id' => (int) $route['id'],
            'metadata' => ['profile_id' => $callerId, 'from_profile_id' => $from, 'to_profile_id' => $profileId, 'step_id' => $stepId, 'to_themselves' => $profileId === $callerId],
        ]);

        return Response::json(['data' => ['step_id' => $stepId, 'profile_id' => $profileId]]);
    }

    /**
     * Whether this person could open the form to change its answers (WHIT-2132).
     *
     * @param array<string, mixed> $route
     */
    private function mayOpenForm(int $tenantId, array $route, int $profileId): bool
    {
        $submission = $this->submissionRows()->find($tenantId, (int) $route['subject_id']);
        if ($submission === null) {
            return false;
        }
        $form = (new FormRepository($this->db))->find($tenantId, (int) $submission['form_id']);

        return $form !== null && ($this->roleChecker->hasPermissionForProfile($profileId, CorePermissions::FORMS_SUBMIT, $tenantId)
            || MemberFormsApiHandler::openToSignedIn($form));
    }

    private function submissionRows(): FormSubmissionRepository
    {
        return new FormSubmissionRepository($this->db);
    }

    /**
     * POST /api/v1/routes/{routeId}/end {reason} — end what was sent back to
     * somebody who has no access any more (WHIT-2132).
     *
     * @param array<string, string> $params
     */
    public function end(Request $request, array $params): Response
    {
        $resolved = $this->lookedAfter($request, $params);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$tenantId, $callerId, $route] = $resolved;
        $body = json_decode($request->getBody(), true);
        $reason = is_array($body) && is_string($body['reason'] ?? null) ? trim($body['reason']) : '';
        if (mb_strlen($reason) > DocumentRoutingApiHandler::MAX_NOTE_LENGTH) {
            return Response::error('The reason is too long.', 422, ['code' => 'reason_long', 'field' => 'reason']);
        }
        $form = $route['subject_type'] === FormSubmissionRouteSubject::TYPE;
        $id = (int) $route['subject_id'];
        try {
            $this->router->endSentBack($tenantId, $callerId, $route, $reason, fn (): bool => $this->submissionRows()->markEnded($tenantId, $id, $callerId));
        } catch (RoutingRejectedException $e) {
            return RoutingPresenter::refused($e);
        }
        if ($form) {
            $this->audit?->record('forms.submission_withdrawn', [
                'tenant_id' => $tenantId,
                'actor_user_id' => $callerId,
                'target_type' => 'form_submission',
                'target_id' => $id,
                'metadata' => ['profile_id' => $callerId, 'route_id' => (int) $route['id'], 'sender_gone' => true],
            ]);
            $formId = (int) ($this->submissionRows()->find($tenantId, $id)['form_id'] ?? 0);
            SubmissionEvents::announce($this->hooks, Events::SUBMISSION_WITHDRAWN, $tenantId, $id, $formId, $callerId);
        }

        return Response::json(['data' => ['ended' => true]]);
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

    /** @return list<array<mixed>> the answers of each recorded version of a submission, oldest first */
    private function sentAnswers(int $tenantId, int $submissionId): array
    {
        return array_map(
            static fn (array $version): array => is_array($version['data']) && is_array($version['data']['values'] ?? null) ? $version['data']['values'] : [],
            $this->versions->listForSubject($tenantId, FormSubmissionRouteSubject::TYPE, $submissionId),
        );
    }

    /**
     * GET /api/v1/routes/{routeId}/files/{fileId} — a file attached to the
     * form submission a route travels on, for a reviewer who may read it. Also
     * one that an earlier version of it names (WHIT-2337), by the same rule.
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

        return $this->submissions->fileForReviewer($tenantId, (int) $route['subject_id'], (int) ($params['fileId'] ?? 0), $this->sentAnswers($tenantId, (int) $route['subject_id']));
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
            return Response::error('There is no final document to try again', 404, ['code' => 'final_nothing_to_retry']);
        }
        if (!$this->canManageFinal($tenantId, $callerId, $route)) {
            return Response::error('Only somebody who may manage this route can try again', 403, ['code' => 'final_not_yours']);
        }
        if (!$this->finaliser->retry($tenantId, (int) $route['id'])) {
            return Response::error('There is no final document to try again', 409, ['code' => 'final_nothing_to_retry']);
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
            || !$this->mayRead($tenantId, $callerId, (string) $route['subject_type'], (int) $route['subject_id'], $request->user, $asReviewer)) {
            return Response::error('Route not found', 404);
        }

        return [$tenantId, $callerId, $route];
    }

    public function mayRead(int $tenantId, int $callerId, string $type, int $subjectId, mixed $mcpUser = null, bool $asReviewer = false): bool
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
