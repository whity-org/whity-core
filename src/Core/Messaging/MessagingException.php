<?php

declare(strict_types=1);

namespace Whity\Core\Messaging;

/**
 * Something the caller asked for cannot be sent or done.
 *
 * Only Messages code throws it, always with a sentence written for the person
 * who asked ("The message is empty."), never with driver or provider text. That
 * is what makes {@see plain()} safe to put in a response, unlike
 * `getMessage()` on an arbitrary exception (WC-186).
 */
final class MessagingException extends \RuntimeException
{
    /**
     * @param string|null               $reason why, for a screen that says it in the reader's own words (#3480)
     * @param array<string, int|string> $values what those words need, such as `max`
     */
    public function __construct(string $plain, private readonly ?string $reason = null, private readonly array $values = [])
    {
        parent::__construct($plain);
    }

    /** @return array<string, int|string> `code` and what its words need; [] without a reason */
    public function details(): array
    {
        return $this->reason === null ? [] : ['code' => $this->reason] + $this->values;
    }

    /** The plain-words reason, safe to show to the person who asked. */
    public function plain(): string
    {
        return $this->getMessage();
    }
}
