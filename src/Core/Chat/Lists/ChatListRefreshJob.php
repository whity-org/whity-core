<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Lists;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;

/** Copies one list again after its plugin said that it changed (WHIT-1741). */
final class ChatListRefreshJob implements JobInterface
{
    public const NAME = 'core.chat.list_refresh';

    /** @param \Closure(): ChatListCopy $copy */
    public function __construct(private readonly \Closure $copy)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $tenantId = TenantContext::getTenantId() ?? 0;
        $type = $payload['type'] ?? null;
        $id = $payload['id'] ?? null;
        if ($tenantId > 0 && is_string($type) && is_string($id)) {
            ($this->copy)()->refresh($tenantId, $type, $id);
        }

        return [];
    }
}
