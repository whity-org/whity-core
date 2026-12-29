<?php

declare(strict_types=1);

namespace Whity\Core\Plugin\Tenant;

/**
 * The record is no longer the version the caller opened (WHIT-1986). Nothing
 * was written; {@see self::$row} is the record as it is now.
 */
final class RecordChangedException extends \RuntimeException
{
    /** @param array<string, mixed> $row as {@see TenantRecordRepository::find()} gives it */
    public function __construct(public readonly array $row)
    {
        parent::__construct('The record was changed after it was opened.');
    }
}
