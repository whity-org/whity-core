<?php

declare(strict_types=1);

namespace Whity\Core\Document\Print;

/**
 * A blocks screen as a dated PDF snapshot (#2864): what the person had on
 * screen, as Whity Render's flowing payload.
 *
 * WHERE THE CONTENT COMES FROM, AND WHY
 * -------------------------------------
 * The web app sends what it is showing: each visible block already turned
 * into a small print vocabulary (headings, text, key facts, tables, lists and
 * charts), with the values its selectors hold. Every one of those values was
 * fetched with the person's own session, from routes that enforce their own
 * permissions, so the PDF can never show more than the person can see. The
 * server does not fetch the screen's data a second time: it could not apply
 * the screen's own visibility rules, access gates, tabs and selections the
 * way the screen did, and a snapshot that differs from the screen it was made
 * from is the one thing a snapshot must not do.
 *
 * What the server adds is what the client must not decide: who made it and
 * when (the signed-in person and the server's clock, in the workspace's time
 * zone), the workspace's name, and the page. The caller's content is checked
 * here against a closed vocabulary with hard size caps; anything else is
 * refused with a sentence naming the part, never passed through.
 *
 * Charts print as the register says a chart prints on paper (section 6): grey,
 * the one bar that matters in ink, values on the bars, no legend. One chart is
 * one series; the web app sends a chart per series.
 */
final class ScreenSnapshotPrinter
{
    public const MAX_PARTS = 300;
    public const MAX_TEXT = 4000;
    public const MAX_SHORT = 200;
    public const MAX_TABLE_ROWS = 1000;
    public const MAX_TABLE_COLUMNS = 12;
    public const MAX_FACTS = 24;
    public const MAX_LIST_ITEMS = 500;
    public const MAX_BARS = 40;
    public const MAX_SELECTIONS = 12;

    /** How many key facts print on one row. */
    private const FACTS_PER_ROW = 4;

    /** The render service's own cap on a list panel; longer lists print as a one-column table. */
    private const LIST_PANEL_ITEMS = 30;

    /** @var array<string, array{widthMm: float, heightMm: float}> */
    private const PAPER = [
        'portrait' => ['widthMm' => 210.0, 'heightMm' => 297.0],
        'landscape' => ['widthMm' => 297.0, 'heightMm' => 210.0],
    ];

    private const MARGIN_MM = 16.0;

    public function __construct(private readonly ScreenPrintLabels $labels = new ScreenPrintLabels())
    {
    }

    /**
     * Why a snapshot cannot print, one sentence per problem; empty when it can.
     *
     * @param array<mixed> $snapshot the request body
     * @return list<string>
     */
    public function errors(array $snapshot): array
    {
        $errors = [];
        $lang = $snapshot['lang'] ?? 'en';
        if (!in_array($lang, ['en', 'ar'], true)) {
            $errors[] = '"lang" must be en or ar';
        }
        $selections = $snapshot['selections'] ?? [];
        if (!is_array($selections) || !array_is_list($selections) || count($selections) > self::MAX_SELECTIONS) {
            $errors[] = '"selections" must list at most ' . self::MAX_SELECTIONS . ' {label, value}';
        } else {
            foreach ($selections as $i => $selection) {
                if (!self::labelled($selection)) {
                    $errors[] = "\"selections[{$i}]\" must be {label, value} strings";
                }
            }
        }
        $content = $snapshot['content'] ?? null;
        if (!is_array($content) || !array_is_list($content) || $content === []) {
            $errors[] = '"content" must list what the screen shows';

            return $errors;
        }
        if (count($content) > self::MAX_PARTS) {
            $errors[] = '"content" may list at most ' . self::MAX_PARTS . ' parts';

            return $errors;
        }
        foreach ($content as $i => $part) {
            $error = self::partError($part, "content[{$i}]");
            if ($error !== null) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * The flowing payload. Call {@see errors()} first: this assumes a valid snapshot.
     *
     * @param array<mixed> $snapshot the request body
     * @param array{title: string, madeBy: string, madeAt: \DateTimeImmutable, workspace: string, orientation?: string} $context
     * @return array<string, mixed>
     */
    public function payload(array $snapshot, array $context): array
    {
        $title = self::clip(trim($context['title']) !== '' ? trim($context['title']) : 'Screen', self::MAX_SHORT);
        $date = $context['madeAt']->format('Y-m-d');
        $time = $context['madeAt']->format('H:i');
        $zone = $context['madeAt']->getTimezone()->getName();
        $orientation = ($context['orientation'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait';

        $content = [
            ['type' => 'heading', 'level' => 1, 'text' => $title, 'unnumbered' => true, 'inContents' => false],
            ['type' => 'paragraph', 'text' => $this->labels->madeBy($context['madeBy'], $date, $time, $zone)],
            ['type' => 'paragraph', 'text' => $this->labels->asOf()],
        ];
        /** @var list<array{label: string, value: string}> $selections */
        $selections = is_array($snapshot['selections'] ?? null) ? $snapshot['selections'] : [];
        foreach (self::factRows($selections) as $row) {
            $content[] = $row;
        }
        /** @var list<array<string, mixed>> $parts */
        $parts = $snapshot['content'];
        foreach ($parts as $part) {
            foreach (self::print($part) as $block) {
                $content[] = $block;
            }
        }

        $paper = self::PAPER[$orientation];
        $m = self::MARGIN_MM;
        $workspace = trim($context['workspace']);

        return [
            'title' => $title,
            'lang' => $snapshot['lang'] ?? 'en',
            'direction' => ($snapshot['lang'] ?? 'en') === 'ar' ? 'rtl' : 'ltr',
            'page' => [
                'widthMm' => $paper['widthMm'],
                'heightMm' => $paper['heightMm'],
                'margin' => ['topMm' => $m, 'rightMm' => $m, 'bottomMm' => $m, 'leftMm' => $m],
            ],
            'content' => $content,
            'header' => ['start' => $workspace, 'end' => $this->labels->continued($title), 'fromPage' => 2],
            'footer' => [
                'start' => $this->labels->pageOf(),
                'end' => $workspace !== '' ? $workspace . ' · ' . $date . ' ' . $time : $date . ' ' . $time,
            ],
        ];
    }

    /** The file name: the screen and the day it was made, `orders-board-2026-12-18.pdf`. */
    public static function fileName(string $featureId, \DateTimeImmutable $madeAt): string
    {
        $slug = preg_replace('/[^a-z0-9-]+/', '-', strtolower($featureId)) ?? 'screen';
        $slug = trim($slug, '-');

        return ($slug !== '' ? $slug : 'screen') . '-' . $madeAt->format('Y-m-d') . '.pdf';
    }

    private static function partError(mixed $part, string $at): ?string
    {
        if (!is_array($part)) {
            return "\"{$at}\" must be an object";
        }
        $type = $part['type'] ?? null;
        switch ($type) {
            case 'heading':
                if (!self::text($part['text'] ?? null, self::MAX_SHORT) || !in_array($part['level'] ?? 2, [2, 3], true)) {
                    return "\"{$at}\" must be {text, level: 2|3}";
                }

                return null;
            case 'text':
            case 'note':
                return self::text($part['text'] ?? null, self::MAX_TEXT) ? null : "\"{$at}.text\" must be a string";
            case 'facts':
                $items = $part['items'] ?? null;
                if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::MAX_FACTS) {
                    return "\"{$at}.items\" must list 1-" . self::MAX_FACTS . ' {label, value}';
                }
                foreach ($items as $item) {
                    if (!self::labelled($item)) {
                        return "\"{$at}.items\" entries must be {label, value} strings";
                    }
                }

                return null;
            case 'table':
                $columns = $part['columns'] ?? null;
                if (!is_array($columns) || !array_is_list($columns) || $columns === [] || count($columns) > self::MAX_TABLE_COLUMNS) {
                    return "\"{$at}.columns\" must list 1-" . self::MAX_TABLE_COLUMNS . ' headings';
                }
                foreach ($columns as $column) {
                    if (!self::text($column, self::MAX_SHORT)) {
                        return "\"{$at}.columns\" must be strings";
                    }
                }
                $rows = $part['rows'] ?? null;
                if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_TABLE_ROWS) {
                    return "\"{$at}.rows\" must list at most " . self::MAX_TABLE_ROWS . ' rows';
                }
                foreach ($rows as $row) {
                    if (!is_array($row) || !array_is_list($row) || count($row) !== count($columns)) {
                        return "\"{$at}.rows\" must each have one cell per column";
                    }
                    foreach ($row as $cell) {
                        if (!self::text($cell, self::MAX_TEXT)) {
                            return "\"{$at}.rows\" cells must be strings";
                        }
                    }
                }

                return self::optional($part, 'caption') ? null : "\"{$at}.caption\" must be a string";
            case 'list':
                $items = $part['items'] ?? null;
                if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::MAX_LIST_ITEMS) {
                    return "\"{$at}.items\" must list 1-" . self::MAX_LIST_ITEMS . ' strings';
                }
                foreach ($items as $item) {
                    if (!self::text($item, self::MAX_TEXT)) {
                        return "\"{$at}.items\" must be strings";
                    }
                }
                if (array_key_exists('ordered', $part) && !is_bool($part['ordered'])) {
                    return "\"{$at}.ordered\" must be true or false";
                }

                return self::optional($part, 'title') ? null : "\"{$at}.title\" must be a string";
            case 'chart':
                $bars = $part['bars'] ?? null;
                if (!is_array($bars) || !array_is_list($bars) || $bars === [] || count($bars) > self::MAX_BARS) {
                    return "\"{$at}.bars\" must list 1-" . self::MAX_BARS . ' bars';
                }
                foreach ($bars as $bar) {
                    if (!is_array($bar) || !self::text($bar['label'] ?? null, self::MAX_SHORT)
                        || !(is_int($bar['value'] ?? null) || (is_float($bar['value'] ?? null) && is_finite($bar['value'])))
                        || !self::optional($bar, 'display')) {
                        return "\"{$at}.bars\" entries must be {label, value: a number, display?}";
                    }
                }
                $highlight = $part['highlight'] ?? null;
                if ($highlight !== null && (!is_int($highlight) || $highlight < 0 || $highlight >= count($bars))) {
                    return "\"{$at}.highlight\" must be the index of one of its bars";
                }

                return self::optional($part, 'title') && self::optional($part, 'valueLabel')
                    ? null
                    : "\"{$at}.title\" and \"{$at}.valueLabel\" must be strings";
            default:
                return "\"{$at}.type\" must be one of: heading, text, note, facts, table, list, chart";
        }
    }

    /**
     * One valid part as render-service blocks.
     *
     * @param array<string, mixed> $part
     * @return list<array<string, mixed>>
     */
    private static function print(array $part): array
    {
        switch ($part['type']) {
            case 'heading':
                return [[
                    'type' => 'heading',
                    'level' => (int) ($part['level'] ?? 2),
                    'text' => (string) $part['text'],
                    'unnumbered' => true,
                    'inContents' => false,
                ]];
            case 'text':
                return [['type' => 'paragraph', 'text' => (string) $part['text']]];
            case 'note':
                $text = (string) $part['text'];

                return [['type' => 'paragraph', 'text' => $text, 'runs' => [['text' => $text, 'italic' => true]]]];
            case 'facts':
                /** @var list<array{label: string, value: string}> $items */
                $items = $part['items'];

                return self::factRows($items);
            case 'table':
                // A screen's table title prints as a small heading above it, not as
                // a numbered "Table 3" caption: a snapshot has no list of tables.
                $out = [];
                if (is_string($part['caption'] ?? null) && trim($part['caption']) !== '') {
                    $out[] = ['type' => 'heading', 'level' => 3, 'text' => $part['caption'], 'unnumbered' => true, 'inContents' => false];
                }
                $out[] = ['type' => 'table', 'columns' => $part['columns'], 'rows' => $part['rows']];

                return $out;
            case 'list':
                /** @var list<string> $items */
                $items = $part['items'];
                $title = is_string($part['title'] ?? null) && trim($part['title']) !== '' ? $part['title'] : null;
                if (count($items) > self::LIST_PANEL_ITEMS) {
                    $rows = [];
                    foreach ($items as $n => $item) {
                        $rows[] = [($part['ordered'] ?? false) === true ? ($n + 1) . '. ' . $item : $item];
                    }

                    return [['type' => 'table', 'columns' => [$title ?? ''], 'rows' => $rows]];
                }
                $list = ['type' => 'list', 'tone' => 'plain', 'ordered' => ($part['ordered'] ?? false) === true, 'items' => $items];
                if ($title !== null) {
                    $list['title'] = $title;
                }

                return [$list];
            case 'chart':
                $chart = ['type' => 'barChart', 'bars' => []];
                foreach ($part['bars'] as $bar) {
                    $entry = ['label' => (string) $bar['label'], 'value' => $bar['value'] + 0];
                    if (is_string($bar['display'] ?? null) && $bar['display'] !== '') {
                        $entry['display'] = $bar['display'];
                    }
                    $chart['bars'][] = $entry;
                }
                foreach (['title', 'valueLabel'] as $key) {
                    if (is_string($part[$key] ?? null) && trim($part[$key]) !== '') {
                        $chart[$key] = $part[$key];
                    }
                }
                if (is_int($part['highlight'] ?? null)) {
                    $chart['highlight'] = $part['highlight'];
                }

                return [$chart];
        }

        return [];
    }

    /**
     * Key facts in rows of {@see FACTS_PER_ROW}, each a `facts` block.
     *
     * @param list<array{label: string, value: string}> $items
     * @return list<array<string, mixed>>
     */
    private static function factRows(array $items): array
    {
        $rows = [];
        foreach (array_chunk($items, self::FACTS_PER_ROW) as $chunk) {
            $rows[] = ['type' => 'facts', 'items' => array_map(
                static fn (array $item): array => ['label' => (string) $item['label'], 'value' => (string) $item['value']],
                $chunk,
            )];
        }

        return $rows;
    }

    private static function labelled(mixed $item): bool
    {
        return is_array($item) && self::text($item['label'] ?? null, self::MAX_SHORT) && self::text($item['value'] ?? null, self::MAX_TEXT);
    }

    /** @param array<mixed> $part */
    private static function optional(array $part, string $key): bool
    {
        return !array_key_exists($key, $part) || $part[$key] === null || self::text($part[$key], self::MAX_SHORT);
    }

    private static function text(mixed $value, int $max): bool
    {
        return is_string($value) && mb_strlen($value) <= $max;
    }

    private static function clip(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }
}
