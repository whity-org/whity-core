<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Accounting\ReportQuery;
use Whity\Sdk\Accounting\ReportSheet;

/**
 * Adds money reports to the workspace's Reports (SDK 1.183, WHIT-1461, design
 * section 32 §10.3). Core's own money reports (profit and loss, balance
 * sheet, cash flow, aged receivables and payables, trial balance) come
 * through this same point, so a plugin's report is listed, printed to PDF
 * and exported to Excel exactly like them, under `GET /api/reports`.
 *
 * Core binds at most one, through the host's service container, keyed by
 * this interface, and lists its reports BESIDE core's: a plugin adds, it
 * never replaces. A key that clashes with one already listed is left out
 * (and logged).
 *
 * The workspace comes from the call, never from an argument. Read the books
 * through the accounting services (`Reports`, `Ledger`); every report names
 * the existing permission that governs reading what it shows, and core shows
 * it only to people who hold that permission.
 */
interface WorkspaceReports
{
    /**
     * The reports this adds: lowercase slugs (`[a-z][a-z0-9_]*`), unique.
     *
     * @return list<string>
     */
    public function keys(): array;

    /** The report's name in a language (`en`, `ar`). */
    public function label(string $key, string $language): string;

    /** The permission needed to read it, such as `accounting:read`. */
    public function permission(string $key): string;

    /**
     * The query keys the report reads, from `from`, `to`, `as_of`, `ou_id`
     * and `basis`.
     *
     * @return list<string>
     */
    public function queryKeys(string $key): array;

    /** Runs the report for the workspace the call is in. */
    public function sheet(string $key, ReportQuery $query, string $language): ReportSheet;
}
