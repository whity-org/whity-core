<?php

declare(strict_types=1);

namespace Whity\Sdk\Skin;

/**
 * Builds a skin file in PHP (SDK 1.238, WHIT-1722): one versioned file that
 * brands everything a customer sees (docs/design/50-skins.md). The same file
 * as `defineSkin` writes in TypeScript, byte for byte.
 *
 * ```php
 * Skin::make('acme.harbour', 'Harbour', 'الميناء')
 *     ->colour('#0e7c66')
 *     ->components(button: 'tonal', card: 'raised')
 *     ->signIn(layout: 'cover', artwork: 'assets/cover.svg')
 *     ->save(__DIR__ . '/skin');
 * ```
 *
 * Each method returns a new object and only records what it is given;
 * {@see SkinValidator} says what is wrong and how to fix it.
 */
final class Skin
{
    public const SCHEMA = 'https://whity.dev/schema/skin/v1.json';
    /** The key order of the file. */
    private const ORDER = ['$schema', 'schemaVersion', 'id', 'version', 'name', 'description', 'author', 'extends', 'brand', 'theme', 'fonts', 'typography', 'components', 'shell', 'signIn', 'art', 'words'];

    /** @param array<string, mixed> $data */
    private function __construct(private readonly array $data)
    {
    }

    public static function make(string $id, string $name, ?string $arabic = null, string $version = '1.0.0'): self
    {
        return new self(['$schema' => self::SCHEMA, 'schemaVersion' => 1, 'id' => $id, 'version' => $version, 'name' => self::words2($name, $arabic)]);
    }

    /**
     * Read a skin written elsewhere, to change it.
     *
     * @param array<string, mixed> $skin
     */
    public static function from(array $skin): self
    {
        return new self($skin);
    }

    /** Start from another skin; keys not set here come from it. */
    public function extends(string $id): self
    {
        return $this->set('extends', $id);
    }

    /** The brand colour, kept exactly as given wherever the brand is a surface. */
    public function colour(string $hex): self
    {
        return $this->merge('brand', ['colour' => $hex]);
    }

    public function productName(string $name, ?string $arabic = null): self
    {
        return $this->merge('brand', ['name' => self::words2($name, $arabic)]);
    }

    /** The wide logo and the square mark, as files in `assets/`. */
    public function logo(string $light, ?string $dark = null, ?string $mark = null, ?string $markDark = null): self
    {
        return $this->merge('brand', array_filter([
            'logo' => self::art2($light, $dark),
            'mark' => $mark === null ? null : self::art2($mark, $markDark),
        ]));
    }

    /**
     * The theme v1 choices (schemas/theme/v1.json): colour, type, shape,
     * density, elevation, motion, documents.
     *
     * @param array<string, mixed> $choices
     */
    public function theme(array $choices): self
    {
        return $this->merge('theme', $choices);
    }

    /**
     * One of the brand's own fonts. Name it in {@see typography()} as `skin:<id>`.
     *
     * @param list<'latin'|'arabic'> $scripts
     * @param list<array{path: string, weight: 400|500|600, script?: 'latin'|'arabic'}> $files
     * @param array{id: string, file?: string, holder?: string, webUse?: bool} $licence
     */
    public function font(string $id, string $family, array $scripts, array $files, array $licence): self
    {
        $fonts = is_array($this->data['fonts'] ?? null) ? $this->data['fonts'] : [];

        return $this->set('fonts', [...$fonts, compact('id', 'family', 'scripts', 'files', 'licence')]);
    }

    /**
     * @param array{latin?: string, arabic?: string}|null $body
     * @param array{latin?: string, arabic?: string}|null $heading
     */
    public function typography(?array $body = null, ?array $heading = null, ?string $headingCase = null, ?string $headingScale = null): self
    {
        return $this->merge('typography', self::given(compact('body', 'heading', 'headingCase', 'headingScale')));
    }

    public function components(?string $button = null, ?string $card = null, ?string $table = null, ?string $field = null, ?string $navigation = null): self
    {
        return $this->merge('components', self::given(compact('button', 'card', 'table', 'field', 'navigation')));
    }

    public function shell(?string $layout = null, ?string $tone = null): self
    {
        return $this->merge('shell', self::given(compact('layout', 'tone')));
    }

    /**
     * The menu some roles see, in this order. `*` is everyone else.
     *
     * @param list<string> $roles
     * @param list<array{id: string, label?: array{en: string, ar?: string}}> $items
     */
    public function menu(array $roles, array $items, string $rest = 'after'): self
    {
        $shell = is_array($this->data['shell'] ?? null) ? $this->data['shell'] : [];
        $menus = is_array($shell['menus'] ?? null) ? $shell['menus'] : [];

        return $this->merge('shell', ['menus' => [...$menus, compact('roles', 'items', 'rest')]]);
    }

    /**
     * @param array{en: string, ar?: string}|null $headline
     * @param array{en: string, ar?: string}|null $message
     */
    public function signIn(?string $layout = null, ?string $artwork = null, ?string $artworkDark = null, ?array $headline = null, ?array $message = null): self
    {
        $art = $artwork === null ? null : self::art2($artwork, $artworkDark);

        return $this->merge('signIn', self::given(['layout' => $layout, 'artwork' => $art, 'headline' => $headline, 'message' => $message]));
    }

    /** The picture an empty list shows. */
    public function emptyArt(string $file): self
    {
        return $this->merge('art', ['empty' => $file]);
    }

    /** Your words for one interface string, by its key: `common:sidebar.item.contacts`. */
    public function word(string $key, string $english, ?string $arabic = null): self
    {
        $words = is_array($this->data['words'] ?? null) ? $this->data['words'] : [];
        $strings = is_array($words['strings'] ?? null) ? $words['strings'] : [];

        return $this->merge('words', ['strings' => [...$strings, $key => self::words2($english, $arabic)]]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [];
        foreach (self::ORDER as $key) {
            if (isset($this->data[$key])) {
                $out[$key] = $this->data[$key];
            }
        }

        return $out;
    }

    public function toJson(): string
    {
        $json = json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);

        // Two spaces, as JSON.stringify(skin, null, 2). A string can't hold a raw line break, so only indents match.
        return preg_replace_callback('/^ +/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[0]), 2)), $json) . "\n";
    }

    /** Write `skin.json` into the skin's folder, beside its `assets/`. */
    public function save(string $folder): void
    {
        if (!is_dir($folder) && !mkdir($folder, 0o775, true) && !is_dir($folder)) {
            throw new \RuntimeException("Can't create {$folder}.");
        }
        file_put_contents($folder . '/skin.json', $this->toJson());
    }

    private function set(string $key, mixed $value): self
    {
        return new self([...$this->data, $key => $value]);
    }

    /** @param array<string, mixed> $values */
    private function merge(string $key, array $values): self
    {
        $now = is_array($this->data[$key] ?? null) ? $this->data[$key] : [];

        return $this->set($key, [...$now, ...$values]);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function given(array $values): array
    {
        return array_filter($values, static fn (mixed $v): bool => $v !== null);
    }

    /** @return array{en: string, ar?: string} */
    private static function words2(string $english, ?string $arabic): array
    {
        return $arabic === null ? ['en' => $english] : ['en' => $english, 'ar' => $arabic];
    }

    /** @return array{light: string, dark?: string} */
    private static function art2(string $light, ?string $dark): array
    {
        return $dark === null ? ['light' => $light] : ['light' => $light, 'dark' => $dark];
    }
}
