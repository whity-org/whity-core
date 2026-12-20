<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * One turn of a conversation with a model (SDK 1.222): the person's (`user`)
 * or the model's (`assistant`), as a list of {@see ModelPart}s.
 *
 * To continue after a reply, append {@see self::fromReply()} and then a user
 * message with the tool results; the reply's parts keep what the provider
 * needs to see again (its thinking, its signatures) so the conversation stays
 * valid.
 */
final class ModelMessage
{
    public const USER = 'user';
    public const ASSISTANT = 'assistant';

    /** @param list<ModelPart> $parts */
    public function __construct(
        public readonly string $role,
        public readonly array $parts,
    ) {
        if ($role !== self::USER && $role !== self::ASSISTANT) {
            throw new \InvalidArgumentException('role is user or assistant.');
        }
        if ($parts === []) {
            throw new \InvalidArgumentException('A message needs at least one part.');
        }
        foreach ($parts as $part) {
            if (!$part instanceof ModelPart) { // @phpstan-ignore instanceof.alwaysTrue (a plugin's list is only typed in a docblock)
                throw new \InvalidArgumentException('parts are ModelPart objects.');
            }
        }
    }

    public static function user(string $text): self
    {
        return new self(self::USER, [ModelPart::text($text)]);
    }

    public static function assistant(string $text): self
    {
        return new self(self::ASSISTANT, [ModelPart::text($text)]);
    }

    /** The results of the reply's tool calls, in one user message. */
    public static function toolResults(ModelPart ...$results): self
    {
        return new self(self::USER, array_values($results));
    }

    /** The model's turn as it answered, to send back on the next request. */
    public static function fromReply(ModelReply $reply): self
    {
        return new self(self::ASSISTANT, $reply->parts !== [] ? $reply->parts : [ModelPart::text($reply->text)]);
    }
}
