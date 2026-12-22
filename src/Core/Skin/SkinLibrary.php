<?php

declare(strict_types=1);

namespace Whity\Core\Skin;

use Whity\Sdk\Skin\SkinValidator;

/**
 * The skins this installation has: the ones plugins ship, plus the samples in
 * examples/skins while the preview flag is on (WHIT-1722).
 *
 * PROTOTYPE. Behind `WHITY_SKINS_PREVIEW=1`: a visitor's own browser picks a
 * skin with `?skin=<id>` or the `whity_skin_preview` cookie, for that browser
 * only. Nothing is stored and no workspace changes. Choosing a skin for a
 * workspace is milestone 1 of docs/design/50-skins.md.
 */
final class SkinLibrary
{
    public const FLAG = 'WHITY_SKINS_PREVIEW';
    public const COOKIE = 'whity_skin_preview';

    private const TYPES = ['svg' => 'image/svg+xml', 'png' => 'image/png', 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'woff2' => 'font/woff2', 'txt' => 'text/plain; charset=utf-8'];

    /** @param (\Closure(): list<string>)|null $pluginFolders Checked skin folders (PluginLoader::getPluginSkins). */
    public function __construct(private readonly ?\Closure $pluginFolders = null, private readonly ?string $samples = null)
    {
    }

    public static function previewOn(): bool
    {
        return getenv(self::FLAG) === '1';
    }

    /**
     * The skin this request asks to see, compiled; null when it asks for none.
     *
     * @return array{payload: array<string, mixed>, theme: array<string, mixed>, adjustments: list<array<string, mixed>>}|null
     */
    public function requested(): ?array
    {
        $id = $_GET['skin'] ?? $_COOKIE[self::COOKIE] ?? null;

        return self::previewOn() && is_string($id) && $id !== '' ? $this->compiled($id) : null;
    }

    /** @return array{payload: array<string, mixed>, theme: array<string, mixed>, adjustments: list<array<string, mixed>>}|null */
    public function compiled(string $id): ?array
    {
        $all = $this->all();
        $skin = $all[$id]['skin'] ?? null;
        if ($skin === null) {
            return null;
        }
        $base = isset($skin['extends']) ? ($all[$skin['extends']]['skin'] ?? null) : null;
        $url = static function (string $path) use ($all, $skin): string {
            $owner = is_file($all[$skin['id']]['folder'] . '/' . $path) || !isset($skin['extends']) ? $skin : $all[$skin['extends']]['skin'];

            return sprintf('/api/v1/skins/%s/%s?v=%s', $owner['id'], substr($path, 7), rawurlencode($owner['version']));
        };

        return SkinCompiler::compile($skin, $url, $base);
    }

    /**
     * A file of a skin, for the public asset route: only one the skin names.
     *
     * @return array{type: string, bytes: string}|null
     */
    public function asset(string $id, string $file): ?array
    {
        $entry = $this->all()[$id] ?? null;
        $path = 'assets/' . $file;
        if ($entry === null || !in_array($path, SkinValidator::assets($entry['skin']), true) || !is_file($entry['folder'] . '/' . $path)) {
            return null;
        }

        return ['type' => self::TYPES[pathinfo($file, PATHINFO_EXTENSION)], 'bytes' => (string) file_get_contents($entry['folder'] . '/' . $path)];
    }

    /** @return array<string, array{folder: string, skin: array<string, mixed>}> */
    private function all(): array
    {
        $folders = $this->pluginFolders !== null ? ($this->pluginFolders)() : [];
        if ($this->samples !== null && self::previewOn()) {
            foreach (glob($this->samples . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
                if (SkinValidator::folder($folder) === []) {
                    $folders[] = $folder;
                }
            }
        }
        $out = [];
        foreach ($folders as $folder) {
            $skin = json_decode((string) file_get_contents($folder . '/skin.json'), true);
            $out[(string) $skin['id']] ??= ['folder' => $folder, 'skin' => $skin];
        }

        return $out;
    }
}
