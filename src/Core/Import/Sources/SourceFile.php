<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources;

use Whity\Core\Import\ImportKind;
use Whity\Core\Import\ImportOption;

/**
 * One export of another tool that "Bring in from…" knows (WHIT-1585): HubSpot's
 * contacts, Odoo's products, QuickBooks' open invoices. It names the export's
 * columns as that tool writes them, so a file straight from the tool is
 * matched without anyone choosing a column, and says which record each row
 * becomes ({@see $record}).
 *
 * {@see $idTarget} is the column that names a row in the tool (HubSpot's
 * Record ID, Odoo's ID, a QuickBooks name or number). Bringing a file in
 * again finds each row by it, so nothing is made twice; a file without that
 * column falls back to {@see $fallbackIdTarget}.
 *
 * It is an {@see ImportKind} on the shared import screen, in the area
 * `from.{source}`, with the same endpoints as every kind.
 */
final class SourceFile
{
    public const SOURCES = ['hubspot', 'odoo', 'quickbooks'];
    public const RECORDS = ['contact', 'deal', 'item', 'account', 'invoice'];

    /**
     * @param array{en: string, ar: string} $label
     * @param array{en: string, ar: string} $description
     * @param array<string, array{en: string, ar: string, names: list<string>}> $targets key => name, and the headings the tool writes
     * @param list<string> $required
     * @param list<string> $permissions
     * @param array<string, string|null> $defaults the choices' defaults for this export (`dates`, `default_kind`, `tax`)
     * @param array{title: array{en: string, ar: string}, create: array{en: string, ar: string}, run: array{en: string, ar: string}} $words
     * @param array{href: string, label: array{en: string, ar: string}} $back
     */
    public function __construct(
        public readonly string $source,
        public readonly string $file,
        public readonly string $record,
        public readonly array $label,
        public readonly array $description,
        public readonly array $targets,
        public readonly array $required,
        public readonly string $idTarget,
        public readonly string $fallbackIdTarget,
        public readonly array $permissions,
        public readonly array $defaults,
        public readonly array $words,
        public readonly array $back,
    ) {
        if (!in_array($source, self::SOURCES, true) || preg_match('/^[a-z][a-z_]*$/', $file) !== 1 || !in_array($record, self::RECORDS, true)) {
            throw new \LogicException('A source file is one of ' . implode(', ', self::SOURCES) . ' with a lower-case file and a known record');
        }
        foreach ([...$required, $idTarget, $fallbackIdTarget] as $target) {
            if (!isset($targets[$target])) {
                throw new \LogicException('Source file ' . $this->key() . ' names ' . $target . ', which is not one of its targets');
            }
        }
    }

    /** `from.hubspot.contacts`: the import kind, and `import_jobs.kind`. */
    public function key(): string
    {
        return 'from.' . $this->source . '.' . $this->file;
    }

    public function area(): string
    {
        return 'from.' . $this->source;
    }

    public function path(): string
    {
        return '/api/v1/imports/from/' . $this->source . '/' . $this->file;
    }

    /** @return array<string, list<string>> target => the headings it is matched by, its own name first */
    public function headings(): array
    {
        $out = [];
        foreach ($this->targets as $key => $target) {
            $out[$key] = array_values(array_unique([...$target['names'], $target['en'], $target['ar']]));
        }

        return $out;
    }

    public function toKind(): ImportKind
    {
        $targets = [];
        foreach ($this->targets as $key => $target) {
            $targets[$key] = ['en' => $target['en'], 'ar' => $target['ar']];
        }

        return new ImportKind(
            key: $this->key(),
            label: $this->label,
            description: $this->description,
            permissions: $this->permissions,
            path: $this->path(),
            area: $this->area(),
            back: $this->back,
            targets: $targets,
            required: $this->required,
            options: $this->options(),
            words: [
                'title' => $this->words['title'],
                'create' => $this->words['create'],
                'update' => ['en' => 'Already in Whity, linked', 'ar' => 'موجودة في Whity، رُبطت'],
                'run' => $this->words['run'],
            ],
            targetHints: [
                $this->idTarget => [
                    'en' => 'Whity remembers this for every row, so bringing the same file in again never makes anything twice.',
                    'ar' => 'يتذكر Whity هذا لكل صف، فإدخال الملف نفسه مرة أخرى لا يكرر شيئًا.',
                ],
            ],
        );
    }

    /** @return list<ImportOption> */
    private function options(): array
    {
        $options = [];
        if ($this->hasDates()) {
            $options[] = new ImportOption(
                key: 'dates',
                type: 'select',
                label: ['en' => 'Dates with slashes are written', 'ar' => 'التواريخ التي فيها شرطات مائلة مكتوبة'],
                hint: ['en' => 'Dates such as 2026-12-31 are always read right.', 'ar' => 'التواريخ مثل 2026-12-31 تُقرأ صحيحة دائمًا.'],
                choices: [
                    ['value' => 'mdy', 'label' => ['en' => 'Month first (12/31/2026)', 'ar' => 'الشهر أولًا (12/31/2026)']],
                    ['value' => 'dmy', 'label' => ['en' => 'Day first (31/12/2026)', 'ar' => 'اليوم أولًا (31/12/2026)']],
                ],
                default: $this->defaults['dates'] ?? 'mdy',
            );
        }
        if ($this->record === 'contact') {
            $options[] = new ImportOption(
                key: 'country_code',
                type: 'text',
                label: ['en' => 'Country code for local numbers', 'ar' => 'رمز الدولة للأرقام المحلية'],
                placeholder: '+962',
            );
        }
        if ($this->record === 'invoice') {
            $options[] = new ImportOption(
                key: 'tax',
                type: 'select',
                label: ['en' => 'The amounts', 'ar' => 'المبالغ'],
                hint: [
                    'en' => 'Invoices come in as drafts with one line for what is still owed. Look at them before you issue them.',
                    'ar' => 'تصل الفواتير مسودات بسطر واحد لما بقي مستحقًا. راجعها قبل إصدارها.',
                ],
                choices: [
                    ['value' => 'standard', 'label' => ['en' => 'Include tax at the standard rate', 'ar' => 'تشمل الضريبة بالنسبة العادية']],
                    ['value' => 'zero', 'label' => ['en' => 'Have no tax in them', 'ar' => 'لا تشمل ضريبة']],
                ],
                default: $this->defaults['tax'] ?? 'standard',
            );
        }

        return $options;
    }

    private function hasDates(): bool
    {
        foreach (['issue_date', 'due_date', 'close_date'] as $target) {
            if (isset($this->targets[$target])) {
                return true;
            }
        }

        return false;
    }
}
