<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Settings\SettingAnswer;
use Whity\Sdk\Settings\SettingChange;

/**
 * A plugin that answers before one of its own settings changes (SDK 1.289,
 * WHIT-2114).
 *
 * Core asks when a person, an API script or an AI app changes a setting you
 * declared with `admin => true`, on the settings screen or its API. You are
 * asked only about your own keys, all of them in one request before anything
 * is written. Answer:
 *
 * - {@see SettingAnswer::fine()}: it is saved.
 * - {@see SettingAnswer::warn()}: the person sees your words and must confirm;
 *   only then is it saved.
 * - {@see SettingAnswer::refuse()}: nothing in the request is saved, and the
 *   person sees your words. Use it when the change would make stored data
 *   wrong, for example a currency setting while amounts exist that have no
 *   currency of their own.
 *
 * Answer quickly: read, change nothing. A throw, or an answer slower than
 * 2 seconds, counts as no answer, and nothing is saved; the platform operator
 * can still save it. Core never changes your stored data for you.
 *
 * You are not asked when your own code saves through
 * {@see \Whity\Sdk\Settings\PluginSettingsStore}: check there yourself.
 * {@see \Whity\Sdk\Hooks\Events::PLUGIN_SETTINGS_CHANGED} still tells you
 * after any change.
 */
interface PluginSettingsGuardInterface
{
    public function settingChanging(SettingChange $change): SettingAnswer;
}
