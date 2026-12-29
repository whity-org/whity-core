<?php

declare(strict_types=1);

namespace Whity\Core\Plan;

/**
 * Which plans a workspace may see and buy (WHIT-2186). The one place that decides.
 *
 * A plan that isn't private is for everyone. A private one is only for the
 * workspaces it was offered to and those already on it. To anyone else it does
 * not exist: this is a condition inside each query, so a hidden plan takes the
 * same path, and gets the same answer, as a key nobody ever used.
 *
 * The operator's own screens read the whole catalogue and do not use this.
 */
final class PlanVisibility
{
    /**
     * An SQL condition on a row of `plans`.
     *
     * @param string   $plans    The alias of `plans` in the query.
     * @param int|null $tenantId The workspace asking, or null when nobody is known to
     *                           ask (a public page): then no private plan is there.
     */
    public static function sql(string $plans, ?int $tenantId): string
    {
        $public = "{$plans}.is_private = FALSE";
        if ($tenantId === null) {
            return "({$public})";
        }

        // An int, so it is safe in the text, and a named parameter can't be repeated.
        return "({$public}"
            . " OR EXISTS (SELECT 1 FROM plan_offers po WHERE po.tenant_id = {$tenantId} AND po.plan_id = {$plans}.id)"
            . " OR EXISTS (SELECT 1 FROM tenant_plan own WHERE own.tenant_id = {$tenantId} AND own.plan_id = {$plans}.id)"
            . " OR EXISTS (SELECT 1 FROM tenant_plan_addons held WHERE held.tenant_id = {$tenantId} AND held.plan_id = {$plans}.id))";
    }
}
