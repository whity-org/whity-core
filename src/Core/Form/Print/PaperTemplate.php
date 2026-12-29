<?php

declare(strict_types=1);

namespace Whity\Core\Form\Print;

use Whity\Core\Form\FieldType;

/**
 * An organisation's own paper form, cell by cell (WHIT-2158): the rows, widths,
 * shades and words of the original, with a place for each answer. Where
 * {@see PaperFormLayout} works the grid out from the online form, this prints
 * exactly what the layout says, so a form that moved online still comes out as
 * the approved document it replaced.
 *
 * The layout is data, set for one form in the document theme
 * (`form.prints["form:<key>"].layout`): `{lang?, skip?, items}`. An item is one of
 *
 *  - `{section}`: a section's heading; `{note}`: a line outside the grid
 *  - `{office: {label, committee?, rows: [{label, hint?, value}]}}`: the box at the top
 *  - `{cells, start?}`: one row; `start` leaves a gap above it, as between two tables
 *  - `{each: "<repeating question>", min?, items}`: the items once for each entry,
 *    and empty ones up to `min`
 *
 * and any item takes `if`. A cell is `{look?, w?, centre?, lines}`, or `rows` of
 * cells in place of `lines` (a label beside several rows), or `sign` (a drawn
 * signature). `look` is `head`, `label`, `text` or `answer`.
 *
 * In a line: `**bold**`, `<<small>>`, `[[condition]]` a tick box, `{value}` an
 * answer, `{value|words}` with words for when there is none,
 * `{value?condition|words}` an answer printed only when the condition holds, and
 * `{?condition:words}` words of the form that do. A line starting `- `
 * is a bullet; one starting `?` is left out while it has no answer in it.
 *
 * A value is a question's key, `key.name` or `key.date` (a signature),
 * `.column` (inside `each`), `key[column=value].column`, `attachment:key`,
 * `office:key`, `office:key.date`, `office:key.by`, `decision.date`,
 * `decision.conditions`, `submission.date` or `approval.number`. A condition is
 * a value, or `value=option`.
 *
 * NOTHING ANSWERED GETS LOST: a question with an answer that the layout neither
 * prints nor names in `skip` prints after the form.
 */
final class PaperTemplate
{
    public const LOOKS = ['head', 'label', 'text', 'answer'];
    private const MAX_ITEMS = 600;
    private const MAX_CELLS = 12;
    private const MAX_LINES = 40;
    private const MAX_LINE = 3000;
    /** A cell of rows holding more than this breaks across pages row by row. */
    private const STACK_TEXT = 400;
    private const RUN_TEXT = 20000;
    private const TOKEN = '/(\*\*|<<|>>|\[\[[^\[\]]+\]\]|\{[^{}]+\})/u';

    /** @var array<string, array<string, mixed>> */
    private array $fields = [];
    /** @var array<string, mixed> */
    private array $answers = [];
    /** @var array<string, array{value: string, raw: string, by: ?string, at: ?string}> */
    private array $office = [];
    /** @var array{field: array<string, mixed>, row: array<string, mixed>}|null the entry being printed */
    private ?array $entry = null;
    /** @var array<string, string> */
    private array $facts = [];
    private string $status = '';
    /** @var array<string, list<string>> the files numbered so far, so a second mention keeps its number */
    private array $numbered = [];

    public function __construct(private readonly FormPrintout $printout, private readonly FormPrintLabels $t)
    {
    }

    /**
     * @param array<string, mixed> $layout
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     * @param list<array<string, mixed>> $stages
     * @param array<string, mixed>|null $decision
     * @return list<array<string, mixed>>
     */
    public function build(array $layout, array $fields, array $answers, array $stages, ?array $decision, string $reference, ?string $receivedAt): array
    {
        $this->fields = array_column($fields, null, 'field_key');
        $this->answers = $answers;
        $this->status = (string) ($decision['status'] ?? '');
        $this->facts = [
            'submission.date' => $this->t->date($receivedAt),
            'approval.number' => in_array($this->status, ['approved', 'conditional'], true) ? $reference : '',
            'decision.date' => $this->t->date($decision['decidedAt'] ?? null),
            'decision.conditions' => trim((string) ($decision['conditions'] ?? '')),
        ];
        $this->office = [];
        $this->numbered = [];
        foreach ($stages as $stage) {
            foreach ($stage['rows'] as $row) {
                $chosen = array_column(array_filter($row['options'], static fn (array $o): bool => $o['chosen']), 'text');
                $this->office[(string) $row['key']] = [
                    'value' => $chosen !== [] ? implode(', ', $chosen) : (string) $row['value'], 'raw' => (string) $row['value'],
                    'by' => $stage['by'], 'at' => $stage['at'],
                ];
            }
        }

        return $this->items($layout['items'] ?? []);
    }

    /**
     * The questions the layout prints or leaves out on purpose.
     *
     * @param array<string, mixed> $layout
     * @return list<string>
     */
    public static function placed(array $layout): array
    {
        $keys = array_map('strval', is_array($layout['skip'] ?? null) ? $layout['skip'] : []);
        array_walk_recursive($layout, static function (mixed $value, int|string $name) use (&$keys): void {
            if (!is_string($value)) {
                return;
            }
            if (in_array($name, ['each', 'sign', 'if'], true)) {
                $keys[] = self::keyOf($value);

                return;
            }
            preg_match_all(self::TOKEN, $value, $m);
            foreach ($m[1] as $token) {
                if ($token[0] === '{' || str_starts_with($token, '[[')) {
                    $keys[] = self::keyOf(trim($token, '{}[]?'));
                }
            }
        });

        return array_values(array_unique(array_filter($keys)));
    }

    /** What is wrong with a layout, or null. */
    public static function error(mixed $layout): ?string
    {
        if (!is_array($layout) || array_diff(array_keys($layout), ['lang', 'skip', 'items']) !== []) {
            return 'must be { lang?, skip?, items }.';
        }
        if (!in_array($layout['lang'] ?? 'en', ['en', 'ar'], true)) {
            return 'lang must be en or ar.';
        }
        $skip = $layout['skip'] ?? [];
        if (!is_array($skip) || !array_is_list($skip) || array_filter($skip, static fn (mixed $k): bool => !is_string($k)) !== []) {
            return 'skip must list question keys.';
        }
        $count = 0;

        return self::itemsError($layout['items'] ?? null, 'items', $count, true);
    }

    private static function itemsError(mixed $items, string $at, int &$count, bool $outer): ?string
    {
        if (!is_array($items) || !array_is_list($items) || $items === []) {
            return "{$at} must be a list.";
        }
        foreach ($items as $i => $item) {
            $here = "{$at}[{$i}]";
            if (++$count > self::MAX_ITEMS) {
                return 'holds more than ' . self::MAX_ITEMS . ' items.';
            }
            if (!is_array($item)) {
                return "{$here} must be an object.";
            }
            $kind = array_values(array_intersect(['section', 'note', 'office', 'cells', 'each'], array_keys($item)));
            $allowed = ['if', ...$kind, ...match ($kind[0] ?? '') {
                'cells' => ['start'],
                'each' => ['min', 'items'],
                default => [],
            }];
            if (count($kind) !== 1 || array_diff(array_keys($item), $allowed) !== [] || (isset($item['if']) && !is_string($item['if']))) {
                return "{$here} must be one of section, note, office, cells and each.";
            }
            $error = match ($kind[0]) {
                'section', 'note' => is_string($item[$kind[0]]) && mb_strlen($item[$kind[0]]) <= self::MAX_LINE ? null : "{$here} must be text.",
                'office' => self::officeError($item['office'], $here),
                'cells' => self::cellsError($item['cells'], "{$here}.cells", false),
                default => !$outer || !is_string($item['each']) || !is_int($item['min'] ?? 0) || ($item['min'] ?? 0) < 0 || ($item['min'] ?? 0) > 20
                    ? "{$here} must be { each: a repeating question, min?: 0-20, items }, and not inside another."
                    : self::itemsError($item['items'] ?? null, "{$here}.items", $count, false),
            };
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private static function officeError(mixed $box, string $at): ?string
    {
        $rows = is_array($box) ? ($box['rows'] ?? null) : null;
        $good = is_array($box) && array_diff(array_keys($box), ['label', 'committee', 'rows']) === []
            && is_string($box['label'] ?? null) && is_string($box['committee'] ?? '') && is_array($rows) && array_is_list($rows) && count($rows) >= 1 && count($rows) <= 4;
        foreach ($good ? $rows : [] as $row) {
            $good = $good && is_array($row) && is_string($row['label'] ?? null) && is_string($row['hint'] ?? '') && is_string($row['value'] ?? null);
        }

        return $good ? null : "{$at}.office must be { label, committee?, rows: 1-4 { label, hint?, value } }.";
    }

    private static function cellsError(mixed $cells, string $at, bool $stacked): ?string
    {
        if (!is_array($cells) || !array_is_list($cells) || $cells === [] || count($cells) > self::MAX_CELLS) {
            return "{$at} must be 1-" . self::MAX_CELLS . ' cells.';
        }
        foreach ($cells as $i => $cell) {
            $here = "{$at}[{$i}]";
            if (!is_array($cell) || array_diff(array_keys($cell), ['look', 'w', 'centre', 'lines', 'rows', 'sign']) !== []
                || !in_array($cell['look'] ?? 'text', self::LOOKS, true) || !is_bool($cell['centre'] ?? false)
                || (isset($cell['w']) && (!is_numeric($cell['w']) || $cell['w'] < 1 || $cell['w'] > 100))
                || (isset($cell['sign']) && !is_string($cell['sign']))) {
                return "{$here} must be { look?, w?, centre?, lines | rows | sign }.";
            }
            $lines = $cell['lines'] ?? [];
            if (!is_array($lines) || !array_is_list($lines) || count($lines) > self::MAX_LINES
                || array_filter($lines, static fn (mixed $l): bool => !is_string($l) || mb_strlen($l) > self::MAX_LINE) !== []) {
                return "{$here}.lines must be at most " . self::MAX_LINES . ' texts.';
            }
            if (isset($cell['rows'])) {
                if ($stacked || !is_array($cell['rows']) || !array_is_list($cell['rows']) || $cell['rows'] === [] || count($cell['rows']) > 20) {
                    return "{$here}.rows must be 1-20 rows, and not inside another cell's rows.";
                }
                foreach ($cell['rows'] as $r => $row) {
                    $error = self::cellsError($row, "{$here}.rows[{$r}]", true);
                    if ($error !== null) {
                        return $error;
                    }
                }
            }
        }

        return null;
    }

    /* ---------------------------------------------------------------- items */

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function items(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (isset($item['if']) && !$this->holds((string) $item['if'])) {
                continue;
            }
            if (isset($item['section'])) {
                $out[] = ['type' => 'formSection', 'style' => 'capitals', 'number' => '', 'title' => (string) $item['section']];
            } elseif (isset($item['note'])) {
                $out[] = ['type' => 'formNote', 'text' => $this->plain((string) $item['note'])];
            } elseif (isset($item['office'])) {
                $box = $item['office'];
                $out[] = ['type' => 'officeBox', 'committee' => (string) ($box['committee'] ?? ''), 'label' => (string) $box['label'], 'rows' => array_map(
                    fn (array $r): array => ['label' => (string) $r['label'], 'value' => mb_substr($this->plain((string) $r['value']), 0, 300)] + (isset($r['hint']) ? ['hint' => (string) $r['hint']] : []),
                    $box['rows'],
                )];
            } elseif (isset($item['each'])) {
                $field = $this->fields[(string) $item['each']] ?? [];
                $rows = $this->answers[(string) $item['each']] ?? null;
                $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
                foreach (array_pad($rows, (int) ($item['min'] ?? 0), []) as $row) {
                    $this->entry = ['field' => $field, 'row' => $row];
                    array_push($out, ...$this->items($item['items']));
                }
                $this->entry = null;
            } else {
                array_push($out, ...$this->row($item['cells'], ($item['start'] ?? false) === true));
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $cells
     * @return list<array<string, mixed>>
     */
    private function row(array $cells, bool $start): array
    {
        $drawn = array_map($this->cell(...), $cells);
        $first = $start ? ['start' => true] : [];
        foreach ($drawn as $i => $cell) {
            if ($cell['kind'] !== 'stack' || self::length($cell) <= self::STACK_TEXT) {
                continue;
            }
            // Too much for one row that never splits: a row for each of its
            // rows, the label beside the first.
            $out = [];
            $inside = $cell['rows'];
            foreach ($inside as $n => $row) {
                $around = $drawn;
                foreach ($around as $j => $other) {
                    if ($n > 0 && $j !== $i && $other['kind'] === 'rich') {
                        $around[$j]['paragraphs'] = [];
                    }
                }
                $total = array_sum(array_map(static fn (array $c): float => (float) ($c['width'] ?? 100 / count($row)), $row));
                $width = (float) ($cell['width'] ?? 100 / count($drawn));
                $scaled = array_map(static fn (array $c): array => ['width' => max(1, round((float) ($c['width'] ?? 100 / count($row)) / $total * $width, 2))] + $c, $row);
                array_splice($around, $i, 1, $scaled);
                $out[] = ['type' => 'paperRow', 'cells' => $around] + ($n === 0 ? $first : []);
            }

            return $out;
        }

        return [['type' => 'paperRow', 'cells' => $drawn] + (self::isHeading($cells) ? ['keepWithNext' => true] : []) + $first];
    }

    /**
     * A row of grey cells only is a heading: it goes with what follows.
     *
     * @param list<array<string, mixed>> $cells
     */
    private static function isHeading(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (!in_array($cell['look'] ?? 'text', ['head', 'label'], true) || isset($cell['rows']) || isset($cell['sign'])
                || preg_match('/\[\[/', implode('', $cell['lines'] ?? [])) === 1) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $cell */
    private static function length(array $cell): int
    {
        $n = 0;
        array_walk_recursive($cell, static function (mixed $v, int|string $k) use (&$n): void {
            $n += $k === 'text' ? mb_strlen((string) $v) : 0;
        });

        return $n;
    }

    /**
     * @param array<string, mixed> $cell
     * @return array<string, mixed>
     */
    private function cell(array $cell): array
    {
        $shape = (isset($cell['w']) ? ['width' => $cell['w']] : []) + (($cell['centre'] ?? false) === true ? ['centre' => true] : []);
        if (isset($cell['rows'])) {
            return ['kind' => 'stack', 'rows' => array_map(fn (array $row): array => array_map($this->cell(...), $row), $cell['rows'])] + $shape;
        }
        if (isset($cell['sign'])) {
            $answer = $this->answers[(string) $cell['sign']] ?? null;
            $drawing = is_array($answer) ? FormPrintout::drawing($answer['drawing'] ?? null) : null;
            $name = $this->values((string) $cell['sign'] . '.name')[0] ?? '';

            // Signed by typing the name, or drawn.
            return ['kind' => 'drawing'] + ($drawing !== null ? ['drawing' => $drawing] : ($name !== '' ? ['text' => mb_substr($name, 0, 300)] : [])) + $shape;
        }
        $paragraphs = [];
        foreach ($cell['lines'] ?? [] as $line) {
            array_push($paragraphs, ...$this->line((string) $line));
        }

        return ['kind' => 'rich', 'look' => (string) ($cell['look'] ?? 'text'), 'paragraphs' => array_slice($paragraphs, 0, 400)] + $shape;
    }

    /* ---------------------------------------------------------------- words */

    /** @return list<array<string, mixed>> */
    private function line(string $line): array
    {
        $optional = str_starts_with($line, '?');
        $line = $optional ? substr($line, 1) : $line;
        $bullet = str_starts_with($line, '- ') ? ['bullet' => true] : [];
        $line = $bullet !== [] ? substr($line, 2) : $line;
        // An answer alone on its line keeps the paragraphs it was typed in.
        if (preg_match('/^\{([^{}|?]+)\}$/u', $line, $m) === 1) {
            return array_map(static fn (string $p): array => ['runs' => [['text' => mb_substr($p, 0, self::RUN_TEXT), 'answer' => true]]] + $bullet, $this->values($m[1]));
        }
        $runs = [];
        $look = [];
        $answered = false;
        foreach (preg_split(self::TOKEN, $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if ($part === '**') {
                $look = isset($look['bold']) ? array_diff_key($look, ['bold' => 1]) : $look + ['bold' => true];
            } elseif ($part === '<<') {
                $look += ['small' => true];
            } elseif ($part === '>>') {
                unset($look['small']);
            } elseif (str_starts_with($part, '[[')) {
                $runs[] = ['chosen' => $this->holds(substr($part, 2, -2))];
            } elseif ($part[0] === '{' && str_ends_with($part, '}')) {
                [$text, $own] = $this->filled(substr($part, 1, -1));
                $answered = $answered || $own;
                if ($text !== '') {
                    $runs[] = ['text' => mb_substr($text, 0, self::RUN_TEXT)] + ($own ? ['answer' => true] : []) + $look;
                }
            } else {
                $runs[] = ['text' => $part] + $look;
            }
        }

        return $optional && !$answered ? [] : [['runs' => array_slice($runs, 0, 60)] + $bullet];
    }

    /** A line without its marks, for a place that takes words only. */
    private function plain(string $line): string
    {
        return trim(implode('', array_map(static fn (array $p): string => implode('', array_column($p['runs'], 'text')), $this->line($line))));
    }

    /**
     * What goes in braces: an answer (true), or the form's own words (false).
     *
     * @return array{0: string, 1: bool}
     */
    private function filled(string $inside): array
    {
        if ($inside[0] === '?') {
            [$condition, $words] = array_pad(explode(':', substr($inside, 1), 2), 2, '');

            return $this->holds($condition) ? [$words, true] : ['', false];
        }
        [$value, $otherwise] = array_pad(explode('|', $inside, 2), 2, '');
        [$value, $condition] = array_pad(explode('?', $value, 2), 2, '');
        $text = $condition === '' || $this->holds($condition) ? implode(' ', $this->values($value)) : '';

        return $text !== '' ? [$text, true] : [$otherwise, false];
    }

    private function holds(string $condition): bool
    {
        // The last "=" outside brackets: `list[activity=x].time` has none.
        $open = strrpos($condition, ']');
        $at = strpos($condition, '=', $open === false ? 0 : $open);
        if ($at === false) {
            $asked = str_starts_with($condition, 'attachment:') ? substr($condition, 11) : $condition;
            // Answered at all, whatever kind of question it is.
            return array_key_exists($asked, $this->fields) ? !$this->printout->isBlank($this->answers[$asked] ?? null) : $this->values($condition) !== [];
        }
        [$value, $option] = [substr($condition, 0, $at), substr($condition, $at + 1)];
        if ($value === 'decision') {
            return $this->status === $option;
        }
        if (str_starts_with($value, 'office:')) {
            return ($this->office[substr($value, 7)]['raw'] ?? null) === $option;
        }
        $answer = $value[0] === '.' ? ($this->entry['row'][substr($value, 1)] ?? null) : ($this->answers[$value] ?? null);
        $chosen = array_map(static fn (mixed $v): string => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, array_filter(is_array($answer) ? $answer : [$answer], 'is_scalar'));

        return in_array($option, $chosen, true);
    }

    /**
     * A value's paragraphs, none when there is no answer.
     *
     * @return list<string>
     */
    private function values(string $value): array
    {
        $value = trim($value);
        if (isset($this->facts[$value])) {
            return self::some($this->facts[$value]);
        }
        if ($value === '') {
            return [];
        }
        if ($value[0] === '.') {
            return $this->entry === null ? [] : $this->column($this->entry['field'], $this->entry['row'], substr($value, 1));
        }
        if (str_starts_with($value, 'attachment:')) {
            $answer = $this->answers[substr($value, 11)] ?? null;
            if (isset($this->numbered[$value])) {
                return $this->numbered[$value];
            }
            $names = [];
            $count = $this->printout->isBlank($answer) ? 0 : (is_array($answer) ? count($answer) : 1);
            for ($i = 0; $i < $count && $i < 5; $i++) {
                $names[] = $this->t->get('attachmentN', ['n' => ++$this->printout->attachments]);
            }

            return $this->numbered[$value] = self::some(implode(', ', $names));
        }
        if (str_starts_with($value, 'office:')) {
            [$key, $part] = array_pad(explode('.', substr($value, 7), 2), 2, 'value');
            $entry = $this->office[$key] ?? null;
            if ($entry === null || $entry['value'] === '') {
                return [];
            }

            return self::some(match ($part) {
                'date' => $this->t->date($entry['at']),
                'by' => (string) $entry['by'],
                default => $entry['value'],
            });
        }
        if (preg_match('/^([\w-]+)\[(\w+)=([^\]]*)\]\.(\w+)$/', $value, $m) === 1) {
            $out = [];
            foreach (is_array($this->answers[$m[1]] ?? null) ? $this->answers[$m[1]] : [] as $row) {
                if (is_array($row) && (string) ($row[$m[2]] ?? '') === $m[3]) {
                    array_push($out, ...$this->column($this->fields[$m[1]] ?? [], $row, $m[4]));
                }
            }

            return $out;
        }
        [$key, $part] = array_pad(explode('.', $value, 2), 2, null);
        $answer = $this->answers[(string) $key] ?? null;
        if ($part !== null) {
            $signed = is_array($answer) ? $answer : ['name' => is_string($answer) ? $answer : ''];

            return self::some($part === 'date' ? $this->t->date((string) ($signed['signed_at'] ?? '')) : (string) ($signed['name'] ?? ''));
        }

        return isset($this->fields[(string) $key]) ? $this->words($this->fields[(string) $key], $answer) : [];
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function column(array $field, array $row, string $key): array
    {
        foreach (is_array($field['validation']['columns'] ?? null) ? $field['validation']['columns'] : [] as $column) {
            if (is_array($column) && ($column['key'] ?? null) === $key) {
                return $this->words(['field_key' => $key, 'field_type' => $column['type'] ?? FieldType::TEXT, 'options' => $column['options'] ?? []], $row[$key] ?? null);
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $field
     * @return list<string>
     */
    private function words(array $field, mixed $answer): array
    {
        if ($this->printout->isBlank($answer)) {
            return [];
        }
        $block = [];
        $out = $this->printout->answer($field, $answer, $block);

        return match ($out['kind'] ?? '') {
            'text' => array_values(array_map('strval', $out['paragraphs'] ?? [])),
            'choices' => self::some(implode(', ', array_column(array_filter($out['options'] ?? [], static fn (array $o): bool => $o['chosen']), 'text'))),
            'yesNo' => self::some((string) ($out['word'] ?? '')),
            default => [],
        };
    }

    /** @return list<string> */
    private static function some(string $text): array
    {
        return trim($text) === '' ? [] : [trim($text)];
    }

    /** The question a value or a condition is about; '' when it is about none. */
    private static function keyOf(string $value): string
    {
        $value = str_starts_with($value, 'attachment:') ? substr($value, 11) : $value;

        return preg_match('/^(?!office:|decision\b|submission\.|approval\.)([\w-]+)/', $value, $m) === 1 ? $m[1] : '';
    }
}
