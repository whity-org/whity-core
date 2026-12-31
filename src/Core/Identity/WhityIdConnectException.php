<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

/**
 * Connecting this installation to Whity ID failed (WHIT-1623). The message is one of the
 * connector's own fixed sentences, safe to show the operator; the status says whose problem it
 * is (422 something to fix here, 403 who, 409 not connected, 502 Whity ID). `why` is the fixed
 * code a screen words it by in the reader's language (#3480).
 */
final class WhityIdConnectException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 502, public readonly string $why = 'whity_id_failed')
    {
        parent::__construct($message);
    }

    public function clientMessage(): string
    {
        return $this->getMessage();
    }
}
