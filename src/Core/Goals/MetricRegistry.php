<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Core\Container\HostWiredService;
use Whity\Sdk\Metrics\Metric;
use Whity\Sdk\Metrics\MetricValue;

/**
 * What a KPI can be counted from (WHIT-1511, design section 48 §4.1): core's
 * metrics under their own key (`invoiced`), a plugin's under its namespace
 * (`loyalty_plus.points_given`), offered only where the plugin is on.
 */
final class MetricRegistry implements HostWiredService
{
    /** @var array<string, array{metric: Metric, onIn: (\Closure(int): bool)|null}> */
    private array $metrics = [];

    /** @param list<Metric> $core */
    public function __construct(array $core = [])
    {
        foreach ($core as $metric) {
            $this->metrics[$metric->key()] = ['metric' => $metric, 'onIn' => null];
        }
    }

    /**
     * Adds a plugin's metrics. One with a mistake is left out, the rest stay.
     *
     * @param list<mixed>            $metrics     what `getWorkspaceMetrics()` returned
     * @param list<string>           $permissions the plugin's own
     * @param \Closure(string): bool $isCorePermission
     * @param \Closure(int): bool    $onIn        whether the plugin is on in a workspace
     * @return list<string> why each left-out metric was left out
     */
    public function registerPlugin(string $pluginSlug, array $metrics, array $permissions, \Closure $isCorePermission, \Closure $onIn): array
    {
        $refused = [];
        $seen = [];
        foreach ($metrics as $metric) {
            if (!$metric instanceof Metric) {
                $refused[] = 'not a Metrics\\Metric';
                continue;
            }
            try {
                $problem = self::problem($metric, $permissions, $isCorePermission)
                    ?? (isset($seen[$metric->key()]) ? $metric->key() . ' is declared twice' : null);
                if ($problem !== null) {
                    $refused[] = $problem;
                    continue;
                }
                $seen[$metric->key()] = true;
                $this->metrics[$pluginSlug . '.' . $metric->key()] = ['metric' => $metric, 'onIn' => $onIn];
            } catch (\Throwable $e) {
                $refused[] = $e->getMessage();
            }
        }

        return $refused;
    }

    /** A metric by its full key, where it can be counted now; null when it isn't there or its plugin is off. */
    public function get(string $key, int $tenantId): ?Metric
    {
        $entry = $this->metrics[$key] ?? null;
        if ($entry === null || ($entry['onIn'] !== null && !($entry['onIn'])($tenantId))) {
            return null;
        }

        return $entry['metric'];
    }

    /** @return array<string, Metric> by full key */
    public function availableIn(int $tenantId): array
    {
        $out = [];
        foreach (array_keys($this->metrics) as $key) {
            $metric = $this->get((string) $key, $tenantId);
            if ($metric !== null) {
                $out[(string) $key] = $metric;
            }
        }

        return $out;
    }

    /**
     * @param list<string>           $permissions
     * @param \Closure(string): bool $isCorePermission
     */
    public static function problem(Metric $metric, array $permissions, \Closure $isCorePermission): ?string
    {
        $key = $metric->key();
        if (preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key) !== 1) {
            return 'its key is not lowercase letters, digits and underscores: ' . $key;
        }
        foreach ([$metric->label(), $metric->description()] as $words) {
            if (trim($words['en']) === '' || trim($words['ar']) === '') {
                return $key . ' has no name or description in English and Arabic';
            }
        }
        if (!in_array($metric->unit(), [MetricValue::MONEY, MetricValue::PERCENT, MetricValue::NUMBER], true)) {
            return $key . ' has no known unit: ' . $metric->unit();
        }
        if (!in_array($metric->direction(), [Metric::UP, Metric::DOWN], true)) {
            return $key . ' says neither up nor down';
        }
        $cadences = $metric->cadences();
        if ($cadences === [] || array_diff($cadences, KpiPeriods::ALL) !== []) {
            return $key . ' is counted by week, month, quarter or period, and says something else';
        }
        $permission = $metric->permission();
        if (!in_array($permission, $permissions, true) && !$isCorePermission($permission)) {
            return $key . ' is gated on ' . $permission . ', which is neither the plugin\'s nor core\'s';
        }

        return null;
    }
}
