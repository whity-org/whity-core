<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

/**
 * Whether labels fit one printer, for a person's print and a plugin's alike
 * (WHIT-2155, whity-desktop ADR 0011, section 8).
 *
 * @phpstan-import-type Printer from Printers
 */
final class LabelsForPrinter
{
    /**
     * @param Printer $printer
     * @return array{type: string, bytes: string}|string the document, or why not
     */
    public static function make(LabelDocument $label, array $printer, int $copies): array|string
    {
        // The limit is on what comes out, however it is asked for.
        if ($label->count() * $copies > Printers::maxCopies($printer)) {
            return 'too_many_copies';
        }
        // Never scaled: a price that shrank is worse than one that wasn't printed.
        $set = LabelSettings::of($printer['settings']);
        if (abs($set['width_mm'] - $label->widthMm) >= 0.15 || abs($set['height_mm'] - $label->heightMm) >= 0.15) {
            return 'wrong_label_size';
        }

        return $label->reaches($set) ? $label->document() : 'outside_print_area';
    }
}
