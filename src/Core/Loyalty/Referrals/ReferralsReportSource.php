<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty\Referrals;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\Accounting\MoneyReports;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Report\QueryableReportSource;
use Whity\Core\Report\ReportColumn;
use Whity\Core\Report\ReportSourceInterface;
use Whity\Core\Report\TitledReportSource;

/**
 * How referrals are doing, a row for each month (WHIT-1551): invites (links
 * opened and codes typed), joins, qualified friends, perks given, refusals,
 * perks taken back and what the perks cost. Like the loyalty reports, it prints
 * as a PDF and saves as Excel.
 *
 * A month is the workspace's own; the first and last are cut at the dates
 * asked for. The cost is what the perks were worth when given: stamps and
 * points at the value the settings give them, coupons at their amount.
 *
 * @i18n-keys admin
 *   report.referrals.title = Referrals by month
 *   report.referrals.month = Month
 *   report.referrals.invites = Invites
 *   report.referrals.joins = Joined
 *   report.referrals.qualified = Bought
 *   report.referrals.perks = Perks given
 *   report.referrals.rejected = Refused
 *   report.referrals.reversed = Taken back
 *   report.referrals.cost = Cost
 */
final class ReferralsReportSource implements QueryableReportSource, TitledReportSource
{
    public const KEY = 'loyalty_referrals';
    private const MOST_DAYS = 366;

    private ?string $dates = null;

    /**
     * @param \Closure(int): string $zone the workspace's time zone
     * @param (\Closure(): DateTimeImmutable)|null $clock in UTC
     */
    public function __construct(
        private readonly Referrals $referrals,
        private readonly ServerLabels $labels,
        private readonly \Closure $zone,
        private readonly ?\Closure $clock = null,
        private readonly ?string $from = null,
        private readonly ?string $to = null,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function requiredPermission(): string
    {
        return CorePermissions::LOYALTY_REFERRALS_VIEW;
    }

    public function queryKeys(): array
    {
        return ['from', 'to'];
    }

    public function withQuery(array $query, string $language): ReportSourceInterface
    {
        $day = static function (string $field) use ($query): ?string {
            $value = $query[$field] ?? '';
            if ($value === '') {
                return null;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : throw new InvalidReportQueryException($field . ' is a date written YYYY-MM-DD', $field, 'date_wrong');
        };

        return new self($this->referrals, $this->labels, $this->zone, $this->clock, $day('from'), $day('to'));
    }

    public function label(string $language): string
    {
        return $this->t('title', 'Referrals by month');
    }

    public function title(string $language): string
    {
        return $this->label($language) . ($this->dates === null ? '' : ', ' . $this->dates);
    }

    public function columns(string $language): array
    {
        return [
            ReportColumn::text('month', $this->t('month', 'Month')),
            ReportColumn::number('invites', $this->t('invites', 'Invites')),
            ReportColumn::number('joins', $this->t('joins', 'Joined')),
            ReportColumn::number('qualified', $this->t('qualified', 'Bought')),
            ReportColumn::number('perks', $this->t('perks', 'Perks given')),
            ReportColumn::number('rejected', $this->t('rejected', 'Refused')),
            ReportColumn::number('reversed', $this->t('reversed', 'Taken back')),
            ReportColumn::amount('cost', $this->t('cost', 'Cost')),
        ];
    }

    public function rows(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, int $limit): array
    {
        return array_slice($this->months($tenantId), 0, $limit);
    }

    public function total(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu): int
    {
        return count($this->months($tenantId));
    }

    /** @return list<array<string, mixed>> the latest month first */
    private function months(int $tenantId): array
    {
        $zone = $this->zoneOf($tenantId);
        $today = $this->now()->setTimezone($zone)->setTime(0, 0);
        $to = $this->to === null ? $today : new DateTimeImmutable($this->to, $zone);
        $from = $this->from === null ? $to->modify('first day of this month') : new DateTimeImmutable($this->from, $zone);
        if ($from > $to) {
            throw new InvalidReportQueryException('from is on or before to', 'from', 'dates_order');
        }
        if ($from->diff($to)->days >= self::MOST_DAYS) {
            throw new InvalidReportQueryException('Choose at most a year', 'from', 'dates_long');
        }
        $this->dates = $from->format('Y-m-d') . ' – ' . $to->format('Y-m-d');
        $end = $to->modify('+1 day');

        $rows = [];
        for ($start = $from; $start < $end; $start = $start->modify('first day of next month')) {
            $until = min($end, $start->modify('first day of next month'));
            $t = $this->referrals->totals($tenantId, self::utc($start), self::utc($until));
            $rows[] = [
                'month' => $start->format('Y-m'),
                'invites' => $t['invites'], 'joins' => $t['joins'], 'qualified' => $t['qualified'], 'perks' => $t['perks'],
                'rejected' => $t['rejected'], 'reversed' => $t['reversed'],
                'currency' => $t['currency'], 'cost' => MoneyReports::decimal($t['cost_minor'], $t['currency']),
            ];
        }

        return array_reverse($rows);
    }

    private function zoneOf(int $tenantId): DateTimeZone
    {
        try {
            return new DateTimeZone(($this->zone)($tenantId));
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : ($this->clock)();
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function t(string $key, string $english): string
    {
        return $this->labels->label('admin', 'report.referrals.' . $key, $english);
    }
}
