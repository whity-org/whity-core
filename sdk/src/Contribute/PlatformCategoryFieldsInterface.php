<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * Fields a plugin adds to a platform's categories (SDK 1.198, WHIT-1519, design
 * section 45 §4.5), filled in by the platform's owner: a delivery plugin's
 * "How long it keeps", say.
 *
 * The value is kept on the category as `<your plugin>.<key>` and comes with
 * `GET /api/platform/categories`. At most 10 fields. They show while your plugin
 * is on in the owner's workspace; values are kept while it is off.
 */
interface PlatformCategoryFieldsInterface
{
    public const MAX_FIELDS = 10;

    /** @return list<\Whity\Sdk\Platform\PlatformField> */
    public function getPlatformCategoryFields(): array;
}
