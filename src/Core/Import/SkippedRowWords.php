<?php

declare(strict_types=1);

namespace Whity\Core\Import;

use Whity\Core\i18n\ServerLabels;

/**
 * The file of skipped rows in the reader's language (#3480): the same words the
 * import screen has, found by the row's fixed code. English readers keep the
 * sentence the row already carries, and so does a row with no code.
 *
 * @i18n-keys admin
 *   import.file.row = Row
 *   import.file.reason = Reason
 */
final class SkippedRowWords
{
    /** @param \Closure(): string $product the installation's product name */
    public function __construct(
        private readonly ServerLabels $labels,
        private readonly ImportKinds $kinds,
        private readonly \Closure $product,
    ) {
    }

    /**
     * @param list<string> $header the headings of the file somebody brought
     * @return list<string>
     */
    public function header(array $header): array
    {
        return array_merge([
            $this->labels->label('admin', 'import.file.row', 'Row'),
            $this->labels->label('admin', 'import.file.reason', 'Reason'),
        ], $header);
    }

    /** @param array<string, mixed> $row a skipped row, as {@see ImportWhy::skip()} leaves it */
    public function reason(string $kind, array $row): string
    {
        $english = is_string($row['reason'] ?? null) ? $row['reason'] : '';
        $why = is_array($row['why'] ?? null) ? $row['why'] : [];
        $code = $why['code'] ?? null;
        $language = $this->labels->languageCode();
        if ($language === 'en' || !is_string($code) || !isset(ImportWhy::ROWS[$code])) {
            return $english;
        }

        $key = self::keyFor($code);
        $said = $this->labels->label('admin', $key, $english);
        if ($said === $english) {
            return $english;
        }
        $values = ['{product}' => ($this->product)()];
        foreach ($why as $name => $value) {
            if (is_string($value) || is_int($value)) {
                $values['{' . $name . '}'] = (string) $value;
            }
        }
        // A workspace's own field has a name in each language.
        if (is_string($why['name_' . $language] ?? null)) {
            $values['{name}'] = $why['name_' . $language];
        }
        if (is_string($why['field'] ?? null)) {
            $label = $this->kinds->get($kind)?->targets[$why['field']] ?? null;
            $values['{field}'] = $label[$language] ?? $label['en'] ?? $why['field'];
        } elseif ($code === 'option_long') {
            $values['{field}'] = (string) ($why['option'] ?? '');
        }

        return strtr($said, $values);
    }

    /** The screen's key for a code: `same_item` is `import.why.sameItem`. */
    public static function keyFor(string $code): string
    {
        return 'import.why.' . ($code === 'option_long' ? 'tooLong' : lcfirst(str_replace('_', '', ucwords($code, '_'))));
    }
}
