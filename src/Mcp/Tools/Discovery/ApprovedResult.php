<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Discovery;

use Whity\Mcp\Tools\ToolsCallHandler;

/**
 * What the app that asked is told once its call was approved and ran (WHIT-1844):
 * that it is done, which operation it was, and a reference. The operation's own
 * answer can hold anything about anybody, and the person may have changed the call
 * before approving it, so the answer stays with the person, in Approvals.
 *
 * An operation whose answer is safe for the app says so itself with
 * `resultAfterApproval` ({@see \Whity\Mcp\Tools\ToolSurface::answersInFull()}).
 */
final class ApprovedResult
{
    /** Said when it did not go through; the reason can quote what somebody entered. */
    public const WHY = 'It was approved and did not go through. The person can see why in Approvals: ask them before you try again.';

    /**
     * @param mixed $result as the proposal keeps it; null while it has not run
     * @return array{done: bool, operation: string, reference: array{proposal: int, id?: int}, message?: string, nextStep?: array<array-key, mixed>}|null
     */
    public static function of(int $proposalId, string $operation, mixed $result): ?array
    {
        if ($result === null) {
            return null;
        }
        $done   = is_array($result) && ($result['isError'] ?? false) !== true;
        $record = $done ? self::recordOf($result) : null;
        // Ids and codes only, checked when it ran (WHIT-2353).
        $next   = is_array($result) ? ($result['_meta'][ToolsCallHandler::META_NEXT_STEP] ?? null) : null;

        return [
            'done'      => $done,
            'operation' => $operation,
            ...(is_array($next) ? ['nextStep' => $next] : []),
            'reference' => ['proposal' => $proposalId] + ($record !== null ? ['id' => $record] : []),
        ] + ($done ? [] : ['message' => self::WHY]);
    }

    /**
     * The number of the record the call made or changed, when its answer has one
     * under `id`, at the top or in `data`. Only a number: any other id could be
     * something a person entered.
     */
    public static function recordOf(mixed $result): ?int
    {
        $text = is_array($result) ? ($result['content'][0]['text'] ?? null) : null;
        $body = is_string($text) ? json_decode($text, true) : null;
        if (!is_array($body)) {
            return null;
        }
        $id = $body['id'] ?? (is_array($body['data'] ?? null) ? ($body['data']['id'] ?? null) : null);

        return is_int($id) && $id > 0 ? $id : null;
    }
}
