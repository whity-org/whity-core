<?php

declare(strict_types=1);

namespace Whity\Sdk\I18n;

/**
 * How the workspace the code runs in writes its dates (SDK 1.262, WHIT-1837):
 * `$ctx->dates()`. Needs no declaration.
 *
 * ```php
 * $ctx->dates()->arabicMonths()->date($day);   // "6 ديسمبر 2026", or "6 كانون الأول 2026"
 * ```
 *
 * The workspace comes from the request or the job at the moment of each call.
 * Outside a workspace it answers for the installation.
 */
interface WorkspaceDates
{
    /**
     * The workspace's country as an ISO 3166 code such as `JO`, or null when it
     * isn't known. There is no setting of its own: it is the country in the main
     * language when that is Arabic with one (`ar-JO`), else the time zone's.
     */
    public function country(): ?string;

    /** The Arabic month names the workspace uses, the same ones the host prints. */
    public function arabicMonths(): ArabicMonths;
}
