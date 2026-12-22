<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use ZipArchive;

/**
 * The ZIP of one export while it is being made (WHIT-1367). Everything is
 * written to a directory of its own first and packed at the end, so nothing is
 * held in memory. {@see self::discard()} removes all of it.
 */
final class ExportPackage
{
    private readonly string $directory;

    private int $next = 0;

    /** @var array<string, array{bytes: int, sha256: string}> path in the ZIP => what it is */
    private array $files = [];

    /** @var array<string, string> path in the ZIP => file on disk */
    private array $staged = [];

    /** @var array<string, true> paths whose contents are already compressed, such as pictures and PDFs */
    private array $stored = [];

    public function __construct(?string $parent = null)
    {
        $directory = ($parent ?? sys_get_temp_dir()) . '/whity-export-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('No temporary directory for the export');
        }
        $this->directory = $directory;
    }

    /** Free bytes where the export is being made. */
    public function freeSpace(): int
    {
        return (int) disk_free_space($this->directory);
    }

    /**
     * Write one file of the package.
     *
     * @param callable(resource): void $write
     * @param bool $compressed the contents are compressed already
     * @return array{bytes: int, sha256: string}
     */
    public function add(string $path, callable $write, bool $compressed = false): array
    {
        if (isset($this->files[$path])) {
            throw new \LogicException('The export already has ' . $path);
        }
        $file = $this->directory . '/' . $this->next++;
        $stream = fopen($file, 'xb');
        if ($stream === false) {
            throw new \RuntimeException('The export could not be written');
        }
        try {
            $write($stream);
            if (!fflush($stream)) {
                throw new \RuntimeException('The export could not be written');
            }
        } catch (\Throwable $e) {
            fclose($stream);
            @unlink($file);
            throw $e;
        }
        fclose($stream);
        $this->staged[$path] = $file;
        if ($compressed) {
            $this->stored[$path] = true;
        }

        return $this->files[$path] = ['bytes' => (int) filesize($file), 'sha256' => (string) hash_file('sha256', $file)];
    }

    public function text(string $path, string $contents): void
    {
        $this->add($path, static fn ($stream) => self::put($stream, $contents));
    }

    /** Takes a file out again. */
    public function drop(string $path): void
    {
        if (isset($this->staged[$path])) {
            @unlink($this->staged[$path]);
        }
        unset($this->files[$path], $this->staged[$path], $this->stored[$path]);
    }

    public function has(string $path): bool
    {
        return isset($this->files[$path]);
    }

    /** @return array<string, array{bytes: int, sha256: string}> */
    public function files(): array
    {
        return $this->files;
    }

    /** Packs everything and answers with the ZIP's path, gone after {@see self::discard()}. */
    public function pack(): string
    {
        $path = $this->directory . '/export.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('The export could not be packed');
        }
        foreach ($this->staged as $name => $file) {
            if (!$zip->addFile($file, $name, 0, ZipArchive::LENGTH_TO_END, ZipArchive::FL_ENC_UTF_8)) {
                throw new \RuntimeException('The export could not be packed');
            }
            if (isset($this->stored[$name])) {
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }
        if (!$zip->close()) {
            throw new \RuntimeException('The export could not be packed');
        }

        return $path;
    }

    public function discard(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
    }

    /** @param resource $stream */
    public static function put($stream, string $bytes): void
    {
        if (fwrite($stream, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('The disk is full');
        }
    }

    /** A name every system can unpack, at most 120 characters, with its ending kept. */
    public static function safeName(string $name): string
    {
        $name = trim((string) preg_replace('/[\p{C}\\\\\/:*?"<>|]+/u', ' ', $name), ' .');
        if (mb_strlen($name) <= 120) {
            return $name;
        }
        $ending = strrchr($name, '.');
        $ending = $ending === false || mb_strlen($ending) > 12 ? '' : $ending;

        return rtrim(mb_substr($name, 0, 120 - mb_strlen($ending))) . $ending;
    }
}
