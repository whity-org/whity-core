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
 * is left out. Amounts are written in the record's own currency with its
 * decimals (CU.1 to CU.4). Dates stay as recorded, for the screen to write in
 * the workspace's way.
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

    /** @var list<array{label: string, value: string, kind: string}> */
    private array $rows = [];

    /** @var array{columns: list<array{label: string, kind: string}>, rows: list<list<string|null>>}|null */
    private ?array $table = null;

    public function __construct(private readonly ?ServerLabels $labels = null)
    {
    }

    /** @param key-of<self::LABELS> $label */
    public function row(string $label, mixed $value, string $kind = self::TEXT): self
    {
        $text = self::text($value);
        if ($text !== null) {
            $this->rows[] = ['label' => $this->label($label), 'value' => $text, 'kind' => $kind];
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
        $filled = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_array($line)) {
                /** @var array<string, mixed> $line */
                $filled[] = $cells($line);
            }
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
     * @return array{rows: list<array{label: string, value: string, kind: string}>, table: array{columns: list<array{label: string, kind: string}>, rows: list<list<string|null>>}|null}|null
     */
    public function present(): ?array
    {
        return $this->rows === [] && $this->table === null ? null : ['rows' => $this->rows, 'table' => $this->table];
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
        return is_numeric($minor) && is_string($currency) && preg_match('/^[A-Za-z]{3}$/', $currency) === 1
            ? Currency::display((int) $minor, $currency)
            : null;
    }

    /** A quantity with its unit: "24 bag". */
    public static function quantity(mixed $quantity, mixed $unit = null): ?string
    {
        $number = self::text($quantity);

        return $number === null ? null : trim($number . ' ' . (self::text($unit) ?? ''));
    }

    /** Hundredths of a percent as people write them: 1250 is "12.5%". Null for none. */
    public static function percent(mixed $bp): ?string
    {
        return is_numeric($bp) && (int) $bp !== 0 ? (string) ((int) $bp / 100) . '%' : null;
    }

    public static function text(mixed $value): ?string
    {
        $text = is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    /** @param key-of<self::LABELS> $label */
    private function label(string $label): string
    {
        $english = self::LABELS[$label];

        return $this->labels?->label('documents', 'approval.content.' . $label, $english) ?? $english;
    }
}
