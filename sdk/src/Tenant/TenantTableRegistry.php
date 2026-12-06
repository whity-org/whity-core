<?php

declare(strict_types=1);

namespace Whity\Sdk\Tenant;

/**
 * The set of tables the {@see TenantPredicateScanner} reasons about (WC-194).
 *
 * Tenant isolation is enforced logically: a TENANT-OWNED table carries a
 * `tenant_id` column and every SELECT/UPDATE/DELETE on it must bind a
 * `tenant_id` predicate. A small set of tables are, by design, GLOBAL (no
 * `tenant_id` column; platform-unique rows) and are exempt.
 *
 * This registry is the SDK-portable, dependency-free model of those two sets.
 * It is what makes the scanner reusable across hosts and plugins:
 *
 *  - whity-core builds a registry from its OWN schema (users, roles, …) plus
 *    its sanctioned globals (revoked_tokens, …);
 *  - a distributable plugin builds a registry from ITS own migration tables
 *    (e.g. `announcements`) and {@see merge()}s in the host's table sets so a
 *    handler that reads a CORE tenant table without scoping is still flagged.
 *
 * The registry is immutable: {@see withTenantOwned()} / {@see withGlobal()} /
 * {@see merge()} return new instances, so a shared base set can be safely
 * extended per call site without spooky action at a distance.
 */
final class TenantTableRegistry
{
    /** The list of platforms itself, found by its `owner_tenant_id` (SDK 1.194). */
    public const PLATFORM_ROOT = 'platform_root';

    /** A platform's own rows, such as its rules: a `platform_id` and no `tenant_id` (SDK 1.194). */
    public const PLATFORM_ROWS = 'platform_rows';

    /**
     * Vendors' rows the platform's owner may read: a `tenant_id`, the vendor's,
     * AND a `platform_id` (SDK 1.194). Also list the table as tenant-owned.
     */
    public const VENDOR_ROWS = 'vendor_rows';

    public const PLATFORM_KINDS = [self::PLATFORM_ROOT, self::PLATFORM_ROWS, self::VENDOR_ROWS];

    /**
     * Tenant-owned table names (carry a `tenant_id` column), keyed by lowercase
     * name with a short provenance/rationale string.
     *
     * @var array<string, string>
     */
    private array $tenantOwned;

    /**
     * Sanctioned global table names (no `tenant_id` column, platform-unique),
     * keyed by lowercase name with a documented rationale.
     *
     * @var array<string, string>
     */
    private array $global;

    /**
     * Tables a platform's owner reads by `platform_id`, keyed by lowercase name
     * with their kind. On every other table that predicate scopes nothing.
     *
     * @var array<string, string>
     */
    private array $platform;

    /** Whether another registry was merged in, so its tables are settled. */
    private bool $merged = false;

    /**
     * @param array<string, string> $tenantOwned table => provenance/rationale
     * @param array<string, string> $global      table => rationale
     * @param array<string, string> $platform    table => one of {@see self::PLATFORM_KINDS} (SDK 1.194)
     */
    public function __construct(array $tenantOwned = [], array $global = [], array $platform = [])
    {
        $this->tenantOwned = self::lowercaseKeys($tenantOwned);
        $this->global = self::lowercaseKeys($global);
        $this->platform = self::lowercaseKeys($platform);
        foreach ($this->platform as $table => $kind) {
            if (!in_array($kind, self::PLATFORM_KINDS, true)) {
                throw new \InvalidArgumentException("{$table}: {$kind} is not a kind of platform table");
            }
        }
    }

    /**
     * A registry declaring the given tenant-owned tables (each with a reason),
     * and optionally the sanctioned globals. Convenience for plugins that only
     * need to name their own tables.
     *
     * @param array<string, string> $tenantOwned
     * @param array<string, string> $global
     */
    public static function for(array $tenantOwned, array $global = []): self
    {
        return new self($tenantOwned, $global);
    }

    /**
     * Return a copy with an extra tenant-owned table declared.
     */
    public function withTenantOwned(string $table, string $reason = ''): self
    {
        $tenantOwned = $this->tenantOwned;
        $tenantOwned[strtolower($table)] = $reason;

        return $this->with($tenantOwned, $this->global, $this->platform);
    }

    /**
     * Return a copy with an extra sanctioned-global table declared.
     */
    public function withGlobal(string $table, string $reason = ''): self
    {
        $global = $this->global;
        $global[strtolower($table)] = $reason;

        return $this->with($this->tenantOwned, $global, $this->platform);
    }

    /**
     * Return a copy with one more table a platform's owner reads by `platform_id`
     * (SDK 1.194, design section 45 §4.1). Vendors' rows also need
     * {@see self::withTenantOwned()}. Call it before {@see self::merge()}: after
     * that, a table either registry knows can't be opened to platform owners.
     *
     * @param string $kind {@see self::PLATFORM_ROWS} or {@see self::VENDOR_ROWS}
     */
    public function withPlatformTable(string $table, string $kind): self
    {
        $table = strtolower($table);
        if ($this->merged && $this->platformKind($table) !== $kind && ($this->isTenantOwned($table) || $this->isGlobal($table) || $this->platformKind($table) !== null)) {
            throw new \InvalidArgumentException("{$table}: say what a platform may read before merging another registry");
        }

        return $this->with($this->tenantOwned, $this->global, [$table => $kind] + $this->platform);
    }

    /**
     * Return a copy that also knows every table the other registry knows.
     *
     * A plugin merges the host's registry into its own so an unscoped query
     * against a HOST tenant table (not just the plugin's tables) is still
     * flagged. On a key collision the OTHER registry's entry wins for globals
     * (a host may sanction a table the plugin naively treated as owned) while
     * tenant-owned membership is the union. A table both registries know is a
     * platform table only if BOTH say so, whichever is merged into which: a
     * plugin can't open a host table, such as the host's invoices, to platform
     * owners.
     */
    public function merge(self $other): self
    {
        $platform = [];
        foreach ([[$this, $other], [$other, $this]] as [$one, $two]) {
            foreach ($one->platform as $table => $kind) {
                $known = isset($two->tenantOwned[$table]) || isset($two->global[$table]) || isset($two->platform[$table]);
                if (!$known || ($two->platform[$table] ?? null) === $kind) {
                    $platform[$table] = $kind;
                }
            }
        }
        $merged = new self([...$this->tenantOwned, ...$other->tenantOwned], [...$this->global, ...$other->global], $platform);
        $merged->merged = true;

        return $merged;
    }

    /**
     * @param array<string, string> $tenantOwned
     * @param array<string, string> $global
     * @param array<string, string> $platform
     */
    private function with(array $tenantOwned, array $global, array $platform): self
    {
        $copy = new self($tenantOwned, $global, $platform);
        $copy->merged = $this->merged;

        return $copy;
    }

    /**
     * What kind of platform table this is (one of {@see self::PLATFORM_KINDS}),
     * or null when `platform_id` scopes nothing on it (SDK 1.194).
     */
    public function platformKind(string $table): ?string
    {
        return $this->platform[strtolower($table)] ?? null;
    }

    /**
     * The tables a platform's owner reads by `platform_id` (SDK 1.194).
     *
     * @return list<string>
     */
    public function platformTables(): array
    {
        return array_keys($this->platform);
    }

    /**
     * Whether the table carries a `tenant_id` column and must therefore bind a
     * tenant predicate on every SELECT/UPDATE/DELETE.
     */
    public function isTenantOwned(string $table): bool
    {
        return array_key_exists(strtolower($table), $this->tenantOwned);
    }

    /**
     * Whether the table is a sanctioned global (non-tenant-scoped) table.
     */
    public function isGlobal(string $table): bool
    {
        return array_key_exists(strtolower($table), $this->global);
    }

    /**
     * The tenant-owned table names.
     *
     * @return list<string>
     */
    public function tenantOwnedTables(): array
    {
        return array_keys($this->tenantOwned);
    }

    /**
     * The sanctioned global table names.
     *
     * @return list<string>
     */
    public function globalTables(): array
    {
        return array_keys($this->global);
    }

    /**
     * @param array<string, string> $map
     * @return array<string, string>
     */
    private static function lowercaseKeys(array $map): array
    {
        $out = [];
        foreach ($map as $table => $reason) {
            $out[strtolower($table)] = $reason;
        }

        return $out;
    }
}
