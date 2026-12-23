<?php

declare(strict_types=1);

namespace Whity\Core\Splash;

use Whity\Core\Form\FormBanner;
use Whity\Sdk\Splash\Splash;

/**
 * A splash a plugin brings ready made (SDK 1.254, WHIT-1805), checked by the
 * same rules as one a person writes.
 */
final class ReadySplash
{
    private function __construct()
    {
    }

    /**
     * What is wrong with it, or nothing.
     *
     * @return list<string>
     */
    public static function problems(Splash $splash): array
    {
        $problems = [];
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $splash->id) !== 1 || strlen($splash->id) > 64) {
            $problems[] = 'id must be lowercase letters, digits and dashes, at most 64';
        }
        $empty = ['kind' => null, 'notice_for' => null, 'reason' => '', 'reach' => 'all', 'place' => SplashFields::PLACES['usual'], 'texts' => [], 'link' => '', 'starts_on' => null, 'ends_on' => null, 'role_ids' => []];
        try {
            $read = SplashFields::read(self::body($splash), $empty, false);
            foreach (SplashFields::missing(['picture' => 'here'] + $read, '') as $field => $why) {
                $problems[] = "{$field}: {$why}";
            }
        } catch (SplashRefused $e) {
            foreach ($e->fields as $field => $why) {
                $problems[] = "{$field}: {$why}";
            }
        }
        if (self::picture($splash) === null) {
            $problems[] = 'picture must be the path of a PNG, JPEG or WebP file of 5 MB or less';
        }

        return $problems;
    }

    /** @return array{texts: array<string, array<string, string>>, link: string} what a new draft starts with */
    public static function body(Splash $splash): array
    {
        $texts = [];
        foreach (SplashFields::LANGUAGES as $language) {
            $texts[$language] = [
                'heading' => self::words($splash->heading, $language),
                'body' => self::words($splash->text, $language),
                'button' => self::words($splash->button, $language),
                'alt' => self::words($splash->pictureText, $language),
            ];
        }

        return ['texts' => $texts, 'link' => $splash->link];
    }

    /**
     * A plugin may leave a language out or give something that isn't text: PHP
     * checks only that it is an array.
     *
     * @param array<string, mixed> $both
     */
    private static function words(array $both, string $language): string
    {
        $words = $both[$language] ?? '';

        return is_string($words) ? $words : '';
    }

    /** @return array{0: string, 1: string}|null the bytes and the extension */
    public static function picture(Splash $splash): ?array
    {
        if (!is_file($splash->picture) || filesize($splash->picture) > FormBanner::IMAGE_MAX_BYTES) {
            return null;
        }
        $bytes = file_get_contents($splash->picture);
        $ext = $bytes === false ? null : FormBanner::imageExtension($bytes);

        return $bytes === false || $ext === null ? null : [$bytes, $ext];
    }
}
