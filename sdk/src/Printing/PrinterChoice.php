<?php

declare(strict_types=1);

namespace Whity\Sdk\Printing;

/** A printer a person can choose, from {@see Printing::printers()} (SDK 1.291). */
final class PrinterChoice
{
    /**
     * @param string $name      what an admin called it, such as "Counter printer"
     * @param bool   $online    whether its computer answered in the last minutes; when not, a print waits up to ten minutes
     * @param int    $maxCopies the most in one go
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly bool $online,
        public readonly int $maxCopies,
    ) {
    }
}
