<?php

declare(strict_types=1);

namespace Whity\Core\Calendar;

use PDO;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * How a workspace's prices show to its customers (WHIT-1535, owner 6 Dec 2026:
 * "make tax show a config").
 *
 * Money settings › How customers see prices (`accounting.customer_prices`):
 *  - `plus_tax` (the default): the price before tax, and the page says
 *    "plus tax", as in "$28.00 plus tax".
 *  - `include_tax`: the price with its tax in, as in $32.48.
 *
 * DISPLAY ONLY. What is stored, and how an invoice works out its tax, stay as
 * they are. The split is the invoice's own ({@see Taxes::split()}), from the
 * same two facts an invoice made from the booking uses: whether the
 * workspace's invoice prices include tax (`accounting.prices_include_tax`),
 * and the tax code for the service's item's tax category (or the standard
 * rate when the service has no item). So what the customer is shown is what
 * the invoice will say.
 *
 * Answers are kept for the life of the instance, so a long-lived holder
 * (a handler in a worker) takes {@see self::fresh()} for each request.
 *
 * READ ONLY. Unlike {@see Taxes::codeFor()} this never sets accounting up: it
 * answers public pages. A workspace with no tax codes yet, or a price with no
 * tax, shows the price as it is, with no word about tax.
 */
final class CustomerPrices
{
    public const PLUS_TAX = 'plus_tax';
    public const INCLUDE_TAX = 'include_tax';
    public const MODES = [self::PLUS_TAX, self::INCLUDE_TAX];

    /** Shown beside the amount: "plus tax", the tax is in it, or nothing to say. */
    public const TAX_PLUS = 'plus';
    public const TAX_INCLUDED = 'included';

    /** @var array<int, array{mode: string, inclusive: bool}> */
    private array $settings = [];

    /** @var array<string, int> "tenant:category" => rate in basis points, 0 for none */
    private array $rates = [];

    /** @var array<string, string> "tenant:service" => its item's tax category */
    private array $categories = [];

    public function __construct(
        private readonly PDO $db,
        private readonly ?\Closure $today = null,
    ) {
    }

    /** A copy that remembers nothing yet: one per request. */
    public function fresh(): self
    {
        return new self($this->db, $this->today);
    }

    /**
     * A price as the customer sees it: `price_shown_minor` and `price_tax`
     * (`plus`, `included`, or null when there is no tax to speak of).
     *
     * @return array{price_shown_minor: int|null, price_tax: string|null}
     */
    public function show(int $tenantId, ?int $serviceId, ?int $priceMinor): array
    {
        if ($priceMinor === null) {
            return ['price_shown_minor' => null, 'price_tax' => null];
        }
        $rate = $serviceId === null ? 0 : $this->rate($tenantId, $this->category($tenantId, $serviceId));
        if ($rate <= 0 || $priceMinor <= 0) {
            return ['price_shown_minor' => $priceMinor, 'price_tax' => null];
        }
        $settings = $this->settingsFor($tenantId);
        $split = Taxes::split($priceMinor, $rate, $settings['inclusive']);

        return $settings['mode'] === self::INCLUDE_TAX
            ? ['price_shown_minor' => $split['total'], 'price_tax' => self::TAX_INCLUDED]
            : ['price_shown_minor' => $split['net'], 'price_tax' => self::TAX_PLUS];
    }

    /**
     * The whole price of a booking of several services: each part as the
     * customer sees it, added up, since each service may carry its own tax.
     * One part (or none) is {@see self::show()} of the total.
     *
     * @param list<array{service_id: int|null, price_minor: int|null}> $parts
     * @return array{price_shown_minor: int|null, price_tax: string|null}
     */
    public function showTotal(int $tenantId, ?int $serviceId, ?int $totalMinor, array $parts): array
    {
        if ($totalMinor === null || count($parts) <= 1) {
            return $this->show($tenantId, $serviceId, $totalMinor);
        }
        $sum = 0;
        $tax = null;
        foreach ($parts as $part) {
            $one = $this->show($tenantId, $part['service_id'], $part['price_minor']);
            $sum += $one['price_shown_minor'] ?? 0;
            $tax ??= $one['price_tax'];
        }

        return ['price_shown_minor' => $sum, 'price_tax' => $tax];
    }

    /** The workspace's choice, `plus_tax` unless it chose otherwise. */
    public function mode(int $tenantId): string
    {
        return $this->settingsFor($tenantId)['mode'];
    }

    /** @return array{mode: string, inclusive: bool} */
    private function settingsFor(int $tenantId): array
    {
        if (!isset($this->settings[$tenantId])) {
            $keys = [SettingsRegistry::ACCOUNTING_CUSTOMER_PRICES, SettingsRegistry::ACCOUNTING_PRICES_INCLUDE_TAX];
            $stored = (new TenantSettingsRepository($this->db))->valuesFor($tenantId, $keys);
            $value = static fn (string $key): string => $stored[$key] ?? SettingsRegistry::defaultFor($key);
            $mode = $value(SettingsRegistry::ACCOUNTING_CUSTOMER_PRICES);
            $this->settings[$tenantId] = [
                'mode' => in_array($mode, self::MODES, true) ? $mode : self::PLUS_TAX,
                'inclusive' => $value(SettingsRegistry::ACCOUNTING_PRICES_INCLUDE_TAX) === 'true',
            ];
        }

        return $this->settings[$tenantId];
    }

    /** The tax category of the service's item, '' (the standard rate) when it has none. */
    private function category(int $tenantId, int $serviceId): string
    {
        $key = $tenantId . ':' . $serviceId;
        if (!isset($this->categories[$key])) {
            $stmt = $this->db->prepare(
                'SELECT i.tax_category FROM calendar_services s
                   JOIN inv_items i ON i.id = s.item_id AND i.tenant_id = s.tenant_id
                  WHERE s.tenant_id = :tid AND s.id = :id'
            );
            $stmt->execute([':tid' => $tenantId, ':id' => $serviceId]);
            $this->categories[$key] = strtolower(trim((string) ($stmt->fetchColumn() ?: '')));
        }

        return $this->categories[$key];
    }

    /** The sales tax rate for a category today, as an invoice would find it; 0 when there is none. */
    private function rate(int $tenantId, string $category): int
    {
        $category = $category === '' ? 'standard' : $category;
        $key = $tenantId . ':' . $category;
        if (!isset($this->rates[$key])) {
            $today = $this->today !== null ? (string) ($this->today)() : gmdate('Y-m-d');
            $stmt = $this->db->prepare(
                "SELECT rate_bp FROM acc_tax_codes
                  WHERE tenant_id = :tid AND direction = 'output' AND category = :category AND archived_at IS NULL
                    AND (valid_from IS NULL OR valid_from <= :d1) AND (valid_to IS NULL OR valid_to >= :d2)
                  ORDER BY valid_from DESC, id LIMIT 1"
            );
            $stmt->execute([':tid' => $tenantId, ':category' => $category, ':d1' => $today, ':d2' => $today]);
            $this->rates[$key] = max(0, (int) ($stmt->fetchColumn() ?: 0));
        }

        return $this->rates[$key];
    }
}
