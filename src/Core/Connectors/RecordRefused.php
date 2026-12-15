<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

/** Whity can't save what a connection brought for one record; the sentence goes in the sync log (WHIT-1583). */
final class RecordRefused extends \RuntimeException
{
}
