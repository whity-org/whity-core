<?php

declare(strict_types=1);

namespace Whity\Core\Document\Theme;

use Whity\Core\Form\Print\FormPrintLabels;

/**
 * The page frame of an organisation's official paper (WHIT-1708): its names on
 * both sides of its logo, the department and a black rule at the top of every
 * page; its marks, the document control lines, a QR code, its stamp and the
 * page number at the bottom; its typeface, answer colour and grid.
 *
 * A theme whose `form.header` is `official` prints it on everything the theme
 * prints: form responses, the approval certificate, the editor's documents and
 * a screen's snapshot. The form printer lays out its own pages and takes the
 * bands from here; {@see self::around()} puts a finished flowing payload in the
 * frame. The control lines and the stamp belong to one document
 * (`form.prints`), so a document the theme says nothing about has neither.
 *
 * Pure and stateless.
 */
final class OfficialFrame
{
    /** Narrower paper (a receipt, A5) has no room for the frame and keeps its own look. */
    public const MIN_WIDTH_MM = 180.0;

    /** Room for the bands above and below, and the paper form's sides. */
    public const MARGIN = ['topMm' => 40, 'rightMm' => 20, 'bottomMm' => 34, 'leftMm' => 20];

    private const TITLE_MAX = 300;

    /** @param array<string, mixed> $style a resolved {@see FormPrintStyle} */
    public static function applies(array $style): bool
    {
        return ($style['header'] ?? null) === 'official';
    }

    /**
     * The name in the document's language where its text starts, the logo in the
     * middle with the department under it, and the other name at the end.
     *
     * @param array<string, mixed> $style
     * @param array<string, mixed> $workspace name, nameAr and logo
     * @return array<string, mixed>
     */
    public static function header(array $style, array $workspace, FormPrintLabels $t): array
    {
        $names = [(string) ($workspace['name'] ?? ''), trim((string) ($workspace['nameAr'] ?? ''))];
        if ($t->lang === 'ar' && $names[1] !== '') {
            $names = array_reverse($names);
        }
        $header = ['layout' => 'official', 'startName' => $names[0], 'endName' => $names[1], 'department' => $t->pick($style['department'])];
        $logo = $style['logo']['src'] ?? $workspace['logo'] ?? null;
        if ($logo !== null) {
            $header['logo'] = ['src' => $logo, 'alt' => ($style['logo']['alt'] ?? '') ?: (string) ($workspace['name'] ?? '')];
        }

        return $header;
    }

    /**
     * The marks, the document control lines, the QR code, the stamp, and the
     * page number in the middle under them.
     *
     * @param array<string, mixed> $style
     * @param array{value: string, caption?: string}|null $qr
     * @return array<string, mixed>
     */
    public static function footer(array $style, FormPrintLabels $t, ?array $qr = null): array
    {
        $pageOf = $t->lang === 'ar' ? 'صفحة {{page}} من {{pages}}' : 'Page {{page}} of {{pages}}';
        $footer = ['layout' => 'official', 'lines' => $style['control'], 'page' => $style['pageNumbers'] === 'short' ? '{{page}}-{{pages}}' : $pageOf];
        if ($style['footer']['marks'] && $style['marks'] !== []) {
            $footer['marks'] = array_map(static fn (array $m): array => ['src' => $m['src'], 'alt' => (string) ($m['alt'] ?? '')], array_slice($style['marks'], 0, FormPrintStyle::MAX_MARKS));
        }
        if ($qr !== null) {
            $footer['qr'] = $qr;
        }
        if ($style['stamp'] !== null) {
            $footer['stamp'] = $style['stamp'];
        }

        return $footer;
    }

    /**
     * The paper's typeface and colours, as Whity Render's theme keys.
     *
     * @param array<string, mixed> $style
     * @return array<string, string>
     */
    public static function theme(array $style): array
    {
        return array_filter([
            'face' => $style['font'] === 'serif' ? 'serif' : null,
            'answerStyle' => $style['answerStyle'] === 'italic' ? 'italic' : null,
            'answerColor' => $style['answerColor'],
            'fillColor' => $style['fillColor'],
        ], static fn (?string $v): bool => $v !== null);
    }

    /**
     * A finished flowing payload in the frame: the bands on every page, the
     * title in a box in place of the payload's own letterhead or heading, and
     * its tables drawn as a grid. What the letterhead said besides the name
     * (an address, a tax number, the reference, the date) prints under the
     * title, so nothing the document carried is lost.
     *
     * Returned as it came when the theme has no official frame or the paper is
     * too narrow for one.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $style
     * @param array<string, mixed> $workspace name, nameAr and logo
     * @param array{reference?: ?string, date?: ?string, lines?: list<string>} $details
     * @return array<string, mixed>
     */
    public static function around(array $payload, array $style, array $workspace, string $lang, array $details = []): array
    {
        if (!self::applies($style) || (float) ($payload['page']['widthMm'] ?? 0) < self::MIN_WIDTH_MM) {
            return $payload;
        }
        $t = new FormPrintLabels($lang);
        $content = array_values(is_array($payload['content'] ?? null) ? $payload['content'] : []);
        if (in_array($content[0]['type'] ?? '', ['letterhead', 'heading'], true)) {
            array_shift($content);
        }
        $top = [];
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title !== '') {
            $top[] = ['type' => 'formTitle', 'title' => mb_substr($title, 0, self::TITLE_MAX)] + ($style['titleStyle'] === 'boxed' ? ['style' => 'boxed'] : []);
        }
        $lines = array_values(array_filter(array_map(trim(...), $details['lines'] ?? []), static fn (string $l): bool => $l !== ''));
        if ($lines !== []) {
            $top[] = ['type' => 'formNote', 'text' => implode(' · ', $lines), 'centred' => true];
        }
        $cells = [];
        foreach (['reference' => $details['reference'] ?? null, 'date' => $details['date'] ?? null] as $label => $value) {
            if (trim((string) $value) !== '') {
                $cells[] = ['kind' => 'label', 'text' => $t->get($label), 'width' => 20];
                $cells[] = ['kind' => 'text', 'paragraphs' => [trim((string) $value)], 'width' => 30];
            }
        }
        if ($cells !== []) {
            $top[] = ['type' => 'paperRow', 'cells' => $cells];
        }

        $payload['content'] = [...$top, ...$content];
        $payload['lang'] = $lang;
        $payload['page']['margin'] = self::MARGIN;
        $payload['header'] = self::header($style, $workspace, $t);
        $payload['footer'] = self::footer($style, $t);
        $payload['theme'] = (is_array($payload['theme'] ?? null) ? $payload['theme'] : []) + self::theme($style) + ['grid' => true];

        return $payload;
    }

    /**
     * The verification code of an issued document: beside the stamp on every
     * page when the payload has the frame and the theme puts it there, else a
     * block of its own at the end, as always.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function withQr(array $payload, string $url, string $reference): array
    {
        if (($payload['footer']['layout'] ?? null) === 'official') {
            $payload['footer']['qr'] = ['value' => $url, 'caption' => (new FormPrintLabels((string) ($payload['lang'] ?? 'en')))->get('scanToVerify')];
        } else {
            $payload['content'][] = ['type' => 'qr', 'value' => $url, 'reference' => $reference];
        }

        return $payload;
    }
}
