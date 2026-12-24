<?php

declare(strict_types=1);

namespace Whity\Auth;

use Closure;

/**
 * What becomes of the caller's own session when they leave a workspace
 * (WHIT-1366), worked out before they leave: afterwards their token is refused.
 */
final class LeavingSession
{
    /** @param (Closure(): ?int)|null $move Puts the session in the person's next workspace; null when they have none it may enter. */
    public function __construct(
        /** The session is in the workspace being left. */
        public readonly bool $isHere = false,
        /** An app that holds its own tokens can't be handed new ones here. */
        public readonly bool $mustSwitchFirst = false,
        private readonly ?Closure $move = null,
    ) {
    }

    /** @return int|null The workspace the session is in now, when it moved. */
    public function moveOn(): ?int
    {
        return $this->move === null ? null : ($this->move)();
    }
}
