<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Psr\Log\LoggerInterface;
use Whity\Sdk\JobInterface;

/**
 * Deletes the earlier words of private chats after 30 days (WHIT-1744). Queued
 * once a day by `schedule:run`. It deletes all it can, and fails at the end
 * when something is left, so that somebody notices.
 */
final class PrivateChatKeptWordsJob implements JobInterface
{
    public const NAME = 'core.chat.private_kept_words';

    /** @param \Closure(): PrivateChatLines $lines */
    public function __construct(private readonly \Closure $lines, private readonly ?LoggerInterface $logger = null)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $done = ($this->lines)()->forgetOld($this->logger);
        if ($done['failed'] > 0) {
            throw new \RuntimeException("{$done['failed']} earlier wordings of private chats could not be deleted ({$done['deleted']} were). The log names the messages.");
        }

        return ['deleted' => $done['deleted']];
    }
}
