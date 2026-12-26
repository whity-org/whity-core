<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Settings\SettingAnswer;
use Whity\Sdk\Settings\SettingChange;

/**
 * A plugin that answers before one of its own settings changes (SDK 1.284,
 * WHIT-2114).
 *
 * Core asks when a person, an API script or an AI app changes a setting you
 * declared with `admin => true`, on the settings screen or its API, and only
 * when the value in effect changes (see {@see SettingChange::$afterInEffect}).
 * You are asked only about your own keys, all of them in one request, before
 * anything is written and outside any database transaction. Answer:
 *
 * - {@see SettingAnswer::fine()}: it is saved.
 * - {@see SettingAnswer::warn()}: the person sees your words and must confirm;
 *   only then is it saved.
 * - {@see SettingAnswer::refuse()}: nothing in the request is saved, and the
 *   person sees your words. Use it when the change would make stored data
 *   wrong, for example a currency setting while amounts exist that have no
 *   currency of their own.
 *
 * Answer quickly: read, change nothing. You are called inside a read-only
 * database transaction that is rolled back afterwards, so a write fails; on
 * PostgreSQL a query slower than 2 seconds is also cut off. A throw counts as
 * no answer, and nothing is saved; your exception's words are never logged.
 * Core cannot stop PHP code that runs long without the database: it measures
 * your time once you return, and an answer that took longer than 2 seconds
 * also counts as no answer. The platform operator can still save a change with
 * no answer. Core never changes your stored data for you.
 *
 * Do not start a transaction of your own: you already run inside one, and
 * starting another fails with "already active", which counts as no answer.
 *
 * Only a person confirms. A warning, or no answer, stops a change an AI app or
 * an API key asked for: it gets the answer 409, with your words, and is told a
 * person must make the change on the settings page. It cannot confirm, or save
 * without an answer. (No API key reaches settings today; this holds if one
 * ever does.) An AI app's request a person approved on the Approvals
 * page still runs as the AI app, so it ends the same way, and the approver
 * reads your words in its result.
 *
 * When the deployment's value changes ({@see SettingChange::forEveryWorkspace()}),
 * answer for every workspace without a value of its own; never name one.
 *
 * You are not asked:
 *
 * - while your plugin is switched off for the workspace: your settings there
 *   cannot be changed meanwhile, so your data still fits them when it comes
 *   back. Blocked or removed, your settings are not offered at all;
 * - when your own code saves through
 *   {@see \Whity\Sdk\Settings\PluginSettingsStore}: check there yourself.
 *
 * No other part of core writes your settings: the command line and workspace
 * setup write core's own settings only, and a workspace export only reads.
 * {@see \Whity\Sdk\Hooks\Events::PLUGIN_SETTINGS_CHANGED} still tells you
 * after any change.
 */
interface PluginSettingsGuardInterface
{
    public function settingChanging(SettingChange $change): SettingAnswer;
}
