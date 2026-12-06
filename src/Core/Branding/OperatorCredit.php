<?php

declare(strict_types=1);

namespace Whity\Core\Branding;

use Whity\Core\Navigation\HomeLinks;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * The operator's credit on an installation's public pages: a short line such
 * as "Enabled by Example Partner", shown beside "Built on Whity" on the
 * sign-in, join, form and customer pages, and optionally linking to the
 * operator's own site.
 *
 * A partner that runs Whity for a client names itself here; the client's own
 * name and logo stay the site's branding. Instance-wide, like the home path:
 *
 *  - `branding.credit_label` / `WHITY_CREDIT_LABEL`: the words, plain text on
 *    one line, up to 60 characters. No credit while it is empty.
 *  - `branding.credit_url` / `WHITY_CREDIT_URL`: an https address the words
 *    link to, or empty for plain text.
 *
 * A stored setting wins; an empty one falls back to the environment variable.
 * It does not depend on `brand.remove_badge`: that grant is about Whity's own
 * credit, and this one is the operator's.
 */
final class OperatorCredit
{
    public const LABEL_ENV = 'WHITY_CREDIT_LABEL';
    public const URL_ENV = 'WHITY_CREDIT_URL';

    public const MAX_LABEL = 60;

    public static function validateLabel(string $value): ?string
    {
        if (mb_strlen($value) > self::MAX_LABEL) {
            return SettingsRegistry::BRANDING_CREDIT_LABEL . ' must be at most ' . self::MAX_LABEL . ' characters.';
        }
        if (preg_match('/[\x00-\x1F\x7F<>]/u', $value) === 1) {
            return SettingsRegistry::BRANDING_CREDIT_LABEL . ' must be plain text on one line.';
        }

        return null;
    }

    public static function validateUrl(string $value): ?string
    {
        if ($value === '' || HomeLinks::isHttpsUrl($value)) {
            return null;
        }

        return SettingsRegistry::BRANDING_CREDIT_URL . ' must be an https:// address.';
    }

    /**
     * The credit, or null when none is set. A stored value that would now be
     * refused counts as unset, so a bad environment variable never reaches a
     * page.
     *
     * @return array{label: string, url: string|null}|null
     */
    public static function fromSettings(?SettingsService $settings): ?array
    {
        $label = HomeLinks::pick($settings, SettingsRegistry::BRANDING_CREDIT_LABEL, self::LABEL_ENV);
        if ($label === '' || self::validateLabel($label) !== null) {
            return null;
        }
        $url = HomeLinks::pick($settings, SettingsRegistry::BRANDING_CREDIT_URL, self::URL_ENV);

        return ['label' => $label, 'url' => $url !== '' && HomeLinks::isHttpsUrl($url) ? $url : null];
    }
}
