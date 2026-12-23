<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Sdk\JobInterface;

/** One person's daily email about unread announcements (WHIT-1746). Queued by {@see PrivateChatEmails::queue()}. */
final class PrivateChatEmailJob implements JobInterface
{
    public const NAME = 'core.chat.private_email';

    /** @param \Closure(): PrivateChatEmails $emails */
    public function __construct(private readonly \Closure $emails)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return ['status' => ($this->emails)()->send((int) ($payload['tenant_id'] ?? 0), (int) ($payload['profile_id'] ?? 0), time())];
    }
}
