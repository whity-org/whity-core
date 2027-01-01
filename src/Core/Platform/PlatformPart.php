<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Sdk\Contribute\PlatformCategoryFieldsInterface;
use Whity\Sdk\Contribute\PlatformReportsInterface;
use Whity\Sdk\Contribute\PlatformRulesInterface;
use Whity\Sdk\Contribute\PlatformScreensInterface;
use Whity\Sdk\Contribute\PlatformSignupInterface;
use Whity\Sdk\Platform\PlatformField;
use Whity\Sdk\Platform\PlatformReport;
use Whity\Sdk\Platform\PlatformRule;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginNamespace;

/**
 * What one plugin adds to platforms (SDK 1.198, WHIT-1519, design section 45
 * §4.5). Read once, when the plugin loads; a part that breaks a rule is dropped
 * alone with a logged reason, and the rest are kept.
 */
final class PlatformPart
{
    private const REPORT_KINDS = ['text', 'number', 'money', 'percent', 'date'];

    /**
     * @param list<PlatformRule>            $rules
     * @param array<string, PlatformField>  $questions by `<plugin>.<key>`
     * @param array<string, PlatformField>  $fields    of a category, by `<plugin>.<key>`
     * @param array<string, PlatformReport> $reports   by `<plugin>.<key>`
     * @param list<string>                  $screens   ids of its own screens
     */
    private function __construct(
        public readonly string $plugin,
        public readonly array $rules,
        public readonly array $questions,
        public readonly array $fields,
        public readonly array $reports,
        public readonly array $screens,
    ) {
    }

    /**
     * Null when the plugin adds nothing.
     *
     * @param list<string>              $screenIds the plugin's own screens that were accepted
     * @param \Closure(string): void    $warn
     */
    public static function of(PluginInterface $plugin, array $screenIds, \Closure $warn): ?self
    {
        $slug = PluginNamespace::slug($plugin->getName());
        if ($slug === null) {
            return null;
        }
        $rules = [];
        foreach ($plugin instanceof PlatformRulesInterface ? self::read('getPlatformRules', $plugin->getPlatformRules(...), $warn) : [] as $rule) {
            $problem = match (true) {
                !$rule instanceof PlatformRule => 'it is not a PlatformRule',
                !str_starts_with($rule->key, $slug . '.') => "its key has to start with '{$slug}.'",
                isset($rules[$rule->key]) => 'its key is used twice',
                default => null,
            };
            if ($problem !== null) {
                $warn('getPlatformRules(): ' . ($rule instanceof PlatformRule ? $rule->key : 'a rule') . ' dropped: ' . $problem);
            } else {
                $rules[$rule->key] = $rule;
            }
        }
        $reports = [];
        foreach ($plugin instanceof PlatformReportsInterface ? self::read('getPlatformReports', $plugin->getPlatformReports(...), $warn) : [] as $report) {
            $problem = self::reportProblem($report);
            if ($problem !== null || !$report instanceof PlatformReport) {
                $warn('getPlatformReports(): a report was dropped: ' . $problem);
            } else {
                $reports[$slug . '.' . $report->key()] = $report;
            }
        }
        $screens = [];
        foreach ($plugin instanceof PlatformScreensInterface ? self::read('getPlatformScreens', $plugin->getPlatformScreens(...), $warn) : [] as $id) {
            if (is_string($id) && in_array($id, $screenIds, true)) {
                $screens[$id] = $id;
            } else {
                $warn('getPlatformScreens(): ' . (is_string($id) ? "'{$id}'" : 'an entry') . ' is none of the plugin\'s screens');
            }
        }
        $part = new self(
            $plugin->getName(),
            array_values($rules),
            $plugin instanceof PlatformSignupInterface ? self::named($slug, 'getPlatformSignupQuestions', $plugin->getPlatformSignupQuestions(...), PlatformSignupInterface::MAX_QUESTIONS, $warn) : [],
            $plugin instanceof PlatformCategoryFieldsInterface ? self::named($slug, 'getPlatformCategoryFields', $plugin->getPlatformCategoryFields(...), PlatformCategoryFieldsInterface::MAX_FIELDS, $warn) : [],
            $reports,
            array_values($screens),
        );

        return $part->rules === [] && $part->questions === [] && $part->fields === [] && $part->reports === [] && $part->screens === [] ? null : $part;
    }

    /**
     * What was given, checked against what is asked: each value under its
     * `<plugin>.<key>`, with nothing that wasn't asked.
     *
     * @param array<string, PlatformField> $fields
     * @return array<string, int|float|bool|string>
     */
    public static function answers(array $fields, mixed $given, string $in): array
    {
        if ($given !== null && !is_array($given)) {
            throw PlatformRejectedException::field($in, "{$in} is an object");
        }
        $out = [];
        foreach ($fields as $key => $field) {
            $value = $given[$key] ?? null;
            $value = is_string($value) ? trim($value) : $value;
            $problem = $field->problem($value);
            if ($problem !== null) {
                [$code, $values] = match (true) {
                    $value === null || $value === '' => ['answer_needed', []],
                    $field->type === PlatformField::NUMBER => ['number_wrong', []],
                    !is_string($value) || !in_array($field->type, [PlatformField::TEXT, PlatformField::LONG_TEXT], true) => ['choice_wrong', []],
                    // The most a text holds is the SDK's own; its sentence is the one place that says it.
                    default => ['text_long', ['max' => (int) preg_replace('/\D+/', '', $problem)]],
                };
                throw PlatformRejectedException::field($in . '.' . $key, $problem, code: $code, values: $values);
            }
            if ($value !== null && $value !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * A field as a screen draws it.
     *
     * @return array<string, mixed>
     */
    public static function present(string $key, PlatformField $field): array
    {
        return [
            'key' => $key, 'type' => $field->type, 'label' => $field->label, 'help' => $field->help === [] ? null : $field->help, 'required' => $field->required,
            'choices' => array_map(static fn (string|int $value, array $label): array => ['value' => (string) $value, 'label' => $label], array_keys($field->choices), $field->choices),
        ];
    }

    /**
     * @param \Closure(): mixed      $declared
     * @param \Closure(string): void $warn
     * @return array<string, PlatformField>
     */
    private static function named(string $slug, string $method, \Closure $declared, int $most, \Closure $warn): array
    {
        $out = [];
        foreach (self::read($method, $declared, $warn) as $field) {
            $problem = match (true) {
                !$field instanceof PlatformField => 'it is not a PlatformField',
                isset($out[$slug . '.' . $field->key]) => "'{$field->key}' is used twice",
                count($out) >= $most => "at most {$most}",
                default => null,
            };
            if ($problem !== null) {
                $warn("{$method}(): one was dropped: {$problem}");
            } else {
                $out[$slug . '.' . $field->key] = $field;
            }
        }

        return $out;
    }

    /**
     * @param \Closure(): mixed      $declared
     * @param \Closure(string): void $warn
     * @return array<array-key, mixed>
     */
    private static function read(string $method, \Closure $declared, \Closure $warn): array
    {
        try {
            $out = $declared();
        } catch (\Throwable $e) {
            $warn("{$method}() failed: " . $e::class);

            return [];
        }

        return is_array($out) ? $out : [];
    }

    private static function reportProblem(mixed $report): ?string
    {
        if (!$report instanceof PlatformReport) {
            return 'it is not a PlatformReport';
        }
        try {
            if (preg_match('/^[a-z][a-z0-9_]{0,59}$/', $report->key()) !== 1) {
                return 'its key is lower case letters, digits and underscores';
            }
            $labels = [$report->label()];
            $columns = $report->columns();
            foreach ($columns as $column) {
                if (preg_match('/^[a-z][a-z0-9_]*$/', $column['key']) !== 1 || !in_array($column['kind'], self::REPORT_KINDS, true)) {
                    return $report->key() . ': a column needs a key and a kind';
                }
                $labels[] = $column['label'];
            }
            foreach ($labels as $label) {
                if (trim($label['en']) === '' || trim($label['ar']) === '') {
                    return $report->key() . ': labels are in English and Arabic';
                }
            }

            return $columns === [] ? $report->key() . ': it has no columns' : null;
        } catch (\Throwable $e) {
            return 'it failed: ' . $e::class;
        }
    }
}
