<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Http\Outbound\AddressPolicy;

/**
 * Where webhooks may go: the public internet only. Whoever runs a Whity of their
 * own can also allow programs on their own network, as a comma-separated list
 * of ranges in `WEBHOOKS_ALLOWED_NETWORKS` (`10.20.0.0/16`). Empty by default,
 * and never set where strangers share an instance.
 */
final class WebhookAddresses
{
    /** @param array<string, mixed> $env */
    public static function fromEnv(array $env): AddressPolicy
    {
        $value = $env['WEBHOOKS_ALLOWED_NETWORKS'] ?? getenv('WEBHOOKS_ALLOWED_NETWORKS');
        $policy = AddressPolicy::publicOnly();
        foreach (array_filter(array_map('trim', explode(',', is_string($value) ? $value : ''))) as $range) {
            try {
                $policy = $policy->allowing($range);
            } catch (\InvalidArgumentException $e) {
                // A slip in one range must not stop the whole app from starting.
                ScrubbedErrorLog::failure('[webhooks] WEBHOOKS_ALLOWED_NETWORKS', $e);
            }
        }

        return $policy;
    }
}
