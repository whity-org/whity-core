<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use Whity\Sdk\Workspace\ExportWriter;

/** One plugin's folder in the export (WHIT-1367). */
final class PluginExportWriter implements ExportWriter
{
    /** @var array<string, int|null> path => records in it, null for a file */
    private array $written = [];

    /** @var list<array{en: string, ar: string}> */
    private array $leftOut = [];

    public function __construct(private readonly ExportPackage $package, private readonly string $slug)
    {
    }

    public function records(string $name, iterable $rows): int
    {
        $path = $this->path($name . '.jsonl');
        $count = 0;
        $this->package->add($path, static function ($stream) use ($rows, &$count): void {
            foreach ($rows as $row) {
                ExportPackage::put($stream, WorkspaceExporter::line($row));
                $count++;
            }
        });
        $this->written[$path] = $count;

        return $count;
    }

    public function file(string $name, string $contents): void
    {
        $path = $this->path($name);
        $this->package->text($path, $contents);
        $this->written[$path] = null;
    }

    public function leftOut(string $english, string $arabic): void
    {
        $this->leftOut[] = ['en' => self::oneLine($english), 'ar' => self::oneLine($arabic)];
    }

    /** Takes back everything written, for a part that failed. */
    public function undo(): void
    {
        foreach (array_keys($this->written) as $path) {
            $this->package->drop($path);
        }
        $this->written = [];
        $this->leftOut = [];
    }

    /** @return array<string, int> path => records */
    public function counts(): array
    {
        return array_filter($this->written, 'is_int');
    }

    /** @return list<array{en: string, ar: string}> */
    public function leftOuts(): array
    {
        return $this->leftOut;
    }

    private function path(string $name): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,85}$/', $name) !== 1 || str_contains($name, '..')) {
            throw new \InvalidArgumentException('Not a name for a file in an export: ' . $name);
        }

        return 'plugins/' . $this->slug . '/' . $name;
    }

    private static function oneLine(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 300);
    }
}
