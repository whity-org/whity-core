<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * What a plugin adds to easy mode (SDK 1.252, WHIT-1820): the mode with large
 * text and a few big buttons that a person can choose for themselves.
 *
 * ```php
 * public function getEasyMode(): array
 * {
 *     return [
 *         'actions' => [[
 *             'id' => 'courses',
 *             'label' => ['en' => 'Open my courses', 'ar' => 'فتح دوراتي'],
 *             'line' => ['en' => 'Lessons and homework', 'ar' => 'الدروس والواجبات'],
 *             'icon' => 'book',
 *             'permission' => 'learnco_courses:read',
 *             'screen' => 'learnco-courses',
 *         ]],
 *         'next' => ['source' => '/api/learnco-courses/easy-next', 'permission' => 'learnco_courses:read'],
 *         'startsEasy' => ['Learnco teacher'],
 *     ];
 * }
 * ```
 *
 * `actions`: up to four big actions for easy mode's Home, each opening one of
 * the plugin's own screens (`path` is an address under that screen). Listed
 * only to people who hold `permission`. Home has four places: where core has
 * enough of its own, two are for plugins, in load order.
 *
 * `next`: one GET route of the plugin, under the same `permission`, that says
 * what is next for the person asking:
 *
 * ```json
 * {"data": [{"id": "homework-12", "title": "Homework is waiting", "line": "Grade 4, 12 answers",
 *            "action": "See the homework", "path": "/admin/x/learnco-courses/12",
 *            "kind": "waiting", "at": "2026-12-23T09:00:00Z"}]}
 * ```
 *
 * `kind` is one of {@see self::KINDS}. Home shows one thing: the first kind that
 * has something, and in it the oldest, core's own included (`soon` counts from
 * now to an hour ahead). `title`, `line` and `action` are already in the
 * person's language, and `path` starts with `/`. Answer a few rows, quickly: a
 * route that fails or takes longer than three seconds is left out.
 *
 * `startsEasy`: names of the plugin's own roles
 * ({@see PluginRolesInterface::getRoles()}) whose people start in easy mode
 * while neither they, their workspace nor the installation chose.
 *
 * `own`: true when the plugin brings an easy mode of its own, with its own
 * question. In a workspace where the plugin is on, core then asks nothing, never
 * shows its easy frame and leaves Easy or Full out of My settings, so nobody
 * meets two easy modes. What the person chose stays with their account and
 * holds in their other workspaces.
 *
 * A bad part is left out alone, with a logged reason, and the plugin keeps
 * loading. Easy versions of screens are `easyScreens` in the plugin's web
 * extension, and {@see \Whity\Sdk\Easy\EasyMode} reads a person's mode.
 */
interface PluginEasyModeInterface
{
    /** The most actions one plugin may add. */
    public const MAX_ACTIONS = 4;

    /** What a row of `next` can be, in the order Home shows them. */
    public const KINDS = ['waiting', 'soon', 'unanswered', 'unfinished'];

    /**
     * `label` is at most 40 characters in each language and `line` at most 60.
     *
     * @return array{
     *     actions?: list<array{
     *         id: string,
     *         label: array{en: string, ar: string},
     *         line?: array{en: string, ar: string},
     *         icon?: string,
     *         permission: string,
     *         screen: string,
     *         path?: string
     *     }>,
     *     next?: array{source: string, permission: string},
     *     startsEasy?: list<string>,
     *     own?: bool
     * }
     */
    public function getEasyMode(): array;
}
