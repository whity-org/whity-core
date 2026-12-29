<?php

declare(strict_types=1);

namespace Whity\Core\Plan;

use PDO;
use Whity\Core\Container\HostWiredService;
use Whity\Core\Db\DbBool;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Billing\PlanCatalogue;
use Whity\Sdk\Billing\PlanPriceTerms;

/**
 * {@see PlanCatalogue} for plugins: read-only views of `plans` and
 * `plan_prices` (SDK 1.84, WHIT-1011). Both are global catalogue tables, the
 * operator's. A private plan is there only while the current request is for a
 * workspace it is for ({@see PlanVisibility}); {@see self::price()} still answers
 * for any price, because it reads back what was already bought.
 */
final class HostPlanCatalogue implements PlanCatalogue, HostWiredService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function activePrice(string $planKey, string $period, string $currency): ?PlanPriceTerms
    {
        $statement = $this->db->prepare(
            'SELECT pp.id, pp.unit_amount, pp.currency, pp.billing_period, pp.is_per_seat, pp.is_per_device, p.plan_key, p.name
               FROM plan_prices pp JOIN plans p ON p.id = pp.plan_id
              WHERE p.plan_key = :plan_key AND ' . self::visible() . '
                AND p.is_active = :on AND pp.is_active = :on2
                AND pp.billing_period = :period AND pp.currency = :currency
              ORDER BY pp.id ASC LIMIT 1'
        );
        $statement->bindValue(':plan_key', $planKey);
        $statement->bindValue(':on', true, PDO::PARAM_BOOL);
        $statement->bindValue(':on2', true, PDO::PARAM_BOOL);
        $statement->bindValue(':period', $period);
        $statement->bindValue(':currency', strtoupper($currency));
        $statement->execute();

        return self::terms($statement->fetch(PDO::FETCH_ASSOC));
    }

    public function price(int $priceId): ?PlanPriceTerms
    {
        $statement = $this->db->prepare(
            'SELECT pp.id, pp.unit_amount, pp.currency, pp.billing_period, pp.is_per_seat, pp.is_per_device, p.plan_key, p.name
               FROM plan_prices pp JOIN plans p ON p.id = pp.plan_id
              WHERE pp.id = :id'
        );
        $statement->execute([':id' => $priceId]);

        return self::terms($statement->fetch(PDO::FETCH_ASSOC));
    }

    public function isAddon(string $planKey): bool
    {
        $statement = $this->db->prepare('SELECT p.is_addon FROM plans p WHERE p.plan_key = :plan_key AND ' . self::visible());
        $statement->execute([':plan_key' => $planKey]);
        $value = $statement->fetchColumn();

        return $value !== false && DbBool::of($value);
    }

    public function addonPrices(): array
    {
        $statement = $this->db->prepare(
            'SELECT pp.id, pp.unit_amount, pp.currency, pp.billing_period, pp.is_per_seat, pp.is_per_device, p.plan_key, p.name
               FROM plan_prices pp JOIN plans p ON p.id = pp.plan_id
              WHERE ' . self::visible() . ' AND p.is_addon = :addon AND p.is_active = :on AND pp.is_active = :on2
              ORDER BY p.plan_key ASC, pp.billing_period ASC, pp.currency ASC, pp.id ASC'
        );
        $statement->bindValue(':addon', true, PDO::PARAM_BOOL);
        $statement->bindValue(':on', true, PDO::PARAM_BOOL);
        $statement->bindValue(':on2', true, PDO::PARAM_BOOL);
        $statement->execute();

        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $terms = self::terms($row);
            if ($terms !== null) {
                $out[] = $terms;
            }
        }

        return $out;
    }

    private static function visible(): string
    {
        return PlanVisibility::sql('p', TenantContext::getTenantId());
    }

    private static function terms(mixed $row): ?PlanPriceTerms
    {
        if (!is_array($row)) {
            return null;
        }

        return new PlanPriceTerms(
            (int) $row['id'],
            (string) $row['plan_key'],
            (string) $row['name'],
            (string) $row['currency'],
            (int) $row['unit_amount'],
            (string) $row['billing_period'],
            DbBool::of($row['is_per_seat']),
            DbBool::of($row['is_per_device'] ?? false),
        );
    }
}
