<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

/** {@see NeedsWorkspace}, as the \RuntimeException the SDK promises there. */
final class NoWorkspaceInScope extends \RuntimeException implements NeedsWorkspace
{
}
