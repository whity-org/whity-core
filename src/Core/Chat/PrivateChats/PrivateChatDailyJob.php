<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Sdk\JobInterface;

/**
 * At 18:00 in each workspace that has private chats on: one summary to devices,
 * and the emails about unread announcements (WHIT-1746, design section 51 §9).
 * The scheduler queues it once an hour.
 */
final class PrivateChatDailyJob implements JobInterface
{
    public const NAME = 'core.chat.private_daily';
    public const HOUR = 18;

    /**
     * @param \Closure(int): \DateTimeZone                                  $zone  a workspace's time zone
     * @param \Closure(): array{0: PrivateChatPushes, 1: PrivateChatEmails} $build
     */
    public function __construct(
        private readonly PDO $db,
        private readonly \Closure $zone,
        private readonly \Closure $build,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $now = $this->clock !== null ? (int) ($this->clock)() : time();
        $done = ['summaries' => 0, 'emails' => 0];
        foreach (PrivateChatNotices::workspaces($this->db) as $tenantId) {
            try {
                $here = (new \DateTimeImmutable('@' . $now))->setTimezone(($this->zone)($tenantId));
                if ((int) $here->format('G') !== self::HOUR) {
                    continue;
                }
                [$pushes, $emails] = ($this->build)();
                $done['summaries'] += $pushes->summarise($tenantId, $now, $here->format('Ymd'));
                $done['emails'] += $emails->queue($tenantId, $now, $here->format('Ymd'));
            } catch (\Throwable $e) {
                // One workspace never holds up the others.
                $this->logger?->error('[private chats] the daily summary failed', ['tenant_id' => $tenantId, 'error' => $e->getMessage()]);
            }
        }

        return $done;
    }
}
