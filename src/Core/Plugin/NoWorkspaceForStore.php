<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

/** {@see NeedsWorkspace}, as the \LogicException the SDK promises there. */
final class NoWorkspaceForStore extends \LogicException implements NeedsWorkspace
{
}
