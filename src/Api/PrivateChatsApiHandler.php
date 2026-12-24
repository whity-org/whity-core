<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\Invites\ChatListInvites;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\JsonBody;

/**
 * Chats between private people and the staff who look after them, for both
 * sides (WHIT-1742, design section 51): `/api/me/private-chats`, and the
 * workspace's switch and limits at `/api/private-chats/settings`.
 *
 * The routes name no permission: the list is the whole check
 * ({@see PrivateGroups}), and a route without one is never offered to connected
 * AI apps ({@see PrivateChatsHandler}).
 */
final class PrivateChatsApiHandler extends PrivateChatsHandler
{
    /** @param \Closure(int, int): bool $isAdmin whether this profile may change this workspace's settings: (tenant, profile) */
    public function __construct(
        private readonly PrivateGroups $groups,
        private readonly PrivateChatSettings $settings,
        private readonly \Closure $isAdmin,
        private readonly ?AuditLogger $audit = null,
        private readonly ?ChatListInvites $invites = null,
        private readonly ?ChatListRegistry $registry = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me): Response {
            $on = $this->groups->on($tenantId);

            return Response::json(['data' => [
                'on' => $on,
                'groups' => $this->groups->mine($tenantId, $me),
                'lists' => $this->groups->withoutGroup($tenantId, $me, ($this->isAdmin)($tenantId, $me)),
                // Headings, which name nobody and no list.
                'labels' => ($on ? $this->registry?->labels($tenantId) : null) ?? ['section' => null, 'people' => null],
            ]]);
        });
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
                self::files($body),
            )], 201);
        });
    }

    /** @param array<string, string> $params */
    public function notify(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $level = JsonBody::parsed($request)['level'] ?? null;
            $this->groups->notify($tenantId, $me, self::id($params), $level);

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
            $this->groups->read($tenantId, $me, self::id($params), $upTo);

            return Response::json(['data' => ['read' => $upTo]]);
        });
    }

    /** @param array<string, string> $params */
    public function settings(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me): Response {
            $this->adminsOnly($tenantId, $me);

            return Response::json(['data' => $this->settings->get($tenantId) + $this->besides($tenantId, $me)]);
        });
    }

    /**
     * Before somebody shortens how long chats are kept: how many would be deleted a week later.
     *
     * @param array<string, string> $params
     */
    public function keeping(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request): Response {
            $this->adminsOnly($tenantId, $me);

            return Response::json(['data' => ['chats' => $this->settings->wouldPlan($tenantId, MessagesApiHandler::query($request)['keep_months'] ?? null, time())]]);
        });
    }

    /** @param array<string, string> $params */
    public function changeSettings(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request): Response {
            $this->adminsOnly($tenantId, $me);
            $before = $this->settings->get($tenantId);
            $body = JsonBody::parsed($request);
            $contact = array_key_exists('outside_contact', $body) ? [$body['outside_contact']] : [];
            unset($body['outside_contact']);
            // All of it or nothing: a contact that is refused keeps the rest as it was.
            $now = $this->settings->changeAll($tenantId, $me, $body, $contact);
            $changed = array_filter($now, static fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH);
            if ($contact !== []) {
                $changed['outside_contact'] = $this->settings->outsideContact($tenantId);
            }
            if ($changed !== []) {
                $this->audit?->record('private_chat.settings_changed', ['tenant_id' => $tenantId, 'actor_user_id' => $me, 'metadata' => $changed]);
            }

            return Response::json(['data' => $now + $this->besides($tenantId, $me)]);
        });
    }

    /** @return array{outside_contact: string|null, moderators: int, can_invite: bool, invite_roles: list<array{id: int, name: string}>, suggested_domain: string|null} */
    private function besides(int $tenantId, int $me): array
    {
        $canInvite = $this->invites?->possible($tenantId) ?? false;

        return [
            'outside_contact' => $this->settings->outsideContact($tenantId),
            'moderators' => $this->settings->moderators($tenantId),
            // Whether a plugin here can name the people to invite (WHIT-1749), and the roles they may get.
            'can_invite' => $canInvite,
            'invite_roles' => $canInvite ? $this->settings->inviteRoles($tenantId) : [],
            'suggested_domain' => $canInvite ? $this->settings->suggestedDomain($me) : null,
        ];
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
}
