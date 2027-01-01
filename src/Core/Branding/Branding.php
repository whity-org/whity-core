<?php

declare(strict_types=1);

namespace Whity\Core\Branding;

/**
 * Immutable effective branding for one tenant (Tenant Branding). The single
 * typed contract every caller consumes — never raw setting keys. URLs point at
 * the public asset route; null means "unset" (the frontend falls back to text
 * for logos and omits the favicon link).
 */
final readonly class Branding
{
    public function __construct(
        public string $siteName,
        public ?string $logoWideUrl,
        public ?string $logoSquareUrl,
        public ?string $faviconUrl,
        public ?string $mainColor = null,
        /** @var array<string, mixed>|null The resolved theme (ThemeResolver): light, dark, vars, fonts, id, version, adjustments. */
        public ?array $theme = null,
        /**
         * Whether the web app offers itself as an installable app (#1733). An
         * instance setting, not a workspace one: the same on every host.
         */
        public bool $installable = true,
        /**
         * Whether the workspace's public pages show "Built on Whity" (WHIT-932):
         * false when its plan holds `brand.remove_badge`.
         */
        public bool $builtOnWhity = true,
        /**
         * The workspace's currency (CU.4): what Money shows and new amounts
         * start in when a screen has no row of its own. USD by default.
         */
        public string $currency = 'USD',
        // WHIT-1225 (TH.12): the tokens Higher contrast changes, per mode.
        /** @var array{light: array<string, string>, dark: array<string, string>} */
        public array $themeHigh = ['light' => [], 'dark' => []],
        /**
         * #2386: where people land after signing in and where home links go,
         * a path on this site. An instance setting ({@see \Whity\Core\Navigation\HomeLinks}).
         */
        public string $homePath = '/dashboard',
        /**
         * #2386: the sidebar's link back to the product Whity runs beside,
         * or null for none.
         *
         * @var array{url: string, label: string}|null
         */
        public ?array $backToProduct = null,
        /**
         * The operator's credit beside "Built on Whity", such as "Enabled by
         * Example Partner", or null for none. An instance setting
         * ({@see OperatorCredit}).
         *
         * @var array{label: string, url: string|null}|null
         */
        public ?array $credit = null,
        // WHIT-1553: the dark-mode logos (null: the light one shows) and the
        // wide logo's size on sign-in.
        public ?string $logoWideDarkUrl = null,
        public ?string $logoSquareDarkUrl = null,
        public string $logoWideSize = 'standard',
        /**
         * PI.1: the installation's product name, what `{product}` reads in
         * every string: the instance's `site_name`, never a workspace's.
         */
        public string $productName = 'Whity',
        /** @var array<string, mixed>|null WHIT-1722: the skin in use (SkinResolver), or null for none. */
        public ?array $skin = null,
        /**
         * What the theme says about printed documents (its `documents` block:
         * accentUse, titleFace, largePrint). Only the document themes read it
         * ({@see \Whity\Core\Document\Theme\DocumentThemeResolver}).
         *
         * @var array<string, mixed>
         */
        public array $documents = [],
        /** WHIT-2332: where the menu stands ({@see MenuStyle}). */
        public string $menuStyle = MenuStyle::SIDE,
    ) {
    }

    /**
     * The name in each language, when the name shown is the skin's own. Null
     * when it was set by hand, which has one form.
     *
     * @return array<string, string>|null
     */
    public function skinNames(): ?array
    {
        /** @var array<string, string>|null $names */
        $names = $this->skin['brand']['name'] ?? null;

        return $names !== null && ($names['en'] ?? null) === $this->siteName ? $names : null;
    }

    /**
     * The colour the brand is known by where there is room for one: an email's
     * tile, a notification's icon, a shared link's card, an installed app. The
     * main colour when one is set, else the chosen theme's or skin's own, else
     * null for Whity Blue. `mainColor` stays what somebody set by hand.
     */
    public function brandColour(): ?string
    {
        if ($this->mainColor !== null) {
            return $this->mainColor;
        }
        $light = is_array($this->theme['light'] ?? null) ? $this->theme['light'] : [];
        $colour = $light['brand'] ?? $light['primary'] ?? null;

        return is_string($colour) && preg_match('/^#[0-9a-fA-F]{6}$/', $colour) === 1 ? strtolower($colour) : null;
    }

    /**
     * The main colour (2.8) and the light and dark token sets derived from it
     * are null until the workspace sets one; clients then keep Whity Blue.
     *
     * @return array{siteName: string, logoWideUrl: ?string, logoSquareUrl: ?string, faviconUrl: ?string, mainColor: ?string, theme: array<string, mixed>|null, installable: bool, builtOnWhity: bool, currency: string, themeHigh: array{light: array<string, string>, dark: array<string, string>}, homePath: string, backToProduct: array{url: string, label: string}|null, credit: array{label: string, url: string|null}|null, logoWideDarkUrl: ?string, logoSquareDarkUrl: ?string, logoWideSize: string, productName: string, menuStyle: string, skin?: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'siteName' => $this->siteName,
            'logoWideUrl' => $this->logoWideUrl,
            'logoSquareUrl' => $this->logoSquareUrl,
            'faviconUrl' => $this->faviconUrl,
            'mainColor' => $this->mainColor,
            'theme' => $this->theme,
            'installable' => $this->installable,
            'builtOnWhity' => $this->builtOnWhity,
            'currency' => $this->currency,
            'themeHigh' => $this->themeHigh,
            'homePath' => $this->homePath,
            'backToProduct' => $this->backToProduct,
            'credit' => $this->credit,
            'logoWideDarkUrl' => $this->logoWideDarkUrl,
            'logoSquareDarkUrl' => $this->logoSquareDarkUrl,
            'logoWideSize' => $this->logoWideSize,
            'productName' => $this->productName,
            'menuStyle' => $this->menuStyle,
        ] + ($this->skin === null ? [] : ['skin' => $this->skin]);
    }
}
