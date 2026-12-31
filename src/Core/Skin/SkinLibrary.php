<?php

declare(strict_types=1);

namespace Whity\Core\Skin;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Skin\SkinValidator;

/**
 * The skins this installation has: the folders its plugins ship, checked when
 * the plugin loaded (PluginLoader::getPluginSkins, WHIT-1722).
 *
 * A skin that is missing or can't be read is null here with one line in the
 * log, and the caller keeps Whity's own look: a brand never stops a page.
 * Holds no request state. The workspace is always an argument.
 */
final class SkinLibrary
{
    private const TYPES = ['svg' => 'image/svg+xml', 'png' => 'image/png', 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'woff2' => 'font/woff2', 'txt' => 'text/plain; charset=utf-8'];

    /** @var array<string, array<string, mixed>|null> A folder's skin by path and change time. */
    private array $read = [];

    /** @var array<string, string> A file's fingerprint by path and change time. */
    private array $marks = [];

    /** @var array<string, true> */
    private array $reported = [];

    /** @var array<string, array{plugin: string, skin: string, problem: string}> By folder. */
    private array $broken = [];

    /**
     * @param (\Closure(?int): list<string>)|null $folders Skin folders: every active
     *        plugin's for null, else those of the plugins on in that workspace.
     * @param (\Closure(): list<array{plugin: string, skin: string, problem: string}>)|null $dropped
     *        The skins left out when their plugin loaded.
     */
    public function __construct(private readonly ?\Closure $folders = null, private readonly ?\Closure $dropped = null)
    {
    }

    /**
     * The skins that are left out, each with the first thing wrong with it.
     *
     * @return list<array{plugin: string, skin: string, problem: string}>
     */
    public function problems(): array
    {
        // One that was fine when its plugin loaded and has changed since.
        $this->all(null);

        return [...($this->dropped === null ? [] : ($this->dropped)()), ...array_values($this->broken)];
    }

    public function isEmpty(): bool
    {
        return $this->all(null) === [];
    }

    /**
     * A skin with its base merged in, and where its files are.
     *
     * @param int|null $workspace Only a skin whose plugin is on in this workspace; null for any.
     * @return array<string, mixed>|null
     */
    public function find(string $id, ?int $workspace = null): ?array
    {
        $skin = $this->all($workspace)[$id]['skin'] ?? null;
        if ($skin === null) {
            $this->report("skin {$id} isn't installed" . ($workspace === null ? '' : " for workspace {$workspace}") . '; showing the look without it.');

            return null;
        }
        if (!isset($skin['extends'])) {
            return $skin;
        }
        // The base may come from a plugin that is off in the workspace: it is only a part of this skin.
        $base = $this->all(null)[$skin['extends']]['skin'] ?? null;
        if ($base === null) {
            $this->report("skin {$id} extends {$skin['extends']}, which isn't installed; showing the look without it.");

            return null;
        }

        return SkinCompiler::resolve($skin, $base) + ['extends' => $skin['extends']];
    }

    /**
     * The skins to choose from, each as {@see self::find()} answers it.
     *
     * @param int|null $workspace Only those whose plugin is on in this workspace; null for all.
     * @return list<array<string, mixed>>
     */
    public function available(?int $workspace = null): array
    {
        return array_values(array_filter(array_map(fn (string $id): ?array => $this->find($id, $workspace), array_keys($this->all($workspace)))));
    }

    /**
     * The address of a file a skin names. It carries the file's fingerprint, so
     * a browser keeps the file for good and asks again when it changes.
     *
     * @param array<string, mixed> $skin What {@see self::find()} answered.
     */
    public function url(array $skin, string $path): string
    {
        $all = $this->all(null);
        $owner = (string) $skin['id'];
        if (!is_file(($all[$owner]['folder'] ?? '') . '/' . $path) && isset($skin['extends'])) {
            $owner = (string) $skin['extends'];
        }

        return sprintf('/api/v1/skins/%s/%s?v=%s', $owner, substr($path, 7), $this->mark(($all[$owner]['folder'] ?? '') . '/' . $path));
    }

    /**
     * A file of a skin, for the public asset route: only one the skin names.
     *
     * @return array{type: string, bytes: string, mark: string}|null
     */
    public function asset(string $id, string $file): ?array
    {
        $entry = $this->all(null)[$id] ?? null;
        $path = 'assets/' . $file;
        if ($entry === null || !in_array($path, SkinValidator::assets($entry['skin']), true) || !is_file($entry['folder'] . '/' . $path)) {
            return null;
        }

        return [
            'type' => self::TYPES[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream',
            'bytes' => (string) file_get_contents($entry['folder'] . '/' . $path),
            'mark' => $this->mark($entry['folder'] . '/' . $path),
        ];
    }

    /** One line in the log for each problem, not one for each page view. */
    public function report(string $problem): void
    {
        if (!isset($this->reported[$problem])) {
            $this->reported[$problem] = true;
            ScrubbedErrorLog::write('[skin] ' . $problem);
        }
    }

    /** @return array<string, array{folder: string, skin: array<string, mixed>}> */
    private function all(?int $workspace): array
    {
        try {
            $folders = $this->folders === null ? [] : ($this->folders)($workspace);
        } catch (\Throwable $e) {
            $this->report('the plugins\' skins are unavailable: ' . $e->getMessage());

            return [];
        }
        $out = [];
        foreach ($folders as $folder) {
            $skin = $this->read($folder);
            if ($skin !== null) {
                $out[(string) $skin['id']] ??= ['folder' => $folder, 'skin' => $skin];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function read(string $folder): ?array
    {
        $file = $folder . '/skin.json';
        clearstatcache(true, $file);
        $key = $folder . '|' . (is_file($file) ? filemtime($file) . '|' . filesize($file) : 'missing');
        if (!array_key_exists($key, $this->read)) {
            // Checked when the plugin loaded, and again here when the file has changed since.
            $problems = SkinValidator::folder($folder);
            $skin = $problems === [] ? json_decode((string) file_get_contents($file), true) : null;
            unset($this->broken[$folder]);
            if ($problems !== []) {
                $this->broken[$folder] = ['plugin' => basename(dirname($folder)), 'skin' => basename($folder), 'problem' => $problems[0]['message'] . ' ' . $problems[0]['fix']];
                $this->report(basename(dirname($folder)) . '/' . basename($folder) . ' is left out: ' . $problems[0]['message'] . ' ' . $problems[0]['fix']);
            }
            $this->read[$key] = is_array($skin) ? $skin : null;
        }

        return $this->read[$key];
    }

    private function mark(string $file): string
    {
        if (!is_file($file)) {
            return '0';
        }

        return $this->marks[$file . '|' . filemtime($file) . '|' . filesize($file)] ??= substr((string) hash_file('sha256', $file), 0, 12);
    }
}
