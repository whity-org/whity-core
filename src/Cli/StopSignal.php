<?php

declare(strict_types=1);

namespace Whity\Cli;

/**
 * Whether the container was asked to stop (WHIT-2033). `docker stop` and every
 * deploy send SIGTERM; a worker that listens takes nothing new, finishes what it
 * has and ends by itself, within the `stop_grace_period` of its Compose service.
 *
 * Without ext-pcntl (Windows, a PHP somebody built) nothing listens and PHP is
 * ended at once, as before.
 */
final class StopSignal
{
    private bool $asked = false;

    public static function listen(): self
    {
        $signal = new self();
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            // Only a note: whatever is running goes on.
            $note = static function () use ($signal): void {
                $signal->asked = true;
            };
            pcntl_signal(SIGTERM, $note);
            pcntl_signal(SIGINT, $note);
        }

        return $signal;
    }

    public function asked(): bool
    {
        return $this->asked;
    }
}
