<?php

declare(strict_types=1);

namespace Whity\Core\Messaging\Jobs;

use Closure;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\NewMessageNotice;
use Whity\Sdk\JobInterface;

/** Tells the team a customer wrote ({@see NewMessageNotice}). Internal: filing a message queues it. */
final class NewMessageNoticeJob implements JobInterface
{
    public const NAME = MessagingService::NOTICE_JOB;

    /** @param Closure(): NewMessageNotice $notice */
    public function __construct(private readonly Closure $notice)
    {
    }

    public function handle(array $payload): array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $messageId = (int) ($payload['message_id'] ?? 0);
        if ($tenantId <= 0 || $messageId <= 0) {
            return ['status' => 'skipped', 'reason' => 'bad_payload'];
        }

        return ['status' => 'done', 'told' => ($this->notice)()->received($tenantId, $messageId, ($payload['later'] ?? false) === true)];
    }
}
