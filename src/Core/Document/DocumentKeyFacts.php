<?php

declare(strict_types=1);

namespace Whity\Core\Document;

use Whity\Core\Document\Fields\DocumentFieldRegistry;
use Whity\Core\Document\Print\WhityDocumentPrinter;
use Whity\Core\Money\Currency;

/**
 * What matters in a document at a glance: its amount, then two or three of its
 * main fields (WHIT-1807), so somebody asked to approve it knows what they
 * agree to without opening the whole of it.
 *
 * ONLY WHAT THE DOCUMENT PRINTS. The values kept with a document are all of its
 * record's fields, read with the issuer's permissions, and some of them may not
 * be for the person asking. So a field counts only when the template version the
 * document was made from has it on the page, which everybody who may open the
 * document can already read there. The caller checks that they may.
 */
final class DocumentKeyFacts
{
    private const MOST_AMOUNTS = 3;
    private const MOST_FACTS = 3;
    /** Longer than this is a text to read in the document, not a fact. */
    private const LONGEST = 160;

    /** The last part of the path of the one amount that sums a document up, the best first. */
    private const TOTALS = ['total', 'grand_total', 'total_amount', 'amount_total', 'order_total', 'amount'];

    /** What tells people most, the best first. Anything else follows in the order it is printed. */
    private const TELLING = ['customer', 'supplier', 'vendor', 'payee', 'paid_to', 'to', 'for', 'reason', 'purpose', 'description', 'item', 'quantity', 'needed_by', 'due_date', 'valid_until'];

    /** The document's own bookkeeping, which says nothing about what is being agreed to. */
    private const PLAIN = ['kind', 'number', 'currency', 'title', 'reference', 'version', 'content_hash', 'sent_by', 'sent_on', 'issued_by', 'issued_on', 'seller', 'seller_tax_number', 'einvoice_ref', 'einvoice_uuid', 'einvoice_qr'];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed>|null $version  The `document_source_versions` row it was made from.
     * @param array<string, mixed>      $document The `documents` row, with variable_data.
     * @return array{amounts: list<array{label: string, value: string}>, facts: list<array{label: string, value: string}>}
     */
    public static function of(?array $version, array $document, DocumentFieldRegistry $fields, int $tenantId, string $language): array
    {
        $rows = is_array($document['variable_data'] ?? null) ? $document['variable_data'] : [];
        // A batch of labels has a row each, and no one row speaks for the document.
        $values = count($rows) === 1 && is_array($rows[0] ?? null) ? $rows[0] : [];
        if ($version === null || $values === []) {
            return ['amounts' => [], 'facts' => []];
        }

        $recordType = isset($document['record_type']) ? (string) $document['record_type'] : null;
        $labels = self::labels($fields, $tenantId, $recordType, $version['own_fields'] ?? null);

        $printed = [];
        foreach (WhityDocumentPrinter::fieldRefs($version['blocks'] ?? []) as $ref) {
            $printed[(string) $ref['path']] = true;
        }

        $amounts = $facts = [];
        foreach (array_keys($printed) as $path) {
            $path = (string) $path;
            $value = is_scalar($values[$path] ?? null) ? trim((string) $values[$path]) : '';
            if ($value === '' || !isset($labels[$path]) || mb_strlen($value) > self::LONGEST || str_contains($path, '_words_')) {
                continue;
            }
            $name = self::name($path);
            $base = (string) preg_replace('/_(en|ar)$/', '', $path);
            if ($base !== $path || isset($printed[$path . '_ar']) || isset($printed[$path . '_en'])) {
                // The same thing in two languages: only the reader's.
                $theirs = array_values(array_filter(
                    $language === 'ar' ? [$base . '_ar', $base, $base . '_en'] : [$base . '_en', $base, $base . '_ar'],
                    static fn (string $one): bool => isset($printed[$one], $labels[$one]) && is_scalar($values[$one] ?? null) && trim((string) $values[$one]) !== '',
                ))[0] ?? $path;
                if ($theirs !== $path) {
                    continue;
                }
            }
            $fact = ['label' => $labels[$base] ?? $labels[$path], 'value' => $value];
            if (self::isMoney($value) || (in_array($name, self::TOTALS, true) && preg_match('/^[−-]?[\d,]+(\.\d+)?$/u', $value) === 1)) {
                $amounts[$path] = $fact;
            } elseif (!in_array($name, self::PLAIN, true)) {
                $facts[$path] = $fact;
            }
        }

        return ['amounts' => self::theAmounts($amounts), 'facts' => self::theFacts($facts)];
    }

    /**
     * The total alone where the document has one. Without one, the amounts as
     * they are printed, each under its own label, rather than a guess at which counts.
     *
     * @param array<string, array{label: string, value: string}> $amounts
     * @return list<array{label: string, value: string}>
     */
    private static function theAmounts(array $amounts): array
    {
        foreach (self::TOTALS as $total) {
            foreach ($amounts as $path => $amount) {
                if (self::name($path) === $total) {
                    return [$amount];
                }
            }
        }

        return array_slice(array_values($amounts), 0, self::MOST_AMOUNTS);
    }

    /**
     * @param array<string, array{label: string, value: string}> $facts
     * @return list<array{label: string, value: string}>
     */
    private static function theFacts(array $facts): array
    {
        $rank = static function (string $path): int {
            $at = array_search(self::name($path), self::TELLING, true);

            return $at === false ? count(self::TELLING) : (int) $at;
        };
        // PHP's sort is stable, so the rest keeps the order of the page.
        uksort($facts, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));

        return array_slice(array_values($facts), 0, self::MOST_FACTS);
    }

    /** The last part of a path without its language: `invoice.due_date_ar` is `due_date`. */
    private static function name(string $path): string
    {
        $dot = strrpos($path, '.');

        return (string) preg_replace('/_(en|ar)$/', '', $dot === false ? $path : substr($path, $dot + 1));
    }

    /** Whether it is written as {@see Currency::display()} or {@see Currency::format()} writes an amount. */
    private static function isMoney(string $value): bool
    {
        $number = '\d{1,3}(?:,?\d{3})*(?:\.(\d+))?';
        if (preg_match('/^[−-]?\p{Sc}' . $number . '$/u', $value) === 1) {
            return true;
        }
        foreach (['/^[−-]?(?<code>[A-Z]{3}) ' . $number . '$/u', '/^[−-]?' . $number . ' (?<code>[A-Z]{3})$/u'] as $shape) {
            if (preg_match($shape, $value, $m) === 1) {
                // The decimals of that currency, so "REF 2026" is not taken for money.
                $decimals = preg_match('/\.(\d+)/', $value, $d) === 1 ? strlen($d[1]) : 0;

                return $decimals === Currency::exponentFor($m['code']) && ($decimals > 0 || Currency::isExplicitlyKnown($m['code']));
            }
        }

        return false;
    }

    /**
     * What each field is called, in the reader's language: the record's own and
     * the template's own. Company, Today and the like are on every document, so
     * they are left out.
     *
     * @return array<string, string>
     */
    private static function labels(DocumentFieldRegistry $fields, int $tenantId, ?string $recordType, mixed $own): array
    {
        $shared = $fields->paths($tenantId, null);
        $labels = [];
        foreach ($recordType !== null ? $fields->groups($tenantId, $recordType) : [] as $group) {
            foreach ($group['items'] as $item) {
                if (!isset($shared[$item['path']])) {
                    $labels[$item['path']] = $item['label'];
                }
            }
        }
        foreach (is_array($own) ? $own : [] as $field) {
            if (is_array($field) && is_string($field['key'] ?? null)) {
                $label = is_string($field['label'] ?? null) ? trim($field['label']) : '';
                $labels['template.' . $field['key']] = $label !== '' ? $label : $field['key'];
            }
        }

        return $labels;
    }
}
