<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Core\Mail\EmailGate;
use Whity\Core\Notification\Push\PushTransport;
use Whity\Sdk\JobInterface;
use Whity\Sdk\Notification\NotificationMessage;

/**
 * One person's notification of private chats, to their devices (WHIT-1746).
 * The workspace's and the person's own switches are asked first; quiet hours,
 * limits and the digest are {@see PushTransport}'s.
 */
final class PrivateChatPushJob implements JobInterface
{
    public const NAME = 'core.chat.private_push';

    /** @param \Closure(): ?PushTransport $transport */
    public function __construct(private readonly \Closure $transport, private readonly EmailGate $gate)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $profileId = (int) ($payload['profile_id'] ?? 0);
        $type = (string) ($payload['type'] ?? '');
        $transport = ($this->transport)();
        if ($transport === null || $tenantId <= 0 || $profileId <= 0 || !$this->gate->allows($tenantId, $profileId, $type, PushTransport::CHANNEL)) {
            return ['status' => 'skipped'];
        }
        $result = $transport->send(new NotificationMessage(PushTransport::CHANNEL, (string) $profileId, $tenantId, $type, (string) ($payload['en'] ?? ''), data: [
            'subjectAr' => (string) ($payload['ar'] ?? ''),
            'url' => (string) ($payload['url'] ?? ''),
            'push_tag' => (string) ($payload['tag'] ?? ''),
        ]));
        if (!$result->success) {
            throw new \RuntimeException('a private chat notification failed: ' . ($result->error ?? 'send failed'));
        }

        return ['status' => 'sent', 'provider_id' => $result->providerId];
    }
}
