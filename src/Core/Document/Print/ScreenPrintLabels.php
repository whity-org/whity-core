<?php

declare(strict_types=1);

namespace Whity\Core\Document\Print;

use Whity\Core\i18n\ServerLabels;

/**
 * The words a screen snapshot adds around what the screen showed (#2864): who
 * made it and when, and the page furniture. Translated at serving time
 * (#1044); `{{page}}` and `{{pages}}` are filled by Whity Render on each page.
 * Dates and times stay in Western digits in both languages.
 *
 * @i18n-keys documents
 *   print.screen.madeBy = Made by {name} on {date} at {time} ({zone})
 *   print.screen.asOf = A snapshot: every figure is as it was when this was made.
 */
final class ScreenPrintLabels
{
    public function __construct(
        private readonly ?ServerLabels $labels = null,
        private readonly PrintLabels $print = new PrintLabels(),
    ) {
    }

    public function madeBy(string $name, string $date, string $time, string $zone): string
    {
        return str_replace(
            ['{name}', '{date}', '{time}', '{zone}'],
            [$name, $date, $time, $zone],
            $this->get('print.screen.madeBy', 'Made by {name} on {date} at {time} ({zone})'),
        );
    }

    public function asOf(): string
    {
        return $this->get('print.screen.asOf', 'A snapshot: every figure is as it was when this was made.');
    }

    public function pageOf(): string
    {
        return $this->print->pageOf();
    }

    public function continued(string $title): string
    {
        return $this->print->continued($title);
    }

    private function get(string $key, string $english): string
    {
        return $this->labels?->label(PrintLabels::DOMAIN, $key, $english) ?? $english;
    }
}
