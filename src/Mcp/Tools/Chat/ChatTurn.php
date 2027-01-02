<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Chat;

use Whity\Mcp\Protocol\McpProtocol;

/**
 * What one tools/call says about asking the person in the app's chat
 * (WHIT-2352): whether the app can show Whity's own question, and, when the call
 * is sent again with the answer, which question it was and what they said.
 *
 * Only protocol 2026-07-28, and only when THIS call declares elicitation with a
 * form. Older versions would need a connection held open, which this server never
 * does. A url-only app can't show the question either.
 *
 * Everything in it comes from the app and proves nothing: what may be settled in
 * the chat is {@see ChatChanges}, and a code works once ({@see ChatQuestions}).
 *
 * One object per call; `$outcome` is how the question ended, for that call only.
 */
final class ChatTurn
{
    /** The name of the one question in `inputRequests` and `inputResponses`. */
    public const QUESTION = 'approve';

    public const YES = 'accept';
    private const ANSWERS = [self::YES, 'decline', 'cancel'];

    private const MAX_STATE = 200;

    public const ASKED    = 'asked';
    public const APPROVED = 'approved';
    /** No, closed without an answer, or an answer that no longer counts: nothing ran. */
    public const NOTHING_DONE = 'nothing_done';

    /** @var self::ASKED|self::APPROVED|self::NOTHING_DONE|null */
    public ?string $outcome = null;

    private function __construct(
        public readonly bool $canAsk,
        public readonly ?string $code,
        public readonly ?string $answer,
    ) {
    }

    /** @param array<string, mixed>|null $params of tools/call */
    public static function fromParams(?array $params): self
    {
        if (!self::showsForms($params)) {
            return new self(false, null, null);
        }
        $code = $params['requestState'] ?? null;
        $code = is_string($code) && $code !== '' && strlen($code) <= self::MAX_STATE ? $code : null;

        $responses = $params['inputResponses'] ?? null;
        $response  = is_array($responses) ? ($responses[self::QUESTION] ?? null) : null;
        $answer    = is_array($response) ? ($response['action'] ?? null) : null;

        return new self(true, $code, in_array($answer, self::ANSWERS, true) ? $answer : null);
    }

    /**
     * What a call made for another one (call_operation) passes on of this: the
     * `_meta` keys and the two params of the answer.
     *
     * @param array<string, mixed>|null $params
     * @return array{meta: array<string, mixed>, params: array<string, mixed>}
     */
    public static function passOn(?array $params): array
    {
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];

        return [
            'meta'   => array_intersect_key($meta, [McpProtocol::META_VERSION => 0, McpProtocol::META_CLIENT_CAPABILITIES => 0]),
            'params' => array_intersect_key($params ?? [], ['inputResponses' => 0, 'requestState' => 0]),
        ];
    }

    /** @param array<string, mixed>|null $params */
    private static function showsForms(?array $params): bool
    {
        if (!McpProtocol::isModern(McpProtocol::versionOf($params))) {
            return false;
        }
        $meta         = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $capabilities = $meta[McpProtocol::META_CLIENT_CAPABILITIES] ?? null;
        $elicitation  = is_array($capabilities) ? ($capabilities['elicitation'] ?? null) : null;

        // An empty object means a form; one that names only other ways does not.
        return is_array($elicitation) && ($elicitation === [] || is_array($elicitation['form'] ?? null));
    }
}
