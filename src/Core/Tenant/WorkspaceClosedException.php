<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

/** The workspace a request or a job is for is closing or deleted, so nothing runs in it (WHIT-1368). */
final class WorkspaceClosedException extends \RuntimeException
{
    public function __construct(public readonly int $tenantId)
    {
        parent::__construct('The workspace is closed');
    }
}
