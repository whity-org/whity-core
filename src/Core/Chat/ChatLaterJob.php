<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use Whity\Sdk\JobInterface;

/**
 * Sends what people put off in Chat until now: reminders and scheduled
 * messages ({@see ChatLater}, WHIT-1500). `schedule:run` queues it in a minute
 * that has something due.
 */
final class ChatLaterJob implements JobInterface
{
    public const NAME = 'core.chat.later';

    /** @param \Closure(): ChatLater $later so a worker that never needs Chat never builds it */
    public function __construct(private readonly \Closure $later)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, int>
     */
    public function handle(array $payload): array
    {
        return ($this->later)()->run();
    }
}
