<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Sdk\Metrics\Metric;
use Whity\Sdk\Metrics\MetricRequest;
use Whity\Sdk\Metrics\MetricValue;

/** A metric that answers what the test says (WHIT-1511). */
final class FakeMetric implements Metric
{
    /** @param (\Closure(MetricRequest): ?MetricValue)|null $count */
    public function __construct(
        private readonly string $key = 'points_given',
        private readonly string $permission = 'loyaltyplus:read',
        private readonly ?\Closure $count = null,
        private readonly string $unit = MetricValue::NUMBER,
        private readonly bool $byBranch = false,
        private readonly bool $countsPast = true,
    ) {
    }

    public function key(): string
    {
        return $this->key;
    }

    /** @return array{en: string, ar: string} */
    public function label(): array
    {
        return ['en' => 'Points given', 'ar' => 'النقاط الممنوحة'];
    }

    /** @return array{en: string, ar: string} */
    public function description(): array
    {
        return ['en' => 'Points given in the period.', 'ar' => 'النقاط الممنوحة في الفترة.'];
    }

    public function unit(): string
    {
        return $this->unit;
    }

    public function direction(): string
    {
        return self::UP;
    }

    public function permission(): string
    {
        return $this->permission;
    }

    public function cadences(): array
    {
        return [self::WEEK, self::MONTH, self::QUARTER];
    }

    public function byBranch(): bool
    {
        return $this->byBranch;
    }

    public function countsPast(): bool
    {
        return $this->countsPast;
    }

    public function value(MetricRequest $request): ?MetricValue
    {
        return $this->count === null ? MetricValue::count(0) : ($this->count)($request);
    }
}
