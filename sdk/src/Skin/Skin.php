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
    private const ORDER = ['$schema', 'schemaVersion', 'id', 'version', 'name', 'description', 'author', 'extends', 'brand', 'theme', 'fonts', 'typography', 'icons', 'components', 'shell', 'signIn', 'art', 'words'];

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

    /** The brand's own near-black (SDK 1.253): text on the brand colour where it reads, and an ink-toned menu. */
    public function ink(string $hex): self
    {
        return $this->merge('brand', ['ink' => $hex]);
    }

    /**
     * The wide logo and the square mark, as files in `assets/`. Call it again
     * with a language for the files that carry words in it (SDK 1.248):
     *
     * ```php
     * ->logo('assets/logo.svg', 'assets/logo-dark.svg')
     * ->logo('assets/logo-ar.svg', 'assets/logo-ar-dark.svg', language: 'ar')
     * ```
     *
     * @param 'en'|'ar'|null $language Null for the default, which every other language shows.
     */
    public function logo(string $light, ?string $dark = null, ?string $mark = null, ?string $markDark = null, ?string $language = null): self
    {
        $brand = is_array($this->data['brand'] ?? null) ? $this->data['brand'] : [];

        return $this->merge('brand', array_filter([
            'logo' => self::picture($brand['logo'] ?? null, $light, $dark, $language),
            'mark' => $mark === null ? null : self::picture($brand['mark'] ?? null, $mark, $markDark, $language),
        ]));
    }

    /**
     * The logo where the product stands alone: signing in, an error, offline (SDK 1.256). Without it, the wide logo.
     *
     * @param 'en'|'ar'|null $language
     */
    public function standaloneLogo(string $light, ?string $dark = null, ?string $language = null): self
    {
        $brand = is_array($this->data['brand'] ?? null) ? $this->data['brand'] : [];

        return $this->merge('brand', ['standalone' => self::picture($brand['standalone'] ?? null, $light, $dark, $language)]);
    }

    /**
     * The app's icon with its own background, square and to the edges, as SVG or PNG (SDK 1.256).
     *
     * @param string|null $maskable The same with the symbol inside the central 80% circle, for phones that cut icons to a shape.
     * @param string|null $tab For a browser tab, where 16 pixels must read.
     */
    public function icon(string $app, ?string $maskable = null, ?string $tab = null): self
    {
        return $this->merge('brand', ['icon' => self::given(compact('app', 'maskable', 'tab'))]);
    }

    /**
     * Shown while something loads (SDK 1.256): an animated SVG, which slows down by itself under `prefers-reduced-motion`.
     */
    public function loader(string $light, ?string $dark = null): self
    {
        return $this->merge('brand', ['loader' => self::picture(null, $light, $dark, null)]);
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
     * @param list<array{path: string, weight: 300|400|500|600|700|800|900, script?: 'latin'|'arabic'}> $files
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
     * @param 'mono'|'text'|'heading'|null $numbers The face of figures in tables and totals (SDK 1.253).
     * @param array{latin?: string, arabic?: string}|null $labels Buttons, the menu, tabs and badges (SDK 1.257).
     * @param int|null $headingWeight 300 to 900; 300 and 700 up need your own file at that weight (SDK 1.257).
     * @param int|null $labelWeight 500 to 800 (SDK 1.257).
     * @param 'none'|'marker'|'block'|null $headingMark A highlighter behind the page's title (SDK 1.257).
     * @param 'standard'|'open'|null $textLine Room between the lines of running text (SDK 1.257).
     */
    public function typography(?array $body = null, ?array $heading = null, ?string $headingCase = null, ?string $headingScale = null, ?string $numbers = null, ?array $labels = null, ?int $headingWeight = null, ?int $labelWeight = null, ?string $headingMark = null, ?string $textLine = null): self
    {
        return $this->merge('typography', self::given(compact('body', 'heading', 'headingCase', 'headingScale', 'numbers', 'labels', 'headingWeight', 'labelWeight', 'headingMark', 'textLine')));
    }

    /**
     * How icons are drawn (SDK 1.257). The rest of Whity's icons follow it.
     *
     * @param 'standard'|'light'|'bold'|null $weight
     * @param 'round'|'square'|null $ends
     * @param 'outline'|'two-tone'|null $fill
     * @param 'none'|'tile'|'circle'|null $container Behind the icons of the menu.
     * @param 'plain'|'filled'|null $open The open page's icon.
     */
    public function icons(?string $weight = null, ?string $ends = null, ?string $fill = null, ?string $container = null, ?string $open = null): self
    {
        return $this->merge('icons', self::given(compact('weight', 'ends', 'fill', 'container', 'open')));
    }

    /** Your own SVG for one icon, by its name in Whity (`home`) or in Tabler (SDK 1.257). Only its shape is used. */
    public function iconFile(string $name, string $file): self
    {
        $icons = is_array($this->data['icons'] ?? null) ? $this->data['icons'] : [];
        $files = is_array($icons['files'] ?? null) ? $icons['files'] : [];

        return $this->merge('icons', ['files' => [...$files, $name => $file]]);
    }

    /** One variant for each family. `stat` to `header` came with SDK 1.257, `action` with 1.299. */
    public function components(?string $button = null, ?string $card = null, ?string $table = null, ?string $field = null, ?string $navigation = null, ?string $stat = null, ?string $step = null, ?string $tab = null, ?string $badge = null, ?string $avatar = null, ?string $header = null, ?string $featured = null, ?string $action = null): self
    {
        return $this->merge('components', self::given(compact('button', 'card', 'table', 'field', 'navigation', 'stat', 'step', 'tab', 'badge', 'avatar', 'header', 'featured', 'action')));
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
     * @param 'en'|'ar'|null $artworkLanguage The language the artwork is for, when it carries words (SDK 1.248).
     */
    public function signIn(?string $layout = null, ?string $artwork = null, ?string $artworkDark = null, ?array $headline = null, ?array $message = null, ?string $artworkLanguage = null): self
    {
        $now = is_array($this->data['signIn'] ?? null) ? $this->data['signIn'] : [];
        $art = $artwork === null ? null : self::picture($now['artwork'] ?? null, $artwork, $artworkDark, $artworkLanguage);

        return $this->merge('signIn', self::given(['layout' => $layout, 'artwork' => $art, 'headline' => $headline, 'message' => $message]));
    }

    /**
     * The picture an empty list and an error page show. Since SDK 1.248 it may
     * have a dark file, and another for a language.
     *
     * @param 'en'|'ar'|null $language
     */
    public function emptyArt(string $file, ?string $dark = null, ?string $language = null): self
    {
        return $this->drawing('empty', $file, $dark, $language);
    }

    /**
     * On error pages, a page that isn't there and the offline page (SDK 1.256). Without it, the empty-list picture.
     *
     * @param 'en'|'ar'|null $language
     */
    public function errorArt(string $file, ?string $dark = null, ?string $language = null): self
    {
        return $this->drawing('error', $file, $dark, $language);
    }

    /**
     * Beside the greeting on Home (SDK 1.256).
     *
     * @param 'en'|'ar'|null $language
     */
    public function homeArt(string $file, ?string $dark = null, ?string $language = null): self
    {
        return $this->drawing('home', $file, $dark, $language);
    }

    private function drawing(string $name, string $file, ?string $dark, ?string $language): self
    {
        $art = is_array($this->data['art'] ?? null) ? $this->data['art'] : [];
        $now = $art[$name] ?? null;
        $picture = self::picture(is_string($now) ? ['light' => $now] : $now, $file, $dark, $language);

        // One file alone is written as it always was.
        return $this->merge('art', [$name => array_keys($picture) === ['light'] ? $file : $picture]);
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

    /**
     * A picture with these files as its default or as one language's; what was
     * said for the others stays.
     *
     * @return array<string, mixed>
     */
    private static function picture(mixed $now, string $light, ?string $dark, ?string $language): array
    {
        $now = is_array($now) ? $now : [];
        $files = $dark === null ? ['light' => $light] : ['light' => $light, 'dark' => $dark];

        return $language === null ? $files + array_intersect_key($now, ['en' => 1, 'ar' => 1]) : [...$now, $language => $files];
    }
}
