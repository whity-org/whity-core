<?php

declare(strict_types=1);

namespace Whity\Core\Settings;

use Whity\Core\Log\ScrubbedErrorLog;

/**
 * A product's own choices for the installation (WHIT-1723): its name, theme,
 * home page, hidden menu items, any other setting, and what a workspace without a
 * plan may do (`plan`), from `product.json`.
 *
 * They are DEFAULTS, read where a setting's built-in default is read
 * ({@see SettingsRegistry::defaultFor()}, {@see SettingsCatalog::defaultFor()}).
 * Nothing is written to the database, so starting twice changes nothing, a new
 * version of the product moves its defaults, and whatever an administrator
 * saves wins and stays. An environment variable for the same thing wins too:
 * it is the deployment's choice, the file is the product's.
 *
 * The file is `/app/product.json`, or the path in `WHITY_PRODUCT_FILE`. With no
 * file every default is Whity's own. A value a setting would refuse is dropped
 * with a line in the log, and the rest is kept, so a typo never stops the app.
 *
 * Format: `schemas/product/v1.json`. Guide: docs/wiki/Product-File.md.
 */
final class ProductFile
{
    public const ENV = 'WHITY_PRODUCT_FILE';

    /** The file's short names for the settings nearly every product sets. */
    private const FIELDS = [
        'name' => SettingsRegistry::SITE_NAME,
        'theme' => SettingsRegistry::BRANDING_THEME,
        'skin' => SettingsRegistry::BRANDING_SKIN,
        'home' => SettingsRegistry::NAVIGATION_HOME_PATH,
        'hide' => SettingsRegistry::NAVIGATION_HIDDEN_IDS,
    ];

    /** @var array<string, string>|null What the file sets, by setting key; null before the first read. */
    private static ?array $values = null;

    /** The path, change time and size `$values` was read from. */
    private static string $stamp = '';

    private static int $checkedAt = 0;

    private function __construct()
    {
    }

    /**
     * What the product sets for this key, or null. Not checked here against the
     * setting's own rule: a caller that knows the rule does that
     * ({@see self::valid()}).
     */
    public static function value(string $key): ?string
    {
        return self::values()[$key] ?? null;
    }

    /**
     * The product's value for a key when `$validate` accepts it, else `$default`.
     *
     * @param \Closure(string): ?string $validate Why a value is refused, or null.
     */
    public static function valid(string $key, string $default, \Closure $validate): string
    {
        $value = self::value($key);
        if ($value === null) {
            return $default;
        }
        $reason = $validate($value);
        if ($reason === null) {
            return $value;
        }
        ScrubbedErrorLog::write('[product] ' . $key . ' ignored: ' . $reason);
        unset(self::$values[$key]);

        return $default;
    }

    /** Forget what was read, so the next call reads the file again (tests). */
    public static function forget(): void
    {
        self::$values = null;
        self::$stamp = '';
        self::$checkedAt = 0;
    }

    /** @return array<string, string> */
    private static function values(): array
    {
        // A running worker keeps what it read; in development it looks again
        // every second, so saving the file shows on the next page.
        if (self::$values !== null
            && (($_ENV['APP_ENV'] ?? 'production') !== 'development' || self::$checkedAt === time())) {
            return self::$values;
        }

        $path = $_ENV[self::ENV] ?? getenv(self::ENV);
        $path = is_string($path) && trim($path) !== '' ? trim($path) : dirname(__DIR__, 3) . '/product.json';
        self::$checkedAt = time();
        clearstatcache(true, $path);
        $stamp = is_file($path) ? $path . '|' . filemtime($path) . '|' . filesize($path) : '';
        if (self::$values === null || $stamp !== self::$stamp) {
            self::$stamp = $stamp;
            self::$values = $stamp === '' ? [] : self::read($path);
        }

        return self::$values;
    }

    /** @return array<string, string> */
    private static function read(string $path): array
    {
        $file = json_decode((string) file_get_contents($path), true);
        if (!is_array($file)) {
            ScrubbedErrorLog::write('[product] ' . $path . ' is not a JSON object; Whity\'s own defaults apply.');

            return [];
        }

        $wanted = is_array($file['settings'] ?? null) ? $file['settings'] : [];
        foreach (self::FIELDS as $field => $key) {
            if (isset($file[$field])) {
                $wanted[$key] = $file[$field];
            }
        }

        // What a workspace has when neither a plan nor an operator says (WHIT-1808): EntitlementRegistry::defaultFor().
        foreach (is_array($file['plan'] ?? null) ? $file['plan'] : [] as $key => $value) {
            $wanted['plan:' . $key] = $value;
        }

        $values = [];
        foreach ($wanted as $key => $value) {
            $text = match (true) {
                is_string($value) => trim($value),
                is_bool($value) => $value ? 'true' : 'false',
                is_int($value) => (string) $value,
                is_array($value) && array_is_list($value) && $value === array_filter($value, 'is_string') => implode(',', $value),
                default => null,
            };
            if ($text === null) {
                ScrubbedErrorLog::write('[product] ' . $key . ' ignored: write text, a whole number, true or false, or a list of texts.');
                continue;
            }
            $values[(string) $key] = $text;
        }

        return $values;
    }
}
