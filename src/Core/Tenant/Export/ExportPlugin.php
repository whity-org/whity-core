<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use Whity\Sdk\Contribute\WorkspaceExportPart;

/** A plugin that keeps data of its own, and its export part when it has one (WHIT-1367). */
final class ExportPlugin
{
    public function __construct(
        public readonly string $name,
        public readonly string $slug,
        public readonly ?WorkspaceExportPart $part,
    ) {
    }
}
