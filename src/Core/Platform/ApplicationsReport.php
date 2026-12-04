<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Inventory\InventoryDb;
use Whity\Sdk\Platform\PlatformReport;

/** How many workspaces applied each month, and what became of them (WHIT-1519). */
final class ApplicationsReport implements PlatformReport
{
    public function __construct(private readonly InventoryDb $db)
    {
    }

    public function key(): string
    {
        return 'applications';
    }

    public function label(): array
    {
        return ['en' => 'Applications', 'ar' => 'طلبات الانضمام'];
    }

    public function columns(): array
    {
        return [
            ['key' => 'month', 'label' => ['en' => 'Month', 'ar' => 'الشهر'], 'kind' => 'text'],
            ['key' => 'applied', 'label' => ['en' => 'Applied', 'ar' => 'قدّموا'], 'kind' => 'number'],
            ['key' => 'approved', 'label' => ['en' => 'Approved', 'ar' => 'قُبلوا'], 'kind' => 'number'],
            ['key' => 'refused', 'label' => ['en' => 'Refused', 'ar' => 'رُفضوا'], 'kind' => 'number'],
            ['key' => 'withdrawn', 'label' => ['en' => 'Took it back', 'ar' => 'سحبوا الطلب'], 'kind' => 'number'],
            ['key' => 'waiting', 'label' => ['en' => 'Waiting', 'ar' => 'بانتظار القرار'], 'kind' => 'number'],
        ];
    }

    public function rows(int $platformId, \DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $rows = $this->db->all(
            "SELECT SUBSTR(CAST(a.created_at AS VARCHAR(40)), 1, 7) AS month, COUNT(*) AS applied,
                    SUM(CASE WHEN a.outcome = 'approved' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN a.outcome = 'refused' THEN 1 ELSE 0 END) AS refused,
                    SUM(CASE WHEN a.outcome = 'withdrawn' THEN 1 ELSE 0 END) AS withdrawn,
                    SUM(CASE WHEN a.outcome IS NULL THEN 1 ELSE 0 END) AS waiting
               FROM platform_applications a
              WHERE a.platform_id = :platform_id AND a.created_at >= :from AND a.created_at < :until
              GROUP BY SUBSTR(CAST(a.created_at AS VARCHAR(40)), 1, 7) ORDER BY 1 DESC",
            [':platform_id' => $platformId, ':from' => $from->format('Y-m-d H:i:s'), ':until' => $until->format('Y-m-d H:i:s')]
        );

        return array_map(static fn (array $r): array => ['month' => (string) $r['month']] + array_map('intval', array_diff_key($r, ['month' => 0])), $rows);
    }
}
