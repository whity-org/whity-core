<?php

declare(strict_types=1);

namespace Whity\Core\Messaging\Jobs;

use Closure;
use Whity\Core\Messaging\WebsiteRequestEmails;
use Whity\Sdk\JobInterface;

/** Sends one email about a website request ({@see WebsiteRequestEmails}). Internal: the contact form queues it. */
final class WebsiteRequestEmailJob implements JobInterface
{
    public const NAME = WebsiteRequestEmails::JOB;

    /** @param Closure(): WebsiteRequestEmails $emails */
    public function __construct(private readonly Closure $emails)
    {
    }

    public function handle(array $payload): array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $messageId = (int) ($payload['message_id'] ?? 0);
        $kind = $payload['kind'] ?? null;
        if ($tenantId <= 0 || $messageId <= 0 || !in_array($kind, [WebsiteRequestEmails::ALERT, WebsiteRequestEmails::CONFIRM], true)) {
            return ['status' => 'skipped', 'reason' => 'bad_payload'];
        }

        return ['status' => ($this->emails)()->send($tenantId, $messageId, $kind, max(1, (int) ($payload['attempt'] ?? 1)))];
    }
}
