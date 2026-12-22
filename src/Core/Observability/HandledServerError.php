<?php

declare(strict_types=1);

namespace Whity\Core\Observability;

/**
 * A 5xx a handler answered itself, for the error list (WHIT-1761).
 *
 * The handler caught the failure, so what is always known is which route
 * answered what. Its cause is `getPrevious()` when the handler logged it with
 * {@see \Whity\Core\Log\ScrubbedErrorLog::failure()}; otherwise the cause is in
 * the server's log beside the same reference.
 */
final class HandledServerError extends \RuntimeException
{
    /** @param ?string $route The registered pattern, never the address asked for: that can hold a token or a name. */
    public function __construct(public readonly int $status, string $method, ?string $route, ?string $error, ?\Throwable $cause = null)
    {
        $where = $method . ' ' . ($route ?? '(no route)');
        parent::__construct($where . ' answered ' . $status . ($error === null || $error === '' ? '' : ': ' . $error), 0, $cause);
        $this->file = $where;
        $this->line = 0;
    }
}
