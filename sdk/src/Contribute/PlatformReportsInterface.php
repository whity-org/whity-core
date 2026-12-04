<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * Reports a plugin adds to a platform's console (SDK 1.198, WHIT-1519, design
 * section 45 §4.5). People with `platform:read` in the owner's workspace see
 * them while your plugin is on there.
 */
interface PlatformReportsInterface
{
    /** @return list<\Whity\Sdk\Platform\PlatformReport> */
    public function getPlatformReports(): array;
}
