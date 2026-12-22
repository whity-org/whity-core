<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * Ship skins with a plugin (SDK 1.238, WHIT-1722).
 *
 * A skin is a folder: `skin.json` (schemas/skin/v1.json) and an `assets/`
 * folder with its fonts and artwork. It is data, never CSS or scripts, and
 * holds a theme v1 body unchanged, so a plugin that ships a skin needs no
 * separate {@see PluginThemesInterface} entry for the same look.
 *
 * The host checks each folder when the plugin loads
 * ({@see \Whity\Sdk\Skin\SkinValidator::folder()}) and drops one with
 * problems, with the reasons in the log. A person chooses a skin; a plugin
 * never applies one itself.
 *
 * ```php
 * public function getSkins(): array
 * {
 *     return [__DIR__ . '/skin'];
 * }
 * ```
 *
 * A plugin declared in `plugin.json` lists them there instead: `"skins": ["skin"]`.
 */
interface PluginSkinsInterface
{
    /** @return list<string> Absolute paths of skin folders. */
    public function getSkins(): array;
}
