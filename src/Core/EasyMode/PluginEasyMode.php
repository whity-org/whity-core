<?php

declare(strict_types=1);

namespace Whity\Core\EasyMode;

use Whity\Sdk\Contribute\PluginEasyModeInterface;

/**
 * Reads what a plugin declares for easy mode (SDK 1.252, WHIT-1820,
 * {@see PluginEasyModeInterface}). Everything in it is runtime data whatever its
 * declared shape, so every field is checked; a bad part is left out alone.
 */
final class PluginEasyMode
{
    private const LABEL_MAX = 40;
    private const LINE_MAX = 60;

    private function __construct()
    {
    }

    /**
     * @param array<mixed>               $declared
     * @param list<string>               $permissions the plugin's own
     * @param array<string, string|null> $getRoutes   its GET routes and the permission each needs
     * @param list<string>               $screens     its screens' ids
     * @param list<string>               $roles       its roles' names
     * @return array{array{actions: list<array{id: string, label: array{en: string, ar: string}, line: array{en: string, ar: string}|null, icon: string|null, permission: string, href: string}>, next: array{source: string, permission: string}|null, startsEasy: list<string>, own: bool}, list<string>} what is kept, and why the rest isn't
     */
    public static function read(array $declared, array $permissions, array $getRoutes, array $screens, array $roles): array
    {
        $problems = [];
        foreach (array_diff(array_map('strval', array_keys($declared)), ['actions', 'next', 'startsEasy', 'own']) as $key) {
            $problems[] = "{$key}: unknown key";
        }

        $actions = [];
        $rawActions = $declared['actions'] ?? [];
        if (!is_array($rawActions)) {
            $problems[] = 'actions: must be a list';
            $rawActions = [];
        }
        foreach ($rawActions as $i => $action) {
            $problem = self::actionProblem($action, $permissions, $screens);
            if ($problem === null && is_array($action) && in_array($action['id'], array_column($actions, 'id'), true)) {
                $problem = 'id is used twice';
            }
            if ($problem === null && count($actions) >= PluginEasyModeInterface::MAX_ACTIONS) {
                $problem = 'at most ' . PluginEasyModeInterface::MAX_ACTIONS . ' actions';
            }
            if ($problem !== null || !is_array($action)) {
                $problems[] = "actions[{$i}]: {$problem}";
                continue;
            }
            $path = trim((string) ($action['path'] ?? ''), '/');
            $actions[] = [
                'id' => (string) $action['id'],
                'label' => self::words($action['label']),
                'line' => isset($action['line']) ? self::words($action['line']) : null,
                'icon' => isset($action['icon']) ? (string) $action['icon'] : null,
                'permission' => (string) $action['permission'],
                'href' => '/admin/x/' . $action['screen'] . ($path === '' ? '' : '/' . $path),
            ];
        }

        $next = null;
        $rawNext = $declared['next'] ?? null;
        if ($rawNext !== null) {
            $source = is_array($rawNext) ? ($rawNext['source'] ?? null) : null;
            $permission = is_array($rawNext) ? ($rawNext['permission'] ?? null) : null;
            if (is_string($source) && is_string($permission) && in_array($permission, $permissions, true) && !str_contains($source, '{') && ($getRoutes[$source] ?? null) === $permission) {
                $next = ['source' => $source, 'permission' => $permission];
            } else {
                $problems[] = 'next: a GET route of this plugin with no parameters, under one of its own permissions';
            }
        }

        $startsEasy = [];
        $rawRoles = $declared['startsEasy'] ?? [];
        foreach (is_array($rawRoles) ? $rawRoles : [$rawRoles] as $i => $role) {
            if (is_string($role) && in_array($role, $roles, true)) {
                $startsEasy[] = $role;
            } else {
                $problems[] = "startsEasy[{$i}]: not one of this plugin's roles";
            }
        }

        $own = $declared['own'] ?? false;
        if (!is_bool($own)) {
            $problems[] = 'own: must be true or false';
        }

        return [['actions' => $actions, 'next' => $next, 'startsEasy' => $startsEasy, 'own' => $own === true], $problems];
    }

    /**
     * @param list<string> $permissions
     * @param list<string> $screens
     */
    private static function actionProblem(mixed $action, array $permissions, array $screens): ?string
    {
        if (!is_array($action)) {
            return 'must be an object';
        }
        $path = $action['path'] ?? '';

        return match (true) {
            !self::matches('/^[a-z][a-z0-9-]{0,40}$/D', $action['id'] ?? null) => 'id: lowercase letters, digits and dashes, a letter first',
            !self::isWords($action['label'] ?? null, self::LABEL_MAX) => 'label: in English and Arabic, at most ' . self::LABEL_MAX . ' characters',
            isset($action['line']) && !self::isWords($action['line'], self::LINE_MAX) => 'line: in English and Arabic, at most ' . self::LINE_MAX . ' characters',
            isset($action['icon']) && !self::matches('/^[a-z0-9-]{1,64}$/D', $action['icon']) => 'icon: an icon name',
            !in_array($action['permission'] ?? null, $permissions, true) => "permission: one of this plugin's own",
            !in_array($action['screen'] ?? null, $screens, true) => "screen: one of this plugin's screens",
            !is_string($path) || preg_match('#^[A-Za-z0-9_\-/.]{0,120}$#D', $path) !== 1 || str_contains($path, '..') => 'path: an address under the screen',
            default => null,
        };
    }

    private static function matches(string $pattern, mixed $value): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }

    private static function isWords(mixed $value, int $max): bool
    {
        if (!is_array($value)) {
            return false;
        }
        foreach (['en', 'ar'] as $language) {
            $text = $value[$language] ?? null;
            if (!is_string($text) || trim($text) === '' || mb_strlen(trim($text)) > $max) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $value checked by {@see isWords()}
     * @return array{en: string, ar: string}
     */
    private static function words(array $value): array
    {
        return ['en' => trim((string) $value['en']), 'ar' => trim((string) $value['ar'])];
    }
}
