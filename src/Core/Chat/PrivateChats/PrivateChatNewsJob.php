<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Sdk\JobInterface;

/** Finds whom to tell of a new message in a private chat (WHIT-1746). Queued by {@see PrivateChatPushes::changed()}. */
final class PrivateChatNewsJob implements JobInterface
{
    public const NAME = 'core.chat.private_news';

    /** @param \Closure(): PrivateChatPushes $pushes */
    public function __construct(private readonly \Closure $pushes)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return ['told' => ($this->pushes)()->tell((int) ($payload['tenant_id'] ?? 0), (int) ($payload['chat_id'] ?? 0))];
    }
}
