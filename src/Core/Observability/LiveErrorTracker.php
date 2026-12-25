<?php

declare(strict_types=1);

namespace Whity\Core\Observability;

use Closure;
use Throwable;
use Whity\Core\Log\ScrubbedErrorLog;

/**
 * Reads the error-tracking settings when an error happens (WHIT-1761).
 *
 * A worker lives for hours, so a tracker chosen once at start would keep
 * collecting nothing long after an operator turned collecting on. Errors are
 * rare, so reading a few settings for each one costs nothing.
 */
final class LiveErrorTracker implements ErrorTracker
{
    /**
     * @param Closure(): ErrorTracker $current Builds the tracker the settings ask for; may throw.
     * @param ErrorTracker            $last    The one to use until, and whenever, the settings can't be read.
     */
    public function __construct(private readonly Closure $current, private ErrorTracker $last)
    {
    }

    /** Whether an error happening now would be kept anywhere. */
    public function isCollecting(): bool
    {
        try {
            $this->last = ($this->current)();
        } catch (Throwable) {
            // The last known ones, as below.
        }

        return !$this->last instanceof NullErrorTracker;
    }

    /** @param array<string, mixed> $context */
    public function captureException(Throwable $e, array $context = []): void
    {
        try {
            $this->last = ($this->current)();
        } catch (Throwable $inner) {
            ScrubbedErrorLog::failure('[error-tracker] settings could not be read, using the last known ones', $inner);
        }
        $this->last->captureException($e, $context);
    }
}
