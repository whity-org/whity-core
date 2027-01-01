<?php

declare(strict_types=1);

namespace Whity\Core\Convening;

use RuntimeException;

/**
 * A convening request that is not acceptable — the 422 of this subsystem.
 *
 * Carries its client-facing text in a SEPARATE PROPERTY rather than in
 * `getMessage()`, exactly as {@see \Whity\Core\TimeWindow\WindowRejectedException}
 * and {@see \Whity\Core\Document\Routing\RoutingRejectedException} do, and for
 * the reason WC-186 records: a handler that returns `$e->getMessage()` to a
 * caller will one day return the message of an exception nobody wrote for a
 * caller. Giving the safe text its own field makes "only text written FOR a
 * caller reaches a caller" structural instead of a habit every catch site has to
 * remember.
 *
 * Every message here names WHAT WAS REFUSED AND WHY, and where there is an
 * obvious next move it says that too. A refusal a person cannot act on is a dead
 * end wearing a status code.
 */
final class ConveningRejectedException extends RuntimeException
{
    /** @param array<string, string|int> $details what a screen words it by: `code`, and the values it needs (#3480) */
    private function __construct(public readonly string $clientMessage, public readonly array $details = [])
    {
        parent::__construct($clientMessage);
    }

    /** @param array<string, string|int> $details {@see $details} */
    public static function because(string $clientMessage, array $details = []): self
    {
        return new self($clientMessage, $details);
    }
}
