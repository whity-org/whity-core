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
 * Why it failed is told when the app's own call ran as it asked (WHIT-2354): those
 * are the words it would have read had it needed no approval, and without them it
 * can only try again blindly.
 *
 * An operation whose answer is safe for the app says so itself with
 * `resultAfterApproval` ({@see \Whity\Mcp\Tools\ToolSurface::answersInFull()}).
 */
final class ApprovedResult
{
    /** Said when it did not go through; the reason can quote what somebody entered. */
    public const WHY = 'It was approved and did not go through. The person can see why in Approvals: ask them before you try again.';

    /** In a failed result's `_meta`: the call ran as the app asked, with nothing in it kept from the app. */
    public const META_AS_ASKED = 'whity/ranAsAsked';

    /** The most characters of a reason the app is given. */
    private const REASON_LENGTH = 600;

    private const WHY_TOLD = 'It was approved and did not go through. Put right what the reason says before you ask again; if you cannot, tell the person.';

    /**
     * @param mixed $result as the proposal keeps it; null while it has not run
     * @return array{done: bool, operation: string, reference: array{proposal: int, id?: int}, message?: string, reason?: string, nextStep?: array<array-key, mixed>}|null
     */
    public static function of(int $proposalId, string $operation, mixed $result): ?array
    {
        if ($result === null) {
            return null;
        }
        $done   = is_array($result) && ($result['isError'] ?? false) !== true;
        $record = $done ? self::recordOf($result) : null;
        $reason = $done ? null : self::reasonOf($result);
        // Ids and codes only, checked when it ran (WHIT-2353).
        $next   = is_array($result) ? ($result['_meta'][ToolsCallHandler::META_NEXT_STEP] ?? null) : null;

        return [
            'done'      => $done,
            'operation' => $operation,
            ...(is_array($next) ? ['nextStep' => $next] : []),
            'reference' => ['proposal' => $proposalId] + ($record !== null ? ['id' => $record] : []),
        ] + match (true) {
            $done            => [],
            $reason !== null => ['message' => self::WHY_TOLD, 'reason' => $reason],
            default          => ['message' => self::WHY],
        };
    }

    /**
     * A failed result marked as the app's own call, run as it asked.
     *
     * @param array<array-key, mixed> $result
     * @return array<array-key, mixed>
     */
    public static function asAsked(array $result): array
    {
        $result['_meta'] = (is_array($result['_meta'] ?? null) ? $result['_meta'] : []) + [self::META_AS_ASKED => true];

        return $result;
    }

    /** Why it failed, or null when that is only for the person. */
    private static function reasonOf(mixed $result): ?string
    {
        $text = is_array($result) && ($result['_meta'][self::META_AS_ASKED] ?? null) === true ? ($result['content'][0]['text'] ?? null) : null;
        if (!is_string($text) || trim($text) === '') {
            return null;
        }
        $body = json_decode($text, true);
        if (is_array($body) && is_string($body['error'] ?? null) && $body['error'] !== '') {
            $details = $body['details'] ?? [];
            $text    = $body['error'] . (is_array($details) && $details !== [] ? ' ' . json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '');
        }

        return mb_strlen($text) > self::REASON_LENGTH ? mb_substr($text, 0, self::REASON_LENGTH) . '…' : $text;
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
