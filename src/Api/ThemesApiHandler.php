<?php

declare(strict_types=1);

namespace Whity\Api;

use Throwable;
use Whity\Core\Branding\MenuStyle;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Skin\SkinCompiler;
use Whity\Core\Skin\SkinLibrary;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Core\Theme\ThemeFonts;
use Whity\Core\Theme\ThemeImporter;
use Whity\Core\Theme\ThemeImportProblem;
use Whity\Core\Theme\ThemeLibrary;
use Whity\Core\Theme\ThemePackage;
use Whity\Core\Theme\ThemeRepository;
use Whity\Core\Theme\ThemeTokenExport;
use Whity\Core\Theme\ThemeTweaks;
use Whity\Core\Theme\ThemeValidator;

/**
 * The themes a workspace can choose, and importing a theme file (WHIT-1225,
 * TH.13, TH.14). Applying a theme is free: choosing one is the
 * `branding_theme` setting through `PATCH /api/settings`, like the main
 * colour. Making themes is free in core too (TH.25): converting from other
 * tools here, and the editor.
 *
 *   GET    /api/v1/themes            settings:read   the list, each with a preview
 *   GET    /api/v1/themes/export     settings:read   the theme in use as a file (TH.16)
 *   GET    /api/v1/themes/export/tokens  settings:read  the theme in use as CSS, JSON,
 *                                                    Tailwind or Flutter (TH.25)
 *   POST   /api/v1/themes/tokens     settings:write  a draft from the editor, the same way
 *   POST   /api/v1/themes            settings:write  import a theme file (JSON body);
 *                                                    `?check=1` only checks it and says
 *                                                    what a newer version changes
 *   POST   /api/v1/themes/convert    settings:write  turn shadcn CSS, a Tailwind @theme block
 *                                                    or Material Theme Builder JSON into a
 *                                                    theme file; nothing is saved (TH.25)
 *   GET    /api/v1/themes/{themeId}  settings:read   one theme's file, for the editor
 *   POST   /api/v1/themes/preview    settings:write  compile a draft for the live editor;
 *                                                    nothing is saved (TH.25)
 *   POST   /api/v1/themes/compare    settings:read   two themes side by side: what changes
 *                                                    and both previews (TH.25)
 *   POST   /api/v1/themes/package    settings:write  a theme as a store-ready plugin zip
 *                                                    for its publisher to submit (TH.25)
 *   GET    /api/v1/themes/{themeId}/versions                    settings:read   a theme's history
 *   GET    /api/v1/themes/{themeId}/versions/{version}          settings:read   one version's file
 *   POST   /api/v1/themes/{themeId}/versions/{version}/restore  settings:write  bring it back as
 *                                                    the next version (TH.25)
 *   DELETE /api/v1/themes/{themeId}  settings:write  remove an imported theme
 *
 * The free tweaks (TH.15: shape, density, font pair) are part of the
 * `branding_theme_overrides` setting, saved like the colour overrides.
 */
final class ThemesApiHandler
{
    private const MAX_BYTES = 32768;

    public function __construct(
        private readonly ThemeRepository $repository,
        private readonly SettingsService $settings,
        // SDK 1.125: the themes plugins ship (PluginLoader::getPluginThemes).
        private readonly ?\Closure $pluginThemes = null,
        // WHIT-1739: the skins plugins ship, listed beside the themes.
        private readonly SkinLibrary $skins = new SkinLibrary(),
    ) {
    }

    public function list(Request $request): Response
    {
        // The system tenant lists the themes for the installation's theme (the
        // global branding_theme): Whity's own, plugins' and, since WHIT-1553,
        // the ones it imported itself.
        return $this->inWorkspace(function (int $tenantId): Response {
            [$chosen, $seed, $overrides] = $this->adjustments($tenantId);

            $library = new ThemeLibrary($this->repository, $this->pluginThemes);
            $current = $chosen !== '' && $library->find($tenantId, $chosen) !== null ? $chosen : ThemeLibrary::DEFAULT_ID;
            $items = [];
            foreach ($library->available($tenantId) as $entry) {
                // Previews show the workspace's tweaks, as they show its main colour.
                $theme = ThemeTweaks::apply($entry['theme'], $overrides);
                $compiled = ThemeCompiler::compile($theme, $seed, $overrides);
                $items[] = [
                    'id' => $theme['id'],
                    'version' => $theme['version'],
                    'name' => $theme['name'],
                    'description' => $theme['description'] ?? null,
                    'author' => $theme['author']['name'] ?? null,
                    'source' => $entry['source'],
                    'plugin' => $entry['plugin'],
                    'signature_verified' => $entry['signature_verified'],
                    'current' => $theme['id'] === $current,
                    // The main colour replaces this theme's own colour (layer 4).
                    'main_color_replaces_seed' => $seed !== null && isset($theme['colour']['seeds']['primary']),
                    'fonts' => ['body' => ThemeFonts::name($compiled['fonts']['body'], false, $compiled['faces'] ?? []), 'heading' => ThemeFonts::name($compiled['fonts']['heading'], true, $compiled['faces'] ?? [])],
                    'preview' => [
                        'light' => self::swatch($compiled['light'], 'light'),
                        'dark' => self::swatch($compiled['dark'], 'dark'),
                        'radius' => $compiled['vars']['wy-radius-control'] ?? '10px',
                        'card_radius' => $compiled['vars']['wy-radius-card'] ?? '12px',
                    ],
                    'adjustments' => $compiled['adjustments'],
                ];
            }

            // TH.20: each pair with its CSS stacks, so the picker previews it in its own faces.
            $fonts = array_map(static fn (string $id): array => ['id' => $id, 'name' => ThemeFonts::name($id), 'stack' => ThemeFonts::stack($id), 'heading_stack' => ThemeFonts::stack($id, true)], ThemeFonts::ids());

            return Response::json(['data' => [
                'current' => $current,
                'themes' => $items,
                'skins' => $this->skins($tenantId),
                // WHIT-2332: who decides where the menu stands, and what was chosen.
                'menu' => MenuStyle::choice($this->settings, $tenantId) + [
                    'everywhere' => MenuStyle::everywhere($this->settings, $this->skins),
                    'styles' => MenuStyle::STYLES,
                ],
                // TH.15: what the workspace picked on top of the theme, null where it follows it.
                'tweaks' => ThemeTweaks::chosen($overrides),
                'options' => ['shape' => ThemeValidator::SHAPES, 'density' => ThemeValidator::DENSITIES, 'font' => $fonts],
                'colour_overrides' => [
                    'light' => is_array($overrides['light'] ?? null) && $overrides['light'] !== [] ? $overrides['light'] : new \stdClass(),
                    'dark' => is_array($overrides['dark'] ?? null) && $overrides['dark'] !== [] ? $overrides['dark'] : new \stdClass(),
                ],
            ]], 200);
        });
    }

    /**
     * WHIT-1739: the skins to choose from. Choosing one is the `branding_skin`
     * setting. `current` is what this level chose: '' is Whity's own look for
     * the installation, and the installation's skin for a workspace.
     *
     * @return array{current: string, installation: string, items: list<array<string, mixed>>, problems: list<array{plugin: string, skin: string, problem: string}>}
     */
    private function skins(int $tenantId): array
    {
        $workspace = $tenantId === 0 ? null : $tenantId;
        $items = [];
        foreach ($this->skins->available($workspace) as $skin) {
            $theme = SkinCompiler::compile($skin, fn (string $path): string => $this->skins->url($skin, $path))['theme'];
            $items[] = [
                'id' => $skin['id'],
                'version' => $skin['version'],
                'name' => $skin['name'],
                'description' => $skin['description'] ?? null,
                'preview' => [
                    'light' => self::swatch($theme['light'], 'light'),
                    'dark' => self::swatch($theme['dark'], 'dark'),
                    'radius' => $theme['vars']['wy-radius-control'] ?? '10px',
                    'card_radius' => $theme['vars']['wy-radius-card'] ?? '12px',
                ],
            ];
        }
        $key = SettingsRegistry::BRANDING_SKIN;
        $installation = $items === [] ? '' : trim($this->settings->getGlobal()[$key] ?? '');
        $own = match (true) {
            $items === [] => '',
            $tenantId === 0 => $installation,
            in_array($key, $this->settings->overriddenKeys($tenantId), true) => trim($this->settings->effective($tenantId)[$key] ?? ''),
            default => '',
        };

        return [
            // One that is gone, or off here, is not in use: the page shows the look without it.
            'current' => in_array($own, array_column($items, 'id'), true) ? $own : '',
            'installation' => $installation,
            'items' => $items,
            // WHIT-2201: only for the installation, whose plugins they are.
            'problems' => $tenantId === 0 ? $this->skins->problems() : [],
        ];
    }

    /** TH.16: the theme in use as a theme file, free, with everything the workspace set folded in. */
    public function export(Request $request): Response
    {
        return $this->inWorkspace(function (int $tenantId): Response {
            [$chosen, $seed, $overrides] = $this->adjustments($tenantId);
            $library = new ThemeLibrary($this->repository, $this->pluginThemes);
            $theme = ($chosen !== '' ? $library->find($tenantId, $chosen) : null) ?? $library->find($tenantId, ThemeLibrary::DEFAULT_ID)
                ?? ThemeLibrary::builtIn()[ThemeLibrary::DEFAULT_ID];
            $values = $tenantId === 0 ? $this->settings->getGlobal() : $this->settings->effective($tenantId);
            $file = ThemeTweaks::export($theme, $seed, $overrides, (string) ($values[SettingsRegistry::SITE_NAME] ?? ''));
            if (ThemeValidator::validate($file) !== []) {
                return Response::error('The theme in use could not be exported.', 500);
            }
            $name = preg_replace('/[^a-z0-9.-]/', '', (string) $file['id']) . '-' . (string) $file['version'] . '.json';

            return Response::json(['data' => ['theme' => $file, 'filename' => $name]], 200);
        });
    }

    /**
     * TH.25 (30-themes 11, 14.7): the theme in use, with everything the
     * workspace set, as resolved tokens for another tool. Free.
     */
    public function exportTokens(Request $request): Response
    {
        return $this->inWorkspace(function (int $tenantId) use ($request): Response {
            $format = (string) self::queryParam($request, 'format');
            if (!in_array($format, ThemeTokenExport::FORMATS, true)) {
                return Response::error('Choose css, json, tailwind or flutter.', 422);
            }
            [$chosen, $seed, $overrides] = $this->adjustments($tenantId);
            $library = new ThemeLibrary($this->repository, $this->pluginThemes);
            $theme = ($chosen !== '' ? $library->find($tenantId, $chosen) : null) ?? $library->find($tenantId, ThemeLibrary::DEFAULT_ID)
                ?? ThemeLibrary::builtIn()[ThemeLibrary::DEFAULT_ID];
            $values = $tenantId === 0 ? $this->settings->getGlobal() : $this->settings->effective($tenantId);
            $file = ThemeTweaks::export($theme, $seed, $overrides, (string) ($values[SettingsRegistry::SITE_NAME] ?? ''));
            if (ThemeValidator::validate($file) !== []) {
                return Response::error('The theme in use could not be exported.', 500);
            }

            return Response::json(['data' => ThemeTokenExport::export($file, $format)], 200);
        });
    }

    /** TH.25: a draft from the editor as resolved tokens, the same way; nothing is saved. */
    public function tokens(Request $request): Response
    {
        return $this->inWorkspace(function () use ($request): Response {
            $body = $request->getBody();
            if (strlen($body) > self::MAX_BYTES + 256) {
                return Response::error('The theme is too large.', 413);
            }
            $decoded = json_decode($body, true);
            $format = is_array($decoded) && is_string($decoded['format'] ?? null) ? $decoded['format'] : '';
            $theme = is_array($decoded) ? ($decoded['theme'] ?? null) : null;
            if (!in_array($format, ThemeTokenExport::FORMATS, true)) {
                return Response::error('Choose css, json, tailwind or flutter.', 422);
            }
            $errors = ThemeValidator::validate($theme);
            if ($errors !== [] || !is_array($theme)) {
                return Response::error('This theme can\'t be exported yet.', 422, ['theme' => implode(' ', array_slice($errors, 0, 5))]);
            }

            return Response::json(['data' => ThemeTokenExport::export($theme, $format)], 200);
        });
    }

    public function import(Request $request): Response
    {
        return $this->inWorkspace(function (int $tenantId) use ($request): Response {
            $body = $request->getBody();
            if (strlen($body) > self::MAX_BYTES) {
                return Response::error('The theme file is too large.', 413);
            }
            $decoded = json_decode($body, true);
            $theme = is_array($decoded) && is_array($decoded['theme'] ?? null) ? $decoded['theme'] : $decoded;
            $errors = ThemeValidator::validate($theme);
            if ($errors === [] && str_starts_with((string) $theme['id'], 'whity.')) {
                $errors[] = 'Theme ids starting with "whity." are Whity\'s own. Use your own name, like acme.harbour.';
            }
            if ($errors !== []) {
                return Response::error('This theme file can\'t be used.', 422, ['theme' => implode(' ', array_slice($errors, 0, 5))]);
            }
            $installed = (new ThemeLibrary($this->repository, $this->pluginThemes))->find($tenantId, (string) $theme['id']);
            if (self::queryParam($request, 'check') === '1') {
                // TH.16: say what a newer version changes before it replaces the old one.
                return Response::json(['data' => [
                    'id' => $theme['id'],
                    'version' => $theme['version'],
                    'installed_version' => $installed['version'] ?? null,
                    'changes' => $installed === null ? [] : ThemeTweaks::changes($installed, $theme),
                ]], 200);
            }
            // TH.25: a theme made or changed in the editor says so, as an import says it came from a file.
            $source = is_array($decoded) && ($decoded['source'] ?? null) === 'editor' && is_array($decoded['theme'] ?? null) ? 'editor' : 'import';
            $this->repository->save($tenantId, $theme, $source, false, self::profileId($request));

            return Response::json(['data' => ['id' => $theme['id'], 'version' => $theme['version']]], 201);
        });
    }

    /**
     * TH.25 (30-themes 11, 14.7): a theme made with shadcn, Tailwind or
     * Material Theme Builder, as a Whity theme file with what was kept in
     * words and a preview. Nothing is saved; importing it is `POST /themes`.
     */
    public function convert(Request $request): Response
    {
        return $this->inWorkspace(function () use ($request): Response {
            if (strlen($request->getBody()) > ThemeImporter::MAX_BYTES + 1024) {
                return Response::error('This is too long to be a theme. Paste only the colour variables.', 413);
            }
            $body = json_decode($request->getBody(), true);
            $format = is_array($body) && is_string($body['format'] ?? null) ? $body['format'] : '';
            $source = is_array($body) && is_string($body['source'] ?? null) ? $body['source'] : '';
            $name = is_array($body) && is_string($body['name'] ?? null) ? $body['name'] : '';
            try {
                $result = ThemeImporter::convert($format, $source, $name);
            } catch (ThemeImportProblem $problem) {
                return Response::error('This could not be turned into a theme.', 422, ['source' => $problem->reason()]);
            }
            $compiled = ThemeCompiler::compile($result['theme']);
            if ($compiled['adjustments'] !== []) {
                $result['notes'][] = count($compiled['adjustments']) === 1
                    ? 'One colour is changed when the theme is used, so text on it stays readable.'
                    : count($compiled['adjustments']) . ' colours are changed when the theme is used, so text on them stays readable.';
            }

            return Response::json(['data' => [
                'theme' => $result['theme'],
                'notes' => $result['notes'],
                'preview' => [
                    'light' => self::swatch($compiled['light'], 'light'),
                    'dark' => self::swatch($compiled['dark'], 'dark'),
                    'radius' => $compiled['vars']['wy-radius-control'] ?? '10px',
                    'card_radius' => $compiled['vars']['wy-radius-card'] ?? '12px',
                ],
                'adjustments' => $compiled['adjustments'],
            ]], 200);
        });
    }

    /**
     * One theme's file, as the editor starts from it (TH.25). `editable` is
     * true for the workspace's own (imported or made here); any other is
     * changed as a copy.
     *
     * @param array<string, mixed> $params
     */
    public function show(Request $request, array $params = []): Response
    {
        return $this->inWorkspace(function (int $tenantId) use ($params): Response {
            $id = (string) ($params['themeId'] ?? '');
            if (preg_match(ThemeValidator::ID_RE, $id) !== 1) {
                return Response::error('Theme not found', 404);
            }
            foreach ((new ThemeLibrary($this->repository, $this->pluginThemes))->available($tenantId) as $entry) {
                if (($entry['theme']['id'] ?? null) === $id) {
                    return Response::json(['data' => [
                        'theme' => $entry['theme'],
                        'source' => $entry['source'],
                        'editable' => in_array($entry['source'], ['import', 'editor', 'restore'], true),
                    ]], 200);
                }
            }

            return Response::error('Theme not found', 404);
        });
    }

    /**
     * The live editor's preview (TH.25, 30-themes 11): a draft theme compiled
     * as it would be used, with every colour in both modes so the editor can
     * show light and dark side by side whatever mode the person is in, the
     * roles a colour may be set by hand for, and every problem with the draft
     * so the editor can say them all at once. Nothing is saved.
     */
    public function preview(Request $request): Response
    {
        return $this->inWorkspace(function () use ($request): Response {
            $body = $request->getBody();
            if (strlen($body) > self::MAX_BYTES) {
                return Response::error('The theme is too large.', 413);
            }
            $decoded = json_decode($body, true);
            $theme = is_array($decoded) && is_array($decoded['theme'] ?? null) ? $decoded['theme'] : $decoded;
            $errors = ThemeValidator::validate($theme);
            if ($errors !== []) {
                return Response::json(['data' => ['valid' => false, 'problems' => array_slice($errors, 0, 20)]], 200);
            }

            return Response::json(['data' => ['valid' => true, 'problems' => []] + self::previewOf($theme) + ['roles' => ThemeCompiler::overridableRoles()]], 200);
        });
    }

    /**
     * The side-by-side diff (TH.25, 30-themes 11 and 14.7): two theme files,
     * what the newer one changes in words (as a re-import says it, TH.16)
     * and both compiled for a preview. Nothing is saved.
     */
    public function compare(Request $request): Response
    {
        return $this->inWorkspace(function () use ($request): Response {
            $body = $request->getBody();
            if (strlen($body) > 2 * self::MAX_BYTES + 256) {
                return Response::error('The themes are too large.', 413);
            }
            $decoded = json_decode($body, true);
            $before = is_array($decoded) ? ($decoded['before'] ?? null) : null;
            $after = is_array($decoded) ? ($decoded['after'] ?? null) : null;
            foreach (['before' => $before, 'after' => $after] as $which => $theme) {
                $errors = ThemeValidator::validate($theme);
                if ($errors !== [] || !is_array($theme)) {
                    return Response::error('These themes can\'t be compared.', 422, [$which => implode(' ', array_slice($errors, 0, 5))]);
                }
            }
            if (!is_array($before) || !is_array($after)) {
                return Response::error('These themes can\'t be compared.', 422);
            }

            return Response::json(['data' => [
                'changes' => ThemeTweaks::changes($before, $after),
                'before' => self::previewOf($before),
                'after' => self::previewOf($after),
            ]], 200);
        });
    }

    /**
     * Publishing (TH.25, 30-themes 11): a theme as a store-ready package, a
     * theme-only plugin zip (ThemePackage), for its publisher to download and
     * submit. Whity's own themes are not the workspace's to publish. Nothing
     * is saved; the editor saves the theme first.
     */
    public function package(Request $request): Response
    {
        return $this->inWorkspace(function () use ($request): Response {
            $body = $request->getBody();
            if (strlen($body) > self::MAX_BYTES + 256) {
                return Response::error('The theme is too large.', 413);
            }
            $decoded = json_decode($body, true);
            $theme = is_array($decoded) && is_array($decoded['theme'] ?? null) ? $decoded['theme'] : null;
            $errors = ThemeValidator::validate($theme);
            if ($errors === [] && is_array($theme) && str_starts_with((string) $theme['id'], 'whity.')) {
                $errors[] = 'Whity\'s own themes are published by Whity. Make a copy to publish your own.';
            }
            if ($errors !== [] || !is_array($theme)) {
                return Response::error('This theme can\'t be packaged yet.', 422, ['theme' => implode(' ', array_slice($errors, 0, 5))]);
            }
            $package = ThemePackage::build($theme);

            return Response::json(['data' => [
                'plugin' => $package['plugin'],
                'filename' => $package['filename'],
                'media_type' => $package['media_type'],
                'sha256' => $package['sha256'],
                'size_bytes' => $package['size_bytes'],
                'content_base64' => base64_encode($package['content']),
            ]], 200);
        });
    }

    /**
     * A valid theme compiled for a preview: every colour in both modes, the
     * values, the fonts by name and what the guard rails change.
     *
     * @param array<string, mixed> $theme
     * @return array<string, mixed>
     */
    private static function previewOf(array $theme): array
    {
        $compiled = ThemeCompiler::compile($theme);

        return [
            'light' => array_merge(ThemeCompiler::base('light'), $compiled['light']),
            'dark' => array_merge(ThemeCompiler::base('dark'), $compiled['dark']),
            'vars' => $compiled['vars'] === [] ? new \stdClass() : $compiled['vars'],
            'fonts' => ['body' => ThemeFonts::name($compiled['fonts']['body'], false, $compiled['faces'] ?? []), 'heading' => ThemeFonts::name($compiled['fonts']['heading'], true, $compiled['faces'] ?? [])],
            'adjustments' => $compiled['adjustments'],
        ];
    }

    /**
     * Versions (TH.25, 30-themes 11): the history of one of the workspace's
     * own themes, newest first, with the version in use marked. Whity's and
     * plugins' themes have no history here: their versions come with Whity or
     * the plugin.
     *
     * @param array<string, mixed> $params
     */
    public function versions(Request $request, array $params = []): Response
    {
        return $this->inWorkspace(function (int $tenantId) use ($params): Response {
            $current = $this->ownTheme($tenantId, (string) ($params['themeId'] ?? ''));
            if ($current === null) {
                return Response::error('Theme not found', 404);
            }
            $versions = $this->repository->versions($tenantId, (string) $current['id']);

            return Response::json(['data' => [
                'theme_id' => $current['id'],
                'current' => $current['version'],
                'versions' => array_map(static fn (array $v): array => $v + ['current' => $v['version'] === $current['version']], $versions),
            ]], 200);
        });
    }

    /**
     * One version's theme file, for the side-by-side diff.
     *
     * @param array<string, mixed> $params
     */
    public function version(Request $request, array $params = []): Response
    {
        return $this->inWorkspace(function (int $tenantId) use ($params): Response {
            $current = $this->ownTheme($tenantId, (string) ($params['themeId'] ?? ''));
            $version = (string) ($params['version'] ?? '');
            $theme = $current !== null && preg_match(ThemeValidator::VERSION_RE, $version) === 1
                ? $this->repository->version($tenantId, (string) $current['id'], $version)
                : null;
            if ($theme === null) {
                return Response::error('Version not found', 404);
            }

            return Response::json(['data' => ['theme' => $theme]], 200);
        });
    }

    /**
     * Restores an earlier version as the next one: its file, numbered past
     * the newest, so the history only grows and nothing is lost. Workspaces
     * using the theme see it at once, as after any save.
     *
     * @param array<string, mixed> $params
     */
    public function restore(Request $request, array $params = []): Response
    {
        return $this->inWorkspace(function (int $tenantId) use ($request, $params): Response {
            $current = $this->ownTheme($tenantId, (string) ($params['themeId'] ?? ''));
            $version = (string) ($params['version'] ?? '');
            $theme = $current !== null && preg_match(ThemeValidator::VERSION_RE, $version) === 1
                ? $this->repository->version($tenantId, (string) $current['id'], $version)
                : null;
            if ($current === null || $theme === null) {
                return Response::error('Version not found', 404);
            }
            $newest = array_reduce(
                $this->repository->versions($tenantId, (string) $current['id']),
                static fn (string $carry, array $v): string => version_compare($v['version'], $carry, '>') ? $v['version'] : $carry,
                (string) $current['version']
            );
            [$major, $minor, $patch] = array_map('intval', explode('.', $newest));
            $theme['version'] = "{$major}.{$minor}." . ($patch + 1);
            if (ThemeValidator::validate($theme) !== []) {
                return Response::error('This version can\'t be restored.', 422);
            }
            $this->repository->save($tenantId, $theme, 'restore', false, self::profileId($request));

            return Response::json(['data' => ['id' => $theme['id'], 'version' => $theme['version'], 'restored_from' => $version]], 201);
        });
    }

    /**
     * One of the workspace's own themes (imported, made in the editor or
     * restored), or null.
     *
     * @return array<string, mixed>|null
     */
    private function ownTheme(int $tenantId, string $themeId): ?array
    {
        if (preg_match(ThemeValidator::ID_RE, $themeId) !== 1) {
            return null;
        }
        foreach ($this->repository->forTenant($tenantId) as $row) {
            if (($row['theme']['id'] ?? null) === $themeId) {
                return $row['theme'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $params */
    public function delete(Request $request, array $params = []): Response
    {
        return $this->inWorkspace(function (int $tenantId) use ($params): Response {
            $id = (string) ($params['themeId'] ?? '');
            if (preg_match(ThemeValidator::ID_RE, $id) !== 1 || str_starts_with($id, 'whity.')) {
                return Response::error('Only themes this workspace imported can be removed.', 422);
            }
            if (!$this->repository->delete($tenantId, $id)) {
                return Response::error('Theme not found', 404);
            }
            // A removed theme leaves the workspace on the installation's (section 5),
            // and the installation on Whity's (WHIT-1553).
            if ($tenantId === ThemeLibrary::INSTALL_TENANT) {
                if (($this->settings->getGlobal()[SettingsRegistry::BRANDING_THEME] ?? '') === $id) {
                    $this->settings->setGlobal(SettingsRegistry::BRANDING_THEME, null);
                }
            } elseif (($this->settings->effective($tenantId)[SettingsRegistry::BRANDING_THEME] ?? '') === $id) {
                $this->settings->setTenant($tenantId, SettingsRegistry::BRANDING_THEME, null);
            }

            return Response::json(['data' => ['deleted' => true]], 200);
        });
    }

    /**
     * The workspace's choice, main colour and adjustments (colour overrides and tweaks).
     *
     * @return array{0: string, 1: ?string, 2: array<string, mixed>}
     */
    private function adjustments(int $tenantId): array
    {
        $values = $tenantId === 0 ? $this->settings->getGlobal() : $this->settings->effective($tenantId);
        $chosen = trim((string) ($values[SettingsRegistry::BRANDING_THEME] ?? ''));
        $seed = trim((string) ($values[SettingsRegistry::BRANDING_MAIN_COLOR] ?? ''));
        $seed = preg_match(ThemeValidator::HEX_RE, $seed) === 1 ? strtolower($seed) : null;
        $overrides = json_decode((string) ($values[SettingsRegistry::BRANDING_THEME_OVERRIDES] ?? ''), true);
        $overrides = is_array($overrides) && ThemeValidator::validateOverrides($overrides) === [] ? $overrides : [];

        return [$chosen, $seed, $overrides];
    }

    /**
     * The colours a picker card shows: the page, a card, text and the main button.
     *
     * @param array<string, string> $tokens
     * @return array<string, string>
     */
    private static function swatch(array $tokens, string $mode): array
    {
        $base = ThemeCompiler::base($mode);
        $out = [];
        foreach (['background', 'card', 'foreground', 'muted-foreground', 'primary', 'primary-foreground', 'border', 'tertiary', 'sidebar', 'sidebar-primary', 'sidebar-border', 'sidebar-foreground'] as $role) {
            $out[$role] = $tokens[$role] ?? $base[$role] ?? ($mode === 'dark' ? '#333333' : '#e5e5e5');
        }

        return $out;
    }

    /**
     * Runs in the request's workspace. The system workspace (0) works on the
     * installation's themes (WHIT-1553): what it imports every workspace can
     * choose, and it sets the install default.
     */
    private function inWorkspace(callable $then): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId < 0) {
                return Response::error('Open a workspace to choose its theme.', 403);
            }

            return $then($tenantId);
        } catch (Throwable $e) {
            error_log('[ThemesApiHandler] ' . $e->getMessage());

            return Response::error('The request could not be processed', 500);
        }
    }

    private static function queryParam(Request $request, string $name): ?string
    {
        $value = isset($_GET[$name]) && is_string($_GET[$name]) ? $_GET[$name] : null;
        $query = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            $params = [];
            parse_str($query, $params);
            if (isset($params[$name]) && is_string($params[$name])) {
                $value = $params[$name];
            }
        }

        return $value;
    }

    private static function profileId(Request $request): ?int
    {
        $actor = $request->user;

        return is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
    }
}
