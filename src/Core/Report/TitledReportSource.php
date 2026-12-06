<?php

declare(strict_types=1);

namespace Whity\Core\Report;

/**
 * A report whose printed title says more than its name, such as the dates it
 * covers (WHIT-1524). Ask for it once {@see ReportSourceInterface::rows()} ran.
 */
interface TitledReportSource extends ReportSourceInterface
{
    public function title(string $language): string;
}
