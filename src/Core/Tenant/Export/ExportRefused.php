<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

/** Why a copy can't be asked for now (WHIT-1367). */
final class ExportRefused extends \RuntimeException
{
    public const RUNNING = 'export_running';
    public const TOO_SOON = 'export_too_soon';

    public function __construct(public readonly string $reason, public readonly ?string $nextAt = null)
    {
        parent::__construct($reason);
    }
}
