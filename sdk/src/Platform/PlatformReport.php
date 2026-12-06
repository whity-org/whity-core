<?php

declare(strict_types=1);

namespace Whity\Sdk\Platform;

/**
 * A report a plugin adds to a platform's console (SDK 1.198, design section 45
 * §4.5): a table over a period, for the workspace that owns the platform.
 *
 * Core asks for it only after it has checked that the person may see the
 * platform's reports, and passes the id of THEIR platform. Read your own tables
 * with `platform_id = :platform_id`, listed as platform tables
 * ({@see \Whity\Sdk\Tenant\TenantTableRegistry::withPlatformTable()}), and never
 * a vendor's other records.
 */
interface PlatformReport
{
    /** Lower case letters, digits and underscores. It is shown as `<your plugin>.<key>`. */
    public function key(): string;

    /** @return array{en: string, ar: string} */
    public function label(): array;

    /**
     * `kind` says how a value is shown: `text`, `number`, `money` (minor units of
     * the platform's currency), `percent` (basis points) or `date`.
     *
     * @return list<array{key: string, label: array{en: string, ar: string}, kind: string}>
     */
    public function columns(): array;

    /**
     * @param \DateTimeImmutable $from  The first moment, in UTC.
     * @param \DateTimeImmutable $until The first moment after it.
     * @return list<array<string, int|float|string|null>> At most 1,000 rows, each with the columns' keys.
     */
    public function rows(int $platformId, \DateTimeImmutable $from, \DateTimeImmutable $until): array;
}
