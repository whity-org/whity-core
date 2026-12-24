<?php

declare(strict_types=1);

namespace Whity\Sdk\Skin;

/**
 * The look of the workspace in the request, for code that draws something
 * itself: an email, a document, a chart, an image (SDK 1.238, WHIT-1722).
 * The browser reads the same values from `host.skin`.
 *
 * Unlike {@see \Whity\Sdk\Theme\WorkspaceTheme::current()}, which lists only
 * what differs from Whity's own look, every colour is here with a value, so
 * nothing has to be guessed.
 */
interface WorkspaceSkin
{
    /**
     * One colour as `#rrggbb`, by role: `primary`, `brand`, `foreground`,
     * `card`, `border`, `chart-1`…
     *
     * @throws \InvalidArgumentException For a role that doesn't exist.
     */
    public function colour(string $role, string $mode = 'light'): string;

    /** Black or white, whichever is easier to read on this colour. */
    public function labelOn(string $hex): string;

    /** The workspace's word for an interface string, or null where the skin has none. */
    public function word(string $key, string $language): ?string;

    /**
     * Everything at once. `brand.name`, `logoUrl` and `markUrl` are the default
     * ones. Since SDK 1.248 `names`, `logo` and `mark` also hold the ones for a
     * language: use `$logo[$language] ?? $logo`, and `light` where `dark` is null.
     *
     * @return array{
     *   id: string,
     *   version: string,
     *   colours: array{light: array<string, string>, dark: array<string, string>},
     *   vars: array<string, string>,
     *   charts: array{light: list<string>, dark: list<string>},
     *   attributes: array<string, string>,
     *   brand: array{name: string, colour: string, logoUrl: ?string, markUrl: ?string, names: array<string, string>, logo: array<string, mixed>|null, mark: array<string, mixed>|null}
     * }
     */
    public function current(): array;
}
