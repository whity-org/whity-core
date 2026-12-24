<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

/**
 * Something the caller asked of a team chat cannot be done.
 *
 * Only Chat code throws it, always with a sentence written for the person who
 * asked, so {@see plain()} is safe to put in a response. `status` is the HTTP
 * status the handler answers with: 404 for a chat the caller is not in (an
 * agent or person never learns that a chat they are not in exists), 403 for
 * something their membership does not allow, 422 for input.
 */
final class ChatException extends \RuntimeException
{
    /**
     * @param string|null               $reason why, for a page that says it in the reader's own words
     * @param array<string, int|string> $values what those words need, such as `max`
     */
    public function __construct(string $plain, private readonly int $status = 422, private readonly ?string $reason = null, private readonly array $values = [])
    {
        parent::__construct($plain);
    }

    public static function notFound(): self
    {
        return new self('Chat not found', 404, 'chat_gone');
    }

    public function plain(): string
    {
        return $this->getMessage();
    }

    /** @return array<string, int|string> `code` and what its words need, for the answer's details; [] without a reason */
    public function details(): array
    {
        return $this->reason === null ? [] : ['code' => $this->reason] + $this->values;
    }

    public function status(): int
    {
        return $this->status;
    }
}
