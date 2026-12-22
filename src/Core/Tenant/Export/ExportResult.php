<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

/** What {@see WorkspaceExporter::write()} put in the package (WHIT-1367). */
final class ExportResult
{
    /**
     * @param int          $records         records of every kind, plugins' included
     * @param int          $files           the workspace's files that are in it
     * @param list<string> $missingFiles    files that could not be read from storage, by their path in the ZIP
     * @param list<string> $missingPlugins  plugins whose data is not in it
     */
    public function __construct(
        public readonly int $records,
        public readonly int $files,
        public readonly array $missingFiles,
        public readonly array $missingPlugins,
    ) {
    }

    public function isComplete(): bool
    {
        return $this->missingFiles === [] && $this->missingPlugins === [];
    }
}
