<?php

declare(strict_types=1);

namespace Whity\Sdk\Mcp;

use Whity\Sdk\Http\Request;

/**
 * The connected AI app that made this MCP call (SDK 1.239, WHIT-1729).
 *
 * In a route handler: `CallingApp::of($request)`. In an MCP tool or resource
 * handler: `$context->app`. Both are null when no app made the call (a person
 * in a browser, a job) and when the host can't tell which one it was. Handle
 * null: never guess an app from {@see McpConnections::apps()} instead.
 *
 * `id` is the app's `id` in {@see McpConnections::apps()}: stable for one
 * person, app and workspace. Compare apps by it, never by name.
 *
 * `name` is what the app calls itself. It is not proof of who the app is, so a
 * screen that asks a person to decide something should say so ("an app that
 * calls itself ...").
 *
 * Never a secret: no token, no token id and no client id.
 */
final class CallingApp
{
    /** Where the host puts it in the request's claims. */
    public const CLAIM = 'mcp_app';

    public function __construct(
        public readonly int $id,
        public readonly string $name,
        /** How it signs in: `oauth`, `user` (a personal key) or `ai-agent`. */
        public readonly string $kind,
    ) {
    }

    /** The app that made this request, or null. */
    public static function of(Request $request): ?self
    {
        $claims = $request->getAttribute(Request::ATTR_JWT_CLAIMS);
        $app    = is_array($claims) && ($claims['type'] ?? null) === 'mcp' ? ($claims[self::CLAIM] ?? null) : null;

        return $app instanceof self ? $app : null;
    }
}
