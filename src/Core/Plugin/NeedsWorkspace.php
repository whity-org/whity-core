<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

/** A plugin asked for something that lives in a workspace, and the call has none (WHIT-1994). */
interface NeedsWorkspace extends \Throwable
{
}
