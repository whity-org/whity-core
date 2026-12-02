<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

/**
 * A feed request the feed will not answer, with the status and a plain
 * message written to be shown to the person who set up the tool (DF.5).
 *
 * 400 for a request that is wrong (an unknown column, a value of the wrong
 * type, a cursor that was edited), 501 for one that is valid OData the feed
 * does not do (a function in `$filter`, `$skip`, `$expand`).
 */
final class FeedQueryException extends \RuntimeException
{
    private function __construct(public readonly int $status, public readonly string $clientMessage)
    {
        parent::__construct($clientMessage);
    }

    public static function badRequest(string $message): self
    {
        return new self(400, $message);
    }

    public static function notImplemented(string $message): self
    {
        return new self(501, $message);
    }
}
