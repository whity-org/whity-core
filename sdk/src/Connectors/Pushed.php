<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/** What the other side answered to {@see Connector::push()} (SDK 1.214). */
final class Pushed
{
    public function __construct(
        public readonly string $externalId,
        public readonly string $version = '',
    ) {
        if ($externalId === '' || strlen($externalId) > 255) {
            throw new \InvalidArgumentException('Pushed: the id is 1 to 255 bytes.');
        }
    }
}
