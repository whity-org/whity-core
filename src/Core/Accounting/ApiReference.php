<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

/**
 * How a request's `idempotency_key` is kept with the document it made. The kind
 * of document is part of it, so an invoice and a bill may carry the same key (#3455).
 */
final class ApiReference
{
    private const LONGEST = 160;

    /** @return array{external_ref: ?string, earlier_ref: ?string} `earlier_ref` is how it was kept before */
    public static function of(string $kind, mixed $key): array
    {
        if (!is_string($key) || $key === '') {
            return ['external_ref' => null, 'earlier_ref' => null];
        }
        $earlier = 'api:' . $key;
        $ref = 'api:' . $kind . ':' . $key;
        if (mb_strlen($ref) > self::LONGEST && mb_strlen($earlier) <= self::LONGEST) {
            // A long key that was accepted before still is.
            $ref = 'api:' . $kind . ':sha256:' . hash('sha256', $key);
        }

        return ['external_ref' => $ref, 'earlier_ref' => $earlier];
    }
}
