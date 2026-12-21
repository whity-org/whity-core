<?php

declare(strict_types=1);

namespace Whity\Core\Form\Print;

use Whity\Core\Form\FieldType;

/**
 * A form's questions laid out like its paper original (WHIT-1708): one bordered
 * grid, each question a grey row with its number, words and guidance over a
 * white row with the answer.
 *
 *  - Questions sharing a print group (`validation.printGroup`) print as label
 *    and answer cells under the group's row, two short ones side by side.
 *  - Choices print every option with a ticked or an empty box, a long list in
 *    two ruled columns; choices of one group with the same options print as one
 *    table with a column of boxes for each question.
 *  - Three or more Yes / No questions in a row print as a table; with files
 *    attached to them, as a checklist (Yes, No, N/A, item, attachment).
 *  - A repeating question prints as a table, or, past {@see TABLE_COLUMNS}
 *    columns, as label and answer cells for each entry.
 *  - Signatures print as rows of name, date and signature.
 *  - The route's stages print at the end as the committee's blocks, empty until
 *    somebody fills them in.
 *
 * {@see FormPrintout} decides everything around the grid and lends its answers'
 * words; Whity Render draws the rows (`paperRow`, `paperTable`).
 */
final class PaperFormLayout
{
    /** A repeating question with more columns than this prints entry by entry. */
    public const TABLE_COLUMNS = 5;
    /** More options than this print in two ruled columns. */
    private const LISTED_OPTIONS = 6;
    private const YES_NO_RUN = 3;
    /** An answer this short shares its row with the next question's. */
    private const SHORT_ANSWER = 40;
    private const SHORT_LABEL = 80;
    private const CELL_TEXT = 20000;
    /** Label, answer, label, answer: the widths of a row of four, in percent. */
    private const PAIR = [27, 31.5, 21.5, 20];

    /** @var list<array<mixed>> */
    private array $content = [];
    /** @var list<array{text: string, value: ?string, na: bool, files: ?string, key: string, asked: mixed, block: array<string, mixed>}> */
    private array $run = [];

    /** @param array<string, mixed> $style the resolved options */
    public function __construct(
        private readonly FormPrintout $printout,
        private readonly FormPrintLabels $t,
        private readonly array $style,
    ) {
    }

    /**
     * @param list<array<mixed>> $content
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     */
    public function section(array &$content, array $fields, array $answers, string $prefix): void
    {
        $this->content = [];
        $this->run = [];
        $units = [];
        foreach ($fields as $field) {
            if ($this->leftOut($field, $answers[(string) $field['field_key']] ?? null)) {
                continue;
            }
            $group = $this->printout->printGroup($field);
            $last = count($units) - 1;
            if ($group !== null && $last >= 0 && $units[$last]['group'] === $group) {
                $units[$last]['fields'][] = $field;
                continue;
            }
            $units[] = ['group' => $group, 'fields' => [$field]];
        }
        $n = 0;
        foreach ($units as $unit) {
            $first = $unit['fields'][0];
            if ($unit['group'] !== null) {
                $this->flush();
                $own = FormPrintout::numbered($unit['group'])[0] ?? $this->labelOf($first)[0];
                $n++;
                $this->group($own !== null ? (preg_replace('/(?:[a-z]+|\p{Arabic})$/u', '', $own) ?? $own) : $this->numberFor($prefix . $n), $unit['group'], $unit['fields'], $answers);
                continue;
            }
            $answer = $answers[(string) $first['field_key']] ?? null;
            if ($this->fold($first, $answer)) {
                continue;
            }
            $n += ($first['field_type'] ?? '') === FieldType::SIGNATURE ? 0 : 1;
            $this->question($this->numberFor($prefix . $n), $first, $answer);
        }
        $this->flush();
        array_push($content, ...$this->content);
    }

    /**
     * What closes the form: the route's stages as the committee's own tables,
     * empty until somebody fills them in. Nothing else, because the paper has
     * no place for it.
     *
     * @param list<array<mixed>> $content
     * @param list<array<string, mixed>> $stages
     */
    public function end(array &$content, array $stages): void
    {
        $t = $this->t;
        $this->content = [];
        foreach ($stages as $stage) {
            $title = (string) $stage['title'];
            $of = 'date';
            $this->row([$this->head('', $title !== '' ? $title : $t->get('officeUse'))], true);
            foreach ($stage['rows'] as $row) {
                $key = (string) $row['key'];
                $of = FormPrintoutService::isDecisionKey($key) ? 'dateOfDecision' : (str_ends_with($key, 'recommendation') ? 'dateOfRecommendation' : $of);
                $label = (string) $row['label'];
                if ($label !== $title) {
                    $this->row([$this->head('', $label, '', 'label')], true);
                }
                if ($row['options'] !== []) {
                    $this->optionCells($row['options']);
                    continue;
                }
                $this->row([$this->answerCell(self::paragraphs((string) $row['value']))]);
            }
            $this->row([
                $this->label($t->get($of), 27.5), $this->cell([$t->date($stage['at'])], 21),
                $this->label($t->get('signHere'), 21.5), ['kind' => 'drawing', 'width' => 30, 'text' => (string) $stage['by']],
            ]);
        }
        array_push($content, ...$this->content);
    }

    /* ------------------------------------------------------------ questions */

    /**
     * What a paper form has no cell for: an optional signature nobody gave, an
     * optional look-up of somebody's account, a file nobody was asked for.
     *
     * @param array<string, mixed> $field
     */
    private function leftOut(array $field, mixed $answer): bool
    {
        if (!$this->printout->isBlank($answer)) {
            return false;
        }

        return match ($field['field_type'] ?? '') {
            FieldType::SIGNATURE, FieldType::PROFILE_REF, FieldType::OU_REF => !($field['is_required'] ?? false),
            // Kept when it hangs on a Yes / No question: fold() makes it a checklist.
            default => $this->style['empty'] === 'hide',
        };
    }

    /**
     * One question on its own: its grey row, then its answer.
     *
     * @param array<string, mixed> $field
     */
    private function question(string $number, array $field, mixed $answer): void
    {
        $type = (string) ($field['field_type'] ?? '');
        [$own, $text] = $this->labelOf($field);
        $number = $own ?? $number;
        $guidance = $this->guidance($field);
        if ($type === FieldType::SIGNATURE) {
            $this->flush();
            $this->signature($field, $answer);

            return;
        }
        if ($this->isYesNo($field)) {
            $this->yesNo($number, $text, $guidance, $field, $answer);

            return;
        }
        $this->flush();
        if ($type === FieldType::FILE) {
            $this->row([$this->head($number, $text, $guidance) + ['width' => 68], $this->cell($this->words($field, $answer), 32)]);

            return;
        }
        if ($type === FieldType::CHECKBOX) {
            // A declaration: its text in full. Sending the form accepts one that
            // is required, as signing the paper does, so it has no box.
            $long = mb_strlen($guidance) > 300;
            $this->row([$this->head($number, $text, $long ? '' : $guidance)], true);
            if ($long) {
                $this->row([['kind' => 'text', 'paragraphs' => self::paragraphs($guidance)]]);
                if ($field['is_required'] ?? false) {
                    return;
                }
            }
            $this->row([$this->options([['text' => $this->t->get('confirmedBox'), 'chosen' => in_array($answer, [true, 1, '1', 'true'], true)]])]);

            return;
        }
        $this->row([$this->head($number, $text, $guidance)], true);
        $this->answerRows($field, $answer, trim($number . ' ' . $text));
    }

    /**
     * Questions printed as one: the group's grey row, then a cell for each.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     */
    private function group(string $number, string $title, array $fields, array $answers): void
    {
        $this->row([$this->head($number, FormPrintout::numbered($title)[1], $this->guidance($fields[0]))], true);
        /** @var list<array<string, mixed>>|null $waiting a short question's two cells, waiting for a neighbour */
        $waiting = null;
        $settle = function () use (&$waiting): void {
            if ($waiting !== null) {
                $this->pair($waiting[0], $waiting[1]);
                $waiting = null;
            }
        };
        $count = count($fields);
        for ($i = 0; $i < $count; $i++) {
            $field = $fields[$i];
            $answer = $answers[(string) $field['field_key']] ?? null;
            if ($this->fold($field, $answer)) {
                continue;
            }
            $type = (string) ($field['field_type'] ?? '');
            $text = $this->labelOf($field)[1];
            $guidance = $i === 0 ? '' : $this->guidance($field);
            if ($this->isYesNo($field)) {
                $settle();
                $this->yesNo('', $text, $guidance, $field, $answer);
                continue;
            }
            $this->flush();
            if ($type === FieldType::SIGNATURE) {
                $settle();
                $this->signature($field, $answer);
                continue;
            }
            // Choices from one list, asked more than once: one table.
            $same = [$field];
            while (isset($fields[$i + count($same)]) && $this->sameChoices($field, $fields[$i + count($same)])) {
                $same[] = $fields[$i + count($same)];
            }
            if (count($same) > 1) {
                $settle();
                $this->matrix($same, $answers);
                $i += count($same) - 1;
                continue;
            }
            if (in_array($type, [FieldType::REPEATING, FieldType::CHECKBOX, FieldType::MULTISELECT], true) || ($type === FieldType::SELECT && count($field['options'] ?? []) > 4)) {
                $settle();
                $this->row([$this->head('', $text, $guidance, 'label')], true);
                $this->answerRows($field, $answer, $text);
                continue;
            }
            $label = $this->label($text, 27, $guidance);
            $words = $this->words($field, $answer);
            $short = $type !== FieldType::TEXTAREA && $guidance === '' && mb_strlen($text) <= self::SHORT_LABEL
                && count($words) <= 1 && mb_strlen($words[0] ?? '') <= self::SHORT_ANSWER;
            $cell = $type === FieldType::SELECT ? $this->options($this->chosen($field, $answer), 0) : $this->answerCell($words);
            if ($waiting !== null && $short) {
                $this->pair($waiting[0], $waiting[1], $label, $cell);
                $waiting = null;
                continue;
            }
            $settle();
            if ($short && $type !== FieldType::SELECT) {
                $waiting = [$label, $cell];
                continue;
            }
            $this->pair($label, $cell);
        }
        $settle();
        $this->flush();
    }

    /**
     * The white row or rows under a question.
     *
     * @param array<string, mixed> $field
     */
    private function answerRows(array $field, mixed $answer, string $question): void
    {
        $type = (string) ($field['field_type'] ?? '');
        if ($type === FieldType::REPEATING) {
            $this->entries($field, is_array($answer) ? array_values(array_filter($answer, 'is_array')) : []);

            return;
        }
        $choices = in_array($type, [FieldType::SELECT, FieldType::MULTISELECT], true) ? $this->chosen($field, $answer) : [];
        if ($choices !== []) {
            if (count($choices) > self::LISTED_OPTIONS) {
                $this->choiceGrid($choices);

                return;
            }
            $length = array_sum(array_map(static fn (array $o): int => mb_strlen($o['text']) + 6, $choices));
            $this->row([$this->options($choices, $length <= 95 ? 0 : 1)]);

            return;
        }
        $block = [];
        $cell = $this->answerCell($this->words($field, $answer, $block));
        if (isset($block['wordCount'])) {
            $cell['wordCount'] = $block['wordCount'];
        }
        $row = ['type' => 'paperRow', 'cells' => [$cell]];
        if ($this->style['longAnswers'] === 'countAndContinued') {
            $row['continued'] = mb_substr($question, 0, 600) . ' ' . $this->t->get('continuedShort', ['word' => $this->t->get('continued')]);
        }
        $this->content[] = $row;
    }

    /**
     * A long list of options in two ruled columns, read down the first and
     * then down the second, with a cell for each box.
     *
     * @param list<array{text: string, chosen: bool}> $options
     */
    private function choiceGrid(array $options): void
    {
        $half = (int) ceil(count($options) / 2);
        for ($i = 0; $i < $half; $i++) {
            $cells = [];
            foreach ([$options[$i], $options[$i + $half] ?? null] as $option) {
                $cells[] = $this->text($option['text'] ?? '') + ['width' => 43];
                $cells[] = $option === null ? $this->text('') + ['width' => 7] : ['kind' => 'box', 'chosen' => $option['chosen'], 'width' => 7];
            }
            $this->row($cells);
        }
    }

    /**
     * Several questions over one list of options: the options down the side, a
     * column of boxes for each question.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $answers
     */
    private function matrix(array $fields, array $answers): void
    {
        $width = count($fields) > 2 ? 60 / count($fields) : 25;
        $columns = [['text' => $this->t->get('item'), 'width' => 100 - $width * count($fields)]];
        $lists = [];
        foreach ($fields as $field) {
            $columns[] = ['text' => $this->labelOf($field)[1], 'width' => $width];
            $lists[] = $this->chosen($field, $answers[(string) $field['field_key']] ?? null, true);
        }
        $rows = [];
        foreach ($lists[0] as $i => $option) {
            $rows[] = [$this->text($option['text']), ...array_map(static fn (array $list): array => ['kind' => 'box', 'chosen' => $list[$i]['chosen']], $lists)];
        }
        $this->content[] = ['type' => 'paperTable', 'columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function sameChoices(array $a, array $b): bool
    {
        $types = [FieldType::SELECT, FieldType::MULTISELECT];

        return in_array($a['field_type'] ?? '', $types, true) && in_array($b['field_type'] ?? '', $types, true)
            && ($a['options'] ?? []) !== [] && ($a['options'] ?? []) === ($b['options'] ?? []);
    }

    /**
     * A repeating question's entries: a table, or label and answer cells for
     * each entry when it has too many columns for one.
     *
     * @param array<string, mixed> $field
     * @param list<array<string, mixed>> $rows
     */
    private function entries(array $field, array $rows): void
    {
        $columns = array_values(array_filter(is_array($field['validation']['columns'] ?? null) ? $field['validation']['columns'] : [], 'is_array'));
        // A look-up of accounts nobody used is not on the paper.
        $columns = array_values(array_filter($columns, fn (array $c): bool => ($c['type'] ?? null) !== FieldType::PROFILE_REF
            || array_filter($rows, fn (array $r): bool => !$this->printout->isBlank($r[(string) ($c['key'] ?? '')] ?? null)) !== []));
        if ($columns === []) {
            $this->row([$this->cell($this->blank())]);

            return;
        }
        if ($rows === []) {
            $rows = $this->style['empty'] === 'printAll' ? [[]] : [];
            if ($rows === []) {
                $this->row([$this->cell($this->blank())]);

                return;
            }
        }
        $block = [];
        $table = $this->printout->answer(['field_type' => FieldType::REPEATING, 'validation' => ['columns' => array_slice($columns, 0, 8)]] + $field, $rows, $block);
        /** @var list<string> $heads */
        $heads = $table['columns'] ?? [];
        /** @var list<list<string>> $cells */
        $cells = $table['rows'] ?? [];
        if ($rows === [[]]) {
            $cells = [array_fill(0, count($heads), '')];
        }
        if (count($heads) <= self::TABLE_COLUMNS) {
            $widths = array_map(static fn (int $i): int => max(12, min(45, max([mb_strlen($heads[$i]), ...array_map(static fn (array $r): int => mb_strlen($r[$i]), $cells)]))), array_keys($heads));
            $total = array_sum($widths);
            $this->content[] = [
                'type' => 'paperTable',
                'columns' => array_map(static fn (string $h, int $w): array => ['text' => $h, 'width' => round($w / $total * 100, 2)], $heads, $widths),
                'rows' => array_map(fn (array $r): array => array_map(fn (string $c): array => $this->answerCell(self::paragraphs($c)), $r), $cells),
            ];

            return;
        }
        foreach ($cells as $n => $entry) {
            $waiting = null;
            $first = true;
            foreach ($entry as $i => $value) {
                $pair = [$this->label($heads[$i], 27), $this->answerCell(self::paragraphs($value))];
                $short = mb_strlen($value) <= self::SHORT_ANSWER && mb_strlen($heads[$i]) <= 24;
                if ($waiting !== null && $short) {
                    $this->pair($waiting[0], $waiting[1], $pair[0], $pair[1], $n > 0 && $first);
                    [$waiting, $first] = [null, false];
                    continue;
                }
                if ($waiting !== null) {
                    $this->pair($waiting[0], $waiting[1], null, null, $n > 0 && $first);
                    $first = false;
                }
                $waiting = $pair;
                if (!$short) {
                    $this->pair($pair[0], $pair[1], null, null, $n > 0 && $first);
                    [$waiting, $first] = [null, false];
                }
            }
            if ($waiting !== null) {
                $this->pair($waiting[0], $waiting[1]);
            }
        }
    }

    /* --------------------------------------------------- Yes / No / N/A */

    /** @param array<string, mixed> $field */
    private function isYesNo(array $field): bool
    {
        return ($field['field_type'] ?? '') === FieldType::SELECT && $this->printout->yesNoOptions(is_array($field['options'] ?? null) ? array_values($field['options']) : []);
    }

    /**
     * A Yes / No question waits: with two more after it, they print as a table.
     *
     * @param array<string, mixed> $field
     */
    private function yesNo(string $number, string $text, string $guidance, array $field, mixed $answer): void
    {
        $options = array_values($field['options']);
        $value = $this->printout->isBlank($answer) ? null : $this->printout->yesNoValue($answer, $options);
        $cells = [];
        $na = false;
        foreach ($options as $option) {
            $kind = $this->printout->kindOf($option);
            $na = $na || $kind === 'na';
            $cells[] = $this->options([['text' => $this->printout->optionLabel($option), 'chosen' => $kind !== null && $kind === $value]], 0) + ['width' => count($options) > 2 ? 12.5 : 14];
        }
        $head = $this->head($number, $text, $guidance) + ['width' => count($options) > 2 ? 62.5 : 72];
        $row = ['type' => 'paperRow', 'cells' => [$head, ...$cells]];
        if ($guidance !== '') {
            // Its guidance needs a row of its own.
            $this->flush();
            $this->content[] = $row;

            return;
        }
        // A table's questions are asked together: under one condition or none.
        $asked = $field['visible_when'] ?? null;
        if ($this->run !== [] && $this->run[0]['asked'] !== $asked) {
            $this->flush();
        }
        $this->run[] = ['text' => trim($number . ' ' . $text), 'value' => $value, 'na' => $na, 'files' => null, 'key' => (string) $field['field_key'], 'asked' => $asked, 'block' => $row];
    }

    /**
     * A file asked for when the Yes / No question above says Yes: the
     * checklist's "Attachment" cell, numbered through the printout. One nobody
     * was asked for has no cell at all.
     *
     * @param array<string, mixed> $field
     */
    private function fold(array $field, mixed $answer): bool
    {
        if (($field['field_type'] ?? '') !== FieldType::FILE) {
            return false;
        }
        $controller = is_array($field['visible_when'] ?? null) ? ($field['visible_when']['field'] ?? null) : null;
        $last = count($this->run) - 1;
        if ($controller !== null && $last >= 0 && $this->run[$last]['key'] === $controller) {
            $names = [];
            $count = $this->printout->isBlank($answer) ? 0 : (is_array($answer) ? count($answer) : 1);
            for ($i = 0; $i < $count && $i < 5; $i++) {
                $names[] = $this->t->get('attachmentN', ['n' => ++$this->printout->attachments]);
            }
            $this->run[$last]['files'] = implode(', ', $names);

            return true;
        }

        return $controller !== null && $this->printout->isBlank($answer);
    }

    /** Print the Yes / No questions that waited. */
    private function flush(): void
    {
        $run = $this->run;
        $this->run = [];
        $checklist = array_filter($run, static fn (array $r): bool => $r['files'] !== null) !== [];
        if (count($run) < self::YES_NO_RUN && !$checklist) {
            foreach ($run as $item) {
                $this->content[] = $item['block'];
            }

            return;
        }
        $t = $this->t;
        $na = $checklist || array_filter($run, static fn (array $r): bool => $r['na']) !== [];
        $marks = $na ? ['yes', 'no', 'na'] : ['yes', 'no'];
        $boxes = static fn (array $r): array => array_map(static fn (string $m): array => ['kind' => 'box', 'chosen' => $r['value'] === $m], $marks);
        $markHeads = array_map(static fn (string $m): array => ['text' => $t->get($m), 'width' => 7.7], $marks);
        if ($checklist) {
            $this->content[] = [
                'type' => 'paperTable',
                'columns' => [...$markHeads, ['text' => $t->get('item'), 'width' => 54.9], ['text' => $t->get('attachment'), 'width' => 22]],
                'rows' => array_map(fn (array $r): array => [...$boxes($r), $this->text($r['text']), $this->answerCell(self::paragraphs((string) $r['files']))], $run),
            ];

            return;
        }
        $this->content[] = [
            'type' => 'paperTable',
            'columns' => [['text' => $t->get('item'), 'width' => 100 - 7.7 * count($marks)], ...$markHeads],
            'rows' => array_map(fn (array $r): array => [$this->text($r['text']), ...$boxes($r)], $run),
        ];
    }

    /* ----------------------------------------------------------- signatures */

    /** @param array<string, mixed> $field */
    private function signature(array $field, mixed $answer): void
    {
        $t = $this->t;
        $name = is_array($answer) ? trim((string) ($answer['name'] ?? '')) : (is_string($answer) ? trim($answer) : '');
        $at = is_array($answer) ? (string) ($answer['signed_at'] ?? '') : '';
        $cell = ['kind' => 'drawing', 'width' => 17];
        $drawing = is_array($answer) && $this->style['signatures'] !== 'confirmedOnly' ? FormPrintout::drawing($answer['drawing'] ?? null) : null;
        if ($drawing !== null) {
            $cell['drawing'] = $drawing;
        } elseif ($name !== '') {
            // Signed by typing the name.
            $cell['text'] = $name;
        }
        [$own, $text] = $this->labelOf($field);
        $this->row([
            $this->label(trim(($this->printout->printGroup($field) === null ? (string) $own : '') . ' ' . $text), 21), $this->cell([$name], 25),
            $this->label($t->get('date'), 8.5), $this->cell([$t->date($at)], 16.5),
            $this->label($t->get('signHere'), 12), $cell,
        ]);
    }

    /* ---------------------------------------------------------------- cells */

    /** @param list<array<string, mixed>> $cells */
    private function row(array $cells, bool $keep = false, bool $start = false): void
    {
        $this->content[] = ['type' => 'paperRow', 'cells' => $cells] + ($keep ? ['keepWithNext' => true] : []) + ($start ? ['start' => true] : []);
    }

    /**
     * A label and its answer, alone in the row or beside another two.
     *
     * @param array<string, mixed> $label
     * @param array<string, mixed> $answer
     * @param array<string, mixed>|null $label2
     * @param array<string, mixed>|null $answer2
     */
    private function pair(array $label, array $answer, ?array $label2 = null, ?array $answer2 = null, bool $start = false): void
    {
        $cells = $label2 === null || $answer2 === null
            ? [['width' => self::PAIR[0]] + $label, ['width' => 100 - self::PAIR[0]] + $answer]
            : array_map(static fn (array $cell, int|float $w): array => ['width' => $w] + $cell, [$label, $answer, $label2, $answer2], self::PAIR);
        $this->row($cells, false, $start);
    }

    /**
     * A stage's options, a cell for each when they fit one row.
     *
     * @param list<array{text: string, chosen: bool}> $options
     */
    private function optionCells(array $options): void
    {
        $length = array_sum(array_map(static fn (array $o): int => mb_strlen($o['text']), $options));
        if (count($options) > 4 || $length > 85) {
            $this->row([$this->options($options, $length > 85 && count($options) <= 4 ? 1 : 0)]);

            return;
        }
        $this->row(array_map(fn (array $o): array => $this->options([$o], 0) + ['width' => max(14, round((mb_strlen($o['text']) + 8) / ($length + 8 * count($options)) * 100, 1))], $options));
    }

    /** @return array<string, mixed> */
    private function head(string $number, string $text, string $guidance = '', string $kind = 'head'): array
    {
        return ['kind' => $kind] + ($number !== '' ? ['number' => $number] : []) + ['text' => $text] + ($guidance !== '' ? ['guidance' => $guidance] : []);
    }

    /** @return array<string, mixed> */
    private function label(string $text, int|float $width, string $guidance = ''): array
    {
        return $this->head('', $text, $guidance, 'label') + ['width' => $width];
    }

    /**
     * @param list<string> $paragraphs
     * @return array<string, mixed>
     */
    private function answerCell(array $paragraphs): array
    {
        return ['kind' => 'answer', 'paragraphs' => $paragraphs];
    }

    /**
     * @param list<string> $paragraphs
     * @return array<string, mixed>
     */
    private function cell(array $paragraphs, int|float $width = 100): array
    {
        return $this->answerCell(array_values(array_filter($paragraphs, static fn (string $p): bool => $p !== ''))) + ['width' => $width];
    }

    /** @return array<string, mixed> */
    private function text(string $text): array
    {
        return ['kind' => 'text', 'paragraphs' => self::paragraphs($text)];
    }

    /**
     * @param list<array{text: string, chosen: bool}> $options
     * @return array<string, mixed>
     */
    private function options(array $options, int $columns = 1): array
    {
        return $options === [] ? $this->answerCell($this->blank()) : ['kind' => 'options', 'columns' => $columns, 'options' => array_slice($options, 0, 60)];
    }

    /* ---------------------------------------------------------------- words */

    /**
     * Every option with the chosen ones ticked, or only the chosen
     * (`choices: chosenOnly`).
     *
     * @param array<string, mixed> $field
     * @return list<array{text: string, chosen: bool}>
     */
    private function chosen(array $field, mixed $answer, bool $all = false): array
    {
        $chosen = array_map('strval', array_filter(is_array($answer) ? $answer : [$answer], 'is_scalar'));
        $out = [];
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
            $on = in_array((string) ($option['value'] ?? ''), $chosen, true);
            if ($on || $all || $this->style['choices'] === 'allOptions') {
                $out[] = ['text' => mb_substr($this->printout->optionLabel($option), 0, 600), 'chosen' => $on];
            }
        }

        return $out;
    }

    /**
     * An answer's paragraphs, none for an empty cell.
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $block takes the word count, when there is one
     * @return list<string>
     */
    private function words(array $field, mixed $answer, array &$block = []): array
    {
        if ($this->printout->isBlank($answer)) {
            return $this->blank();
        }
        $extra = [];
        $out = $this->printout->answer($field, $answer, $extra);
        if (isset($out['wordCount'])) {
            $block['wordCount'] = (string) $out['wordCount'];
        }

        return match ($out['kind'] ?? '') {
            'text' => array_values(array_map(static fn (mixed $p): string => mb_substr((string) $p, 0, self::CELL_TEXT), $out['paragraphs'] ?? [])),
            'choices' => [implode(', ', array_column(array_filter($out['options'] ?? [], static fn (array $o): bool => $o['chosen']), 'text'))],
            'yesNo' => [(string) ($out['word'] ?? '')],
            default => $this->blank(),
        };
    }

    /**
     * An unanswered question: an empty cell on a form that prints everything,
     * else the words that say so.
     *
     * @return list<string>
     */
    private function blank(): array
    {
        return $this->style['empty'] === 'printAll' ? [] : [$this->t->get('notAnswered')];
    }

    /**
     * @param array<string, mixed> $field
     * @return array{0: ?string, 1: string}
     */
    private function labelOf(array $field): array
    {
        $label = $this->t->pick($field['label'] ?? null) ?: (string) $field['field_key'];
        [$number, $text] = FormPrintout::numbered($label);
        // "4.1ca", "2.1أ": a paper form's numbers go further than a printout's.
        if ($number === null && preg_match('/^\s*(\d{1,3}(?:\.\d{1,3}){0,3}(?:[a-z]{1,3}|\p{Arabic}))\s+(\S.*)$/su', $label, $m) === 1) {
            [$number, $text] = [$m[1], trim($m[2])];
        }

        return [$number, mb_substr($text, 0, 2000)];
    }

    /** The place in the section as a number, unless the form numbers its questions itself. */
    private function numberFor(string $place): string
    {
        return $this->printout->ownNumbers ? '' : $place;
    }

    /** @param array<string, mixed> $field */
    private function guidance(array $field): string
    {
        return mb_substr(trim($this->t->pick($field['help_text_i18n'] ?? null) ?: (string) ($field['help_text'] ?? '')), 0, 6000);
    }

    /** @return list<string> */
    private static function paragraphs(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R+/u', $text) ?: [$text]), static fn (string $p): bool => $p !== ''));
    }
}
