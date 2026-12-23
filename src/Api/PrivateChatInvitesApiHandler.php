<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\Invites\ChatListInvites;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\JsonBody;

/**
 * Inviting the people on a group's list who have no account (WHIT-1749, design
 * section 51 §11). A manager sees who can be invited and asks for the emails;
 * an administrator sees what waits and can stop it.
 *
 * The routes name no permission, so no connected AI app is ever offered them;
 * {@see ChatListInvites} checks `chat:invite-list` itself.
 */
final class PrivateChatInvitesApiHandler extends PrivateChatsHandler
{
    /** @param \Closure(int, int): bool $isAdmin whether this profile may change this workspace's settings: (tenant, profile) */
    public function __construct(
        private readonly PrivateGroups $groups,
        private readonly ChatListInvites $invites,
        private readonly \Closure $isAdmin,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->invites->show($tenantId, $me, $this->list($tenantId, $me, $params))]));
    }

    /** @param array<string, string> $params */
    public function ask(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $body = JsonBody::parsed($request);

            return Response::json(['data' => $this->invites->ask($tenantId, $me, $this->list($tenantId, $me, $params), $body['who'] ?? null, $body['count'] ?? null)], 202);
        });
    }

    /** @param array<string, string> $params */
    public function waiting(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me): Response {
            $this->adminsOnly($tenantId, $me);

            return Response::json(['data' => $this->invites->waiting($tenantId)]);
        });
    }

    /** @param array<string, string> $params */
    public function stop(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me): Response {
            $this->adminsOnly($tenantId, $me);

            return Response::json(['data' => ['stopped' => $this->invites->stop($tenantId, $me)]]);
        });
    }

    /** @param array<string, string> $params */
    private function list(int $tenantId, int $me, array $params): int
    {
        return $this->groups->listOf($tenantId, $me, self::id($params)) ?? throw ChatException::notFound();
    }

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
