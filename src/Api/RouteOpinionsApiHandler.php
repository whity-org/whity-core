<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\Routing\RoutingPresenter;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * Opinions on a form submission while it is on a step (WHIT-1712).
 *
 *   GET  /api/v1/routes/{routeId}/opinions       what was asked and answered
 *   POST /api/v1/routes/{routeId}/opinions       ask people
 *   POST /api/v1/routes/{routeId}/opinion-notes  choose about several notes at once
 *   POST /api/v1/route-opinions/{id}/cancel      take a request back
 *   POST /api/v1/route-opinions/{id}/note        keep, edit or remove a note
 *   POST /api/v1/route-opinions/{id}/answer      the reviewer's opinion
 *
 * Session-gated with no permission, like the routes themselves: holding the step
 * is what lets a person ask, and being asked is what lets a person answer.
 * Everybody else gets the 404 of a request that does not exist, whatever
 * permissions they hold. A reviewer reads their own request with the submission
 * ({@see RoutesApiHandler::bySubject()}).
 */
final class RouteOpinionsApiHandler
{
    private const MAX_CHOICES = 200;

    public function __construct(
        private readonly RouteOpinions $opinions,
        /** WHIT-1856: who was invited is shown to people who may read invitations. Without it, only how many. */
        private readonly ?RoleChecker $roleChecker = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params): Response
    {
        return $this->with($request, fn (int $tenantId, int $callerId): Response => $this->shown($tenantId, $callerId, (int) ($params['routeId'] ?? 0), 200));
    }

    /** @param array<string, string> $params */
    public function ask(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $routeId = (int) ($params['routeId'] ?? 0);
            $asked = $this->asked($request, $tenantId, $callerId, $routeId);
            if ($asked instanceof Response) {
                return $asked;
            }
            $this->opinions->ask($tenantId, $callerId, $routeId, $asked['reviewers'], $asked['days'], $asked['message'], $asked['seen']);

            return $this->shown($tenantId, $callerId, $routeId, 201);
        });
    }

    /**
     * Why {@see self::ask()} would refuse this now, or null (WHIT-2357): nobody is
     * asked to approve a request that can't be made. Nothing is written.
     *
     * @param array<string, mixed> $params
     */
    public function askRefusal(Request $request, array $params): ?Response
    {
        $answer = $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $routeId = (int) ($params['routeId'] ?? 0);
            $asked = $this->asked($request, $tenantId, $callerId, $routeId);
            $askable = $asked instanceof Response ? null : $this->opinions->askable($tenantId, $callerId, $routeId);

            return match (true) {
                $asked instanceof Response => $asked,
                $askable === null => Response::error('Only the person holding this now can do that. It may have moved on.', 422, ['code' => 'not_with_you']),
                $asked['reviewers'] === [] => Response::error('Choose at least one person to ask.', 422, ['code' => 'choose_who_to_ask']),
                array_diff($asked['reviewers'], array_keys($askable['people'])) !== [] => Response::error('One of these people cannot be asked for an opinion here.', 422, ['code' => 'can_not_be_asked']),
                array_intersect($asked['reviewers'], $askable['asked']) !== [] => Response::error('One of these people has already been asked and has not answered yet.', 422, ['code' => 'asked_already']),
                default => Response::json([]),
            };
        });

        return $answer->getStatusCode() >= 400 ? $answer : null;
    }

    /** @return Response|array{reviewers: list<int>, days: ?int, message: ?string, seen: ?int} */
    private function asked(Request $request, int $tenantId, int $callerId, int $routeId): Response|array
    {
        if ($this->opinions->forCoordinator($tenantId, $callerId, $routeId) === null) {
            return Response::error('Not found', 404);
        }
        $body = JsonBody::parsed($request);
        $reviewers = [];
        $given = $body['reviewers'] ?? null;
        foreach (is_array($given) && array_is_list($given) ? $given : [null] as $id) {
            if (!is_int($id)) {
                return Response::error("'reviewers' must be a list of people", 422);
            }
            $reviewers[] = $id;
        }
        $days = $body['days'] ?? null;
        if ($days !== null && !is_int($days)) {
            return Response::error("'days' must be a whole number", 422);
        }
        $message = $body['message'] ?? null;
        if ($message !== null && !is_string($message)) {
            return Response::error("'message' must be text", 422);
        }
        $seen = $body['seen'] ?? null;
        if ($seen !== null && !is_int($seen)) {
            return Response::error("'seen' must be the route's 'state', a whole number", 422);
        }

        return ['reviewers' => $reviewers, 'days' => $days, 'message' => $message, 'seen' => $seen];
    }

    /**
     * Keep, reword or leave out any of an application's notes, all in one go
     * (WHIT-2357). One that can't be done changes none of them.
     *
     * @param array<string, string> $params
     */
    public function chooseNotes(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $routeId = (int) ($params['routeId'] ?? 0);
            $choices = self::choices($request);
            if ($choices instanceof Response) {
                return $choices;
            }

            return $this->opinions->decideSeveral($tenantId, $callerId, $routeId, $choices)
                ? $this->shown($tenantId, $callerId, $routeId, 200)
                : Response::error('Not found', 404);
        });
    }

    /**
     * Why {@see self::chooseNotes()} would refuse this now, or null. Nothing is written.
     *
     * @param array<string, mixed> $params
     */
    public function chooseNotesRefusal(Request $request, array $params): ?Response
    {
        $answer = $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $choices = self::choices($request);
            if ($choices instanceof Response) {
                return $choices;
            }

            return $this->opinions->decideSeveral($tenantId, $callerId, (int) ($params['routeId'] ?? 0), $choices, true)
                ? Response::json([])
                : Response::error('Not found', 404);
        });

        return $answer->getStatusCode() >= 400 ? $answer : null;
    }

    /** @return Response|non-empty-list<array{opinion_id: int, part: ?string, decision: string, text: ?string, seen: ?int}> */
    private static function choices(Request $request): Response|array
    {
        $given = JsonBody::parsed($request)['choices'] ?? null;
        $choices = [];
        foreach (is_array($given) && array_is_list($given) ? $given : [] as $one) {
            $part = is_array($one) ? ($one['part'] ?? null) : null;
            $text = is_array($one) ? ($one['text'] ?? null) : null;
            $seen = is_array($one) ? ($one['seen'] ?? null) : null;
            if (!is_array($one) || !is_int($one['opinion_id'] ?? null) || !is_string($one['decision'] ?? null)
                || ($part !== null && !is_string($part)) || ($text !== null && !is_string($text)) || ($seen !== null && !is_int($seen))) {
                return Response::error("Each of 'choices' needs an 'opinion_id' and a 'decision'; 'part' and 'text' are text, and 'seen' the opinion's 'state'", 422);
            }
            $choices[] = ['opinion_id' => $one['opinion_id'], 'part' => $part, 'decision' => $one['decision'], 'text' => $text, 'seen' => $seen];
        }

        return $choices === [] || count($choices) > self::MAX_CHOICES
            ? Response::error("'choices' must be a list of 1 to " . self::MAX_CHOICES, 422)
            : $choices;
    }

    /** @param array<string, string> $params */
    public function cancel(Request $request, array $params): Response
    {
        return $this->with($request, fn (int $tenantId, int $callerId): Response => self::done(
            $this->opinions->cancel($tenantId, $callerId, (int) ($params['id'] ?? 0))
        ));
    }

    /** @param array<string, string> $params */
    public function note(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $decision = $body['decision'] ?? null;
            $text = $body['text'] ?? null;
            if (!is_string($decision) || ($text !== null && !is_string($text))) {
                return Response::error("'decision' is required, and 'text' must be text", 422);
            }
            $part = $body['part'] ?? null;
            $seen = $body['seen'] ?? null;
            if (($part !== null && !is_string($part)) || ($seen !== null && !is_int($seen))) {
                return Response::error("'part' must be text, and 'seen' the opinion's 'state'", 422);
            }

            return self::done($this->opinions->decide($tenantId, $callerId, (int) ($params['id'] ?? 0), $decision, $text, $part, $seen));
        });
    }

    /** @param array<string, string> $params */
    public function answer(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            if (array_key_exists('overall', $body)) {
                return $this->answerInParts($tenantId, $callerId, (int) ($params['id'] ?? 0), $body);
            }
            $text = $body['text'] ?? null;
            if ($text !== null && !is_string($text)) {
                return Response::error("'text' must be text", 422);
            }

            return self::done($this->opinions->answer($tenantId, $callerId, (int) ($params['id'] ?? 0), $text));
        });
    }

    /** @param array<mixed> $body */
    private function answerInParts(int $tenantId, int $callerId, int $id, array $body): Response
    {
        $written = $body['parts'] ?? [];
        $seen = $body['seen_version'] ?? null;
        if (!is_string($body['overall']) || !is_array($written) || !array_is_list($written) || ($seen !== null && !is_int($seen))) {
            return Response::error("'overall' must be text, 'parts' a list, and 'seen_version' a whole number", 422);
        }
        $parts = [];
        foreach ($written as $one) {
            if (!is_array($one) || !is_string($one['part'] ?? null) || !is_string($one['text'] ?? null)) {
                return Response::error("Each of 'parts' needs a 'part' and a 'text'", 422);
            }
            $parts[] = ['part' => $one['part'], 'text' => $one['text']];
        }

        return self::done($this->opinions->answerInParts($tenantId, $callerId, $id, $body['overall'], $parts, $seen));
    }

    private function shown(int $tenantId, int $callerId, int $routeId, int $status): Response
    {
        $seesInvitations = McpCallerScope::permits(McpCallerScope::active(), CorePermissions::USERS_READ, true)
            && ($this->roleChecker?->hasPermissionForProfile($callerId, CorePermissions::USERS_READ, $tenantId) ?? false);
        $data = $this->opinions->forCoordinator($tenantId, $callerId, $routeId, $seesInvitations);

        return $data === null ? Response::error('Not found', 404) : Response::json(['data' => $data], $status);
    }

    private static function done(bool $found): Response
    {
        return $found ? Response::json(['data' => ['ok' => true]]) : Response::error('Not found', 404);
    }

    /** @param \Closure(int, int): Response $answer */
    private function with(Request $request, \Closure $answer): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 400);
        }
        $actor = $request->user;
        if (!is_object($actor) || !isset($actor->profile_id) || !is_int($actor->profile_id)) {
            return Response::error('Authentication required', 401);
        }
        try {
            return $answer($tenantId, $actor->profile_id);
        } catch (RoutingRejectedException $e) {
            return RoutingPresenter::refused($e);
        }
    }
}
