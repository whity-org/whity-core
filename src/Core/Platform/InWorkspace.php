<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Tenant\TenantContext;

/**
 * Run something in the platform owner's workspace (WHIT-1519): what happens to
 * a vendor is an event of the platform's OWNER, whoever acted, so that the
 * owner's plugins hear it and the event is kept there.
 *
 * {@see VendorEvents} uses it, and {@see PlatformSignup} to keep the answers to
 * the owner's form. Both pass the owner of a platform that was just read: a
 * request chooses a platform by its public @handle, never a workspace.
 *
 * The daily sweeps use it too (WHIT-2042): they run for the whole installation,
 * and announce what they changed in the workspace of the row they changed.
 */
final class InWorkspace
{
    /**
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    public static function run(int $tenantId, \Closure $do): mixed
    {
        $was = TenantContext::getTenantId();
        if ($was === $tenantId) {
            return $do();
        }
        TenantContext::reset();
        try {
            TenantContext::setTenantId($tenantId, askGate: false);

            return $do();
        } finally {
            TenantContext::reset();
            if ($was !== null) {
                TenantContext::setTenantId($was, askGate: false);
            }
        }
    }
}
