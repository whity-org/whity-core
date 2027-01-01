<?php

declare(strict_types=1);

namespace Whity\Core\Inventory\Import;

use Whity\Core\Contacts\Import\ColumnMatcher;
use Whity\Core\Contacts\Import\SpreadsheetReader;
use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Import\ImportJobRepository;
use Whity\Core\Import\ImportUndo;
use Whity\Core\Import\ImportWhy;
use Whity\Core\Import\SkippedRowWords;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryNames;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\StockLedger;
use Whity\Core\Inventory\StockOperations;
use Whity\Core\Inventory\SupplierItems;
use Whity\Core\Money\Currency;
use Whity\Core\Money\MoneyException;
use Whity\Database\LongWork;
use Whity\Database\QueryLimits;

/**
 * Importing items and opening stock from a spreadsheet (WHIT-1322, design
 * section 34 §6, register IM.1-IM.6, `TplImport`), on the same engine and in
 * the same four steps as contacts:
 *
 * 1. **Upload**: CSV or Excel; the header row is found and the rows kept on
 *    the job (`import_jobs`, kind `inventory.items` or
 *    `inventory.opening_stock`), with each column's suggested target from its
 *    English or Arabic heading.
 * 2. **Check**: every row is worked out as create, update or skip with a
 *    reason. Nothing changes.
 * 3. **Import**: worked out again against the data as it is now and applied
 *    in one transaction, each change recorded with the values before and after.
 * 4. **Undo**, for 24 hours: items it made are archived, items it changed get
 *    their values back except where somebody changed them since
 *    ({@see ImportUndo}); opening stock is reversed, unless that stock has
 *    moved since.
 *
 * Items are matched by SKU. A new item has one variant (its SKU); its unit
 * and barcode are set only when it is made. A row never empties a field: a
 * blank cell means "nothing to say". Prices are typed in normal units of the
 * workspace's currency (CU.1-CU.4).
 *
 * Items with variants take a row per variant (WHIT-1234 P3d, IM.3): up to
 * three option columns, each named by its own heading (Size, Colour), and the
 * rows of one item share its group column or its name. A new item is made
 * with all of them; an item that exists gains the new SKUs as variants.
 *
 * Opening stock posts one batch `opening → place` at the given unit cost, to
 * the place named in the row or the one chosen for the whole file.
 *
 * Supplier prices (`SupplierPriceRows`) set what a supplier sells, matched by
 * supplier and SKU.
 *
 * Importing never refuses because of a plan limit (IM.8): items past the
 * base only warn, on Billing and the plan banner.
 */
final class InventoryImports
{
    public const UNDO_SECONDS = 86400;
    public const MAX_LISTED = 200;

    /** Kind in the API => kind on the job. */
    public const KINDS = ['items' => 'inventory.items', 'opening_stock' => 'inventory.opening_stock', 'supplier_prices' => 'inventory.supplier_prices'];

    /** Option columns: a row per variant, the column's own heading names the option (Size, Colour). */
    private const OPTION_TARGETS = ['option1', 'option2', 'option3'];

    /** Targets, with their English label and the headings that mean them (lower case; Arabic forms read alike). */
    private const TARGETS = [
        'items' => [
            'sku' => ['SKU', ['sku', 'code', 'item code', 'item no', 'item number', 'product code', 'الرمز', 'رمز', 'رمز الصنف', 'كود', 'كود الصنف']],
            'name' => ['Name', ['name', 'item', 'item name', 'product', 'product name', 'description', 'الاسم', 'اسم الصنف', 'الصنف', 'المنتج']],
            'name_ar' => ['Arabic name', ['name ar', 'arabic name', 'name (arabic)', 'الاسم بالعربية', 'الاسم العربي']],
            'unit' => ['Unit', ['unit', 'uom', 'unit of measure', 'الوحدة', 'وحدة']],
            'kind' => ['Kind', ['kind', 'type', 'item type', 'النوع']],
            'sale_price' => ['Sale price', ['sale price', 'selling price', 'price', 'سعر البيع', 'السعر']],
            'purchase_price' => ['Purchase price', ['purchase price', 'cost price', 'buying price', 'سعر الشراء', 'سعر الكلفة']],
            'tax_category' => ['Tax category', ['tax category', 'tax', 'vat', 'tax class', 'sales tax', 'tax rate', 'tax %', 'فئة الضريبة', 'الضريبة', 'ضريبة المبيعات', 'نسبة الضريبة']],
            'barcode' => ['Barcode', ['barcode', 'ean', 'upc', 'gtin', 'الباركود', 'باركود']],
            'description' => ['Description', ['details', 'notes', 'long description', 'الوصف', 'التفاصيل']],
            'group' => ['Item group', ['item group', 'group', 'parent sku', 'parent code', 'parent', 'model', 'المجموعة', 'الصنف الرئيسي']],
            'option1' => ['Option 1', ['option 1', 'option1', 'size', 'المقاس', 'الحجم']],
            'option2' => ['Option 2', ['option 2', 'option2', 'colour', 'color', 'اللون']],
            'option3' => ['Option 3', ['option 3', 'option3', 'material', 'flavour', 'flavor', 'المادة', 'النكهة']],
        ],
        'opening_stock' => [
            'sku' => ['SKU', ['sku', 'code', 'item code', 'item no', 'الرمز', 'رمز', 'رمز الصنف', 'كود']],
            'quantity' => ['Quantity', ['quantity', 'qty', 'on hand', 'stock', 'count', 'الكمية', 'الرصيد']],
            'unit' => ['Unit', ['unit', 'uom', 'الوحدة']],
            'place' => ['Place', ['place', 'location', 'warehouse', 'store', 'branch', 'المكان', 'المستودع', 'الموقع', 'الفرع']],
            'unit_cost' => ['Unit cost', ['unit cost', 'cost', 'cost price', 'التكلفة', 'كلفة الوحدة', 'سعر الكلفة']],
        ],
        'supplier_prices' => SupplierPriceRows::TARGETS,
    ];

    /** Only somebody who sees purchases brings these in, or sees them in a file somebody else brought (WHIT-2066). */
    private const BUYING_TARGETS = ['items' => 'purchase_price'];

    private const KIND_WORDS = [
        'stocked' => ['stocked', 'stock', 'product', 'goods', 'مخزون', 'منتج', 'سلعة'],
        'consumable' => ['consumable', 'supplies', 'مستهلك', 'مستهلكات'],
        'service' => ['service', 'خدمة'],
    ];

    /** @var array<string, ImportJobRepository> */
    private array $jobs = [];

    private readonly ?SupplierPriceRows $supplierPrices;

    /**
     * @param \Closure(int): string $currency the workspace's currency
     * @param (\Closure(int): \DateTimeImmutable)|null $clock the time where the workspace is, for the tax rates valid today
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly InventoryWorkspace $workspace,
        private readonly ItemService $items,
        private readonly StockLedger $ledger,
        private readonly \Closure $currency,
        private readonly ?SupplierItems $supplierItems = null,
        private readonly ?StockOperations $operations = null,
        private readonly ?\Closure $clock = null,
    ) {
        $this->supplierPrices = $supplierItems === null ? null : new SupplierPriceRows($db, $items, $supplierItems, $currency);
        foreach (self::KINDS as $api => $kind) {
            $this->jobs[$api] = new ImportJobRepository($db->pdo, $kind);
        }
    }

    /** @return array<string, mixed> the import, API shape, with its columns */
    public function upload(int $tenantId, string $kind, ?int $actor, string $fileName, string $bytes, bool $seesPurchases = true): array
    {
        $jobs = $this->jobs($kind);
        $jobs->sweepAbandoned($tenantId);
        try {
            $rows = SpreadsheetReader::read($bytes, $fileName);
        } catch (ContactRejectedException $e) {
            throw new InventoryRejectedException($e->clientMessage, $e->status, $e->extra);
        }
        $headerAt = SpreadsheetReader::headerIndex($rows);
        $data = array_slice($rows, $headerAt + 1);
        if ($data === []) {
            throw new InventoryRejectedException('The file has a header row but no rows under it', 422, ['code' => 'no_rows']);
        }
        if (count($data) > SpreadsheetReader::MAX_ROWS) {
            throw new InventoryRejectedException('The file has more than ' . SpreadsheetReader::MAX_ROWS . ' rows; import it in parts', 422, ['code' => 'too_many_rows', 'max' => SpreadsheetReader::MAX_ROWS]);
        }

        return $this->show($tenantId, $kind, $jobs->create($tenantId, $actor, $fileName, $rows[$headerAt], $data), $seesPurchases);
    }

    /** @return array<string, mixed> */
    public function show(int $tenantId, string $kind, int $id, bool $seesPurchases = true): array
    {
        $job = $this->jobs($kind)->find($tenantId, $id) ?? throw InventoryRejectedException::notFound('Import');

        return $this->toApi($kind, $job, $seesPurchases);
    }

    /**
     * Works out what the import will do. Nothing changes.
     *
     * @param array<string, mixed> $input `mapping` (column index => target), and for opening stock `location_id` (the place for rows that name none)
     * @return array<string, mixed>
     */
    public function check(int $tenantId, string $kind, int $id, array $input, bool $seesPurchases = true): array
    {
        $jobs = $this->jobs($kind);
        $job = $jobs->find($tenantId, $id) ?? throw InventoryRejectedException::notFound('Import');
        if (!in_array($job['status'], ['uploaded', 'checked'], true)) {
            throw new InventoryRejectedException('This import has already run', 409, ['code' => 'already_run']);
        }
        $this->workspace->ensure($tenantId);
        $options = $this->options($tenantId, $kind, $job, $input);
        self::mayBringIn($kind, $options, $seesPurchases);
        $jobs->saveCheck($tenantId, $id, $options, self::summary($this->plan($tenantId, $kind, $job['rows'], $options)));

        return $this->show($tenantId, $kind, $id, $seesPurchases);
    }

    /**
     * @param bool $seesPurchases asked again here: whoever runs it may not be who checked it
     * @return array<string, mixed>
     */
    public function run(int $tenantId, string $kind, int $id, ?int $actor, bool $seesPurchases = true): array
    {
        $jobs = $this->jobs($kind);
        $this->db->transaction(function () use ($tenantId, $kind, $id, $actor, $jobs, $seesPurchases): void {
            QueryLimits::duringTransaction($this->db->pdo, LongWork::Imports);
            $job = $jobs->find($tenantId, $id, true) ?? throw InventoryRejectedException::notFound('Import');
            if ($job['status'] !== 'checked') {
                throw new InventoryRejectedException($job['status'] === 'uploaded' ? 'Check the import before running it' : 'This import has already run', 409, ['code' => $job['status'] === 'uploaded' ? 'check_first' : 'already_run']);
            }
            self::mayBringIn($kind, $job['options'], $seesPurchases);
            $plan = $this->plan($tenantId, $kind, $job['rows'], $job['options']);
            if ($kind === 'items') {
                $this->applyItems($tenantId, $id, $plan, $actor, $jobs);
            } elseif ($kind === 'supplier_prices') {
                $this->applySupplierPrices($tenantId, $id, $plan, $jobs);
            } else {
                $this->applyStock($tenantId, $id, $plan, $actor, $jobs, (string) ($job['file_name']));
            }
            $jobs->markImported($tenantId, $id, self::summary($plan));
        });

        return $this->show($tenantId, $kind, $id, $seesPurchases);
    }

    /**
     * Undoes an import within 24 hours of it running.
     *
     * @return array<string, mixed>
     */
    public function undo(int $tenantId, string $kind, int $id, ?int $actor, bool $seesPurchases = true): array
    {
        $jobs = $this->jobs($kind);
        $this->db->transaction(function () use ($tenantId, $id, $actor, $jobs): void {
            QueryLimits::duringTransaction($this->db->pdo, LongWork::Imports);
            $job = $jobs->find($tenantId, $id, true) ?? throw InventoryRejectedException::notFound('Import');
            if ($job['status'] !== 'imported' || $job['imported_at'] === null) {
                throw new InventoryRejectedException('Only an import that ran can be undone', 409, ['code' => 'not_run']);
            }
            if (!$this->undoable($job['imported_at'], $jobs->now())) {
                throw new InventoryRejectedException('An import can be undone for 24 hours after it runs; this one ran longer ago', 409, ['code' => 'undo_late']);
            }
            $undo = new ImportUndo($this->db->pdo, $tenantId, $job['imported_at']);
            foreach ($jobs->changes($tenantId, $id) as $change) {
                if ($change['entity_type'] === 'inventory.supplier_item') {
                    $this->supplierPrices()->undo($tenantId, $change, $undo);
                } elseif ($change['entity_type'] === 'inventory.stock') {
                    $this->undoStock($tenantId, (string) ($change['extra']['batch_key'] ?? ''), $actor);
                } elseif ($change['action'] === 'created') {
                    $this->items->archive($tenantId, $change['entity_id'], true, $actor);
                } else {
                    $this->undoItem($tenantId, $change, $undo, $actor);
                }
            }
            $kept = $undo->kept();
            $jobs->markUndone($tenantId, $id, $kept === null ? null : ['kept' => $kept] + $job['summary']);
        });

        return $this->show($tenantId, $kind, $id, $seesPurchases);
    }

    /** The skipped rows as a CSV, each with its reason, to fix and import again. */
    public function skippedCsv(int $tenantId, string $kind, int $id, bool $seesPurchases = true, ?SkippedRowWords $words = null): string
    {
        $job = $this->jobs($kind)->find($tenantId, $id) ?? throw InventoryRejectedException::notFound('Import');
        if ($job['options'] === []) {
            throw new InventoryRejectedException('Check the import first', 409, ['code' => 'check_first']);
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('temp stream');
        }
        fwrite($stream, "\u{FEFF}");
        $hidden = $seesPurchases ? [] : $this->buyingColumns($kind, $job);
        \Whity\Http\CsvCell::writeRow($stream, $words?->header($job['header']) ?? array_merge(['Row', 'Reason'], $job['header']));
        foreach ($this->plan($tenantId, $kind, $job['rows'], $job['options']) as $row) {
            if ($row['action'] === 'skip') {
                $cells = $job['rows'][$row['row'] - 2] ?? [];
                \Whity\Http\CsvCell::writeRow($stream, array_merge(
                    [(string) $row['row'], $words?->reason('inventory.' . $kind, $row) ?? (string) ($row['reason'] ?? '')],
                    array_replace($cells, array_fill_keys(array_intersect(array_keys($cells), $hidden), ''))
                ));
            }
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $tenantId, string $kind): array
    {
        $jobs = $this->jobs($kind);
        $now = $jobs->now();

        return array_map(fn (array $r): array => [
            'id' => (int) $r['id'],
            'kind' => $kind,
            'file_name' => (string) $r['file_name'],
            'status' => (string) $r['status'],
            'summary' => self::counts(json_decode((string) $r['summary_json'], true)),
            'created_by_profile_id' => $r['created_by_profile_id'] === null ? null : (int) $r['created_by_profile_id'],
            'imported_at' => $r['imported_at'],
            'undo_until' => $r['imported_at'] !== null && $r['status'] === 'imported' ? self::undoUntil((string) $r['imported_at']) : null,
            'can_undo' => $r['status'] === 'imported' && $r['imported_at'] !== null && $this->undoable((string) $r['imported_at'], $now),
            'created_at' => (string) $r['created_at'],
        ], $jobs->recent($tenantId, 20));
    }

    /** @return list<array{key: string, label: string}> */
    public static function targets(string $kind): array
    {
        $out = [];
        foreach (self::TARGETS[$kind] ?? [] as $key => [$label]) {
            $out[] = ['key' => $key, 'label' => $label];
        }

        return $out;
    }

    // ── buying prices ────────────────────────────────────────────────────

    /**
     * Somebody who may not see purchases can't bring buying prices in: they
     * would write over a price they aren't shown, and "Already up to date"
     * would tell them what it is.
     *
     * @param array<string, mixed> $options
     */
    private static function mayBringIn(string $kind, array $options, bool $seesPurchases): void
    {
        if (!$seesPurchases && in_array(self::BUYING_TARGETS[$kind] ?? null, $options['mapping'] ?? [], true)) {
            throw InventoryRejectedException::field('mapping', 'You can\'t import purchase prices, because you can\'t see purchases. Leave that column out.', 422, 'purchases_hidden');
        }
    }

    /**
     * The columns of a file that hold buying prices: by its headings, and as it was matched.
     *
     * @param array<string, mixed> $job
     * @return list<int>
     */
    private function buyingColumns(string $kind, array $job): array
    {
        $target = self::BUYING_TARGETS[$kind] ?? null;
        $names = self::TARGETS[$kind][$target] ?? null;
        if ($target === null || $names === null) {
            return [];
        }
        $found = array_keys($job['options']['mapping'] ?? [], $target, true);
        /** @var list<list<string>> $rows */
        $rows = array_slice($job['rows'], 0, 200);
        foreach (ColumnMatcher::suggest($job['header'], $rows, [$target => array_merge([$names[0]], $names[1])], false) as $column) {
            if ($column['suggestion'] !== null) {
                $found[] = $column['index'];
            }
        }

        return array_map(intval(...), $found);
    }

    // ── planning ─────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function options(int $tenantId, string $kind, array $job, array $input): array
    {
        $mapping = $input['mapping'] ?? null;
        if (!is_array($mapping) || $mapping === []) {
            throw InventoryRejectedException::field('mapping', 'Match at least one column', 422, 'match_none');
        }
        $width = count($job['header']);
        foreach ($job['rows'] as $row) {
            $width = max($width, count($row));
        }
        $clean = [];
        $used = [];
        foreach ($mapping as $index => $target) {
            if ($target === null || $target === '') {
                continue;
            }
            if (!is_numeric($index) || (int) $index < 0 || (int) $index >= $width) {
                throw InventoryRejectedException::field('mapping', 'Column ' . $index . ' is not in the file', 422, 'column_gone');
            }
            if (!is_string($target) || !isset(self::TARGETS[$kind][$target])) {
                throw InventoryRejectedException::field('mapping', 'Column ' . $index . ' goes to a field Whity doesn\'t know', 422, 'column_gone');
            }
            if (isset($used[$target])) {
                throw InventoryRejectedException::field('mapping', 'Two columns go to ' . self::TARGETS[$kind][$target][0] . '; choose one', 422, 'column_twice', ['to' => $target]);
            }
            $used[$target] = true;
            $clean[(string) (int) $index] = $target;
        }
        $required = match ($kind) {
            'items' => ['sku' => 'SKU'],
            'supplier_prices' => ['sku' => 'SKU', 'price' => 'price'],
            default => ['sku' => 'SKU', 'quantity' => 'quantity'],
        };
        foreach ($required as $target => $label) {
            if (!isset($used[$target])) {
                throw InventoryRejectedException::field('mapping', 'Choose the column with the ' . $label, 422, 'column_needed', ['to' => $target]);
            }
        }
        $options = ['mapping' => $clean];
        if ($kind === 'opening_stock') {
            $place = $input['location_id'] ?? null;
            if ($place !== null) {
                if (!is_int($place) || $this->place($tenantId, (string) $place, true) === null) {
                    throw InventoryRejectedException::field('location_id', 'location_id is a place here that holds stock', 422, 'place_gone');
                }
            } elseif (!isset($used['place'])) {
                throw InventoryRejectedException::field('location_id', 'Choose the place the stock is in, or the column that names it', 422, 'place_needed');
            }
            $options['location_id'] = $place;
        }
        if ($kind === 'supplier_prices') {
            $supplier = $input['contact_id'] ?? null;
            if ($supplier !== null) {
                if (!is_int($supplier)) {
                    throw InventoryRejectedException::field('contact_id', 'contact_id is a supplier here', 422, 'supplier_gone');
                }
                $this->supplierItemsFor()->supplier($tenantId, $supplier, 'contact_id');
            } elseif (!isset($used['supplier'])) {
                throw InventoryRejectedException::field('contact_id', 'Choose the supplier, or the column that names them', 422, 'supplier_needed');
            }
            $options['contact_id'] = $supplier;
        }
        if ($kind === 'items') {
            // The option's name is the column's own heading (Size, Colour).
            $axes = [];
            foreach ($clean as $index => $target) {
                if (in_array($target, self::OPTION_TARGETS, true)) {
                    $axis = trim((string) ($job['header'][(int) $index] ?? ''));
                    if ($axis === '' || mb_strlen($axis) > 40) {
                        throw InventoryRejectedException::field('mapping', 'Column ' . $index . ' needs a heading of up to 40 characters: it names the option (Size, Colour)', 422, 'option_heading', ['column' => (int) $index + 1, 'max' => 40]);
                    }
                    if (in_array(mb_strtolower($axis), array_map('mb_strtolower', $axes), true)) {
                        throw InventoryRejectedException::field('mapping', 'Two option columns are called "' . $axis . '"; rename one', 422, 'option_twice', ['option' => $axis]);
                    }
                    $axes[$target] = $axis;
                }
            }
            if ($axes !== []) {
                $options['axes'] = $axes;
            }
        }

        return $options;
    }

    /**
     * What each row will do.
     *
     * @param list<list<string>> $rows
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     */
    private function plan(int $tenantId, string $kind, array $rows, array $options): array
    {
        /** @var array<string, string> $mapping */
        $mapping = $options['mapping'] ?? [];
        /** @var array<string, string> $axes */
        $axes = is_array($options['axes'] ?? null) ? $options['axes'] : [];
        $currency = ($this->currency)($tenantId);
        $taxes = new ItemTaxWords($kind === 'items' && in_array('tax_category', $mapping, true) ? $this->saleTaxes($tenantId) : []);
        $plan = [];
        $seen = [];
        $groups = [];
        foreach ($rows as $i => $cells) {
            $rowNumber = $i + 2;
            $values = [];
            foreach ($mapping as $index => $target) {
                $values[$target] = trim(InventoryNames::westernDigits((string) ($cells[(int) $index] ?? '')));
            }
            $sku = $values['sku'] ?? '';
            $base = ['row' => $rowNumber, 'name' => $sku, 'changes' => [], 'before' => null];
            if ($sku === '') {
                $plan[$i] = ImportWhy::skip('no_sku') + $base;
                continue;
            }
            if (mb_strlen($sku) > 64) {
                $plan[$i] = ImportWhy::skip('sku_long', ['max' => 64]) + $base;
                continue;
            }
            $key = mb_strtolower($sku) . '|' . match ($kind) {
                'opening_stock' => mb_strtolower($values['place'] ?? ''),
                'supplier_prices' => mb_strtolower($values['supplier'] ?? ''),
                default => '',
            };
            if (isset($seen[$key])) {
                $plan[$i] = ImportWhy::skip(match ($kind) {
                    'items' => 'same_item',
                    'supplier_prices' => 'same_item_supplier',
                    default => 'same_item_place',
                }, ['row' => $seen[$key]]) + $base;
                continue;
            }
            $seen[$key] = $rowNumber;
            if ($kind === 'items' && $axes !== [] && self::hasOptions($values, $axes)) {
                // A row per variant: rows of one item share its group, or its name.
                $group = mb_strtolower(($values['group'] ?? '') !== '' ? $values['group'] : ($values['name'] ?? ''));
                if ($group === '') {
                    $plan[$i] = ImportWhy::skip('variant_no_item') + $base;
                    continue;
                }
                $groups[$group][$i] = ['values' => $values, 'base' => $base];
                continue;
            }
            $plan[$i] = match ($kind) {
                'items' => $this->planItem($tenantId, $values, $currency, $base, $taxes),
                'supplier_prices' => $this->supplierPrices()->plan($tenantId, $values, $options, $base),
                default => $this->planStock($tenantId, $values, $options, $currency, $base),
            };
        }
        foreach ($groups as $members) {
            $plan = $this->planVariants($tenantId, $members, $axes, $currency, $taxes) + $plan;
        }
        ksort($plan);

        return array_values($plan);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $axes
     */
    private static function hasOptions(array $values, array $axes): bool
    {
        foreach (array_keys($axes) as $target) {
            if (($values[$target] ?? '') !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The rows that are variants of one item (IM.3: one row per variant, the
     * option columns name the axes). A new item is made with all of them; an
     * existing one, found by any row's SKU, gains the new SKUs as variants
     * and keeps the ones it has.
     *
     * @param array<int, array{values: array<string, string>, base: array<string, mixed>}> $members by row index
     * @param array<string, string> $axes option target => its name
     * @return array<int, array<string, mixed>> by row index
     */
    private function planVariants(int $tenantId, array $members, array $axes, string $currency, ItemTaxWords $taxes): array
    {
        $out = [];
        $valid = [];
        $combos = [];
        foreach ($members as $i => ['values' => $v, 'base' => $base]) {
            $options = [];
            foreach ($axes as $target => $axis) {
                if (($v[$target] ?? '') === '') {
                    $out[$i] = ImportWhy::skip('variant_no_option', ['option' => $axis]) + $base;
                    continue 2;
                }
                if (mb_strlen($v[$target]) > 60) {
                    $out[$i] = ImportWhy::skip('option_long', ['option' => $axis, 'max' => 60]) + $base;
                    continue 2;
                }
                $options[$axis] = $v[$target];
            }
            $combo = mb_strtolower(implode('|', $options));
            if (isset($combos[$combo])) {
                $out[$i] = ImportWhy::skip('same_options', ['options' => implode(', ', array_keys($options)), 'row' => $combos[$combo]], implode(' and ', array_keys($options))) + $base;
                continue;
            }
            $parsed = $this->itemFields($tenantId, $v, $currency, $base, $taxes);
            if (isset($parsed['action'])) {
                $out[$i] = $parsed;
                continue;
            }
            $combos[$combo] = $base['row'];
            $valid[$i] = ['values' => $v, 'base' => $base, 'options' => $options] + $parsed;
        }
        if ($valid === []) {
            return $out;
        }
        $skipAll = static function (array $skip) use ($valid, $out): array {
            foreach ($valid as $i => $m) {
                $out[$i] = $skip + $m['base'];
            }

            return $out;
        };

        $itemIds = [];
        foreach ($valid as $m) {
            $id = $this->items->itemIdBySku($tenantId, $m['values']['sku']);
            if ($id !== null) {
                $itemIds[$id] = true;
            }
        }
        if (count($itemIds) > 1) {
            return $skipAll(ImportWhy::skip('group_mixed'));
        }
        $leaderIndex = array_key_first($valid);
        $leader = $valid[$leaderIndex];

        if ($itemIds === []) {
            if (count($valid) > ItemService::MAX_VARIANTS) {
                return $skipAll(ImportWhy::skip('variants_many', ['max' => ItemService::MAX_VARIANTS]));
            }
            $names = [];
            foreach ($valid as $m) {
                if ($m['names'] !== []) {
                    $names = $m['names'];
                    break;
                }
            }
            if ($names === []) {
                return $skipAll(ImportWhy::skip('item_no_name'));
            }
            $unit = ($leader['values']['unit'] ?? '') !== '' ? $leader['values']['unit'] : 'pc';
            if ($this->unitId($tenantId, $unit) === null) {
                return $skipAll(ImportWhy::skip('unit_unknown', ['unit' => $unit]));
            }
            $variants = [];
            foreach ($valid as $i => $m) {
                $barcode = $m['values']['barcode'] ?? '';
                if ($barcode !== '' && $this->barcodeTaken($tenantId, $barcode)) {
                    $out[$i] = ImportWhy::skip('barcode_taken') + $m['base'];
                    continue;
                }
                $variants[] = self::variantInput(null, $m, $leader['fields']);
                $out[$i] = ['action' => 'create', 'group' => true] + $m['base'];
            }
            if ($variants === []) {
                return $out;
            }
            // The item is made once, from the first row that isn't skipped.
            foreach ($out as $i => $row) {
                if (($row['group'] ?? false) === true) {
                    $out[$i]['op'] = ['create', $leader['fields'] + ['name' => $names, 'unit' => $unit, 'variants' => $variants]];
                    break;
                }
            }

            return $out;
        }

        $itemId = (int) array_key_first($itemIds);
        $item = $this->items->show($tenantId, $itemId);
        if ($item['archived']) {
            return $skipAll(ImportWhy::skip('item_archived'));
        }
        $live = array_values(array_filter($item['variants'], static fn (array $x): bool => !$x['archived']));
        $wanted = array_values($axes);
        sort($wanted);
        $bySku = [];
        foreach ($live as $x) {
            $bySku[mb_strtolower((string) $x['sku'])] = $x;
            $has = array_keys($x['options']);
            sort($has);
            if (($has !== [] || count($live) > 1) && $has !== $wanted) {
                return $skipAll($has === []
                    ? ImportWhy::skip('variants_plain', ['name' => (string) $item['name'], 'options' => implode(', ', $wanted)], implode(' and ', $wanted))
                    : ImportWhy::skip('variants_other', ['name' => (string) $item['name'], 'has' => implode(', ', $has), 'options' => implode(', ', $wanted)], implode(' and ', $wanted)));
            }
        }
        $list = array_map(static fn (array $x): array => self::variantFromShown($x), $live);
        $before = $list;
        $variantsChanged = false;
        $rowsSeen = [];
        foreach ($valid as $i => $m) {
            $existing = $bySku[mb_strtolower($m['values']['sku'])] ?? null;
            if ($existing !== null) {
                $rowsSeen[mb_strtolower((string) $existing['sku'])] = true;
                if ($existing['options'] != $m['options']) {
                    foreach ($list as $k => $entry) {
                        if ($entry['id'] === $existing['id']) {
                            $list[$k]['options'] = $m['options'];
                        }
                    }
                    $variantsChanged = true;
                    $out[$i] = ['action' => 'update', 'group' => true, 'changes' => ['options']] + $m['base'];
                } else {
                    $out[$i] = ImportWhy::skip('up_to_date') + ['group' => true, 'item_id' => $itemId] + $m['base'];
                }
                continue;
            }
            $barcode = $m['values']['barcode'] ?? '';
            if ($barcode !== '' && $this->barcodeTaken($tenantId, $barcode)) {
                $out[$i] = ImportWhy::skip('barcode_taken') + $m['base'];
                continue;
            }
            $list[] = self::variantInput(null, $m, $leader['fields'] + array_filter([
                'sale_price_minor' => $item['sale_price_minor'], 'purchase_price_minor' => $item['purchase_price_minor'],
            ], static fn ($p): bool => $p !== null));
            $variantsChanged = true;
            $out[$i] = ['action' => 'create', 'group' => true, 'item_id' => $itemId] + $m['base'];
        }
        // The single variant without options gets them from its row, or the item can't have more.
        if ($variantsChanged && count($live) === 1 && $live[0]['options'] === [] && !isset($rowsSeen[mb_strtolower((string) $live[0]['sku'])])) {
            return $skipAll(ImportWhy::skip('variant_first', ['name' => (string) $item['name'], 'sku' => (string) $live[0]['sku'], 'options' => implode(', ', $wanted)], implode(' or ', $wanted)));
        }
        if (count($list) > ItemService::MAX_VARIANTS) {
            return $skipAll(ImportWhy::skip('variants_many', ['max' => ItemService::MAX_VARIANTS]));
        }

        // The item's own fields come from the first row, as for an item without variants.
        $itemPlan = $this->itemChanges($tenantId, $itemId, $leader['fields'], $leader['names']);
        $fields = $itemPlan['fields'];
        $beforeFields = $itemPlan['before'];
        if ($variantsChanged) {
            $fields['variants'] = $list;
            $beforeFields['variants'] = $before;
        }
        if ($fields === []) {
            return $out;
        }
        if ($itemPlan['fields'] !== [] && ($out[$leaderIndex]['action'] ?? '') === 'skip' && ($out[$leaderIndex]['group'] ?? false) === true) {
            $out[$leaderIndex] = ['action' => 'update', 'group' => true, 'item_id' => $itemId, 'changes' => array_keys($itemPlan['fields'])] + $leader['base'];
        }
        // The change is made once, from the first row that isn't skipped (or the first row).
        $carrier = $leaderIndex;
        foreach ($out as $i => $row) {
            if ($row['action'] !== 'skip' && ($row['group'] ?? false) === true) {
                $carrier = $i;
                break;
            }
        }
        $out[$carrier]['op'] = ['update', $itemId, $fields, $beforeFields];

        return $out;
    }

    /**
     * @param array<string, mixed> $m a planned row: `values`, `options` and `fields`
     * @param array<string, mixed> $itemFields the item's prices, which a variant with the same one doesn't repeat
     * @return array<string, mixed> a variant as `ItemService` takes it
     */
    private static function variantInput(?int $id, array $m, array $itemFields): array
    {
        /** @var array<string, string> $values */
        $values = $m['values'];
        /** @var array<string, mixed> $fields */
        $fields = $m['fields'];
        $variant = ['id' => $id, 'sku' => $values['sku'], 'options' => $m['options']];
        if (($values['barcode'] ?? '') !== '') {
            $variant['barcodes'] = [['code' => $values['barcode']]];
        }
        foreach (['sale_price_minor', 'purchase_price_minor'] as $price) {
            if (isset($fields[$price]) && $fields[$price] !== ($itemFields[$price] ?? null)) {
                $variant[$price] = $fields[$price];
            }
        }

        return $variant;
    }

    /**
     * @param array<string, mixed> $shown a variant as `ItemService::show` gives it
     * @return array<string, mixed> the same variant as `ItemService::update` takes it
     */
    private static function variantFromShown(array $shown): array
    {
        return [
            'id' => (int) $shown['id'],
            'sku' => (string) $shown['sku'],
            'options' => $shown['options'],
            'barcodes' => array_map(static fn (array $b): array => ['code' => (string) $b['code'], 'unit' => $b['unit'] ?? null], $shown['barcodes']),
            'sale_price_minor' => $shown['sale_price_minor'],
            'purchase_price_minor' => $shown['purchase_price_minor'],
        ];
    }

    /**
     * @param array<string, string> $v
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function planItem(int $tenantId, array $v, string $currency, array $base, ItemTaxWords $taxes): array
    {
        $parsed = $this->itemFields($tenantId, $v, $currency, $base, $taxes);
        if (isset($parsed['action'])) {
            return $parsed;
        }
        ['fields' => $fields, 'names' => $names] = $parsed;

        $itemId = $this->items->itemIdBySku($tenantId, $v['sku']);
        if ($itemId === null) {
            if ($names === []) {
                return ImportWhy::skip('item_no_name') + $base;
            }
            $unit = ($v['unit'] ?? '') !== '' ? $v['unit'] : 'pc';
            if ($this->unitId($tenantId, $unit) === null) {
                return ImportWhy::skip('unit_unknown', ['unit' => $unit]) + $base;
            }
            if (($v['barcode'] ?? '') !== '' && $this->barcodeTaken($tenantId, $v['barcode'])) {
                return ImportWhy::skip('barcode_taken') + $base;
            }
            $create = $fields + ['name' => $names, 'unit' => $unit, 'sku' => $v['sku']];
            if (($v['barcode'] ?? '') !== '') {
                $create['barcodes'] = [['code' => $v['barcode']]];
            }

            return ['action' => 'create', 'fields' => $create] + $base;
        }

        $row = $this->items->row($tenantId, $itemId) ?? [];
        if (($row['archived_at'] ?? null) !== null) {
            return ImportWhy::skip('item_archived') + $base;
        }
        ['fields' => $changed, 'before' => $before] = $this->itemChanges($tenantId, $itemId, $fields, $names);
        if ($changed === []) {
            return ImportWhy::skip('up_to_date') + ['item_id' => $itemId] + $base;
        }

        return ['action' => 'update', 'item_id' => $itemId, 'fields' => $changed, 'before' => $before, 'changes' => array_keys($changed)] + $base;
    }

    /**
     * What an item row says about the item, or why it is skipped.
     *
     * @param array<string, string> $v
     * @param array<string, mixed> $base
     * @return array{fields: array<string, mixed>, names: array<string, string>}|array<string, mixed>
     */
    private function itemFields(int $tenantId, array $v, string $currency, array $base, ItemTaxWords $taxes): array
    {
        $fields = [];
        foreach (['sale_price' => 'sale_price_minor', 'purchase_price' => 'purchase_price_minor'] as $target => $field) {
            if (($v[$target] ?? '') === '') {
                continue;
            }
            try {
                $amount = Currency::parse(str_replace([',', ' '], '', $v[$target]), $currency);
            } catch (MoneyException) {
                return ImportWhy::skip('amount_wrong', ['field' => $target, 'currency' => $currency], self::TARGETS['items'][$target][0]) + $base;
            }
            if ($amount < 0) {
                return ImportWhy::skip('amount_below_zero', ['field' => $target], self::TARGETS['items'][$target][0]) + $base;
            }
            $fields[$field] = $amount;
        }
        if (($v['kind'] ?? '') !== '') {
            $kind = self::kindWord($v['kind']);
            if ($kind === null) {
                return ImportWhy::skip('kind_unknown') + $base;
            }
            $fields['kind'] = $kind;
        }
        if (($v['tax_category'] ?? '') !== '') {
            // What an item already has comes back as it is, also when no rate is called that any more.
            $tax = $taxes->category($v['tax_category']) ?? $this->taxKept($tenantId, $v['sku'], $v['tax_category']);
            if ($tax === null) {
                return ImportWhy::skip('tax_unknown', ['tax' => mb_strimwidth($v['tax_category'], 0, 40, '…')]) + $base;
            }
            if (mb_strlen($tax) > 40) {
                return ImportWhy::skip('too_long', ['field' => 'tax_category', 'max' => 40], self::TARGETS['items']['tax_category'][0]) + $base;
            }
            $fields['tax_category'] = $tax;
        }
        if (($v['description'] ?? '') !== '') {
            if (mb_strlen($v['description']) > 2000) {
                return ImportWhy::skip('too_long', ['field' => 'description', 'max' => 2000], self::TARGETS['items']['description'][0]) + $base;
            }
            $fields['description'] = $v['description'];
        }
        $names = [];
        if (($v['name'] ?? '') !== '') {
            $names[\Whity\Core\i18n\LocalizedText::guessLanguage($v['name']) === 'ar' && ($v['name_ar'] ?? '') === '' ? 'ar' : 'en'] = $v['name'];
        }
        if (($v['name_ar'] ?? '') !== '') {
            $names['ar'] = $v['name_ar'];
        }
        foreach ($names as $name) {
            if (mb_strlen($name) > 200) {
                return ImportWhy::skip('too_long', ['field' => 'name', 'max' => 200], 'The name') + $base;
            }
        }

        return ['fields' => $fields, 'names' => $names];
    }

    /** @return list<array{category: string, code: string, name: string, names: array<string, string>, rate_bp: int, state: string}> */
    private function saleTaxes(int $tenantId): array
    {
        $now = $this->clock === null ? new \DateTimeImmutable('now', new \DateTimeZone('UTC')) : ($this->clock)($tenantId);

        return $this->items->saleTaxes($tenantId, $now->format('Y-m-d'));
    }

    /** What the item holds as its tax, when that is exactly what the file says. */
    private function taxKept(int $tenantId, string $sku, string $typed): ?string
    {
        $itemId = $this->items->itemIdBySku($tenantId, $sku);
        $has = $itemId === null ? null : ($this->items->row($tenantId, $itemId)['tax_category'] ?? null);

        return $has === $typed ? $typed : null;
    }

    /**
     * The item's fields a row changes, with their values before.
     *
     * @param array<string, mixed> $fields
     * @param array<string, string> $names
     * @return array{fields: array<string, mixed>, before: array<string, mixed>}
     */
    private function itemChanges(int $tenantId, int $itemId, array $fields, array $names): array
    {
        $row = $this->items->row($tenantId, $itemId) ?? [];
        $changed = [];
        $before = [];
        $current = InventoryNames::decode($row['names'] ?? null, (string) ($row['name'] ?? ''));
        if ($names !== [] && array_diff_assoc($names, $current) !== []) {
            $changed['name'] = $names + $current;
            $before['name'] = $current;
        }
        foreach ($fields as $field => $value) {
            $was = $row[$field] ?? null;
            if ($field === 'sale_price_minor' || $field === 'purchase_price_minor') {
                $was = InventoryDb::int($was);
            }
            if ($was !== $value) {
                $changed[$field] = $value;
                $before[$field] = $was;
            }
        }

        return ['fields' => $changed, 'before' => $before];
    }

    /**
     * @param array<string, string> $v
     * @param array<string, mixed> $options
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function planStock(int $tenantId, array $v, array $options, string $currency, array $base): array
    {
        $itemId = $this->items->itemIdBySku($tenantId, $v['sku']);
        $variant = $itemId === null ? null : $this->db->one(
            'SELECT v.id, i.kind, v.archived_at FROM inv_variants v JOIN inv_items i ON i.tenant_id = v.tenant_id AND i.id = v.item_id
              WHERE v.tenant_id = :tenant_id AND v.sku = :sku',
            [':tenant_id' => $tenantId, ':sku' => $v['sku']]
        );
        if ($variant === null) {
            return ImportWhy::skip('item_unknown') + $base;
        }
        if ($variant['kind'] === 'service') {
            return ImportWhy::skip('service_no_stock') + $base;
        }
        $placeId = ($v['place'] ?? '') !== '' ? $this->place($tenantId, $v['place'], false) : InventoryDb::int($options['location_id'] ?? null);
        if ($placeId === null) {
            return (($v['place'] ?? '') !== '' ? ImportWhy::skip('place_unknown', ['place' => $v['place']]) : ImportWhy::skip('no_place')) + $base;
        }
        $quantity = $v['quantity'] ?? '';
        if (preg_match('/^\d{1,15}(\.\d+)?$/', $quantity) !== 1 || (float) $quantity <= 0.0) {
            return ImportWhy::skip('quantity_wrong') + $base;
        }
        $cost = null;
        if (($v['unit_cost'] ?? '') !== '') {
            try {
                $cost = Currency::parse(str_replace([',', ' '], '', $v['unit_cost']), $currency);
            } catch (MoneyException) {
                return ImportWhy::skip('amount_wrong', ['field' => 'unit_cost', 'currency' => $currency], 'The unit cost') + $base;
            }
            if ($cost < 0) {
                return ImportWhy::skip('amount_below_zero', ['field' => 'unit_cost'], 'The unit cost') + $base;
            }
        }

        $line = [
            'variant_id' => (int) $variant['id'], 'quantity' => $quantity, 'unit' => ($v['unit'] ?? '') !== '' ? $v['unit'] : null,
            'from_location_id' => $this->workspace->virtualId($tenantId, 'opening'), 'to_location_id' => $placeId,
            'unit_cost_minor' => $cost, 'currency' => $cost === null ? null : $currency,
        ];
        if ($this->openingNeedsApproval($tenantId, $line)) {
            return ImportWhy::skip('needs_approval') + $base;
        }

        return ['action' => 'create', 'line' => $line] + $base;
    }

    /** @param array<string, mixed> $line */
    private function openingNeedsApproval(int $tenantId, array $line): bool
    {
        if ($this->operations === null) {
            return false;
        }
        try {
            $steps = $this->ledger->prepareLine($tenantId, $line, 'line')['steps'];
        } catch (InventoryRejectedException) {
            // Posting it says what is wrong with the line.
            return false;
        }

        return $this->operations->openingNeedsApproval($tenantId, $line['variant_id'], $line['to_location_id'], $steps);
    }

    // ── applying ─────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $plan */
    private function applyItems(int $tenantId, int $jobId, array $plan, ?int $actor, ImportJobRepository $jobs): void
    {
        foreach ($plan as $row) {
            if (($row['group'] ?? false) === true) {
                // Variants of one item: the row carrying the item's change makes it.
                $op = $row['op'] ?? null;
                if (is_array($op) && $op[0] === 'create') {
                    $item = $this->items->create($tenantId, $op[1], $actor);
                    $jobs->recordChange($tenantId, $jobId, 'inventory.item', (int) $item['id'], 'created', null);
                } elseif (is_array($op) && $op[0] === 'update') {
                    $this->items->update($tenantId, (int) $op[1], $op[2], $actor);
                    $jobs->recordChange($tenantId, $jobId, 'inventory.item', (int) $op[1], 'updated', $op[3], [ImportUndo::WRITTEN => $this->itemValues($tenantId, (int) $op[1], array_map('strval', array_keys($op[3])))]);
                }
                continue;
            }
            if ($row['action'] === 'create') {
                $item = $this->items->create($tenantId, $row['fields'], $actor);
                $jobs->recordChange($tenantId, $jobId, 'inventory.item', (int) $item['id'], 'created', null);
            } elseif ($row['action'] === 'update') {
                $this->items->update($tenantId, (int) $row['item_id'], $row['fields'], $actor);
                $jobs->recordChange($tenantId, $jobId, 'inventory.item', (int) $row['item_id'], 'updated', $row['before'], [ImportUndo::WRITTEN => $this->itemValues($tenantId, (int) $row['item_id'], array_map('strval', array_keys($row['before'])))]);
            }
        }
    }

    /** @param list<array<string, mixed>> $plan */
    private function applySupplierPrices(int $tenantId, int $jobId, array $plan, ImportJobRepository $jobs): void
    {
        foreach ($plan as $row) {
            if ($row['action'] === 'create' || $row['action'] === 'update') {
                $saved = $this->supplierPrices()->apply($tenantId, $row);
                $jobs->recordChange(
                    $tenantId, $jobId, 'inventory.supplier_item', $saved['id'], $row['action'] === 'create' ? 'created' : 'updated',
                    $row['action'] === 'update' ? $row['before'] : null, ['unpreferred' => $saved['unpreferred'], ImportUndo::WRITTEN => $saved['written']]
                );
            }
        }
    }

    /** @param list<array<string, mixed>> $plan */
    private function applyStock(int $tenantId, int $jobId, array $plan, ?int $actor, ImportJobRepository $jobs, string $fileName): void
    {
        $lines = [];
        foreach ($plan as $row) {
            if ($row['action'] === 'create') {
                $lines[] = $row['line'];
            }
        }
        if ($lines === []) {
            return;
        }
        // One batch per 500 lines, the ledger's most at once; undo reverses each.
        foreach (array_chunk($lines, 500) as $chunk) {
            $posted = $this->ledger->post($tenantId, $actor, $chunk, [
                'source_type' => 'opening', 'source_id' => $jobId, 'note' => mb_substr('Imported from ' . $fileName, 0, 500),
            ]);
            $first = (int) ($posted['moves'][0]['id'] ?? 0);
            $jobs->recordChange($tenantId, $jobId, 'inventory.stock', $first, 'posted', null, ['batch_key' => $posted['batch_key']]);
        }
    }

    /**
     * An item's fields as an import records them.
     *
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function itemValues(int $tenantId, int $itemId, array $fields): array
    {
        $row = $this->items->row($tenantId, $itemId) ?? [];
        $out = [];
        foreach ($fields as $field) {
            $out[$field] = match ($field) {
                'name' => InventoryNames::decode($row['names'] ?? null, (string) ($row['name'] ?? '')),
                'variants' => $this->liveVariants($this->items->show($tenantId, $itemId)),
                'sale_price_minor', 'purchase_price_minor' => InventoryDb::int($row[$field] ?? null),
                default => $row[$field] ?? null,
            };
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $item as `ItemService::show` gives it
     * @return list<array<string, mixed>> its variants as `ItemService::update` takes them
     */
    private function liveVariants(array $item): array
    {
        return array_map(
            static fn (array $x): array => self::variantFromShown($x),
            array_values(array_filter($item['variants'], static fn (array $x): bool => !$x['archived'])),
        );
    }

    /** @param array{entity_type: string, entity_id: int, action: string, before: ?array<string, mixed>, extra: array<string, mixed>} $change */
    private function undoItem(int $tenantId, array $change, ImportUndo $undo, ?int $actor): void
    {
        $itemId = $change['entity_id'];
        $row = $this->items->row($tenantId, $itemId);
        $before = $change['before'] ?? [];
        if ($row === null || $before === []) {
            return;
        }
        $variant = $this->db->one(
            'SELECT MAX(updated_at) AS saved FROM inv_variants WHERE tenant_id = :tenant_id AND item_id = :item_id',
            [':tenant_id' => $tenantId, ':item_id' => $itemId]
        )['saved'] ?? null;
        $written = $change['extra'][ImportUndo::WRITTEN] ?? null;
        $back = $undo->restorable(
            (string) $row['name'],
            $before,
            is_array($written) ? $written : null,
            $this->itemValues($tenantId, $itemId, array_keys($before)),
            $undo->since((string) $row['updated_at']) || $undo->since($variant === null ? null : (string) $variant),
        );
        if ($back !== []) {
            $this->items->update($tenantId, $itemId, $back, $actor);
        }
    }

    private function undoStock(int $tenantId, string $batchKey, ?int $actor): void
    {
        if ($batchKey === '') {
            return;
        }
        $moves = $this->ledger->batch($tenantId, $batchKey);
        $last = 0;
        foreach ($moves as $m) {
            $last = max($last, (int) $m['id']);
        }
        foreach ($moves as $m) {
            $later = $this->db->one(
                'SELECT id FROM inv_moves WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND id > :last
                    AND (from_location_id = :place OR to_location_id = :place) LIMIT 1',
                [':tenant_id' => $tenantId, ':variant_id' => (int) $m['variant_id'], ':last' => $last, ':place' => (int) $m['to_location_id']]
            );
            if ($later !== null) {
                throw new InventoryRejectedException('Some of this stock has moved since it was imported, so the import can\'t be undone. Adjust the stock instead.', 409, ['code' => 'stock_moved']);
            }
        }
        $this->ledger->reverse($tenantId, $batchKey, $actor, 'Import undone', 'opening');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function jobs(string $kind): ImportJobRepository
    {
        return $this->jobs[$kind] ?? throw InventoryRejectedException::field('kind', 'kind is items, opening_stock or supplier_prices');
    }

    private function supplierPrices(): SupplierPriceRows
    {
        return $this->supplierPrices ?? throw new \LogicException('Supplier prices need SupplierItems');
    }

    private function supplierItemsFor(): SupplierItems
    {
        return $this->supplierItems ?? throw new \LogicException('Supplier prices need SupplierItems');
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function toApi(string $kind, array $job, bool $seesPurchases): array
    {
        $names = [];
        foreach (self::TARGETS[$kind] as $key => [$label, $headings]) {
            $names[$key] = array_merge([$label], $headings);
        }
        /** @var list<list<string>> $sample */
        $sample = array_slice($job['rows'], 0, 200);
        /** @var list<string> $header */
        $header = $job['header'];
        $now = $this->jobs($kind)->now();
        $columns = $job['status'] === 'undone' ? [] : ColumnMatcher::suggest($header, $sample, $names, false);
        $targets = self::targets($kind);
        if (!$seesPurchases) {
            foreach ($this->buyingColumns($kind, $job) as $index) {
                if (isset($columns[$index])) {
                    $columns[$index] = ['examples' => [], 'suggestion' => null] + $columns[$index];
                }
            }
            $targets = array_values(array_filter($targets, static fn (array $t): bool => $t['key'] !== (self::BUYING_TARGETS[$kind] ?? null)));
        }

        return [
            'id' => $job['id'],
            'kind' => $kind,
            'file_name' => $job['file_name'],
            'status' => $job['status'],
            'row_count' => count($job['rows']),
            'columns' => $columns,
            'targets' => $targets,
            'options' => $job['options'] === [] ? null : $job['options'],
            'summary' => $job['summary'] === [] ? null : $job['summary'],
            'imported_at' => $job['imported_at'],
            'undone_at' => $job['undone_at'],
            'undo_until' => $job['imported_at'] !== null && $job['status'] === 'imported' ? self::undoUntil($job['imported_at']) : null,
            'can_undo' => $job['status'] === 'imported' && $job['imported_at'] !== null && $this->undoable($job['imported_at'], $now),
            'created_at' => $job['created_at'],
        ];
    }

    /** A place that holds stock, by id (as text), code or name in either language. */
    private function place(int $tenantId, string $ref, bool $byId): ?int
    {
        $rows = $this->db->all(
            "SELECT id, code, name, names FROM inv_locations WHERE tenant_id = :tenant_id AND kind <> 'virtual' AND is_active = TRUE",
            [':tenant_id' => $tenantId]
        );
        $want = mb_strtolower(trim($ref));
        foreach ($rows as $r) {
            if ($byId) {
                if ((string) $r['id'] === $ref) {
                    return (int) $r['id'];
                }
                continue;
            }
            $names = array_map('mb_strtolower', InventoryNames::decode($r['names'] ?? null, (string) $r['name']));
            if ($want === mb_strtolower((string) $r['code']) || $want === mb_strtolower((string) $r['name']) || in_array($want, $names, true)) {
                return (int) $r['id'];
            }
        }

        return null;
    }

    private function unitId(int $tenantId, string $code): ?int
    {
        return InventoryDb::int($this->db->one(
            'SELECT id FROM inv_units WHERE tenant_id = :tenant_id AND code = :code AND archived_at IS NULL',
            [':tenant_id' => $tenantId, ':code' => $code]
        )['id'] ?? null);
    }

    private function barcodeTaken(int $tenantId, string $code): bool
    {
        return $this->db->one('SELECT id FROM inv_barcodes WHERE tenant_id = :tenant_id AND code = :code', [':tenant_id' => $tenantId, ':code' => $code]) !== null;
    }

    private static function kindWord(string $raw): ?string
    {
        $w = mb_strtolower(trim($raw));
        foreach (self::KIND_WORDS as $kind => $words) {
            if (in_array($w, $words, true)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $plan
     * @return array<string, mixed>
     */
    private static function summary(array $plan): array
    {
        $counts = ['create' => 0, 'update' => 0, 'skip' => 0];
        $rows = [];
        foreach ($plan as $row) {
            $counts[$row['action']]++;
            if (count($rows) < self::MAX_LISTED) {
                $rows[] = array_filter([
                    'row' => $row['row'],
                    'action' => $row['action'],
                    'name' => $row['name'],
                    'item_id' => $row['item_id'] ?? null,
                    'reason' => $row['reason'] ?? null,
                    'why' => $row['why'] ?? null,
                    'changes' => $row['changes'] !== [] ? $row['changes'] : null,
                ], static fn ($v): bool => $v !== null);
            }
        }

        return $counts + ['rows' => $rows, 'fixes' => [], 'tags' => []];
    }

    /** @return array{create: int, update: int, skip: int}|null */
    private static function counts(mixed $summary): ?array
    {
        if (!is_array($summary) || !isset($summary['create'])) {
            return null;
        }

        return ['create' => (int) $summary['create'], 'update' => (int) $summary['update'], 'skip' => (int) $summary['skip']];
    }

    private function undoable(string $importedAt, int $now): bool
    {
        $at = strtotime($importedAt);

        return $at !== false && $now - $at <= self::UNDO_SECONDS;
    }

    private static function undoUntil(string $importedAt): ?string
    {
        $at = strtotime($importedAt);

        return $at === false ? null : gmdate('Y-m-d\TH:i:s\Z', $at + self::UNDO_SECONDS);
    }
}
