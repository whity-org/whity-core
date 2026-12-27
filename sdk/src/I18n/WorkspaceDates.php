<?php

declare(strict_types=1);

namespace Whity\Sdk\I18n;

/**
 * How the workspace the code runs in writes its dates (SDK 1.262, WHIT-1837),
 * and which day it is there (SDK 1.273, WHIT-1951): `$ctx->dates()`. Needs no
 * declaration.
 *
 * ```php
 * $ctx->dates()->arabicMonths()->date($day);   // "6 ديسمبر 2026", or "6 كانون الأول 2026"
 * $ctx->dates()->timeZone();                   // "Asia/Amman"
 * $ctx->dates()->today();                      // 2026-12-25, the start of the day in Asia/Amman
 * ```
 *
 * Never work out "today" in UTC or in the server's zone: at 00:30 in Amman it is
 * still yesterday in UTC. Ask `today()`.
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

    /**
     * The workspace's IANA time zone name, such as `Asia/Amman` (1.273). There is
     * no setting of its own: it is the workspace's Time zone setting, else the
     * installation's, else `UTC`. The host's template engine reads the same one.
     */
    public function timeZone(): string;

    /**
     * Today in the workspace: the first moment of the current day, in
     * {@see timeZone()} (1.273). That is 00:00, except on a day whose clocks
     * jump forward at midnight (in some zones), when it is 01:00; the date is
     * right either way. Compare it with `format('Y-m-d')`, or add days with
     * `modify('+1 day')`; it stays in the workspace's zone.
     *
     * Each call reads the workspace's settings: call it once per request or job
     * and keep the value, not once per row.
     */
    public function today(): \DateTimeImmutable;
}
