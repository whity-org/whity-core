<?php

declare(strict_types=1);

namespace Whity\Api;

use Closure;
use Throwable;
use Whity\Core\Assistant\AssistantRefusedException;
use Whity\Core\Assistant\AssistantTasks;
use Whity\Core\Assistant\Briefing;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * The Whity app's own routes (WHIT-1633): the morning briefing and the work a
 * person hands to their assistant.
 *
 *   GET  /api/me/briefing          what needs the caller today, one line per area
 *   GET  /api/me/assistant/tasks   their hand-offs, newest first
 *   POST /api/me/assistant/tasks   {kind}: hand one over; it runs now, as their
 *                                  assistant agent, and answers where it stands
 *
 * Self-scoped like the rest of `/api/me`: every read and write takes the
 * caller's own workspace and profile, so it needs no permission of its own;
 * each area and each call checks the person's permissions itself. Kept off
 * the MCP surface (no schema): an agent never hands work to an agent, and
 * never reads a person's briefing. A caller that is an agent is refused.
 */
final class AssistantApiHandler
{
    /** @param Closure(int, int): ?string $firstName tenant, profile */
    public function __construct(
        private readonly Briefing $briefing,
        private readonly AssistantTasks $tasks,
        private readonly Closure $firstName,
    ) {
    }

    /** @param array<string, string> $params */
    public function briefing(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;

        $name = null;
        try {
            $name = ($this->firstName)($tenantId, $profileId);
        } catch (Throwable) {
            // the greeting goes without a name
        }

        return Response::json(['data' => ['name' => $name] + $this->briefing->for($tenantId, $profileId)], 200);
    }

    /** @param array<string, string> $params */
    public function tasks(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }

        return Response::json(['data' => $this->tasks->list($caller[0], $caller[1])], 200);
    }

    /** @param array<string, string> $params */
    public function start(Request $request, array $params = []): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        $body = json_decode($request->getBody(), true);
        $kind = is_array($body) ? ($body['kind'] ?? null) : null;
        if (!is_string($kind) || $kind === '') {
            return Response::error('Say what to do: kind is one of ' . implode(', ', AssistantTasks::KINDS), 422);
        }
        try {
            return Response::json(['data' => $this->tasks->start($caller[0], $caller[1], $kind)], 201);
        } catch (AssistantRefusedException $e) {
            return Response::error($e->getMessage(), $e->status);
        }
    }

    /** @return array{0: int, 1: int}|Response */
    private function caller(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profile = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $profile === null) {
            return Response::error('Unauthenticated', 401);
        }
        if (is_object($actor) && is_string($actor->agent_principal_id ?? null) && $actor->agent_principal_id !== '') {
            return Response::error('This is for a person, not an agent', 403);
        }

        return [$tenantId, $profile];
    }
}
