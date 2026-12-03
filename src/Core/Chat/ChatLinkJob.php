<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use Whity\Sdk\JobInterface;

/** Looks at a link somebody sent in Chat, then has open chats fetch the message again (WHIT-1502). */
final class ChatLinkJob implements JobInterface
{
    public const NAME = 'core.chat.link';

    /** @param \Closure(): array{ChatLinks, LinkPage, ChatRepository} $parts so a worker that never needs them never builds them */
    public function __construct(private readonly \Closure $parts)
    {
    }

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $hash = $payload['hash'] ?? null;
        $messageId = (int) ($payload['message_id'] ?? 0);
        if ($tenantId <= 0 || !is_string($hash) || $messageId <= 0) {
            return [];
        }
        [$links, $page, $chats] = ($this->parts)();
        $links->fetch($tenantId, $hash, $page);
        $chats->touch($tenantId, $messageId);

        return [];
    }
}
