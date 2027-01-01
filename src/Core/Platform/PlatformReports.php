<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Platform\PlatformReport;

/**
 * The reports of a platform (WHIT-1519, design section 45 §4.4): core's, and
 * those of plugins that are on in the owner's workspace. Each is a table over a
 * period. Core has one so far; orders and money bring theirs.
 */
final class PlatformReports
{
    private const MOST_ROWS = 1000;
    private const MOST_DAYS = 731;

    /** @var array<string, PlatformReport> */
    private readonly array $core;

    /**
     * @param \Closure(int): list<PlatformPart>    $plugins those on in a workspace
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(InventoryDb $db, private readonly \Closure $plugins, private readonly ?\Closure $clock = null)
    {
        $this->core = ['applications' => new ApplicationsReport($db)];
    }

    /** @return list<array<string, mixed>> */
    public function list(OwnedPlatform $platform): array
    {
        $out = [];
        foreach ($this->all($platform) as $key => $report) {
            $out[] = ['key' => $key, 'label' => $report->label(), 'columns' => $report->columns()];
        }

        return $out;
    }

    /**
     * @param ?string $from  the first day, such as `2027-01-01`; a year ago when null
     * @param ?string $until the last day; today when null
     * @return array<string, mixed>
     */
    public function run(OwnedPlatform $platform, string $key, ?string $from, ?string $until): array
    {
        $report = $this->all($platform)[$key] ?? throw PlatformRejectedException::notFound('Report');
        $today = ($this->clock === null ? new \DateTimeImmutable('now', new \DateTimeZone('UTC')) : ($this->clock)())->setTime(0, 0);
        $last = self::day($until, 'until') ?? $today;
        $first = self::day($from, 'from') ?? $last->modify('-1 year')->modify('+1 day');
        if ($first > $last || $first->diff($last)->days > self::MOST_DAYS) {
            throw PlatformRejectedException::field('from', 'Choose a period of up to two years', code: 'period_wrong');
        }
        $columns = $report->columns();
        try {
            $rows = array_slice($report->rows($platform->id, $first, $last->modify('+1 day')), 0, self::MOST_ROWS);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[platform] the report ' . $key . ' failed', $e);

            throw new PlatformRejectedException('This report could not be made. Try again.', 503, ['code' => 'report_failed']);
        }
        $keys = array_column($columns, 'key');

        return [
            'key' => $key, 'label' => $report->label(), 'columns' => $columns, 'from' => $first->format('Y-m-d'), 'until' => $last->format('Y-m-d'),
            // A column the report forgot is empty; one it did not declare is not sent.
            'rows' => array_map(static fn (array $row): array => array_map(
                static fn (string $column): int|float|string|null => $row[$column] ?? null,
                array_combine($keys, $keys)
            ), $rows),
        ];
    }

    /** @return array<string, PlatformReport> */
    private function all(OwnedPlatform $platform): array
    {
        return array_merge($this->core, ...array_map(static fn (PlatformPart $p): array => $p->reports, ($this->plugins)($platform->ownerTenantId)));
    }

    private static function day(?string $value, string $field): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $value) {
            throw PlatformRejectedException::field($field, "{$field} is a day such as 2027-01-31", code: 'day_wrong');
        }

        return $day;
    }
}
