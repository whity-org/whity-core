<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources;

use PDO;
use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Contacts\Import\ColumnMatcher;
use Whity\Core\Contacts\Import\SpreadsheetReader;
use Whity\Core\Import\ArchivedContacts;
use Whity\Core\Import\ImportJobRepository;
use Whity\Core\Import\ImportUndo;
use Whity\Core\Import\ImportWhy;
use Whity\Core\Import\SkippedRowWords;
use Whity\Database\LongWork;
use Whity\Database\QueryLimits;

/**
 * "Bring in from…" (WHIT-1585): another tool's export, on the one import
 * engine (`import_jobs`, WHIT-1322; the steps of WHIT-953).
 *
 * 1. **Upload**: the file is read and kept on the import. Its columns are
 *    matched by the headings the tool writes ({@see SourceFile}), so a file
 *    straight from HubSpot, Odoo or QuickBooks needs no matching.
 * 2. **Check**: every row is worked out: a new record, one already in Whity
 *    it is linked to, or skipped with a reason (not readable, closed, paid,
 *    a customer not brought in yet, or brought in already). A contact that
 *    undoing an import archived is brought back ({@see ArchivedContacts}).
 *    **Nothing changes.**
 * 3. **Import**: the same plan, worked out again, applied in one
 *    transaction. Each row's id in the tool is remembered
 *    ({@see SourceLinks}), so bringing the same file in again skips every
 *    row it already brought in: never a second record.
 * 4. **Undo**, for 24 hours: what it made is removed (archived, for items
 *    and deals, and for a contact something was added to), what it filled in
 *    is put back except where somebody changed it since, and its links are
 *    forgotten, unless what it made is in the books or issued since (409).
 */
final class SourceImports
{
    public const UNDO_SECONDS = 86400;
    public const MAX_LISTED = 200;

    /** @param array<string, SourceWriter> $writers record => its writer */
    public function __construct(
        private readonly PDO $db,
        private readonly SourceLinks $links,
        private readonly array $writers,
    ) {
    }

    public static function file(string $source, string $file): SourceFile
    {
        return SourceFiles::get($source, $file) ?? throw SourceImportRejectedException::notFound('That export');
    }

    /** @return array<string, mixed> */
    public function upload(int $tenantId, SourceFile $file, ?int $actor, string $fileName, string $bytes): array
    {
        $jobs = $this->jobs($file);
        $jobs->sweepAbandoned($tenantId);
        $rows = SpreadsheetReader::read($bytes, $fileName);
        $headerAt = SpreadsheetReader::headerIndex($rows);
        $data = array_slice($rows, $headerAt + 1);
        if ($data === []) {
            throw new SourceImportRejectedException('The file has a header row but no rows under it', 422, ['code' => 'no_rows']);
        }
        if (count($data) > SpreadsheetReader::MAX_ROWS) {
            throw new SourceImportRejectedException('The file has more than ' . SpreadsheetReader::MAX_ROWS . ' rows; bring it in in parts', 422, ['code' => 'too_many_rows', 'max' => SpreadsheetReader::MAX_ROWS]);
        }
        $id = $jobs->create($tenantId, $actor, $fileName, $rows[$headerAt], $data);

        return $this->show($tenantId, $file, $id);
    }

    /** @return array<string, mixed> */
    public function show(int $tenantId, SourceFile $file, int $id): array
    {
        $job = $this->jobs($file)->find($tenantId, $id) ?? throw SourceImportRejectedException::notFound('Import');

        return $this->toApi($file, $job);
    }

    /**
     * Works out what an import will do. Nothing changes.
     *
     * @param array<string, mixed> $input `mapping` (column index => target), `dates`, `country_code`, `tax`, `bring_back`
     * @param bool $bills whether the person may enter supplier bills; rows that are one are skipped otherwise
     * @return array<string, mixed>
     */
    public function check(int $tenantId, SourceFile $file, int $id, array $input, bool $bills = false): array
    {
        $jobs = $this->jobs($file);
        $job = $jobs->find($tenantId, $id) ?? throw SourceImportRejectedException::notFound('Import');
        if (!in_array($job['status'], ['uploaded', 'checked'], true)) {
            throw new SourceImportRejectedException('This import has already run', 409, ['code' => 'already_run']);
        }
        $options = $this->options($file, $job, $input);
        $jobs->saveCheck($tenantId, $id, $options, self::summary($this->plan($tenantId, $file, $job['rows'], $options, $bills)));

        return $this->show($tenantId, $file, $id);
    }

    /**
     * @param bool $bills asked again here: whoever runs it may not be who checked it
     * @return array<string, mixed>
     */
    public function run(int $tenantId, SourceFile $file, int $id, ?int $actor, bool $bills = false): array
    {
        $jobs = $this->jobs($file);
        $writer = $this->writer($file);
        $this->db->beginTransaction();
        QueryLimits::duringTransaction($this->db, LongWork::Imports);
        try {
            $job = $jobs->find($tenantId, $id, true) ?? throw SourceImportRejectedException::notFound('Import');
            if ($job['status'] !== 'checked') {
                throw new SourceImportRejectedException($job['status'] === 'uploaded' ? 'Check the import before running it' : 'This import has already run', 409, ['code' => $job['status'] === 'uploaded' ? 'check_first' : 'already_run']);
            }
            $plan = $this->plan($tenantId, $file, $job['rows'], $job['options'], $bills);
            foreach ($plan as $row) {
                if ($row['action'] === 'skip') {
                    continue;
                }
                try {
                    $done = $writer->apply($tenantId, $actor, $file, $row);
                } catch (SourceImportRejectedException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    $message = property_exists($e, 'clientMessage') && is_string($e->clientMessage) ? $e->clientMessage : null;
                    if ($message === null) {
                        throw $e;
                    }
                    throw new SourceImportRejectedException('Row ' . $row['row'] . ': ' . $message . '. Nothing was brought in.', 409, ['row' => $row['row'], 'code' => 'row_failed']);
                }
                $action = $row['action'] === 'create' ? 'created' : (($row['bring_back'] ?? false) ? ImportJobRepository::RESTORED : 'linked');
                $this->links->put($tenantId, $file->source, $file->file, $row['external_id'], $writer->entityType(), $done['entity_id'], $id);
                $jobs->recordChange($tenantId, $id, $writer->entityType(), $done['entity_id'], $action, $done['before'], ['external_id' => $row['external_id']]
                    + (isset($done['written']) ? [ImportUndo::WRITTEN => $done['written']] : []));
            }
            $jobs->markImported($tenantId, $id, self::summary($plan));
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $this->show($tenantId, $file, $id);
    }

    /**
     * @param bool $bills whether the person may enter supplier bills, as in {@see self::run()}
     * @return array<string, mixed>
     */
    public function undo(int $tenantId, SourceFile $file, int $id, bool $bills = false): array
    {
        $jobs = $this->jobs($file);
        $writer = $this->writer($file);
        $this->db->beginTransaction();
        QueryLimits::duringTransaction($this->db, LongWork::Imports);
        try {
            $job = $jobs->find($tenantId, $id, true) ?? throw SourceImportRejectedException::notFound('Import');
            if ($job['status'] !== 'imported' || $job['imported_at'] === null) {
                throw new SourceImportRejectedException('Only an import that ran can be undone', 409, ['code' => 'not_run']);
            }
            if (!$this->undoable($job['imported_at'], $jobs->now())) {
                throw new SourceImportRejectedException('An import can be undone for 24 hours after it runs; this one ran longer ago', 409, ['code' => 'undo_late']);
            }
            $undo = new ImportUndo($this->db, $tenantId, $job['imported_at'], $bills);
            foreach ($jobs->changes($tenantId, $id) as $change) {
                $written = $change['extra'][ImportUndo::WRITTEN] ?? null;
                $writer->undo($tenantId, $change['action'], $change['entity_id'], $change['before'], is_array($written) ? $written : null, $undo);
                $external = $change['extra']['external_id'] ?? null;
                if (is_string($external)) {
                    $this->links->forget($tenantId, $file->source, $file->file, $external);
                }
            }
            $kept = $undo->kept();
            $jobs->markUndone($tenantId, $id, $kept === null ? null : ['kept' => $kept] + $job['summary'], $undo->archivedContacts());
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $this->show($tenantId, $file, $id);
    }

    /** The skipped rows as a CSV, each with its reason, to fix and bring in again. */
    public function skippedCsv(int $tenantId, SourceFile $file, int $id, bool $bills = false, ?SkippedRowWords $words = null): string
    {
        $job = $this->jobs($file)->find($tenantId, $id) ?? throw SourceImportRejectedException::notFound('Import');
        if ($job['options'] === []) {
            throw new SourceImportRejectedException('Check the import first', 409, ['code' => 'check_first']);
        }
        $summary = $job['status'] === 'imported' || $job['status'] === 'undone'
            ? $job['summary']
            : self::summary($this->plan($tenantId, $file, $job['rows'], $job['options'], $bills));
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('temp stream');
        }
        fwrite($stream, "\u{FEFF}");
        \Whity\Http\CsvCell::writeRow($stream, $words?->header($job['header']) ?? array_merge(['Row', 'Reason'], $job['header']));
        foreach (is_array($summary['skipped'] ?? null) ? $summary['skipped'] : [] as $skip) {
            $rowNumber = (int) $skip['row'];
            \Whity\Http\CsvCell::writeRow($stream, array_merge([(string) $rowNumber, $words?->reason($file->key(), $skip) ?? (string) $skip['reason']], $job['rows'][$rowNumber - 2] ?? []));
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $tenantId, SourceFile $file): array
    {
        $jobs = $this->jobs($file);
        $now = $jobs->now();

        return array_map(function (array $r) use ($now): array {
            $summary = json_decode((string) $r['summary_json'], true);

            return [
                'id' => (int) $r['id'],
                'file_name' => (string) $r['file_name'],
                'status' => (string) $r['status'],
                'summary' => is_array($summary) && isset($summary['create'])
                    ? ['create' => (int) $summary['create'], 'update' => (int) $summary['update'], 'skip' => (int) $summary['skip']]
                    : null,
                'created_by_profile_id' => $r['created_by_profile_id'] === null ? null : (int) $r['created_by_profile_id'],
                'imported_at' => $r['imported_at'],
                'undo_until' => $r['imported_at'] !== null && $r['status'] === 'imported' ? $this->undoUntil((string) $r['imported_at']) : null,
                'can_undo' => $r['status'] === 'imported' && $r['imported_at'] !== null && $this->undoable((string) $r['imported_at'], $now),
                'created_at' => (string) $r['created_at'],
            ];
        }, $jobs->recent($tenantId, 20));
    }

    // ── working it out ───────────────────────────────────────────────────

    /**
     * @param list<list<string>> $rows
     * @param array<string, mixed> $options
     * @return list<array{row: int, action: string, name: string, reason?: string, external_id: string, entity_id?: int, data?: array<string, mixed>, changes?: list<string>, archived?: array{contact: array<string, mixed>, result: string}, bring_back?: bool}>
     */
    private function plan(int $tenantId, SourceFile $file, array $rows, array $options, bool $bills): array
    {
        // Never one of the choices sent in: it says what this person may do.
        $options['bills'] = $bills;
        $writer = $this->writer($file);
        /** @var array<string, string> $mapping */
        $mapping = is_array($options['mapping'] ?? null) ? $options['mapping'] : [];
        $memory = [];
        $seenIds = [];
        $seenKeys = [];
        $plan = [];
        foreach ($rows as $i => $raw) {
            $rowNumber = $i + 2;
            $cells = [];
            foreach ($mapping as $index => $target) {
                $value = trim((string) ($raw[(int) $index] ?? ''));
                $had = $cells[$target] ?? '';
                // Odoo writes the street on two columns; both may go to the address.
                $cells[$target] = $had !== '' && $value !== '' ? $had . ', ' . $value : ($had !== '' ? $had : $value);
            }
            $first = '';
            foreach ($raw as $cell) {
                if (trim((string) $cell) !== '') {
                    $first = mb_strtolower(trim((string) $cell));
                    break;
                }
            }
            if (implode('', $cells) === '' || $first === 'total') {
                continue; // a blank line, a report's spacing or its total
            }
            $external = ($cells[$file->idTarget] ?? '') !== '' ? $cells[$file->idTarget] : ($cells[$file->fallbackIdTarget] ?? '');
            $external = mb_substr(mb_strtolower(trim($external)), 0, 160);
            $base = ['row' => $rowNumber, 'external_id' => $external];
            if ($external === '') {
                $plan[] = $base + ImportWhy::skip('no_id', [], self::recordWord($file)) + ['name' => ''];
                continue;
            }
            if (isset($seenIds[$external])) {
                $plan[] = $base + ImportWhy::skip('same_row', ['row' => $seenIds[$external]]) + ['name' => $external];
                continue;
            }
            $seenIds[$external] = $rowNumber;
            $linked = $this->links->find($tenantId, $file->source, $file->file, $external);
            if ($linked !== null && $writer->exists($tenantId, $linked)) {
                $plan[] = $base + ImportWhy::skip('brought_in') + ['name' => $external, 'entity_id' => $linked];
                continue;
            }
            $worked = $writer->plan($tenantId, $file, $cells, ['external_id' => $external] + $options, $memory);
            $key = $worked['key'] ?? null;
            unset($worked['key']);
            if ($worked['action'] !== 'skip' && $key !== null) {
                if (isset($seenKeys[$key])) {
                    $plan[] = $base + ImportWhy::skip('same_record', ['row' => $seenKeys[$key]], self::recordWord($file)) + ['name' => $worked['name']];
                    continue;
                }
                $seenKeys[$key] = $rowNumber;
            }
            $plan[] = $base + $worked;
        }

        return $plan;
    }

    /**
     * @param list<array<string, mixed>> $plan
     * @return array<string, mixed>
     */
    private static function summary(array $plan): array
    {
        $counts = ['create' => 0, 'update' => 0, 'skip' => 0];
        $rows = [];
        $skipped = [];
        foreach ($plan as $row) {
            $counts[$row['action']]++;
            if ($row['action'] === 'skip') {
                $skipped[] = ['row' => $row['row'], 'reason' => (string) ($row['reason'] ?? ''), 'why' => $row['why'] ?? null];
            }
            if (count($rows) < self::MAX_LISTED) {
                $rows[] = array_filter([
                    'row' => $row['row'],
                    'action' => $row['action'],
                    'name' => $row['name'],
                    'reason' => $row['reason'] ?? null,
                    'why' => $row['why'] ?? null,
                    'changes' => ($row['changes'] ?? []) !== [] ? $row['changes'] : null,
                ], static fn ($v): bool => $v !== null);
            }
        }

        $archived = ArchivedContacts::summary($plan);

        return $counts + ['rows' => $rows, 'skipped' => $skipped, 'fixes' => [], 'tags' => []] + ($archived === null ? [] : ['archived' => $archived]);
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function options(SourceFile $file, array $job, array $input): array
    {
        $mapping = $input['mapping'] ?? null;
        if (!is_array($mapping) || $mapping === []) {
            throw new SourceImportRejectedException('Match at least one column', 422, ['field' => 'mapping', 'code' => 'match_none']);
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
                throw new SourceImportRejectedException('Column ' . $index . ' is not in the file', 422, ['field' => 'mapping', 'code' => 'column_gone']);
            }
            if (!is_string($target) || !isset($file->targets[$target])) {
                throw new SourceImportRejectedException('Column ' . $index . ' goes to a field Whity doesn\'t know', 422, ['field' => 'mapping', 'code' => 'column_gone']);
            }
            if (isset($used[$target]) && $target !== 'address') {
                throw new SourceImportRejectedException('Two columns go to ' . $file->targets[$target]['en'] . '; choose one', 422, ['field' => 'mapping', 'code' => 'column_twice', 'to' => $target]);
            }
            $used[$target] = true;
            $clean[(string) (int) $index] = $target;
        }
        foreach ($file->required as $target) {
            if (!isset($used[$target])) {
                throw new SourceImportRejectedException('Choose the column with the ' . mb_strtolower($file->targets[$target]['en']), 422, ['field' => 'mapping', 'code' => 'column_needed', 'to' => $target]);
            }
        }

        $dates = $input['dates'] ?? ($file->defaults['dates'] ?? 'mdy');
        if (!in_array($dates, ['mdy', 'dmy'], true)) {
            throw new SourceImportRejectedException('dates is mdy or dmy', 422, ['field' => 'dates']);
        }
        $tax = $input['tax'] ?? ($file->defaults['tax'] ?? 'standard');
        if (!in_array($tax, ['standard', 'zero'], true)) {
            throw new SourceImportRejectedException('tax is standard or zero', 422, ['field' => 'tax']);
        }
        $country = $input['country_code'] ?? null;
        if ($country !== null && $country !== '') {
            $country = is_string($country) ? \Whity\Core\Contacts\PhoneNumber::countryCode($country) : null;
            if ($country === null) {
                throw new SourceImportRejectedException('country_code must look like +962', 422, ['field' => 'country_code', 'code' => 'country_code_wrong']);
            }
        } else {
            $country = null;
        }

        $bringBack = $input['bring_back'] ?? true;
        if (!is_bool($bringBack)) {
            throw new SourceImportRejectedException('bring_back is true or false', 422, ['field' => 'bring_back']);
        }

        return ['mapping' => $clean, 'dates' => $dates, 'tax' => $tax, 'country_code' => $country] + ($bringBack ? [] : ['bring_back' => false]);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function toApi(SourceFile $file, array $job): array
    {
        /** @var list<string> $header */
        $header = $job['header'];
        /** @var list<list<string>> $sample */
        $sample = array_slice($job['rows'], 0, 200);
        $targets = [];
        foreach ($file->targets as $key => $target) {
            $targets[] = ['key' => $key, 'label' => $target['en']];
        }
        $summary = $job['summary'];
        unset($summary['skipped']);

        return [
            'id' => $job['id'],
            'file_name' => $job['file_name'],
            'status' => $job['status'],
            'row_count' => count($job['rows']),
            'columns' => $job['status'] === 'undone' ? [] : ColumnMatcher::suggest($header, $sample, $file->headings(), false),
            'targets' => $targets,
            'options' => $job['options'] === [] ? null : $job['options'],
            'summary' => $summary === [] ? null : $summary,
            'imported_at' => $job['imported_at'],
            'undone_at' => $job['undone_at'],
            'undo_until' => $job['imported_at'] !== null && $job['status'] === 'imported' ? $this->undoUntil($job['imported_at']) : null,
            'can_undo' => $job['status'] === 'imported' && $job['imported_at'] !== null && $this->undoable($job['imported_at'], $this->jobs($file)->now()),
            'created_at' => $job['created_at'],
        ];
    }

    private function jobs(SourceFile $file): ImportJobRepository
    {
        return new ImportJobRepository($this->db, $file->key());
    }

    private function writer(SourceFile $file): SourceWriter
    {
        return $this->writers[$file->record] ?? throw new \LogicException('No writer for ' . $file->record . ' records');
    }

    private static function recordWord(SourceFile $file): string
    {
        return ['contact' => 'contact', 'deal' => 'deal', 'item' => 'item', 'account' => 'account', 'invoice' => 'invoice'][$file->record];
    }

    private function undoable(string $importedAt, int $now): bool
    {
        $at = strtotime($importedAt);

        return $at !== false && $now - $at <= self::UNDO_SECONDS;
    }

    private function undoUntil(string $importedAt): ?string
    {
        $at = strtotime($importedAt);

        return $at === false ? null : gmdate('Y-m-d\TH:i:s\Z', $at + self::UNDO_SECONDS);
    }
}
