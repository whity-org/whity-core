<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

/**
 * A route that takes over from another one (WHIT-1714), given to
 * {@see DocumentRouter::issueOnSubject()}.
 *
 * The route is then issued quietly: no notification, email, effect, webhook or
 * completion event, because nothing happened to the person's form except that
 * the office moved it. The trail's first entry names who moved it, while people
 * are still resolved from whoever raised the old route.
 */
final class RouteReplacement
{
    public function __construct(
        /** Who moved it; null for an operator on the server. */
        public readonly ?int $movedBy,
        /**
         * The author, when the old route was waiting for their changes: the new
         * one then waits for them too, and starts once they send it again.
         */
        public readonly ?int $waitsForAuthor,
    ) {
    }
}
