<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Sdk\Metrics\CountsByOu;
use Whity\Sdk\Metrics\MetricRequest;
use Whity\Sdk\Metrics\MetricValue;

/**
 * One of core's own metrics (WHIT-1511): its description and the function that
 * counts it. See {@see CoreMetrics}. Every one is counted by its dates alone,
 * so each offers the workspace's own periods too (#2863).
 */
final class CoreMetric implements CountsByOu
{
    /**
     * @param array{en: string, ar: string} $label
     * @param array{en: string, ar: string} $description
     * @param \Closure(MetricRequest): ?MetricValue $count
     */
    public function __construct(
        private readonly string $key,
        private readonly array $label,
        private readonly array $description,
        private readonly string $unit,
        private readonly string $direction,
        private readonly string $permission,
        private readonly \Closure $count,
        private readonly bool $byBranch = false,
        private readonly bool $countsPast = true,
        private readonly bool $byOu = false,
    ) {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): array
    {
        return $this->label;
    }

    /** @return array{en: string, ar: string} */
    public function description(): array
    {
        return $this->description;
    }

    public function unit(): string
    {
        return $this->unit;
    }

    public function direction(): string
    {
        return $this->direction;
    }

    public function permission(): string
    {
        return $this->permission;
    }

    public function cadences(): array
    {
        return KpiPeriods::ALL;
    }

    public function byBranch(): bool
    {
        return $this->byBranch;
    }

    public function byOu(): bool
    {
        return $this->byOu;
    }

    public function countsPast(): bool
    {
        return $this->countsPast;
    }

    public function value(MetricRequest $request): ?MetricValue
    {
        return ($this->count)($request);
    }
}
