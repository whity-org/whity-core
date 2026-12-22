<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Sdk\JobInterface;

/** Deletes the earlier words of private chats after 30 days (WHIT-1744). Queued once a day by `schedule:run`. */
final class PrivateChatKeptWordsJob implements JobInterface
{
    public const NAME = 'core.chat.private_kept_words';

    /** @param \Closure(): PrivateChatLines $lines */
    public function __construct(private readonly \Closure $lines)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return ['deleted' => ($this->lines)()->forgetOld()];
    }
}
