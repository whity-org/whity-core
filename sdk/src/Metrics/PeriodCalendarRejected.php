<?php

declare(strict_types=1);

namespace Whity\Sdk\Metrics;

use Whity\Sdk\SdkException;

/**
 * A period calendar the host would not keep (SDK 1.224, #2863): periods that
 * overlap, too many of them, no workspace in context, or a calendar still used
 * by a KPI. The message says what to change.
 */
final class PeriodCalendarRejected extends \RuntimeException implements SdkException
{
}
