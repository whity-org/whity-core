<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Keys;

/**
 * Why a feed request was not answered: a status, an OData error code, a
 * message written for the person setting up the tool, and for a 429 how many
 * seconds to wait (WHIT-1470).
 */
final class FeedRefusal
{
    public function __construct(
        public readonly int $status,
        public readonly string $code,
        public readonly string $message,
        public readonly ?int $retryAfter = null,
        public readonly bool $challenge = false,
    ) {
    }
}
