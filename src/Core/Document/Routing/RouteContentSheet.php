<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use Closure;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\Money\Currency;

/**
 * What a route subject's version recorded, for a person to read (WHIT-2039):
 * labelled values and at most one table, the same shape for every subject, so
 * one screen draws them all.
 *
 * A value the version doesn't have leaves no row, and a column nobody filled
 * is left out. A value it has but that can't be written, such as an amount
 * without a currency, is named under `unshown`, so the page can say so.
 * Amounts are written in the record's own currency with its decimals (CU.1 to
 * CU.4). Dates stay as recorded, for the screen to write in the workspace's way.
 *
 * @i18n-keys documents
 *   approval.content.amount = Amount
 *   approval.content.askedAt = Asked on
 *   approval.content.change = Change
 *   approval.content.counted = Counted
 *   approval.content.customer = Customer
 *   approval.content.date = Date
 *   approval.content.deal = Deal
 *   approval.content.description = Description
 *   approval.content.difference = Difference
 *   approval.content.discount = Discount
 *   approval.content.due = Due
 *   approval.content.email = Email
 *   approval.content.expected = Expected
 *   approval.content.expectedOn = Expected on
 *   approval.content.item = Item
 *   approval.content.lines = Lines
 *   approval.content.name = Name
 *   approval.content.note = Note
 *   approval.content.number = Number
 *   approval.content.place = Place
 *   approval.content.price = Price
 *   approval.content.quantity = Quantity
 *   approval.content.reason = Reason
 *   approval.content.received = Received
 *   approval.content.sku = SKU
 *   approval.content.subtotal = Subtotal
 *   approval.content.supplier = Supplier
 *   approval.content.tax = Tax
 *   approval.content.total = Total
 *   approval.content.validUntil = Valid until
 *   approval.content.value = Value
 */
final class RouteContentSheet
{
    public const TEXT = 'text';
    public const NUMBER = 'number';
    public const MONEY = 'money';
    public const DATE = 'date';
    public const TIME = 'time';

    /** What a value that is there but can't be written reads as, until its label is put under `unshown`. */
    public const UNSHOWN = "\0";

    /** The English of each label, as in the block above. */
    public const LABELS = [
        'amount' => 'Amount',
        'askedAt' => 'Asked on',
        'change' => 'Change',
        'counted' => 'Counted',
        'customer' => 'Customer',
        'date' => 'Date',
        'deal' => 'Deal',
        'description' => 'Description',
        'difference' => 'Difference',
        'discount' => 'Discount',
        'due' => 'Due',
        'email' => 'Email',
        'expected' => 'Expected',
        'expectedOn' => 'Expected on',
        'item' => 'Item',
        'lines' => 'Lines',
        'name' => 'Name',
        'note' => 'Note',
        'number' => 'Number',
        'place' => 'Place',
        'price' => 'Price',
        'quantity' => 'Quantity',
        'reason' => 'Reason',
        'received' => 'Received',
        'sku' => 'SKU',
        'subtotal' => 'Subtotal',
        'supplier' => 'Supplier',
        'tax' => 'Tax',
        'total' => 'Total',
        'validUntil' => 'Valid until',
        'value' => 'Value',
    ];

    /** @var array<string, array{label: string, value: string, kind: string}> by label key */
    private array $rows = [];

    /** @var array{columns: list<array{label: string, kind: string}>, rows: list<list<string|null>>}|null */
    private ?array $table = null;

    /** @var array<string, string> by label key */
    private array $unshown = [];

    private bool $valueWithheld = false;

    /** @param bool $showsValue whether the reader may see the amounts */
    public function __construct(private readonly ?ServerLabels $labels = null, private readonly bool $showsValue = true)
    {
    }

    /** @param key-of<self::LABELS> $label */
    public function row(string $label, mixed $value, string $kind = self::TEXT): self
    {
        $text = $this->readable($label, self::text($value), $kind);
        if ($text !== null) {
            $this->rows[$label] = ['label' => $this->label($label), 'value' => $text, 'kind' => $kind];
        }

        return $this;
    }

    /** @param key-of<self::LABELS> $label */
    public function money(string $label, mixed $minor, mixed $currency): self
    {
        return $this->row($label, self::amount($minor, $currency), self::MONEY);
    }

    /**
     * One row for each recorded line; a cell the line doesn't have is empty.
     *
     * @param array<key-of<self::LABELS>, string> $columns label => kind
     * @param Closure(array<string, mixed>): array<string, string|null> $cells by column
     */
    public function table(array $columns, mixed $lines, Closure $cells): self
    {
        if ($lines !== null && !is_array($lines)) {
            $this->readable('lines', self::UNSHOWN, self::TEXT);
        }
        $filled = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (!is_array($line)) {
                $this->readable('lines', self::UNSHOWN, self::TEXT);
                continue;
            }
            /** @var array<string, mixed> $line */
            $written = $cells($line);
            $row = [];
            foreach ($columns as $label => $kind) {
                $row[$label] = $this->readable($label, $written[$label] ?? null, $kind);
            }
            $filled[] = $row;
        }
        $used = array_filter(
            $columns,
            static fn (string $label): bool => array_filter($filled, static fn (array $row): bool => ($row[$label] ?? null) !== null) !== [],
            ARRAY_FILTER_USE_KEY,
        );
        if ($used === []) {
            return $this;
        }

        $heads = [];
        foreach ($used as $label => $kind) {
            $heads[] = ['label' => $this->label($label), 'kind' => $kind];
        }
        $this->table = [
            'columns' => $heads,
            'rows' => array_map(
                static fn (array $row): array => array_map(static fn (string $label): ?string => $row[$label] ?? null, array_keys($used)),
                $filled,
            ),
        ];

        return $this;
    }

    /**
     * What the screen draws, or null when the version had nothing to show.
     *
     * @return array{rows: list<array{label: string, value: string, kind: string}>, table: array{columns: list<array{label: string, kind: string}>, rows: list<list<string|null>>}|null, unshown: list<string>, value_withheld: bool}|null
     */
    public function present(): ?array
    {
        return $this->rows === [] && $this->table === null && $this->unshown === [] && !$this->valueWithheld ? null : [
            'rows' => array_values($this->rows),
            'table' => $this->table,
            'unshown' => array_values($this->unshown),
            'value_withheld' => $this->valueWithheld,
        ];
    }

    /**
     * What this version says that an earlier one didn't, value by value and
     * then line by line. Only what both may show, so it can be empty although
     * the record changed.
     *
     * @return list<array{key: string, label: string, kind: string, before: string|null, after: string|null}>
     */
    public function changesSince(self $before): array
    {
        $changes = [];
        foreach ($before->rows + $this->rows as $key => $either) {
            $was = $before->rows[$key]['value'] ?? null;
            $now = $this->rows[$key]['value'] ?? null;
            if ($was !== $now) {
                $changes[] = ['key' => $key, 'label' => $either['label'], 'kind' => $either['kind'], 'before' => $was, 'after' => $now];
            }
        }

        $gone = $before->lines();
        $new = [];
        foreach ($this->lines() as $line) {
            $same = array_search($line, $gone, true);
            if ($same === false) {
                $new[] = $line;
            } else {
                unset($gone[$same]);
            }
        }
        $gone = array_values($gone);
        for ($i = 0; $i < max(count($gone), count($new)); $i++) {
            $changes[] = ['key' => 'lines.' . $i, 'label' => $this->label('lines'), 'kind' => self::TEXT, 'before' => $gone[$i] ?? null, 'after' => $new[$i] ?? null];
        }

        return $changes;
    }

    /** @return list<string> each line in one piece */
    private function lines(): array
    {
        return array_map(
            static fn (array $cells): string => implode(' · ', array_filter($cells, static fn (?string $cell): bool => $cell !== null)),
            $this->table['rows'] ?? [],
        );
    }

    /**
     * The text to show, or null when there is none, when it can't be written
     * or when the reader may not see it; the last two are remembered.
     *
     * @param key-of<self::LABELS> $label
     */
    private function readable(string $label, ?string $text, string $kind): ?string
    {
        if ($text === null) {
            return null;
        }
        if ($kind === self::MONEY && !$this->showsValue) {
            $this->valueWithheld = true;

            return null;
        }
        if ($text === self::UNSHOWN) {
            $this->unshown[$label] = $this->label($label);

            return null;
        }

        return $text;
    }

    /** A name kept in several languages (`names`), in the reader's, else its plain `name`. */
    public function localName(mixed $names, mixed $name): ?string
    {
        $language = $this->labels?->languageCode() ?? 'en';

        return self::text(LocalizedText::decode($names)[$language] ?? null) ?? self::text($name);
    }

    /** An amount in its own currency, or null when there is none. */
    public static function amount(mixed $minor, mixed $currency): ?string
    {
        if ($minor === null) {
            return null;
        }

        return is_numeric($minor) && is_string($currency) && preg_match('/^[A-Za-z]{3}$/', $currency) === 1
            ? Currency::display((int) $minor, $currency)
            : self::UNSHOWN;
    }

    /** A quantity with its unit: "24 bag". */
    public static function quantity(mixed $quantity, mixed $unit = null): ?string
    {
        $number = self::text($quantity);
        $unit = self::text($unit);
        if ($number === self::UNSHOWN || $unit === self::UNSHOWN) {
            return self::UNSHOWN;
        }

        return $number === null ? null : trim($number . ' ' . $unit);
    }

    /** Hundredths of a percent as people write them: 1250 is "12.5%". Null for none. */
    public static function percent(mixed $bp): ?string
    {
        if ($bp !== null && !is_numeric($bp)) {
            return self::UNSHOWN;
        }

        return (int) $bp !== 0 ? (string) ((int) $bp / 100) . '%' : null;
    }

    public static function text(mixed $value): ?string
    {
        if ($value === null || $value === self::UNSHOWN) {
            return $value;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return self::UNSHOWN;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /** @param key-of<self::LABELS> $label */
    private function label(string $label): string
    {
        $english = self::LABELS[$label];

        return $this->labels?->label('documents', 'approval.content.' . $label, $english) ?? $english;
    }
}
