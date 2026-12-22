<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * Chats between private people and the staff who look after them, for both
 * sides (WHIT-1742, design section 51): `/api/me/private-chats`, and the
 * workspace's switch and limits at `/api/private-chats/settings`.
 *
 * The routes name no permission: the list is the whole check
 * ({@see PrivateGroups}), and a route without one is never offered to connected
 * AI apps. {@see guard()} also refuses an app, an agent, a service account and
 * an API key that comes anyway (section 51 §11).
 */
final class PrivateChatsApiHandler
{
    /** @param \Closure(int, int): bool $isAdmin whether this profile may change this workspace's settings: (tenant, profile) */
    public function __construct(
        private readonly PrivateGroups $groups,
        private readonly PrivateChatSettings $settings,
        private readonly \Closure $isAdmin,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => [
            'on' => $this->groups->on($tenantId),
            'groups' => $this->groups->mine($tenantId, $me),
            'lists' => $this->groups->withoutGroup($tenantId, $me, ($this->isAdmin)($tenantId, $me)),
        ]]));
    }

    /** @param array<string, string> $params */
    public function make(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request): Response {
            $body = JsonBody::parsed($request);
            $type = $body['type'] ?? null;
            $id = $body['id'] ?? null;
            if (!is_string($type) || !is_string($id)) {
                return Response::error('Say which list (type and id).', 422);
            }
            $made = $this->groups->make($tenantId, $me, ($this->isAdmin)($tenantId, $me), $type, $id);

            return Response::json(['data' => ['id' => $made['id']]], $made['created'] ? 201 : 200);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->groups->show($tenantId, $me, self::id($params))]));
    }

    /** @param array<string, string> $params */
    public function change(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->groups->change($tenantId, $me, self::id($params), JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function people(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->groups->names($tenantId, $me, self::id($params))]));
    }

    /** @param array<string, string> $params */
    public function messages(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $query = MessagesApiHandler::query($request);
            $after = (string) ($query['after'] ?? '');
            $before = (string) ($query['before'] ?? '');

            return Response::json(['data' => $this->groups->messages(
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

            return Response::json(['data' => $this->groups->post(
                $tenantId,
                $me,
                self::id($params),
                is_string($body['body'] ?? null) ? $body['body'] : '',
                is_string($clientId) ? $clientId : null,
            )], 201);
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
            $this->groups->read($tenantId, $me, self::id($params), $upTo);

            return Response::json(['data' => ['read' => $upTo]]);
        });
    }

    /** @param array<string, string> $params */
    public function settings(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me): Response {
            $this->adminsOnly($tenantId, $me);

            return Response::json(['data' => $this->settings->get($tenantId)]);
        });
    }

    /** @param array<string, string> $params */
    public function changeSettings(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request): Response {
            $this->adminsOnly($tenantId, $me);
            $before = $this->settings->get($tenantId);
            $now = $this->settings->change($tenantId, $me, JsonBody::parsed($request));
            $changed = array_filter($now, static fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH);
            if ($changed !== []) {
                $this->audit?->record('private_chat.settings_changed', ['tenant_id' => $tenantId, 'actor_user_id' => $me, 'metadata' => $changed]);
            }

            return Response::json(['data' => $now]);
        });
    }

    /** Where no plugin supplies a list there is nothing to set, so nothing to find. */
    private function adminsOnly(int $tenantId, int $me): void
    {
        if (!$this->groups->possible($tenantId)) {
            throw ChatException::notFound();
        }
        if (!($this->isAdmin)($tenantId, $me)) {
            throw new ChatException('Only administrators change this for the workspace.', 403);
        }
    }

    /** @param array<string, string> $params */
    private static function id(array $params): int
    {
        return (int) ($params['id'] ?? 0);
    }

    /** @param \Closure(int, int): Response $fn given the workspace and the person */
    private function guard(Request $request, \Closure $fn): Response
    {
        $user = $request->user;
        $tenantId = TenantContext::getTenantId();
        $me = is_object($user) ? ($user->profile_id ?? null) : null;
        if ($tenantId === null || $tenantId <= 0 || !is_int($me) || $me <= 0) {
            return Response::error('Unauthenticated', 401);
        }
        if (McpCallerScope::active() !== null || $request->isAgent() || ActiveApiKey::current() !== null
            || ($user->type ?? null) === 'mcp' || ($user->principal_kind ?? null) === McpPrincipal::KIND_AGENT) {
            return Response::error('Only people signed in to Whity can use these chats.', 403);
        }

        try {
            return $fn($tenantId, $me);
        } catch (ChatException $e) {
            return Response::error($e->plain(), $e->status());
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PrivateChatsApiHandler] request failed', $e);

            return Response::error('That did not work. Please try again.', 500);
        }
    }
}
