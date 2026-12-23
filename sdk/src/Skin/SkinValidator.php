<?php

declare(strict_types=1);

namespace Whity\Sdk\Skin;

/**
 * Checks a skin against schemas/skin/v1.json and the rules a schema can't say
 * (SDK 1.238, WHIT-1722). Every problem says what is wrong and what to do.
 *
 * The host runs this when a plugin loads and drops a skin with problems. Call
 * it in the plugin's own tests with {@see folder()}. Colours that are hard to
 * read aren't problems: the host's guard rails adjust them, and
 * `validateSkin` in `@whity/plugin-sdk/skin` lists each change.
 *
 * @phpstan-type Problem array{path: string, message: string, fix: string}
 */
final class SkinValidator
{
    private const LATIN = ['noto-sans', 'ibm-plex-sans', 'source-sans-3', 'readex-pro', 'cairo', 'rubik', 'alexandria', 'noto-serif'];
    private const ARABIC = ['noto-sans-arabic', 'ibm-plex-sans-arabic', 'noto-kufi-arabic', 'noto-naskh-arabic', 'readex-pro', 'cairo', 'rubik', 'alexandria'];

    /** @var array<string, mixed>|null */
    private static ?array $schema = null;

    /**
     * A skin's folder: `skin.json` and every file it names.
     *
     * @return list<Problem>
     */
    public static function folder(string $folder): array
    {
        $file = $folder . '/skin.json';
        if (!is_file($file)) {
            return [['path' => 'skin.json', 'message' => 'There is no skin.json in the folder.', 'fix' => 'Write it with Skin::save() or defineSkin.']];
        }
        try {
            $skin = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [['path' => 'skin.json', 'message' => 'skin.json is not valid JSON: ' . $e->getMessage() . '.', 'fix' => 'Correct the file.']];
        }
        $problems = self::validate($skin);
        if ($problems !== []) {
            return $problems;
        }
        /** @var array<string, mixed> $checked */
        $checked = $skin;
        foreach (self::assets($checked) as $path => $asset) {
            if (!is_file($folder . '/' . $asset)) {
                $problems[] = ['path' => $path, 'message' => "{$asset} isn't in the skin's folder.", 'fix' => 'Add the file or correct the path.'];
            } elseif (str_ends_with($asset, '.svg') && preg_match('/<script|<foreignObject|\son\w+\s*=|(?:href|src)\s*=\s*["\'](?!#|data:image\/)/i', (string) file_get_contents($folder . '/' . $asset)) === 1) {
                $problems[] = ['path' => $path, 'message' => "{$asset} holds a script or loads something from elsewhere.", 'fix' => 'Export it as plain shapes, with pictures embedded.'];
            }
        }

        return $problems;
    }

    /** @return list<Problem> */
    public static function validate(mixed $skin): array
    {
        $problems = [];
        self::check($skin, self::schema(), '', $problems);
        if ($problems !== [] || !is_array($skin)) {
            return $problems;
        }
        $fonts = [];
        foreach ($skin['fonts'] ?? [] as $i => $font) {
            $fonts[$font['id']] = $font;
            $licence = $font['licence'];
            if ($licence['id'] !== 'commercial' && ($licence['file'] ?? '') === '') {
                $problems[] = ['path' => "fonts[{$i}].licence", 'message' => "{$font['family']} is open, and its licence asks for its text to travel with it.", 'fix' => 'Put the licence text in `assets/` and name it in `licence.file`.'];
            }
            if ($licence['id'] === 'commercial' && (($licence['holder'] ?? '') === '' || ($licence['webUse'] ?? false) !== true)) {
                $problems[] = ['path' => "fonts[{$i}].licence", 'message' => "{$font['family']} is a commercial font, and the skin doesn't say who holds a licence that covers web use.", 'fix' => 'Fill in `holder` and set `webUse: true` once you have checked the licence.'];
            }
            foreach ($font['files'] as $file) {
                if (!str_ends_with($file['path'], '.woff2')) {
                    $problems[] = ['path' => "fonts[{$i}].files", 'message' => "{$file['path']} isn't a woff2 file.", 'fix' => 'Convert the font to woff2.'];
                }
            }
        }
        foreach (['headingWeight' => 'heading', 'labelWeight' => 'labels'] as $key => $use) {
            $asked = $skin['typography'][$key] ?? null;
            // A skin that starts from another may use its fonts, which aren't here.
            if ($asked === null || ($asked >= 400 && $asked <= 600) || isset($skin['extends']) || in_array($asked, self::weights($skin, $use), true)) {
                continue;
            }
            $problems[] = ['path' => "typography.{$key}", 'message' => "typography.{$key} is {$asked}, but no font of yours for {$use} has a file at {$asked}.", 'fix' => "Add the {$asked} cut to `fonts` and name it in `typography.{$use}`, or choose 400, 500 or 600."];
        }
        foreach (['body', 'heading', 'labels'] as $use) {
            foreach (['latin' => self::LATIN, 'arabic' => self::ARABIC] as $script => $hosted) {
                $face = $skin['typography'][$use][$script] ?? null;
                if ($face === null) {
                    continue;
                }
                $path = "typography.{$use}.{$script}";
                if (!str_starts_with($face, 'skin:')) {
                    if (!in_array($face, $hosted, true)) {
                        $problems[] = ['path' => $path, 'message' => "{$face} isn't one of Whity's " . ucfirst($script) . ' faces.', 'fix' => 'Choose one of: ' . implode(', ', $hosted) . '.'];
                    }
                    continue;
                }
                $font = $fonts[substr($face, 5)] ?? null;
                if ($font === null && !isset($skin['extends'])) {
                    $problems[] = ['path' => $path, 'message' => "{$path} names {$face}, but `fonts` has no such font.", 'fix' => 'Add the font to `fonts`.'];
                } elseif ($font !== null && !in_array($script, $font['scripts'], true)) {
                    $problems[] = ['path' => $path, 'message' => "{$font['family']} has no " . ucfirst($script) . ' letters, so that text would fall back to a system font.', 'fix' => "Choose another face for {$script}."];
                }
            }
        }

        return $problems;
    }

    /**
     * The weights of the skin's own files in the faces a use names (SDK 1.257).
     * Labels and headings without a face use the body's.
     *
     * @param array<string, mixed> $skin
     * @param 'heading'|'labels' $use
     * @return list<int>
     */
    public static function weights(array $skin, string $use): array
    {
        $type = $skin['typography'] ?? [];
        $refs = [];
        foreach (['latin', 'arabic'] as $script) {
            $refs[] = $type[$use][$script] ?? $type['body'][$script] ?? null;
        }
        $out = [];
        foreach ($skin['fonts'] ?? [] as $font) {
            if (in_array('skin:' . $font['id'], $refs, true)) {
                array_push($out, ...array_column($font['files'], 'weight'));
            }
        }

        return $out;
    }

    /**
     * Every file a skin names, by where it names it.
     *
     * @param array<string, mixed> $skin
     * @return array<string, string>
     */
    public static function assets(array $skin): array
    {
        $out = [];
        $walk = static function (mixed $value, string $path) use (&$walk, &$out): void {
            if (is_string($value) && str_starts_with($value, 'assets/')) {
                $out[$path] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $key => $item) {
                    $walk($item, is_int($key) ? "{$path}[{$key}]" : ltrim("{$path}.{$key}", '.'));
                }
            }
        };
        foreach (['brand', 'fonts', 'signIn', 'art', 'icons'] as $part) {
            $walk($skin[$part] ?? null, $part);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        /** @var array<string, mixed> */
        return self::$schema ??= json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/skin.schema.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $rule */
    private static function isObject(array $rule): bool
    {
        $rule = isset($rule['$ref']) ? self::schema()['$defs'][substr((string) $rule['$ref'], 8)] : $rule;

        return ($rule['type'] ?? null) === 'object';
    }

    /**
     * The part of JSON Schema the format uses.
     *
     * @param array<string, mixed> $rule
     * @param list<Problem> $problems
     */
    private static function check(mixed $value, array $rule, string $path, array &$problems): void
    {
        if (isset($rule['$ref'])) {
            $rule = self::schema()['$defs'][substr((string) $rule['$ref'], 8)];
        }
        $where = $path === '' ? 'The skin' : $path;
        $add = static function (string $message, string $fix, ?string $at = null) use (&$problems, $path): void {
            $problems[] = ['path' => $at ?? $path, 'message' => $message, 'fix' => $fix];
        };
        if (isset($rule['anyOf'])) {
            $meant = null;
            foreach ($rule['anyOf'] as $option) {
                $found = [];
                self::check($value, $option, $path, $found);
                if ($found === []) {
                    return;
                }
                // The problems of the form that was meant: an object's, when an object was given.
                if ($meant === null || (is_array($value) && self::isObject($option))) {
                    $meant = $found;
                }
            }
            array_push($problems, ...($meant ?? []));

            return;
        }
        if (array_key_exists('const', $rule) && $value !== $rule['const']) {
            $add("{$where} must be " . json_encode($rule['const']) . '.', $path === 'schemaVersion' ? 'Update Whity, or build the skin with this version of the SDK.' : 'Correct the value.');

            return;
        }
        if (isset($rule['enum']) && !in_array($value, $rule['enum'], true)) {
            $add("{$where} is " . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ", which isn't one of the choices.", 'Choose one of: ' . implode(', ', $rule['enum']) . '.');

            return;
        }
        $isList = is_array($value) && array_is_list($value);
        $fits = match ($rule['type'] ?? null) {
            'object' => is_array($value) && (!$isList || $value === []),
            'array' => $isList,
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            default => true,
        };
        if (!$fits) {
            $add("{$where} must be " . match ($rule['type']) {
                'object' => 'an object', 'array' => 'a list', 'string' => 'text', 'boolean' => 'true or false', default => 'a number',
            } . '.', 'Check the shape against the schema.');

            return;
        }
        if (is_string($value)) {
            if (isset($rule['maxLength']) && mb_strlen($value) > $rule['maxLength']) {
                $add("{$where} is longer than {$rule['maxLength']} characters.", 'Shorten it.');
            }
            if ((isset($rule['minLength']) && mb_strlen(trim($value)) < $rule['minLength'])
                || (isset($rule['pattern']) && preg_match('~' . str_replace('~', '\~', (string) $rule['pattern']) . '~uD', $value) !== 1)) {
                $add("{$where} is \"{$value}\", which doesn't fit.", (string) ($rule['description'] ?? 'Check it against the schema.'));
            }
        } elseif (is_array($value) && ($rule['type'] ?? null) === 'array') {
            if (count($value) < ($rule['minItems'] ?? 0) || count($value) > ($rule['maxItems'] ?? PHP_INT_MAX)) {
                $add("{$where} has " . count($value) . ' entries.', 'It takes ' . ($rule['minItems'] ?? 0) . ' to ' . ($rule['maxItems'] ?? 'any number') . '.');
            }
            foreach ($value as $i => $item) {
                self::check($item, $rule['items'], "{$path}[{$i}]", $problems);
            }
        } elseif (is_array($value) && ($rule['type'] ?? null) === 'object') {
            $join = static fn (string $key): string => $path === '' ? $key : "{$path}.{$key}";
            foreach ($rule['required'] ?? [] as $key) {
                if (!array_key_exists($key, $value)) {
                    $add($join($key) . ' is missing.', 'Add ' . $join($key) . '.', $join($key));
                }
            }
            if (count($value) > ($rule['maxProperties'] ?? PHP_INT_MAX)) {
                $add("{$where} has more than {$rule['maxProperties']} entries.", 'Remove some.');
            }
            $allowed = $rule['properties'] ?? [];
            foreach ($value as $key => $item) {
                $key = (string) $key;
                if (isset($allowed[$key])) {
                    self::check($item, $allowed[$key], $join($key), $problems);
                } elseif (($rule['additionalProperties'] ?? true) === false) {
                    $add($join($key) . " isn't part of a skin.", 'Remove it. Allowed here: ' . implode(', ', array_keys($allowed)) . '.', $join($key));
                } else {
                    if (isset($rule['propertyNames']['pattern']) && preg_match('~' . $rule['propertyNames']['pattern'] . '~D', $key) !== 1) {
                        $add("{$where}: \"{$key}\" isn't a name it can hold.", 'Check the name.');
                    }
                    if (is_array($rule['additionalProperties'] ?? null)) {
                        self::check($item, $rule['additionalProperties'], $join($key), $problems);
                    }
                }
            }
        }
    }
}
