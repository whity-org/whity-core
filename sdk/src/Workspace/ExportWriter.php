<?php

declare(strict_types=1);

namespace Whity\Sdk\Workspace;

/**
 * Where a plugin writes its part of a workspace's export (SDK 1.244). Core
 * passes one to {@see \Whity\Sdk\Contribute\WorkspaceExportPart::exportWorkspace()};
 * everything goes into the plugin's own folder of the ZIP.
 *
 * Names are lowercase letters, digits, `-`, `_` and `.`, at most 80
 * characters, each used once. A bad one throws.
 */
interface ExportWriter
{
    /**
     * One file of records, `{name}.jsonl`: a row per line. Give a generator
     * for a large table, so it is never all in memory.
     *
     * @param iterable<array<string, mixed>> $rows
     * @return int how many were written
     */
    public function records(string $name, iterable $rows): int;

    /** One file as it is, such as `price-list.pdf`. */
    public function file(string $name, string $contents): void;

    /**
     * Say what this part leaves out, in English and Arabic. It is written in
     * the export's README, so the owner never thinks they have everything
     * when they don't.
     */
    public function leftOut(string $english, string $arabic): void;
}
