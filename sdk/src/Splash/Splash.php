<?php

declare(strict_types=1);

namespace Whity\Sdk\Splash;

/**
 * A ready-made splash screen a plugin brings (SDK 1.254, WHIT-1805): one card
 * staff see after signing in. A workspace admin starts a draft from it, changes
 * what they like and publishes it. It never shows by itself.
 *
 * Plain text only, in English and Arabic. The limits are the editor's: heading
 * 60 characters, text 240, button 30, what the picture shows 160.
 */
final class Splash
{
    /**
     * @param string $id Unique within the plugin: lowercase letters, digits and dashes.
     * @param array{en: string, ar: string} $heading
     * @param array{en: string, ar: string} $text One short paragraph.
     * @param array{en: string, ar: string} $button The words on the one button.
     * @param array{en: string, ar: string} $pictureText What the picture shows, for people who can't see it.
     * @param string $link What the button opens: a page in Whity that starts with `/`, or an `https://` address.
     * @param string $picture Absolute path of a PNG, JPEG or WebP file the plugin ships, up to 5 MB. Best at 1200 × 900, without words in it.
     */
    public function __construct(
        public readonly string $id,
        public readonly array $heading,
        public readonly array $text,
        public readonly array $button,
        public readonly array $pictureText,
        public readonly string $link,
        public readonly string $picture,
    ) {
    }
}
