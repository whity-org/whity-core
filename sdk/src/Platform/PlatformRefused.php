<?php

declare(strict_types=1);

namespace Whity\Sdk\Platform;

/** A platform call the host refused (SDK 1.198). `reason` is a short code such as `not_found`. */
final class PlatformRefused extends \RuntimeException implements \Whity\Sdk\SdkException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
