<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Core\Plugin\PluginIdentity;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Metrics\CalendarPeriod;
use Whity\Sdk\Metrics\PeriodCalendarRejected;
use Whity\Sdk\Metrics\PeriodCalendars;
use Whity\Sdk\Metrics\PluginPeriodCalendars;
use Whity\Sdk\PluginInterface;

/**
 * The SDK's `Metrics\PeriodCalendars` (SDK 1.223, #2863): a plugin keeps its
 * own calendar of terms in step, in the workspace in context. Which plugin is
 * asking comes from the loader ({@see PluginIdentity}), never from the plugin,
 * so no plugin reaches another's calendar.
 */
final class HostPeriodCalendars implements PeriodCalendars
{
    /** @var \Closure(): ?int */
    private readonly \Closure $tenant;

    /** @param (\Closure(): ?int)|null $tenant the workspace in scope; the request's or job's by default */
    public function __construct(private readonly KpiPeriodCalendars $calendars, ?\Closure $tenant = null)
    {
        $this->tenant = $tenant ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function for(PluginInterface $plugin): PluginPeriodCalendars
    {
        $slug = PluginIdentity::slugOf($plugin);
        $calendars = $this->calendars;
        $tenant = $this->tenant;

        return new class ($calendars, $slug, $tenant) implements PluginPeriodCalendars {
            /** @param \Closure(): ?int $tenant */
            public function __construct(
                private readonly KpiPeriodCalendars $calendars,
                private readonly string $slug,
                private readonly \Closure $tenant,
            ) {
            }

            public function sync(string $key, array $name, array $periods): void
            {
                $this->guard(fn (int $tenantId) => $this->calendars->sync($tenantId, $this->slug, $key, $name, $periods));
            }

            /** @return list<CalendarPeriod> */
            public function periods(string $key): array
            {
                return $this->guard(fn (int $tenantId): array => $this->calendars->pluginPeriods($tenantId, $this->slug, $key));
            }

            public function remove(string $key): bool
            {
                return $this->guard(fn (int $tenantId): bool => $this->calendars->removePlugin($tenantId, $this->slug, $key));
            }

            /**
             * @template T
             * @param \Closure(int): T $work
             * @return T
             */
            private function guard(\Closure $work): mixed
            {
                $tenantId = ($this->tenant)();
                if ($tenantId === null || $tenantId <= 0) {
                    throw new PeriodCalendarRejected('A period calendar belongs to a workspace: run this for one');
                }
                try {
                    return $work($tenantId);
                } catch (GoalsRejectedException $e) {
                    throw new PeriodCalendarRejected($e->clientMessage, 0, $e);
                }
            }
        };
    }
}
