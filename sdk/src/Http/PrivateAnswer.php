<?php

declare(strict_types=1);

namespace Whity\Sdk\Http;

/**
 * An answer the host hands over once and keeps no copy of (SDK 1.240, WHIT-1734).
 *
 * The host keeps some answers: for a retry with an idempotency key (24 hours),
 * on an approved proposal, and in an undo record. An answer that holds private
 * data must not be in any of them.
 *
 *   - A route handler: `return PrivateAnswer::mark(Response::json($rows));`
 *     It is the ordinary `Cache-Control: no-store`, so a route that already
 *     sends that header is covered without this class.
 *   - A hand-written MCP tool: `return new PrivateAnswer($rows);`
 *
 * What the host does then:
 *
 *   - A retry with the same key does not run again. It is told the answer was
 *     already handed over. A `GET` runs again instead, as it changes nothing.
 *   - A run a person approved keeps only that it ran, so the agent can't read
 *     the answer back. Say `'answersPrivately' => true` on the tool (or under `mcp`
 *     in the route's schema) and the host refuses it before it runs instead.
 *   - No undo is recorded.
 *
 * Arguments are still written to the audit log: put no private data in them.
 *
 * A host older than SDK 1.240 may keep a copy whatever a plugin sends. A plugin
 * that must not allow that checks `class_exists(PrivateAnswer::class)` first.
 */
final class PrivateAnswer
{
    public const CACHE_CONTROL = 'private, no-store';

    /** What a hand-written MCP tool answers: a string, or data sent as JSON. */
    public function __construct(public readonly mixed $value)
    {
    }

    /**
     * @template T of Response
     * @param T $response
     * @return T
     */
    public static function mark(Response $response): Response
    {
        return $response->withHeaders(['Cache-Control' => self::CACHE_CONTROL]);
    }

    /** Whether this answer must not be kept: it is sent with `no-store`. */
    public static function isMarked(Response $response): bool
    {
        $directives = explode(',', strtolower($response->getHeaders()['cache-control'] ?? ''));

        return in_array('no-store', array_map(trim(...), $directives), true);
    }
}
