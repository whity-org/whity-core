<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

/** UTC times as the learning tables store them. */
final class Clock
{
    public static function at(?\DateTimeImmutable $at = null): string
    {
        return ($at ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
