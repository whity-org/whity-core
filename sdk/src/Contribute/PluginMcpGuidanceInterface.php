<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Mcp\McpToolContext;

/**
 * Tell an AI app how to do your product's jobs: which tools, in which order,
 * and what to leave alone (SDK 1.302, WHIT-2353).
 *
 * Without it an app searches, reads an operation in full, calls it, and
 * searches again. With it, it starts with the right tool.
 *
 * ```php
 * public function getMcpGuidance(): array
 * {
 *     return [[
 *         'id'   => '',                          // your root toolset, as in getMcpToolsets()
 *         'jobs' => [
 *             'new-order' => [
 *                 'when'  => ['en' => 'a new order', 'ar' => 'طلب جديد'],
 *                 'tools' => ['bakery_take_order', 'bakery_plan_baking'],
 *                 'how'   => ['en' => 'Ask for the items, day and customer in one message, then send the whole order once.',
 *                             'ar' => 'اسأل عن الأصناف واليوم والزبون في رسالة واحدة، ثم أرسل الطلب كاملًا مرة واحدة.'],
 *             ],
 *         ],
 *         'avoid' => [
 *             'one-by-one' => ['en' => 'Adding items one at a time', 'ar' => 'إضافة الأصناف واحدًا واحدًا'],
 *         ],
 *         'next' => [
 *             'to-bake' => ['en' => '{count} orders wait to be baked', 'ar' => 'طلبات تنتظر الخبز: {count}', 'tool' => 'bakery_plan_baking'],
 *         ],
 *     ]];
 * }
 *
 * public function chooseMcpGuidance(string $toolset, McpToolContext $caller): array
 * {
 *     return ['jobs' => ['new-order'], 'avoid' => ['one-by-one'],
 *             'next' => ['id' => 'to-bake', 'numbers' => ['count' => $this->waiting($caller->tenantId)]]];
 * }
 * ```
 *
 * THE WORDS ARE FIXED, THE CHOICE IS LIVE. {@see self::getMcpGuidance()} holds
 * every text, in your code. {@see self::chooseMcpGuidance()} is asked for each
 * caller and answers only with ids from it, in the order that matters most, and
 * whole numbers. So a name, a title or a note somebody typed can't end up in
 * what an assistant takes as instructions, and a stranger can't give it orders.
 *
 * WHAT THE HOST DOES WITH IT
 * - `init_session` gives the chosen jobs, what to avoid and where the work stands.
 * - Your own address (`/mcp/<your toolset>`) also says the jobs when an app
 *   connects, in English, because some apps never call `init_session`.
 * - A line is left out when this caller can't reach a tool it names, in `tools`
 *   or in the words themselves. So write a tool's real name, or describe the step.
 * - Guidance gives no rights and never says a person agreed to something: every
 *   call is checked and asked about as before.
 * - `chooseMcpGuidance()` runs read-only and with a time limit. When it fails,
 *   the caller gets Whity's general lines only. Keep it to a count or two.
 *
 * LIMITS, for each language: a job's `when` and `how` together
 * {@see self::MAX_JOB_WORDS} words, an `avoid` line {@see self::MAX_AVOID_WORDS},
 * a `next` line {@see self::MAX_NEXT_WORDS}. At most {@see self::MAX_JOBS} jobs
 * and {@see self::MAX_AVOID} `avoid` lines are said to one caller: the first you
 * choose. A bad entry is dropped alone, with a logged reason.
 */
interface PluginMcpGuidanceInterface
{
    public const MAX_JOBS        = 3;
    public const MAX_JOB_TOOLS   = 5;
    public const MAX_JOB_WORDS   = 40;
    public const MAX_AVOID       = 3;
    public const MAX_AVOID_WORDS = 14;
    public const MAX_NEXT_WORDS  = 19;

    /**
     * Every text you may use, by toolset. `id` is relative to your root toolset,
     * as in {@see \Whity\Sdk\PluginMcpToolsetsInterface}; empty is the root. The
     * keys of `jobs`, `avoid` and `next` are your own ids. `when` completes "When
     * the person wants …". `{name}` in a `next` text takes the whole number of
     * that name from `chooseMcpGuidance()`.
     *
     * @return list<array{
     *     id?: string,
     *     jobs?: array<string, array{when: array{en: string, ar: string}, tools: list<string>, how?: array{en: string, ar: string}}>,
     *     avoid?: array<string, array{en: string, ar: string}>,
     *     next?: array<string, array{en: string, ar: string, tool?: string}>
     * }>
     */
    public function getMcpGuidance(): array;

    /**
     * Which of them fit this caller now, by what the person may do, the kind of
     * workspace and where their work stands. An empty array says nothing.
     *
     * @param string $toolset the `id` given in getMcpGuidance()
     * @return array{jobs?: list<string>, avoid?: list<string>, next?: array{id: string, numbers?: array<string, int>}}
     */
    public function chooseMcpGuidance(string $toolset, McpToolContext $caller): array;
}
