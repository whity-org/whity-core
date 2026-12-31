<?php

declare(strict_types=1);

namespace Whity\Core\Mail;

use Whity\Core\Document\Print\WorkspaceName;

use Whity\Core\Branding\BrandingService;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * The brand an {@see EmailLayout} draws (EM.1): the name, its initial on its
 * colour, the support address and footer line, and whether "Sent with Whity"
 * shows.
 *
 * Two sources. {@see fromSettings()} reads the instance's own settings (the
 * account emails a person gets before they are in a workspace). {@see forTenant()}
 * reads the workspace's branding: its name and brand colour, and white-label from
 * its plan (`brand.remove_badge`, the same grant that removes "Built on Whity"
 * from its public pages).
 *
 * A text wordmark (the initial on the colour) rather than a remote logo: email
 * clients block images often, and the initial always renders.
 */
final class EmailBranding
{
    public const DEFAULT_COLOR = '#2B6CD2';

    public function __construct(
        public readonly string $siteName,
        public readonly string $brandColor,
        public readonly string $supportEmail,
        public readonly string $footerText,
        /** True on plans with white-label: "Sent with Whity" is left out. */
        public readonly bool $whiteLabel = false,
        /** @var array<string, string>|null The name per language, when it is a skin's (SDK 1.248). */
        public readonly ?array $names = null,
    ) {
    }

    /** The same brand with its name in the email's language, where a skin gives one. */
    public function in(string $language): self
    {
        $name = $this->names[$language] ?? $this->names['en'] ?? null;

        return $name === null || $name === $this->siteName
            ? $this
            : new self($name, $this->brandColor, $this->supportEmail, $this->footerText, $this->whiteLabel, $this->names);
    }

    /**
     * Resolve branding from the global settings layer, falling back to registry
     * defaults. Never throws on a read issue: the caller (mail) is best-effort.
     */
    public static function fromSettings(SettingsService $settings): self
    {
        try {
            $g = $settings->getGlobal();
        } catch (\Throwable) {
            $g = [];
        }

        $siteName = trim((string) ($g[SettingsRegistry::SITE_NAME] ?? '')) ?: 'Whity';

        return new self(
            siteName: $siteName,
            brandColor: self::color((string) ($g[SettingsRegistry::MAIL_BRAND_COLOR] ?? '')),
            supportEmail: trim((string) ($g[SettingsRegistry::SUPPORT_EMAIL] ?? '')),
            footerText: trim((string) ($g[SettingsRegistry::MAIL_FOOTER_TEXT] ?? '')),
        );
    }

    /**
     * The workspace's brand: its name and colour (its own, else its theme's) over the instance's mail
     * settings, and white-label from its plan. Falls back to {@see fromSettings()}
     * for the system tenant or when the workspace's branding can't be read.
     *
     * WHIT-1536: a workspace that set no site name of its own, on an instance
     * that kept Whity's default, is named by its own name ("Example Bakery"),
     * so its customers never get an email "from Whity". An operator's own
     * site name still wins over the workspace's name. With `$language`, the
     * workspace's own name is the one it gave in that language (WHIT-1779).
     */
    public static function forTenant(SettingsService $settings, BrandingService $branding, int $tenantId, ?WorkspaceName $workspaceName = null, ?string $language = null): self
    {
        $base = self::fromSettings($settings);
        try {
            $effective = $branding->effective(max(0, $tenantId));
        } catch (\Throwable) {
            return $base;
        }
        if ($tenantId <= 0) {
            // The instance's own emails: the product's name, where a skin gives it.
            $names = $effective->skinNames();

            if ($names === null) {
                return $base;
            }
            // And its colour, until somebody sets the emails' own (WHIT-2201).
            $colour = strcasecmp($base->brandColor, self::DEFAULT_COLOR) === 0 ? $effective->brandColour() : null;

            return new self($names['en'], $colour !== null ? self::color($colour) : $base->brandColor, $base->supportEmail, $base->footerText, names: $names);
        }

        $name = trim($effective->siteName);
        if (($name === '' || $name === SettingsRegistry::defaultFor(SettingsRegistry::SITE_NAME)) && $workspaceName !== null) {
            try {
                $name = ($language === null ? $workspaceName->of($tenantId) : $workspaceName->in($tenantId, $language)) ?? $name;
            } catch (\Throwable) {
                // Keep the site name: the email still goes.
            }
        }

        return new self(
            siteName: $name !== '' ? $name : $base->siteName,
            brandColor: self::color($effective->brandColour() ?? $base->brandColor),
            supportEmail: $base->supportEmail,
            footerText: $base->footerText,
            whiteLabel: !$effective->builtOnWhity,
            names: $name === $effective->siteName ? $effective->skinNames() : null,
        );
    }

    /**
     * The single uppercase letter shown on the brand tile (first letter of the
     * site name, or 'W').
     */
    public function initial(): string
    {
        $first = mb_substr($this->siteName, 0, 1);
        return $first !== '' ? mb_strtoupper($first) : 'W';
    }

    private static function color(string $value): string
    {
        $value = trim($value);

        return preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1 ? $value : self::DEFAULT_COLOR;
    }
}
