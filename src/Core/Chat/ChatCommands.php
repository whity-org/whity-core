<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use Whity\Auth\RoleChecker;
use Whity\Core\PluginLoader;
use Whity\Sdk\Contribute\PluginChatCommandsInterface;

/**
 * The commands plugins add to team chat (design section 47 §6, WHIT-1503,
 * {@see PluginChatCommandsInterface}). Whity's own are the web app's.
 *
 * A person sees those they hold the permission for, in a workspace where the
 * plugin is on. The browser calls the plugin's route itself, which checks the
 * permission again.
 */
final class ChatCommands
{
    private const NAME = '/^[a-z][a-z0-9-]{1,23}$/D';
    private const KEYS = ['name', 'description', 'hint', 'permission', 'route'];

    public function __construct(
        private readonly PluginLoader $plugins,
        private readonly RoleChecker $roles,
    ) {
    }

    /** @return list<array{name: string, plugin: array{en: string, ar: string}, description: array{en: string, ar: string}, hint: array{en: string, ar: string}|null, route: string}> */
    public function forPerson(int $tenantId, ChatViewer $viewer): array
    {
        if ($viewer->isAgent()) {
            return [];
        }
        $names = $this->plugins->getDisplayNames();
        $out = [];
        foreach ($this->plugins->getChatCommands() as $c) {
            if ($this->roles->hasPermissionForProfile($viewer->profileId, $c['permission'], $tenantId)) {
                $out[] = [
                    'name' => $c['name'],
                    'plugin' => $names[$c['plugin']] ?? ['en' => $c['plugin'], 'ar' => $c['plugin']],
                    'description' => $c['description'],
                    'hint' => $c['hint'],
                    'route' => $c['route'],
                ];
            }
        }

        return $out;
    }

    /**
     * What is wrong with one command as the plugin declared it, apart from its
     * permission and route, which only the loader can check.
     *
     * @return list<string>
     */
    public static function errors(mixed $command): array
    {
        if (!is_array($command)) {
            return ['must be an object'];
        }
        $errors = [];
        foreach (array_diff(array_keys($command), self::KEYS) as $key) {
            $errors[] = "{$key}: unknown key";
        }
        $name = $command['name'] ?? null;
        if (!is_string($name) || preg_match(self::NAME, $name) !== 1) {
            $errors[] = 'name: 2 to 24 lowercase letters, digits and dashes, a letter first';
        } elseif (in_array($name, PluginChatCommandsInterface::RESERVED, true)) {
            $errors[] = "name: {$name} is Whity's own";
        }
        if (!self::words($command['description'] ?? null, 80)) {
            $errors[] = 'description: needs en and ar, each up to 80 characters';
        }
        if (isset($command['hint']) && !self::words($command['hint'], 40)) {
            $errors[] = 'hint: needs en and ar, each up to 40 characters';
        }

        return $errors;
    }

    private static function words(mixed $label, int $max): bool
    {
        foreach (['en', 'ar'] as $language) {
            $text = is_array($label) ? ($label[$language] ?? null) : null;
            if (!is_string($text) || trim($text) === '' || mb_strlen($text) > $max) {
                return false;
            }
        }

        return true;
    }
}
