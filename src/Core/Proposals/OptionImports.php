<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Contacts\Import\ColumnMatcher;
use Whity\Core\Contacts\Import\SpreadsheetReader;
use Whity\Core\Import\ImportJobRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryNames;
use Whity\Core\Money\Currency;
use Whity\Core\Money\MoneyException;

/**
 * Importing proposal options from a spreadsheet (WHIT-1475, design section 44
 * §4.2, register IM.1-IM.6), on the same engine and in the same four steps as
 * contacts and items: upload, match columns, check, import, and undo for 24
 * hours (`import_jobs`, kind `proposals.options`).
 *
 * - Options are matched by KEY inside a catalog: the one named in the row, or
 *   the one chosen for the whole file.
 * - Rows only ever write DRAFTS. A person looks and publishes (one by one, or
 *   {@see Catalog::publishReady()}), so a file never changes what a proposal
 *   can say.
 * - A group (phase or heading) the catalog doesn't have is made.
 * - Needs and "instead of" are lists of keys, of the catalog or of the file.
 *   A row that needs something in neither is skipped, and so is a row that
 *   needs a skipped row.
 * - A row never empties a field: a blank cell means "nothing to say".
 *
 * Undo takes back what the import made and puts back the drafts it changed. It
 * refuses once one of the changed options was published, because a published
 * version never changes.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class OptionImports
{
    public const KIND = 'proposals.options';
    public const UNDO_SECONDS = 86400;
    public const MAX_LISTED = 200;

    /** Targets, with their English label and the headings that mean them (lower case). */
    public const TARGETS = [
        'catalog' => ['Catalog', ['catalogue', 'الكتالوج', 'كتالوج']],
        'key' => ['Key', ['code', 'id', 'option key', 'الرمز', 'المعرّف', 'رمز البند']],
        'group' => ['Phase or heading', ['phase', 'group', 'heading', 'section', 'المرحلة', 'المجموعة', 'القسم']],
        'group_ar' => ['Phase or heading (Arabic)', ['phase ar', 'phase (arabic)', 'group ar', 'group (arabic)', 'المرحلة بالعربية', 'المجموعة بالعربية']],
        'name' => ['Name', ['option', 'option name', 'title', 'الاسم', 'البند', 'اسم البند']],
        'name_ar' => ['Arabic name', ['name ar', 'name (arabic)', 'الاسم بالعربية', 'الاسم العربي']],
        'summary' => ['Summary', ['description', 'about', 'الملخص', 'الوصف']],
        'summary_ar' => ['Arabic summary', ['summary ar', 'summary (arabic)', 'description ar', 'الملخص بالعربية', 'الوصف بالعربية']],
        'includes' => ['Includes', ['included', 'scope', 'يشمل', 'النطاق']],
        'includes_ar' => ['Includes (Arabic)', ['includes ar', 'scope ar', 'يشمل بالعربية', 'النطاق بالعربية']],
        'excludes' => ['Not included', ['excludes', 'excluded', 'لا يشمل']],
        'excludes_ar' => ['Not included (Arabic)', ['excludes ar', 'not included ar', 'لا يشمل بالعربية']],
        'limits' => ['Accepted limits', ['limits', 'limit', 'حدود متفق عليها', 'الحدود']],
        'limits_ar' => ['Accepted limits (Arabic)', ['limits ar', 'accepted limits ar', 'الحدود بالعربية', 'حدود متفق عليها بالعربية']],
        'hours' => ['Hours', ['hour', 'hrs', 'estimate', 'الساعات', 'ساعات']],
        'fixed_price' => ['Fixed price', ['price', 'السعر', 'سعر ثابت']],
        'feature' => ['Shared work', ['feature', 'feature key', 'shared work key', 'عمل مشترك']],
        'always' => ['Always included', ['always', 'mandatory', 'مشمول دائمًا', 'إلزامي']],
        'needs' => ['Needs', ['requires', 'depends on', 'dependencies', 'يتطلب', 'يعتمد على']],
        'replaces' => ['Instead of', ['replaces', 'alternative to', 'بديل عن']],
    ];

    /** Text fields and how long they may be (as {@see Catalog} holds them). */
    private const TEXTS = ['name' => 200, 'summary' => 1000, 'includes' => 5000, 'excludes' => 5000, 'limits' => 5000];

    private const YES = ['yes', 'y', 'true', '1', 'always', 'x', 'نعم', 'دائمًا', 'دائما'];
    private const NO = ['no', 'n', 'false', '0', 'لا'];

    private readonly ImportJobRepository $jobs;

    public function __construct(
        private readonly InventoryDb $db,
        private readonly Catalog $catalog,
    ) {
        $this->jobs = new ImportJobRepository($db->pdo, self::KIND);
    }

    /** @return array<string, mixed> the import, API shape, with its columns */
    public function upload(int $tenantId, ?int $actor, string $fileName, string $bytes): array
    {
        $this->jobs->sweepAbandoned($tenantId);
        try {
            $rows = SpreadsheetReader::read($bytes, $fileName);
        } catch (ContactRejectedException $e) {
            throw new ProposalsRejectedException($e->clientMessage, $e->status, $e->extra);
        }
        $headerAt = SpreadsheetReader::headerIndex($rows);
        $data = array_slice($rows, $headerAt + 1);
        if ($data === []) {
            throw new ProposalsRejectedException('The file has a header row but no rows under it', 422, ['code' => 'no_rows']);
        }
        if (count($data) > SpreadsheetReader::MAX_ROWS) {
            throw new ProposalsRejectedException('The file has more than ' . SpreadsheetReader::MAX_ROWS . ' rows; import it in parts', 422, ['code' => 'too_many_rows', 'max' => SpreadsheetReader::MAX_ROWS]);
        }

        return $this->show($tenantId, $this->jobs->create($tenantId, $actor, $fileName, $rows[$headerAt], $data));
    }

    /** @return array<string, mixed> */
    public function show(int $tenantId, int $id): array
    {
        return $this->toApi($this->jobs->find($tenantId, $id) ?? throw ProposalsRejectedException::notFound('Import'));
    }

    /**
     * Works out what the import will do. Nothing changes.
     *
     * @param array<string, mixed> $input `mapping` (column index => target), `catalog_id` (for rows that name none), `new_groups` (`phase` or `heading`)
     * @return array<string, mixed>
     */
    public function check(int $tenantId, int $id, array $input): array
    {
        $job = $this->jobs->find($tenantId, $id) ?? throw ProposalsRejectedException::notFound('Import');
        if (!in_array($job['status'], ['uploaded', 'checked'], true)) {
            throw new ProposalsRejectedException('This import has already run', 409, ['code' => 'already_run']);
        }
        $options = $this->options($tenantId, $job, $input);
        $this->jobs->saveCheck($tenantId, $id, $options, self::summary($this->plan($tenantId, $job['rows'], $options)));

        return $this->show($tenantId, $id);
    }

    /** @return array<string, mixed> */
    public function run(int $tenantId, int $id, ?int $actor): array
    {
        $this->db->transaction(function () use ($tenantId, $id, $actor): void {
            $job = $this->jobs->find($tenantId, $id, true) ?? throw ProposalsRejectedException::notFound('Import');
            if ($job['status'] !== 'checked') {
                throw new ProposalsRejectedException($job['status'] === 'uploaded' ? 'Check the import before running it' : 'This import has already run', 409, ['code' => $job['status'] === 'uploaded' ? 'check_first' : 'already_run']);
            }
            $plan = $this->plan($tenantId, $job['rows'], $job['options']);
            $this->apply($tenantId, $id, $plan, ($job['options']['new_groups'] ?? 'phase') === 'phase', $actor);
            $this->jobs->markImported($tenantId, $id, self::summary($plan));
        });

        return $this->show($tenantId, $id);
    }

    /**
     * Undoes an import within 24 hours of it running.
     *
     * @return array<string, mixed>
     */
    public function undo(int $tenantId, int $id, ?int $actor): array
    {
        $this->db->transaction(function () use ($tenantId, $id, $actor): void {
            $job = $this->jobs->find($tenantId, $id, true) ?? throw ProposalsRejectedException::notFound('Import');
            if ($job['status'] !== 'imported' || $job['imported_at'] === null) {
                throw new ProposalsRejectedException('Only an import that ran can be undone', 409, ['code' => 'not_run']);
            }
            if (!self::undoable($job['imported_at'], $this->jobs->now())) {
                throw new ProposalsRejectedException('An import can be undone for 24 hours after it runs; this one ran longer ago', 409, ['code' => 'undo_late']);
            }
            foreach ($this->jobs->changes($tenantId, $id) as $change) {
                if ($change['entity_type'] === 'proposals.group') {
                    $this->catalog->takeBackGroup($tenantId, $change['entity_id']);
                } elseif ($change['action'] === 'created') {
                    $this->catalog->takeBackOption($tenantId, $change['entity_id']);
                } else {
                    $this->putBack($tenantId, $change['entity_id'], $change['before'] ?? [], $actor);
                }
            }
            $this->jobs->markUndone($tenantId, $id);
        });

        return $this->show($tenantId, $id);
    }

    /** The skipped rows as a CSV, each with its reason, to fix and import again. */
    public function skippedCsv(int $tenantId, int $id): string
    {
        $job = $this->jobs->find($tenantId, $id) ?? throw ProposalsRejectedException::notFound('Import');
        if ($job['options'] === []) {
            throw new ProposalsRejectedException('Check the import first', 409, ['code' => 'check_first']);
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('temp stream');
        }
        fwrite($stream, "\u{FEFF}");
        \Whity\Http\CsvCell::writeRow($stream, array_merge(['Row', 'Reason'], $job['header']));
        foreach ($this->plan($tenantId, $job['rows'], $job['options']) as $row) {
            if ($row['action'] === 'skip') {
                \Whity\Http\CsvCell::writeRow($stream, array_merge([(string) $row['row'], (string) ($row['reason'] ?? '')], $job['rows'][$row['row'] - 2] ?? []));
            }
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /** @return list<array<string, mixed>> the last 20, newest first */
    public function recent(int $tenantId): array
    {
        $now = $this->jobs->now();

        return array_map(static function (array $r) use ($now): array {
            $summary = json_decode((string) $r['summary_json'], true);
            $ran = $r['status'] === 'imported' && $r['imported_at'] !== null;

            return [
                'id' => (int) $r['id'],
                'file_name' => (string) $r['file_name'],
                'status' => (string) $r['status'],
                'summary' => is_array($summary) && isset($summary['create'])
                    ? ['create' => (int) $summary['create'], 'update' => (int) $summary['update'], 'skip' => (int) $summary['skip']]
                    : null,
                'created_by_profile_id' => InventoryDb::int($r['created_by_profile_id']),
                'imported_at' => $r['imported_at'],
                'undo_until' => $ran ? self::undoUntil((string) $r['imported_at']) : null,
                'can_undo' => $ran && self::undoable((string) $r['imported_at'], $now),
                'created_at' => (string) $r['created_at'],
            ];
        }, $this->jobs->recent($tenantId, 20));
    }

    // ── planning ─────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function options(int $tenantId, array $job, array $input): array
    {
        $mapping = $input['mapping'] ?? null;
        if (!is_array($mapping) || $mapping === []) {
            throw ProposalsRejectedException::field('mapping', 'Match at least one column');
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
                throw ProposalsRejectedException::field('mapping', 'Column ' . $index . ' is not in the file');
            }
            if (!is_string($target) || !isset(self::TARGETS[$target])) {
                throw ProposalsRejectedException::field('mapping', 'Column ' . $index . ' goes to a field Whity doesn\'t know');
            }
            if (isset($used[$target])) {
                throw ProposalsRejectedException::field('mapping', 'Two columns go to ' . self::TARGETS[$target][0] . '; choose one');
            }
            $used[$target] = true;
            $clean[(string) (int) $index] = $target;
        }
        if (!isset($used['key'])) {
            throw ProposalsRejectedException::field('mapping', 'Choose the column with the key');
        }
        $catalogId = $input['catalog_id'] ?? null;
        if ($catalogId !== null) {
            if (!is_int($catalogId) || !in_array($catalogId, array_column($this->catalog->catalogs($tenantId), 'id'), true)) {
                throw ProposalsRejectedException::field('catalog_id', 'catalog_id is a catalog here');
            }
        } elseif (!isset($used['catalog'])) {
            throw ProposalsRejectedException::field('catalog_id', 'Choose the catalog, or the column that names it');
        }
        $groups = $input['new_groups'] ?? 'phase';
        if (!in_array($groups, ['phase', 'heading'], true)) {
            throw ProposalsRejectedException::field('new_groups', 'new_groups is phase or heading');
        }

        return ['mapping' => $clean, 'catalog_id' => $catalogId, 'new_groups' => $groups];
    }

    /**
     * What each row will do.
     *
     * @param list<list<string>> $rows
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     */
    private function plan(int $tenantId, array $rows, array $options): array
    {
        /** @var array<string, string> $mapping */
        $mapping = $options['mapping'] ?? [];
        $catalogs = $this->catalog->catalogs($tenantId);
        /** @var array<int, array{currency: string, options: array<string, array<string, mixed>>, groups: list<array<string, mixed>>}> $known */
        $known = [];
        $plan = [];
        $seen = [];
        foreach ($rows as $i => $cells) {
            $v = [];
            foreach ($mapping as $index => $target) {
                $v[$target] = trim((string) ($cells[(int) $index] ?? ''));
            }
            foreach (['key', 'hours', 'fixed_price', 'feature', 'needs', 'replaces'] as $target) {
                $v[$target] = InventoryNames::westernDigits($v[$target] ?? '');
            }
            $key = mb_strtolower($v['key']);
            $base = ['row' => $i + 2, 'name' => $v['key'], 'changes' => [], 'before' => null];
            $catalogId = self::catalogFor($catalogs, $v['catalog'] ?? '', InventoryDb::int($options['catalog_id'] ?? null));
            if ($catalogId === null) {
                $plan[] = ['action' => 'skip', 'reason' => ($v['catalog'] ?? '') === '' ? 'No catalog' : 'There is no catalog "' . $v['catalog'] . '"'] + $base;
                continue;
            }
            if ($key === '') {
                $plan[] = ['action' => 'skip', 'reason' => 'No key'] + $base;
                continue;
            }
            if (!self::isKey($key)) {
                $plan[] = ['action' => 'skip', 'reason' => 'A key is up to 60 letters, digits, dots, dashes or underscores, with no spaces'] + $base;
                continue;
            }
            if (isset($seen[$catalogId . '|' . $key])) {
                $plan[] = ['action' => 'skip', 'reason' => 'Same key as row ' . $seen[$catalogId . '|' . $key]] + $base;
                continue;
            }
            $seen[$catalogId . '|' . $key] = $i + 2;
            if (!isset($known[$catalogId])) {
                $shown = $this->catalog->catalog($tenantId, $catalogId);
                $known[$catalogId] = ['currency' => (string) $shown['currency'], 'options' => $this->catalog->editable($tenantId, $catalogId), 'groups' => $shown['groups']];
            }
            $plan[] = self::planOption($key, $v, $catalogId, $known[$catalogId], $base);
        }

        return $this->dropUnmetNeeds($plan, $known);
    }

    /**
     * @param array<string, string> $v
     * @param array{currency: string, options: array<string, array<string, mixed>>, groups: list<array<string, mixed>>} $known
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private static function planOption(string $key, array $v, int $catalogId, array $known, array $base): array
    {
        $existing = $known['options'][$key] ?? null;
        if ($existing !== null && $existing['archived']) {
            return ['action' => 'skip', 'reason' => 'The option with this key is archived'] + $base;
        }
        /** @var array<string, mixed>|null $was */
        $was = $existing['base'] ?? null;
        $fields = [];
        foreach (self::TEXTS as $field => $max) {
            $text = array_filter(['en' => $v[$field] ?? '', 'ar' => $v[$field . '_ar'] ?? ''], static fn (string $t): bool => $t !== '');
            if ($text === []) {
                continue;
            }
            foreach ($text as $value) {
                if (mb_strlen($value) > $max) {
                    return ['action' => 'skip', 'reason' => self::TARGETS[$field][0] . ' is longer than ' . number_format($max) . ' characters'] + $base;
                }
            }
            $old = $was === null ? [] : (array) $was[$field === 'name' ? 'names' : $field];
            $merged = $text + $old;
            ksort($merged);
            ksort($old);
            if ($merged !== $old) {
                $fields[$field] = $merged;
            }
        }
        if (($v['hours'] ?? '') !== '' && ($v['fixed_price'] ?? '') !== '') {
            return ['action' => 'skip', 'reason' => 'Give hours or a fixed price, not both'] + $base;
        }
        if (($v['hours'] ?? '') !== '') {
            $minutes = self::minutes($v['hours']);
            if ($minutes === null) {
                return ['action' => 'skip', 'reason' => 'Hours "' . $v['hours'] . '" is not a number of hours, such as 30, 1.5 or 1:30'] + $base;
            }
            $fields['pricing'] = 'hours';
            $fields['default_minutes'] = $minutes;
        }
        if (($v['fixed_price'] ?? '') !== '') {
            try {
                $minor = Currency::parse(str_replace(',', '', $v['fixed_price']), $known['currency']);
            } catch (MoneyException) {
                $minor = -1;
            }
            if ($minor < 0) {
                return ['action' => 'skip', 'reason' => 'Fixed price "' . $v['fixed_price'] . '" is not an amount in ' . $known['currency']] + $base;
            }
            $fields['pricing'] = 'fixed';
            $fields['fixed_price_minor'] = $minor;
        }
        if (($v['feature'] ?? '') !== '') {
            $feature = mb_strtolower($v['feature']);
            if (!self::isKey($feature)) {
                return ['action' => 'skip', 'reason' => 'Shared work is a short key, with no spaces'] + $base;
            }
            $fields['feature_key'] = $feature;
        }
        if (($v['always'] ?? '') !== '') {
            $word = mb_strtolower($v['always']);
            if (!in_array($word, self::YES, true) && !in_array($word, self::NO, true)) {
                return ['action' => 'skip', 'reason' => 'Always included is yes or no'] + $base;
            }
            $fields['always_included'] = in_array($word, self::YES, true);
        }
        foreach (['pricing', 'default_minutes', 'fixed_price_minor', 'feature_key', 'always_included'] as $field) {
            if ($was !== null && array_key_exists($field, $fields) && $fields[$field] === $was[$field]) {
                unset($fields[$field]);
            }
        }
        $links = [];
        foreach (['requires' => 'needs', 'replaces' => 'replaces'] as $kind => $target) {
            $keys = self::keys($v[$target] ?? '');
            if ($keys === []) {
                continue;
            }
            if (in_array($key, $keys, true)) {
                return ['action' => 'skip', 'reason' => 'An option can\'t need or replace itself'] + $base;
            }
            $old = $was === null ? [] : array_column((array) $was[$kind], 'key');
            sort($keys);
            sort($old);
            if ($keys !== $old) {
                $links[$kind] = $keys;
            }
        }

        $group = self::groupFor($known['groups'], $v['group'] ?? '', $v['group_ar'] ?? '');
        $newGroup = $group === null && (($v['group'] ?? '') !== '' || ($v['group_ar'] ?? '') !== '')
            ? array_filter(['en' => $v['group'] ?? '', 'ar' => $v['group_ar'] ?? ''], static fn (string $t): bool => $t !== '')
            : null;
        foreach ($newGroup ?? [] as $name) {
            if (mb_strlen($name) > 200) {
                return ['action' => 'skip', 'reason' => 'The phase or heading is longer than 200 characters'] + $base;
            }
        }
        $row = ['key' => $key, 'catalog_id' => $catalogId, 'fields' => $fields, 'links' => $links, 'group_id' => $group, 'new_group' => $newGroup];

        if ($existing === null) {
            if (!isset($fields['name'])) {
                return ['action' => 'skip', 'reason' => 'No name for a new option'] + $base;
            }
            if ($group === null && $newGroup === null) {
                return ['action' => 'skip', 'reason' => 'A new option needs its phase or heading'] + $base;
            }

            return ['action' => 'create', 'name' => $fields['name']['en'] ?? $fields['name']['ar'] ?? $key] + $row + $base;
        }
        $moves = $newGroup !== null || ($group !== null && $group !== $existing['group_id']);
        if ($fields === [] && $links === [] && !$moves) {
            return ['action' => 'skip', 'reason' => 'Already up to date'] + $base;
        }

        return [
            'action' => 'update',
            'option_id' => $existing['id'],
            'moves' => $moves,
            'changes' => array_merge(array_keys($fields), array_keys($links), $moves ? ['group'] : []),
            'before' => [
                'current_version_id' => $existing['current_version_id'],
                'group_id' => $existing['group_id'],
                'draft' => $existing['draft'] === null ? null : self::draftInput($existing['draft']),
            ],
            'name' => (string) ($was['name'] ?? $key),
        ] + $row + $base;
    }

    /**
     * Skips rows that name an option found neither in their catalog nor among
     * the rows still standing, until no row does.
     *
     * @param list<array<string, mixed>> $plan
     * @param array<int, array{currency: string, options: array<string, array<string, mixed>>, groups: list<array<string, mixed>>}> $known
     * @return list<array<string, mixed>>
     */
    private function dropUnmetNeeds(array $plan, array $known): array
    {
        do {
            $dropped = false;
            $there = [];
            foreach ($known as $catalogId => $catalog) {
                foreach ($catalog['options'] as $key => $option) {
                    if (!$option['archived']) {
                        $there[$catalogId . '|' . $key] = true;
                    }
                }
            }
            foreach ($plan as $row) {
                if ($row['action'] === 'create') {
                    $there[$row['catalog_id'] . '|' . $row['key']] = true;
                }
            }
            foreach ($plan as $i => $row) {
                if ($row['action'] === 'skip') {
                    continue;
                }
                foreach ($row['links'] as $kind => $keys) {
                    foreach ($keys as $key) {
                        if (!isset($there[$row['catalog_id'] . '|' . $key])) {
                            $plan[$i] = [
                                'action' => 'skip',
                                'reason' => ($kind === 'requires' ? 'It needs "' : 'It is instead of "') . $key . '", which is not in the catalog or coming in from this file',
                                'row' => $row['row'], 'name' => $row['name'], 'changes' => [], 'before' => null,
                            ];
                            $dropped = true;
                            continue 3;
                        }
                    }
                }
            }
        } while ($dropped);

        return $plan;
    }

    // ── applying ─────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $plan */
    private function apply(int $tenantId, int $jobId, array $plan, bool $phases, ?int $actor): void
    {
        /** @var array<string, int> $groups */
        $groups = [];
        /** @var array<int, array<string, int>> $ids */
        $ids = [];
        // New options first, without their links, so a row may name one further down the file.
        foreach ($plan as $i => $row) {
            if ($row['action'] === 'skip') {
                continue;
            }
            $catalogId = (int) $row['catalog_id'];
            $ids[$catalogId] ??= array_map(static fn (array $o): int => $o['id'], $this->catalog->editable($tenantId, $catalogId));
            if ($row['new_group'] !== null) {
                $named = $catalogId . '|' . mb_strtolower((string) ($row['new_group']['en'] ?? $row['new_group']['ar']));
                $groups[$named] ??= $this->makeGroup($tenantId, $jobId, $catalogId, $row['new_group'], $phases);
                $plan[$i]['group_id'] = $row['group_id'] = $groups[$named];
            }
            if ($row['action'] === 'create') {
                $option = $this->catalog->createOption($tenantId, $catalogId, ['key' => $row['key'], 'group_id' => $row['group_id']] + $row['fields'], $actor);
                $ids[$catalogId][$row['key']] = (int) $option['id'];
                $this->jobs->recordChange($tenantId, $jobId, 'proposals.option', (int) $option['id'], 'created', null);
            }
        }
        foreach ($plan as $row) {
            if ($row['action'] === 'skip' || ($row['action'] === 'create' && $row['links'] === [])) {
                continue;
            }
            $catalogId = (int) $row['catalog_id'];
            $draft = $row['action'] === 'update' ? $row['fields'] : [];
            foreach ($row['links'] as $kind => $keys) {
                $draft[$kind] = array_map(static fn (string $key): int => $ids[$catalogId][$key], $keys);
            }
            $optionId = $ids[$catalogId][$row['key']];
            if ($row['action'] === 'update') {
                $this->jobs->recordChange($tenantId, $jobId, 'proposals.option', $optionId, 'updated', $row['before']);
                if ($row['moves']) {
                    $this->catalog->updateOption($tenantId, $optionId, ['group_id' => $row['group_id']]);
                }
            }
            if ($draft !== []) {
                $this->catalog->saveDraft($tenantId, $optionId, $draft, $actor);
            }
        }
    }

    /** @param array<string, string> $name */
    private function makeGroup(int $tenantId, int $jobId, int $catalogId, array $name, bool $phase): int
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($name['en'] ?? '')), '-');
        $slug = $slug === '' ? 'group' : rtrim(substr($slug, 0, 50), '-');
        $taken = array_column($this->catalog->catalog($tenantId, $catalogId, true)['groups'], 'key');
        $key = $slug;
        for ($n = 2; in_array($key, $taken, true); $n++) {
            $key = $slug . '-' . $n;
        }
        $group = $this->catalog->createGroup($tenantId, $catalogId, ['key' => $key, 'name' => $name, 'is_phase' => $phase]);
        $this->jobs->recordChange($tenantId, $jobId, 'proposals.group', (int) $group['id'], 'created', null);

        return (int) $group['id'];
    }

    /** @param array<string, mixed> $before */
    private function putBack(int $tenantId, int $optionId, array $before, ?int $actor): void
    {
        $option = $this->catalog->option($tenantId, $optionId);
        if ($option['current_version_id'] !== ($before['current_version_id'] ?? null)) {
            throw ProposalsRejectedException::conflict(
                '"' . ($option['current']['name'] ?? $option['key']) . '" was published after this import, and a published version never changes. Change it with a new draft instead',
                'published'
            );
        }
        if ($option['group_id'] !== ($before['group_id'] ?? null)) {
            $this->catalog->updateOption($tenantId, $optionId, ['group_id' => $before['group_id'] ?? null]);
        }
        if (is_array($before['draft'] ?? null)) {
            $this->catalog->saveDraft($tenantId, $optionId, $before['draft'], $actor);
        } elseif ($option['draft'] !== null) {
            $this->catalog->discardDraft($tenantId, $optionId);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * A version as {@see Catalog::saveDraft()} takes it.
     *
     * @param array<string, mixed> $version
     * @return array<string, mixed>
     */
    private static function draftInput(array $version): array
    {
        return [
            'name' => $version['names'], 'summary' => $version['summary'], 'includes' => $version['includes'], 'excludes' => $version['excludes'],
            'limits' => $version['limits'], 'pricing' => $version['pricing'], 'default_minutes' => $version['default_minutes'],
            'fixed_price_minor' => $version['fixed_price_minor'], 'feature_key' => $version['feature_key'], 'always_included' => $version['always_included'],
            'requires' => array_column($version['requires'], 'option_id'), 'replaces' => array_column($version['replaces'], 'option_id'),
            'costs' => array_map(static fn (array $c): array => [
                'price_entry_id' => $c['price_entry_id'], 'quantity' => $c['quantity'], 'quantity_note' => $c['quantity_note'],
            ], $version['costs']),
        ];
    }

    /** @param list<array<string, mixed>> $catalogs */
    private static function catalogFor(array $catalogs, string $named, ?int $chosen): ?int
    {
        if ($named === '') {
            return $chosen;
        }
        foreach ($catalogs as $catalog) {
            foreach (array_merge([$catalog['name']], array_values((array) $catalog['names'])) as $name) {
                if (mb_strtolower((string) $name) === mb_strtolower($named)) {
                    return (int) $catalog['id'];
                }
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $groups */
    private static function groupFor(array $groups, string $name, string $nameAr): ?int
    {
        foreach ([$name, $nameAr] as $wanted) {
            if ($wanted === '') {
                continue;
            }
            foreach ($groups as $group) {
                foreach (array_merge([$group['key'], $group['name']], array_values((array) $group['names'])) as $known) {
                    if (mb_strtolower((string) $known) === mb_strtolower($wanted)) {
                        return (int) $group['id'];
                    }
                }
            }
        }

        return null;
    }

    private static function isKey(string $value): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_.-]{0,59}$/', $value) === 1;
    }

    /** @return list<string> */
    private static function keys(string $cell): array
    {
        $parts = preg_split('/[,;،؛\r\n]+/u', mb_strtolower($cell)) ?: [];

        return array_values(array_unique(array_filter(array_map('trim', $parts), static fn (string $k): bool => $k !== '')));
    }

    /** Hours as people type them: 30, 1.5 or 1:30. Null when it isn't a time. */
    private static function minutes(string $typed): ?int
    {
        if (preg_match('/^(\d{1,4}):([0-5]\d)$/', $typed, $m) === 1) {
            $minutes = (int) $m[1] * 60 + (int) $m[2];
        } elseif (preg_match('/^\d{1,4}(?:\.\d{1,4})?$/', $typed) === 1) {
            $minutes = (int) round((float) $typed * 60);
        } else {
            return null;
        }

        return $minutes > 0 && $minutes <= 100000 ? $minutes : null;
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
                    'reason' => $row['reason'] ?? null,
                    'changes' => $row['changes'] !== [] ? $row['changes'] : null,
                ], static fn (mixed $v): bool => $v !== null);
            }
        }

        return $counts + ['rows' => $rows, 'fixes' => [], 'tags' => []];
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function toApi(array $job): array
    {
        $names = [];
        $targets = [];
        foreach (self::TARGETS as $key => [$label, $headings]) {
            $names[$key] = array_merge([$label], $headings);
            $targets[] = ['key' => $key, 'label' => $label];
        }
        /** @var list<list<string>> $sample */
        $sample = array_slice($job['rows'], 0, 200);
        /** @var list<string> $header */
        $header = $job['header'];
        $ran = $job['status'] === 'imported' && $job['imported_at'] !== null;

        return [
            'id' => $job['id'],
            'file_name' => $job['file_name'],
            'status' => $job['status'],
            'row_count' => count($job['rows']),
            'columns' => $job['status'] === 'undone' ? [] : ColumnMatcher::suggest($header, $sample, $names, false),
            'targets' => $targets,
            'options' => $job['options'] === [] ? null : $job['options'],
            'summary' => $job['summary'] === [] ? null : $job['summary'],
            'imported_at' => $job['imported_at'],
            'undone_at' => $job['undone_at'],
            'undo_until' => $ran ? self::undoUntil((string) $job['imported_at']) : null,
            'can_undo' => $ran && self::undoable((string) $job['imported_at'], $this->jobs->now()),
            'created_at' => $job['created_at'],
        ];
    }

    private static function undoable(string $importedAt, int $now): bool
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
