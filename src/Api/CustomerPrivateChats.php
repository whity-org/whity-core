<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Chat\PrivateChats\PrivateChatHome;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;

/**
 * Private chats inside a workspace's customer area (WHIT-1745, design section
 * 51 §12). A customer's session can be in another workspace, so the area has
 * its own address for the same calls: `/customer-area/{handle}/private-chats/…`
 * answers what `/me/private-chats/…` answers, in the workspace of the handle.
 *
 * The caller, {@see CustomerAreaApiHandler}, has checked the session and the
 * membership and entered that workspace. Only calls under `/me/private-chats`
 * can be reached, and their own handlers check everything else.
 */
final class CustomerPrivateChats
{
    private const OF_THE_SESSION = '/api/v1/me/private-chats';

    public function __construct(private readonly Router $router, private readonly PrivateChatHome $home)
    {
    }

    /** @return int|null chats with something new, or null when private chats aren't for them */
    public function waiting(int $tenantId, int $profileId): ?int
    {
        return $this->home->isFor($tenantId, $profileId) ? $this->home->waiting($tenantId, $profileId) : null;
    }

    /**
     * @param array<string, mixed> $claims the session's
     * @param string               $rest   what follows `private-chats/`
     */
    public function answer(Request $request, array $claims, string $rest): Response
    {
        $path = self::OF_THE_SESSION . ($rest === '' ? '' : '/' . $rest);
        $route = $this->router->match(new Request($request->getMethod(), $path));
        // What the address asked for goes along, such as older messages. Routes match without it.
        $query = parse_url($request->getPath(), PHP_URL_QUERY);
        $inner = self::withFilesOf($request, $path . (is_string($query) ? '?' . $query : ''));
        $inner->user = (object) $claims;
        // Who calls goes along: an agent is refused behind this door too.
        $inner->setAttribute(Request::ATTR_ACTOR_KIND, $request->getAttribute(Request::ATTR_ACTOR_KIND));
        // Core's own and open to whoever is signed in, or not for this door.
        if ($route === null || $route['requiredRole'] !== null || $route['requiredPermission'] !== null || $route['namespacePrefix'] !== null) {
            return Response::error('Not found', 404);
        }

        return ($route['handler'])($inner, $route['params']);
    }

    /**
     * The same call at another address. PHP has taken an upload out of the body
     * before anyone reads it, so the files are asked of the call that came in.
     */
    private static function withFilesOf(Request $request, string $path): Request
    {
        $inner = new class ($request->getMethod(), $path, $request->getHeaders(), $request->getBody()) extends Request {
            public Request $cameIn;

            public function getUploadedFiles(): array
            {
                return $this->cameIn->getUploadedFiles();
            }
        };
        $inner->cameIn = $request;

        return $inner;
    }
}
