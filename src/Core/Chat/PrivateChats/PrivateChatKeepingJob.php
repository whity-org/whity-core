<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Sdk\JobInterface;

/**
 * {@see PrivateChatKeeping} in every workspace that has private chats on
 * (WHIT-1747). The scheduler queues it once a night. It does all it can, and
 * fails at the end when a chat is left that should be gone, so that somebody
 * notices.
 */
final class PrivateChatKeepingJob implements JobInterface
{
    public const NAME = 'core.chat.private_keeping';

    /** @param \Closure(): PrivateChatKeeping $keeping */
    public function __construct(
        private readonly PDO $db,
        private readonly \Closure $keeping,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $done = ['planned' => 0, 'deleted' => 0, 'failed' => 0];
        $keeping = ($this->keeping)();
        foreach (PrivateChatNotices::workspaces($this->db) as $tenantId) {
            try {
                foreach ($keeping->run($tenantId, time()) as $what => $chats) {
                    $done[$what] += $chats;
                }
            } catch (NotInTheAuditLog $e) {
                // Nobody else's either: what is deleted has to be written down.
                throw $e;
            } catch (\Throwable $e) {
                // One workspace never holds up the others.
                $done['failed']++;
                $this->logger?->error('[chat] private chats could not be tidied up', ['tenant_id' => $tenantId, 'error' => $e::class]);
            }
        }
        if ($done['failed'] > 0) {
            throw new \RuntimeException("{$done['failed']} private chats could not be deleted ({$done['deleted']} were). The log names them by number.");
        }

        return $done;
    }
}
