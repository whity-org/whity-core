<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Chat\PrivateChats\PrivateDirects;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\JsonBody;

/**
 * One to one between private people and staff, for both sides (WHIT-1743,
 * design section 51): `/api/me/private-chats/direct`, `/contacts` and
 * `/preferences`. Being on a list together is the whole check
 * ({@see PrivateDirects}).
 */
final class PrivateDirectsApiHandler extends PrivateChatsHandler
{
    public function __construct(private readonly PrivateDirects $directs)
    {
    }

    /** @param array<string, string> $params */
    public function contacts(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->directs->contacts($tenantId, $me)]));
    }

    /** @param array<string, string> $params */
    public function people(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->directs->peopleOf($tenantId, $me, self::id($params))]));
    }

    /** @param array<string, string> $params */
    public function preferences(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->directs->preferences($tenantId, $me)]));
    }

    /** @param array<string, string> $params */
    public function changePreferences(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->directs->changePreferences($tenantId, $me, JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->directs->mine($tenantId, $me)]));
    }

    /** @param array<string, string> $params */
    public function open(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request): Response {
            $with = JsonBody::parsed($request)['with'] ?? null;
            if (!is_int($with) || $with <= 0) {
                return Response::error('Say who the chat is with (with).', 422);
            }
            $chat = $this->directs->open($tenantId, $me, $with);

            return Response::json(['data' => ['id' => $chat['id']]], $chat['created'] ? 201 : 200);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->directs->show($tenantId, $me, self::id($params))]));
    }

    /** @param array<string, string> $params */
    public function messages(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $query = MessagesApiHandler::query($request);
            $after = (string) ($query['after'] ?? '');
            $before = (string) ($query['before'] ?? '');

            return Response::json(['data' => $this->directs->messages(
                $tenantId,
                $me,
                self::id($params),
                ctype_digit($after) ? (int) $after : null,
                ctype_digit($before) ? (int) $before : null,
            )]);
        });
    }

    /** @param array<string, string> $params */
    public function post(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $clientId = $body['client_id'] ?? null;
            $quotes = $body['quote_message_id'] ?? null;
            if ($quotes !== null && !is_int($quotes)) {
                return Response::error('quote_message_id is the id of a message.', 422);
            }

            return Response::json(['data' => $this->directs->post(
                $tenantId,
                $me,
                self::id($params),
                is_string($body['body'] ?? null) ? $body['body'] : '',
                is_string($clientId) ? $clientId : null,
                $quotes,
                self::files($body),
            )], 201);
        });
    }

    /** @param array<string, string> $params */
    public function notify(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $level = JsonBody::parsed($request)['level'] ?? null;
            $this->directs->notify($tenantId, $me, self::id($params), $level);

            return Response::json(['data' => ['level' => $level]]);
        });
    }

    /** @param array<string, string> $params */
    public function read(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $upTo = JsonBody::parsed($request)['message_id'] ?? null;
            if (!is_int($upTo) || $upTo <= 0) {
                return Response::error('Say which message was read last (message_id).', 422);
            }
            $this->directs->read($tenantId, $me, self::id($params), $upTo);

            return Response::json(['data' => ['read' => $upTo]]);
        });
    }
}
