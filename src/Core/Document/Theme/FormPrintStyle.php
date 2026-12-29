<?php

declare(strict_types=1);

namespace Whity\Core\Document\Theme;

use Whity\Core\Form\Print\PaperTemplate;

/**
 * How form responses print (design 3.4, FP.2-FP.10; `FormPrintoutStyle` in
 * `docs/design/handoff/editor/whity-document.ts`): the `form` key of a
 * document theme.
 *
 * Every key is optional and a missing one takes the standard layout (FP.3).
 * A workspace without the `documents.form_printouts` entitlement (a free
 * plan) always prints the standard layout, whatever its theme says: the
 * stored options are kept, so they come back with a paid plan, and the gate
 * is applied each time a printout is MADE ({@see resolve()}). A printout
 * already made is a stored PDF and never changes (FP.2).
 *
 * The client's marks (ISO, accreditation; FP.10) are part of the standard
 * footer, so they print on every plan.
 *
 * WHIT-1708: with the `paper` questions, the `official` header, the boxed title
 * and office box, serif type and the document control footer, a printout
 * follows the organisation's own paper form.
 *
 * Pure and stateless.
 */
final class FormPrintStyle
{
    /** @var array<string, list<string>> The enum options, the standard first. */
    public const OPTIONS = [
        'header'        => ['letterhead', 'centred', 'bilingual', 'official'],
        'officeDetails' => ['decisionLine', 'strip', 'box'],
        'decision'      => ['topAndEnd', 'top', 'end'],
        // A number, B the Whity mark, C eyebrow, D rail, E tab, F plane (FP.4).
        'sectionStyle'  => ['mark', 'number', 'eyebrow', 'rail', 'tab', 'plane', 'capitals'],
        'questions'     => ['stacked', 'twoColumns', 'paper'],
        'longAnswers'   => ['countAndContinued', 'plain'],
        'choices'       => ['allOptions', 'chosenOnly'],
        'yesNo'         => ['word', 'threeColumns'],
        'empty'         => ['collapseAndMark', 'hide', 'printAll'],
        'signatures'    => ['confirmedAndDrawn', 'confirmedOnly', 'withPaperLines'],
        'approvals'     => ['list', 'cards'],
        'titleStyle'    => ['plain', 'boxed'],
        'font'          => ['sans', 'serif'],
        'answerStyle'   => ['plain', 'italic'],
        'pageNumbers'   => ['pageOf', 'short'],
    ];

    /** Colours a paper form sets for itself: its answers, and its label cells. */
    public const COLOURS = ['answerColor', 'fillColor'];

    /** Words the official header prints, as {en, ar}. */
    public const TEXTS = ['department'];

    /**
     * What belongs to one controlled document and never to the next one, so it
     * is set for each (`form.prints`) and nothing carries over: the committee
     * and the name of its approval number, the document control lines, whether
     * the "approved document" stamp prints, and the paper form's own layout.
     */
    public const PRINT_TEXTS = ['committee', 'approvalLabel'];
    public const MAX_PRINTS = 100;
    /** A form by its key, the approval certificate, or an editor template by its id. */
    private const PRINT_KEY = '/^(?:form:[a-zA-Z0-9_\-]{1,128}|certificate|template:[1-9][0-9]{0,18})$/';

    /** One image each: the approved document stamp, and a logo other than the workspace's. */
    public const IMAGES = ['stamp', 'logo'];

    /** Document control lines in the footer: the form's code, its reference and its date. */
    public const MAX_CONTROL_LINES = 3;
    public const MAX_CONTROL_LENGTH = 80;
    public const MAX_TEXT_LENGTH = 160;

    public const FOOTER_KEYS = ['reference', 'marks', 'qrEveryPage'];

    /** The standard footer: everything on but the QR on every page (FP.10). */
    public const STANDARD_FOOTER = ['reference' => true, 'pageCount' => true, 'marks' => true, 'qrEveryPage' => false];

    public const MAX_MARKS = 3;
    private const MAX_ALT = 80;

    /**
     * A mark is stored in the theme as an embedded image: a theme is data the
     * render service prints without fetching anything, and three small marks
     * are a few tens of kilobytes.
     */
    private const IMAGE_SRC = '#^data:image/(png|jpeg|webp);base64,[A-Za-z0-9+/]+={0,2}$#';
    public const MAX_MARK_BYTES = 300 * 1024;

    /**
     * What is wrong with a `form` value, keyed by the token's path; empty when
     * it is valid.
     *
     * @return array<string, string>
     */
    public static function errors(mixed $value): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return ['form' => 'form must be an object.'];
        }
        $errors = [];
        foreach ($value as $key => $item) {
            $key = (string) $key;
            if (isset(self::OPTIONS[$key])) {
                if (!in_array($item, self::OPTIONS[$key], true)) {
                    $errors["form.{$key}"] = "form.{$key} must be one of " . implode(', ', self::OPTIONS[$key]) . '.';
                }
                continue;
            }
            if ($key === 'footer') {
                if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                    $errors['form.footer'] = 'form.footer must be an object.';
                    continue;
                }
                foreach ($item as $part => $on) {
                    // Page x of y is always printed, so it may be sent but only as true.
                    if ((string) $part === 'pageCount' && $on === true) {
                        continue;
                    }
                    if (!in_array((string) $part, self::FOOTER_KEYS, true) || !is_bool($on)) {
                        $errors["form.footer.{$part}"] = 'form.footer may set ' . implode(', ', self::FOOTER_KEYS) . ' to true or false.';
                    }
                }
                continue;
            }
            if ($key === 'marks') {
                $reason = self::marksError($item);
                if ($reason !== null) {
                    $errors['form.marks'] = $reason;
                }
                continue;
            }
            if (in_array($key, self::COLOURS, true)) {
                if (!is_string($item) || preg_match('/^#[0-9A-Fa-f]{6}$/', $item) !== 1) {
                    $errors["form.{$key}"] = "form.{$key} must be a colour such as #0070C0.";
                }
                continue;
            }
            if (in_array($key, self::TEXTS, true)) {
                if (!self::isText($item)) {
                    $errors["form.{$key}"] = "form.{$key} must be { en, ar } text of at most " . self::MAX_TEXT_LENGTH . ' characters each.';
                }
                continue;
            }
            if ($key === 'prints') {
                $errors += self::printsErrors($item);
                continue;
            }
            if (in_array($key, self::IMAGES, true)) {
                // Null takes the image away again.
                $reason = $item === null ? null : self::marksError([$item]);
                if ($reason !== null) {
                    $errors["form.{$key}"] = str_replace(['Each mark must be', 'Each mark is'], ["form.{$key} must be", "form.{$key} is"], $reason);
                }
                continue;
            }
            $errors["form.{$key}"] = "form.{$key} is not a form printout option.";
        }

        return $errors;
    }

    /**
     * Every option resolved, with the plan gate applied: without
     * `$customAllowed` the standard layout, keeping only the client's marks.
     *
     * @param array<string, mixed>|null $form  the theme's `form` tokens
     * @param string|null               $print what is printed, as a key of
     *        `form.prints`; its committee, control lines and stamp apply to it
     *        alone, and a print the theme says nothing about has none of them
     * @return array<string, mixed>
     */
    public static function resolve(?array $form, bool $customAllowed, ?string $print = null): array
    {
        $form = is_array($form) && self::errors($form) === [] ? $form : [];
        $resolved = [];
        foreach (self::OPTIONS as $key => $values) {
            $resolved[$key] = $customAllowed && isset($form[$key]) ? (string) $form[$key] : $values[0];
        }
        $footer = self::STANDARD_FOOTER;
        if ($customAllowed && is_array($form['footer'] ?? null)) {
            foreach (self::FOOTER_KEYS as $part) {
                if (is_bool($form['footer'][$part] ?? null)) {
                    $footer[$part] = $form['footer'][$part];
                }
            }
        }
        $resolved['footer'] = $footer;
        $marks = [];
        foreach (is_array($form['marks'] ?? null) ? $form['marks'] : [] as $mark) {
            $marks[] = ['src' => (string) $mark['src'], 'alt' => trim((string) ($mark['alt'] ?? ''))];
        }
        $resolved['marks'] = $marks;
        $custom = $customAllowed ? $form : [];
        foreach (self::COLOURS as $key) {
            $resolved[$key] = isset($custom[$key]) ? (string) $custom[$key] : null;
        }
        foreach (self::TEXTS as $key) {
            $resolved[$key] = self::filled($custom[$key] ?? null);
        }
        foreach (self::IMAGES as $key) {
            $resolved[$key] = is_array($custom[$key] ?? null) ? ['src' => (string) $custom[$key]['src'], 'alt' => trim((string) ($custom[$key]['alt'] ?? ''))] : null;
        }
        /** @var array<string, mixed> $own */
        $own = $print !== null && is_array($custom['prints'][$print] ?? null) ? $custom['prints'][$print] : [];
        foreach (self::PRINT_TEXTS as $key) {
            $resolved[$key] = self::filled($own[$key] ?? null);
        }
        $resolved['control'] = array_values(self::filled($own['control'] ?? null));
        if (($own['stamp'] ?? false) !== true) {
            $resolved['stamp'] = null;
        }
        // WHIT-2158: the paper form itself, cell by cell ({@see PaperTemplate}).
        $resolved['layout'] = is_array($own['layout'] ?? null) ? $own['layout'] : null;
        $resolved['custom'] = $custom !== [];

        return $resolved;
    }

    /**
     * The options with their English and Arabic labels, for the Form printouts
     * tab (`TplFormPrintStyle`) and for agents.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $labels = [
            'header' => ['Header', 'الترويسة', [
                'letterhead' => ['Letterhead and title', 'الترويسة والعنوان'],
                'centred' => ['Centred', 'في الوسط'],
                'bilingual' => ['English and Arabic', 'بالعربية والإنجليزية'],
                'official' => ['Official form, on every page', 'نموذج رسمي، في كل صفحة'],
            ]],
            'officeDetails' => ['Office details', 'بيانات المكتب', [
                'decisionLine' => ['In the decision line', 'في سطر القرار'],
                'strip' => ['A separate strip', 'شريط منفصل'],
                'box' => ['"Office use only" box', 'مربع «لاستخدام المكتب فقط»'],
            ]],
            'decision' => ['Decision', 'القرار', [
                'topAndEnd' => ['Top line and full block', 'سطر في الأعلى وكتلة كاملة'],
                'top' => ['Top only', 'في الأعلى فقط'],
                'end' => ['End only', 'في النهاية فقط'],
            ]],
            'sectionStyle' => ['Section headings', 'عناوين الأقسام', [
                'mark' => ['B · Whity mark', 'B · علامة Whity'],
                'number' => ['A · Number', 'A · رقم'],
                'eyebrow' => ['C · Eyebrow', 'C · سطر علوي'],
                'rail' => ['D · Rail', 'D · شريط تقدّم'],
                'tab' => ['E · Tab', 'E · لسان'],
                'plane' => ['F · Plane', 'F · مستوى'],
                'capitals' => ['Section 1: in capitals', 'القسم 1: بخط عريض'],
            ]],
            'questions' => ['Questions', 'الأسئلة', [
                'stacked' => ['Stacked', 'متتالية'],
                'twoColumns' => ['Two columns', 'عمودان'],
                'paper' => ['Paper form, in a grid', 'نموذج ورقي بجدول'],
            ]],
            'longAnswers' => ['Long answers', 'الإجابات الطويلة', [
                'countAndContinued' => ['Word count and "continued"', 'عدد الكلمات و«تابع»'],
                'plain' => ['Plain', 'بلا إضافات'],
            ]],
            'choices' => ['Choices', 'الخيارات', [
                'allOptions' => ['All options, chosen ticked', 'كل الخيارات مع تعليم المختار'],
                'chosenOnly' => ['Chosen only', 'المختار فقط'],
            ]],
            'yesNo' => ['Yes / No / N/A', 'نعم / لا / لا ينطبق', [
                'word' => ['A word with a mark', 'كلمة مع علامة'],
                'threeColumns' => ['Three columns', 'ثلاثة أعمدة'],
            ]],
            'empty' => ['Empty and N/A', 'الفارغ وغير المنطبق', [
                'collapseAndMark' => ['Collapse N/A, mark empty', 'طيّ غير المنطبق وتعليم الفارغ'],
                'hide' => ['Hide them', 'إخفاؤها'],
                'printAll' => ['Print everything', 'طباعة كل شيء'],
            ]],
            'signatures' => ['Signatures', 'التواقيع', [
                'confirmedAndDrawn' => ['Confirmed and drawn', 'مؤكَّد ومرسوم'],
                'confirmedOnly' => ['Confirmed only', 'مؤكَّد فقط'],
                'withPaperLines' => ['Also a line to sign on paper', 'مع سطر للتوقيع على الورق'],
            ]],
            'approvals' => ['Approvals', 'الموافقات', [
                'list' => ['A list with decisions', 'قائمة بالقرارات'],
                'cards' => ['Signature cards', 'بطاقات توقيع'],
            ]],
            'titleStyle' => ['Title', 'العنوان', [
                'plain' => ['Plain', 'بلا إطار'],
                'boxed' => ['In a grey box', 'في مربع رمادي'],
            ]],
            'font' => ['Font', 'الخط', [
                'sans' => ['Noto Sans', 'Noto Sans'],
                'serif' => ['Serif, like Times New Roman', 'خط نسخي، مثل Times New Roman'],
            ]],
            'answerStyle' => ['Answer text', 'نص الإجابات', [
                'plain' => ['Upright', 'عادي'],
                'italic' => ['Italic', 'مائل'],
            ]],
            'pageNumbers' => ['Page numbers', 'أرقام الصفحات', [
                'pageOf' => ['Page 1 of 12', 'الصفحة 1 من 12'],
                'short' => ['1-12', '1-12'],
            ]],
        ];
        $options = [];
        foreach (self::OPTIONS as $key => $values) {
            [$label, $labelAr, $valueLabels] = $labels[$key];
            $options[] = [
                'key' => "form.{$key}", 'type' => 'enum', 'overridable' => false, 'standard' => $values[0],
                'label' => $label, 'labelAr' => $labelAr,
                'values' => array_map(static function (string $v) use ($valueLabels): array {
                    $names = (array) ($valueLabels[$v] ?? [$v, $v]);

                    return ['value' => $v, 'label' => (string) $names[0], 'labelAr' => (string) $names[1]];
                }, $values),
            ];
        }

        return [
            'entitlement' => 'documents.form_printouts',
            'options' => $options,
            'footer' => [
                ['key' => 'reference', 'label' => 'Reference number', 'labelAr' => 'الرقم المرجعي', 'standard' => true],
                ['key' => 'pageCount', 'label' => 'Page x of y', 'labelAr' => 'الصفحة x من y', 'standard' => true, 'fixed' => true],
                ['key' => 'marks', 'label' => 'Your marks (ISO, accreditation)', 'labelAr' => 'علاماتك (الأيزو، الاعتماد)', 'standard' => true],
                ['key' => 'qrEveryPage', 'label' => 'Small QR on every page', 'labelAr' => 'رمز QR صغير في كل صفحة', 'standard' => false],
            ],
            'marks' => ['max' => self::MAX_MARKS, 'heightMm' => 8],
            // WHIT-1708: what a paper form adds beside its choices.
            'colours' => [
                ['key' => 'answerColor', 'label' => 'Answer colour', 'labelAr' => 'لون الإجابات'],
                ['key' => 'fillColor', 'label' => 'Label cell colour', 'labelAr' => 'لون خلايا العناوين'],
            ],
            'texts' => [
                ['key' => 'department', 'label' => 'Department, under the logo', 'labelAr' => 'الدائرة، تحت الشعار'],
            ],
            // For each form or document: nothing here carries over to another.
            'prints' => [
                'max' => self::MAX_PRINTS,
                'texts' => [
                    ['key' => 'committee', 'label' => 'Committee, beside the office box', 'labelAr' => 'اللجنة، بجانب مربع المكتب'],
                    ['key' => 'approvalLabel', 'label' => 'Name of the approval number', 'labelAr' => 'اسم رقم الموافقة'],
                ],
                'control' => ['max' => self::MAX_CONTROL_LINES, 'maxLength' => self::MAX_CONTROL_LENGTH],
            ],
            'images' => [
                ['key' => 'stamp', 'label' => 'Stamp, at the other end of the footer', 'labelAr' => 'الختم، في الطرف الآخر من التذييل'],
                ['key' => 'logo', 'label' => 'Logo for printed forms', 'labelAr' => 'شعار النماذج المطبوعة'],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function printsErrors(mixed $prints): array
    {
        if (!is_array($prints) || ($prints !== [] && array_is_list($prints)) || count($prints) > self::MAX_PRINTS) {
            return ['form.prints' => 'form.prints must be an object of at most ' . self::MAX_PRINTS . ' forms and documents.'];
        }
        $errors = [];
        foreach ($prints as $print => $own) {
            $path = 'form.prints.' . $print;
            if (preg_match(self::PRINT_KEY, (string) $print) !== 1) {
                $errors[$path] = 'form.prints takes form:<form key>, certificate or template:<id>.';
                continue;
            }
            if (!is_array($own) || ($own !== [] && array_is_list($own)) || array_diff(array_keys($own), [...self::PRINT_TEXTS, 'control', 'stamp', 'layout']) !== []) {
                $errors[$path] = "{$path} may set committee, approvalLabel, control, stamp and layout.";
                continue;
            }
            foreach (self::PRINT_TEXTS as $key) {
                if (isset($own[$key]) && !self::isText($own[$key])) {
                    $errors["{$path}.{$key}"] = "{$path}.{$key} must be { en, ar } text of at most " . self::MAX_TEXT_LENGTH . ' characters each.';
                }
            }
            $control = $own['control'] ?? [];
            if (!is_array($control) || !array_is_list($control) || count($control) > self::MAX_CONTROL_LINES
                || array_filter($control, static fn (mixed $line): bool => !is_string($line) || mb_strlen($line) > self::MAX_CONTROL_LENGTH) !== []) {
                $errors["{$path}.control"] = "{$path}.control must list at most " . self::MAX_CONTROL_LINES . ' lines of at most ' . self::MAX_CONTROL_LENGTH . ' characters.';
            }
            if (isset($own['stamp']) && !is_bool($own['stamp'])) {
                $errors["{$path}.stamp"] = "{$path}.stamp must be true or false.";
            }
            $layout = isset($own['layout']) ? PaperTemplate::error($own['layout']) : null;
            if ($layout !== null) {
                $errors["{$path}.layout"] = "{$path}.layout {$layout}";
            }
        }

        return $errors;
    }

    /**
     * The words that say something, trimmed.
     *
     * @return array<array-key, string>
     */
    private static function filled(mixed $words): array
    {
        return array_filter(array_map(static fn (mixed $w): string => is_string($w) ? trim($w) : '', is_array($words) ? $words : []), static fn (string $w): bool => $w !== '');
    }

    /** `{en?, ar?}` text, each at most {@see self::MAX_TEXT_LENGTH} characters. */
    private static function isText(mixed $value): bool
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value)) || array_diff(array_keys($value), ['en', 'ar']) !== []) {
            return false;
        }

        return array_filter($value, static fn (mixed $t): bool => !is_string($t) || mb_strlen($t) > self::MAX_TEXT_LENGTH) === [];
    }

    private static function marksError(mixed $marks): ?string
    {
        if (!is_array($marks) || !array_is_list($marks) || count($marks) > self::MAX_MARKS) {
            return 'form.marks must list at most ' . self::MAX_MARKS . ' images.';
        }
        foreach ($marks as $mark) {
            if (!is_array($mark) || !is_string($mark['src'] ?? null) || strlen($mark['src']) > (int) ceil(self::MAX_MARK_BYTES * 4 / 3) + 40
                || preg_match(self::IMAGE_SRC, $mark['src']) !== 1) {
                return 'Each mark must be a PNG, JPEG or WebP image of at most 300 KB, embedded as a data: URI.';
            }
            $alt = $mark['alt'] ?? '';
            if (!is_string($alt) || mb_strlen($alt) > self::MAX_ALT || array_diff(array_keys($mark), ['src', 'alt']) !== []) {
                return 'Each mark is { src, alt } with alt text of at most ' . self::MAX_ALT . ' characters.';
            }
        }

        return null;
    }
}
