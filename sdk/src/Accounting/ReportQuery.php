<?php

declare(strict_types=1);

namespace Whity\Sdk\Accounting;

/**
 * What the reader chose for a money report (SDK 1.183, WHIT-1461): dates, a
 * branch and a basis. Core checks the values before a report sees them:
 * dates are `YYYY-MM-DD`, `from` is on or before `to`, and `ouId` is a branch
 * of the workspace the call runs in. A report reads only the keys it named
 * in {@see \Whity\Sdk\Contribute\WorkspaceReports::queryKeys()}.
 */
final class ReportQuery
{
    /** Aged by how late against the due date (the default). */
    public const BASIS_DUE_DATE = 'due_date';

    /** Aged by how old, counted from the invoice date. */
    public const BASIS_INVOICE_DATE = 'invoice_date';

    public function __construct(
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?string $asOf = null,
        public readonly ?int $ouId = null,
        public readonly string $basis = self::BASIS_DUE_DATE,
    ) {
    }
}
