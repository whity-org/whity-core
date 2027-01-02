<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Chat;

/**
 * The question a person reads in an AI app's chat (WHIT-2352): which app, which
 * workspace, what it would do and every value, in one plain paragraph.
 *
 * Nothing is left out or cut. What can't be said in full, or not to the app, is not
 * asked here at all: {@see self::of()} answers null and the change waits in Whity.
 */
final class ChatQuestionText
{
    /** Apps show at most 4,000 characters. */
    private const MOST = 3500;

    /** What core's own everyday operations take. A plugin names its fields in its preview. */
    private const ARABIC = [
        'name' => 'الاسم', 'title' => 'العنوان', 'description' => 'الوصف', 'notes' => 'ملاحظات', 'email' => 'البريد الإلكتروني', 'mobile' => 'الجوال', 'phone' => 'الهاتف',
        'address' => 'العنوان البريدي', 'website' => 'الموقع الإلكتروني', 'contact_person' => 'الشخص المسؤول', 'tax_number' => 'الرقم الضريبي', 'job_title' => 'المسمى الوظيفي',
        'is_customer' => 'عميل', 'is_supplier' => 'مورّد', 'kind' => 'النوع', 'tags' => 'الوسوم', 'fields' => 'الحقول', 'key' => 'الرمز', 'display_name' => 'الاسم الظاهر',
        'to' => 'إلى', 'subject' => 'الموضوع', 'body' => 'النص', 'channel' => 'القناة', 'label' => 'التسمية', 'options' => 'الخيارات', 'record_type' => 'نوع السجل',
        'required' => 'مطلوب', 'form_key' => 'رمز النموذج', 'submit_label' => 'نص زر الإرسال',
    ];

    /**
     * @param array{en: string, ar: ?string}       $operation its name for people
     * @param string|null                          $record    what it is about, by name
     * @param list<mixed>|null                     $preview   rows `{label|field, before?, after}`; null when it has none
     * @param array<string, mixed>                 $arguments shown when there is no preview
     */
    public static function of(string $language, string $app, ?string $workspace, array $operation, ?string $record, ?array $preview, array $arguments): ?string
    {
        $arabic = $language === 'ar';
        $rows   = [];
        if ($preview !== null) {
            foreach ($preview as $row) {
                if (!is_array($row) || (($row['peopleOnly'] ?? false) !== false) || !array_key_exists('after', $row)) {
                    return null;
                }
                $label = self::plain((string) ($row['label'] ?? $row['field'] ?? ''));
                $after = self::value($row['after'], $arabic);
                if ($label === '' || $label === '…' || preg_match('/… \(\+\d+\)/u', $after) === 1) {
                    return null;
                }
                $before = $row['before'] ?? null;
                $rows[] = self::label($label, $arabic) . ': ' . ($before !== null && $before !== '' ? self::value($before, $arabic) . ($arabic ? ' ← ' : ' → ') : '') . $after;
            }
        } else {
            foreach ($arguments as $name => $value) {
                if ($name === 'id' && $record !== null) {
                    continue;
                }
                // A count in the smallest unit reads as a hundred times too much.
                if (preg_match('/_(minor|bp)$/', (string) $name) === 1) {
                    return null;
                }
                $rows[] = self::label((string) $name, $arabic) . ': ' . self::value($value, $arabic);
            }
        }

        $does = self::plain($arabic && ($operation['ar'] ?? '') !== '' ? (string) $operation['ar'] : $operation['en']);
        if ($does === '') {
            return null;
        }
        $does  = rtrim($does, '.');
        $app   = self::quoted($app);
        $where = $workspace !== null && trim($workspace) !== '' ? self::quoted($workspace) : null;
        $start = $arabic
            ? "يطلب التطبيق {$app} هذا التغيير في Whity" . ($where !== null ? "، في مساحة العمل {$where}" : '') . ": {$does}"
            : "The app {$app} asks to make this change in Whity" . ($where !== null ? ", in the workspace {$where}" : '') . ": {$does}";
        $text  = $start . ($record !== null ? ' ' . self::quoted($record) : '') . '. '
            . ($rows !== [] ? implode($arabic ? '؛ ' : '; ', $rows) . '. ' : '')
            . ($arabic ? 'وافق فقط إن كنت تريد ذلك.' : 'Say yes only if you want this.');

        return mb_strlen($text) > self::MOST ? null : $text;
    }

    private static function label(string $name, bool $arabic): string
    {
        if ($arabic && isset(self::ARABIC[$name])) {
            return self::ARABIC[$name];
        }
        $words = mb_strtolower(trim((string) preg_replace(['/(?<=[a-z])(?=[A-Z])/', '/[_-]+/'], ' ', $name)));

        return str_contains($name, ' ') ? self::plain($name) : mb_strtoupper(mb_substr($words, 0, 1)) . mb_substr($words, 1);
    }

    private static function value(mixed $value, bool $arabic): string
    {
        if (is_string($value)) {
            $decoded = str_starts_with(ltrim($value), '{') ? json_decode($value, true) : null;
            if (!is_array($decoded) || !self::isOneTextInLanguages($decoded)) {
                return trim($value) === '' ? ($arabic ? 'فارغ' : 'empty') : self::quoted($value);
            }
            $value = $decoded;
        }

        return match (true) {
            $value === null, $value === [] => $arabic ? 'فارغ' : 'empty',
            is_bool($value)                => $value ? ($arabic ? 'نعم' : 'yes') : ($arabic ? 'لا' : 'no'),
            is_int($value), is_float($value) => (string) $value,
            is_array($value) && self::isOneTextInLanguages($value) => implode(' / ', array_map(self::quoted(...), array_values($value))),
            is_array($value) && array_is_list($value) && array_filter($value, static fn (mixed $v): bool => !is_scalar($v)) === [] => implode($arabic ? '، ' : ', ', array_map(static fn (mixed $v): string => self::value($v, $arabic), $value)),
            default => self::quoted((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        };
    }

    /** @param array<array-key, mixed> $value */
    private static function isOneTextInLanguages(array $value): bool
    {
        return $value !== [] && array_diff(array_keys($value), ['en', 'ar']) === [] && array_filter($value, static fn (mixed $v): bool => !is_string($v)) === [];
    }

    /** In quotes of its own, which the text inside can't close: whatever it says, it reads as a value. */
    private static function quoted(string $text): string
    {
        return '“' . str_replace(['“', '”'], '"', self::plain($text)) . '”';
    }

    /** One line, without characters that are not seen or turn the text around. */
    private static function plain(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        return trim((string) preg_replace(['/[\s\p{Z}]+/u', '/[\p{Cc}\p{Cf}]+/u'], [' ', ''], $text));
    }
}
