<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

/** This workspace may not be purged at all: it is open, before its date, or System (WHIT-1368). */
final class PurgeRefused extends \RuntimeException
{
}
