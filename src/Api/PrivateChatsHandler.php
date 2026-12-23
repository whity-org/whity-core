<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Chat\ChatException;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * The door to private chats, groups and one to one (design section 51 §11):
 * only for people signed in themselves. A connected app, an agent, a service
 * account and an API key are refused.
 */
abstract class PrivateChatsHandler
{
    /** @param array<string, string> $params */
    final protected static function id(array $params, string $name = 'id'): int
    {
        return (int) ($params[$name] ?? 0);
    }

    /**
     * @param array<mixed> $body
     * @return list<int> `files`: the uploads to send with a message
     */
    final protected static function files(array $body): array
    {
        $files = $body['files'] ?? [];
        if (!is_array($files) || array_filter($files, static fn (mixed $id): bool => !is_int($id)) !== []) {
            throw new ChatException('files are the ids of files you uploaded here.');
        }

        return array_values(array_unique($files));
    }

    /** @param \Closure(int, int): Response $fn given the workspace and the person */
    final protected function guard(Request $request, \Closure $fn): Response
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
            return Response::error($e->plain(), $e->status(), $e->details());
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PrivateChatsApiHandler] request failed', $e);

            return Response::error('That did not work. Please try again.', 500);
        }
    }
}
