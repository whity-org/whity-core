<?php

declare(strict_types=1);

namespace Whity\Core\Billing\External;

use PDO;
use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * Where a billing sweep stopped, so the next one goes on from there.
 *
 * A sweep asks about at most a hundred workspaces, to leave the billing service's
 * request budget to the people checking out, and goes round all of them in turn.
 *
 * Kept in `app_settings` as an out-of-registry value, so it is not a setting
 * anybody sees. Losing it costs nothing: the next sweep begins at the start.
 */
final class SweepPosition
{
    /** The highest id the column can hold; PostgreSQL refuses a larger number than that. */
    private const LAST_ID = 2147483647;

    private readonly GlobalSettingsRepository $store;
    private readonly string $key;

    private int $before = 0;

    /** @param string $sweep A fixed name for the sweep, never input. */
    public function __construct(PDO $pdo, string $sweep)
    {
        $this->store = new GlobalSettingsRepository($pdo);
        $this->key = 'billing.sweep_position.' . $sweep;
    }

    /**
     * The next workspaces: those after the last one asked about, then from the
     * start again when the end leaves room. None comes twice.
     *
     * Each is noted as it is handed out and not afterwards, so a workspace that
     * makes the sweep fail does not hold up everybody behind it for ever.
     *
     * @param \Closure(int, int, int): array<int, ?string> $between The candidates by id, lowest first:
     *        above the first argument, up to the second, at most the third of them.
     *
     * @return \Generator<int, ?string>
     */
    public function next(int $limit, \Closure $between): \Generator
    {
        $limit = max(1, $limit);
        $this->before = max(0, (int) ($this->store->get($this->key) ?? '0'));
        $batch = $between($this->before, self::LAST_ID, $limit);
        if ($this->before > 0 && count($batch) < $limit) {
            $batch += $between(0, $this->before, $limit - count($batch));
        }

        foreach ($batch as $tenantId => $value) {
            $this->store->set($this->key, (string) $tenantId);
            yield $tenantId => $value;
            $this->before = $tenantId;
        }
    }

    /** The last one handed out got no answer because of a rate limit: it is first next time. */
    public function askAgain(): void
    {
        $this->store->set($this->key, (string) $this->before);
    }
}
