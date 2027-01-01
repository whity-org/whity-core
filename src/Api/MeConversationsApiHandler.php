<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatGuests;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Conversations a person takes part in as a guest, in any workspace (design
 * 45 §9.1, MK10, WHIT-1594): `/api/me/conversations`. The customer of an
 * order, the courier delivering it and a vendor on the same platform talk with
 * the workspace that owns the order.
 *
 * Session-gated and unpermissioned, like the other `/api/me` routes: the
 * caller's own guest row is the whole check ({@see ChatGuests::access()}),
 * whichever workspace the session is in. A conversation the caller is not a
 * guest in, has left, or that closed more than 30 days ago answers 404.
 */
final class MeConversationsApiHandler
{
    public function __construct(private readonly ChatGuests $guests)
    {
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $me): Response => Response::json(['data' => $this->guests->listFor($me)]));
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $me): Response => Response::json(['data' => $this->guests->show($me, (int) ($params['id'] ?? 0))]));
    }

    /** @param array<string, string> $params */
    public function messages(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $me) use ($request, $params): Response {
            $query = MessagesApiHandler::query($request);
            $after = (string) ($query['after'] ?? '');
            $before = (string) ($query['before'] ?? '');

            return Response::json(['data' => $this->guests->messages(
                $me,
                (int) ($params['id'] ?? 0),
                ctype_digit($after) ? (int) $after : null,
                ctype_digit($before) ? (int) $before : null,
            )]);
        });
    }

    /** @param array<string, string> $params */
    public function post(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $me) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $clientId = $body['client_id'] ?? null;

            return Response::json(['data' => $this->guests->post(
                $me,
                (int) ($params['id'] ?? 0),
                is_string($body['body'] ?? null) ? $body['body'] : '',
                is_string($clientId) ? $clientId : null,
            )], 201);
        });
    }

    /** @param array<string, string> $params */
    public function read(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $me) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $upTo = $body['message_id'] ?? null;
            if (!is_int($upTo) || $upTo <= 0) {
                return Response::error('Say which message was read last (message_id).', 422);
            }
            $this->guests->markRead($me, (int) ($params['id'] ?? 0), $upTo);

            return Response::json(['data' => ['read' => $upTo]]);
        });
    }

    /** @param callable(int): Response $fn */
    private function guard(Request $request, callable $fn): Response
    {
        $user = $request->user;
        $profileId = is_object($user) ? ($user->profile_id ?? null) : null;
        if (TenantContext::getTenantId() === null || !is_int($profileId) || $profileId <= 0) {
            return Response::error('Unauthenticated', 401);
        }

        try {
            return $fn($profileId);
        } catch (ChatException $e) {
            return Response::error($e->plain(), $e->status(), $e->details());
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[MeConversationsApiHandler] request failed', $e);

            return Response::error('That did not work. Please try again.', 500);
        }
    }
}
