<?php

declare(strict_types=1);

namespace Whity\Core\Customers;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Platform\InWorkspace;
use Whity\Sdk\Hooks\Events;

/**
 * Someone who becomes a customer of a workspace on a platform becomes the
 * platform's customer too (WHIT-1593, design section 45 §5.1), and the
 * platform's owner hears `customer.joined_platform` once.
 *
 * Listens to `membership.customer_joined`, which fires after the membership is
 * saved; a failure here is logged and never undoes it.
 */
final class PlatformCustomerJoiner
{
    public function __construct(
        private readonly PlatformCustomers $platforms,
        private readonly HookManager $hooks,
    ) {
    }

    public function register(): void
    {
        $this->hooks->listen(Events::MEMBERSHIP_CUSTOMER_JOINED, [$this, 'onCustomerJoined']);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function onCustomerJoined(array $payload): array
    {
        $tenantId = is_int($payload['tenant_id'] ?? null) ? $payload['tenant_id'] : 0;
        $profileId = is_int($payload['profile_id'] ?? null) ? $payload['profile_id'] : 0;
        try {
            $this->join($tenantId, $profileId);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[platform-customers] could not add a customer to the platform', $e);
        }

        return $payload;
    }

    /** Add the person, and tell the owner when they are new there. */
    public function join(int $tenantId, int $profileId): void
    {
        $joined = $this->platforms->joinThrough($tenantId, $profileId);
        if ($joined === null) {
            return;
        }
        $payload = ['tenant_id' => $joined['owner_tenant_id'], 'platform_id' => $joined['platform_id'], 'profile_id' => $profileId];
        foreach ([fn () => $this->hooks->dispatch(Events::CUSTOMER_JOINED_PLATFORM, $payload), fn () => $this->hooks->dispatchAsync(Events::CUSTOMER_JOINED_PLATFORM_ASYNC, $payload)] as $say) {
            try {
                InWorkspace::run($joined['owner_tenant_id'], $say);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[platform-customers] customer.joined_platform could not be told', $e);
            }
        }
    }
}
