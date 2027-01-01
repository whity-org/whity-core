<?php

declare(strict_types=1);

namespace Whity\Core\ProblemReports;

/**
 * The picture somebody adds to a report (WHIT-2180).
 *
 * It is drawn again from its pixels, so what comes out holds nothing else: no
 * place it was taken, no camera, no second file behind the first. Its size in
 * pixels is read from the header before anything is unpacked, because a few
 * kilobytes can unpack to gigabytes.
 */
final class ReportPicture
{
    public const MAX_MB = 5;
    public const MAX_BYTES = self::MAX_MB * 1024 * 1024;
    /** 16 million: a phone's photo fits, and drawing it (twice, when turned) stays far under the memory limit. */
    public const MAX_PIXELS = 16_000_000;
    public const MAX_SIDE = 12_000;

    private const TYPES = [IMAGETYPE_JPEG => ['image/jpeg', 'jpg'], IMAGETYPE_PNG => ['image/png', 'png']];

    private function __construct()
    {
    }

    /**
     * @return array{bytes: string, type: string, extension: string}
     *
     * @throws ReportRefused
     */
    public static function redraw(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ReportRefused('The picture is too large. It can be up to ' . self::MAX_MB . ' MB.', 422, 'picture_too_large', ['max_mb' => self::MAX_MB]);
        }
        $info = @getimagesizefromstring($bytes);
        $type = $info === false ? null : (self::TYPES[$info[2]] ?? null);
        if ($info === false || $type === null) {
            throw new ReportRefused('Add a PNG or JPG picture.', 422, 'picture_wrong_type');
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
            throw new ReportRefused('The picture has too many pixels. Send a smaller one.', 422, 'picture_too_many_pixels', ['max_pixels' => self::MAX_PIXELS]);
        }
        if (!function_exists('imagecreatefromstring')) {
            // Never kept as it came: it may say where it was taken.
            throw new ReportRefused('Pictures can\'t be added here right now. Send the report without it.', 503, 'picture_unavailable');
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new ReportRefused('The picture could not be read. Try another one.', 422, 'picture_unreadable');
        }
        ob_start();
        try {
            if ($info[2] === IMAGETYPE_JPEG) {
                $drawn = imagejpeg(self::upright($image, self::orientation($bytes)), null, 85);
            } else {
                imagesavealpha($image, true);
                $drawn = imagepng($image, null, 6);
            }
        } finally {
            $out = (string) ob_get_clean();
        }
        if (!$drawn || $out === '') {
            throw new ReportRefused('The picture could not be read. Try another one.', 422, 'picture_unreadable');
        }

        return ['bytes' => $out, 'type' => $type[0], 'extension' => $type[1]];
    }

    private static function upright(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        // Anticlockwise, after the flip.
        $turn = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => 270,
            default => 0,
        };
        $turned = $turn === 0 ? $image : imagerotate($image, $turn, 0);

        return $turned === false ? $image : $turned;
    }

    /** Which way up a camera held it (1 to 8), from the JPEG's Exif block; 1 when it doesn't say. */
    private static function orientation(string $bytes): int
    {
        $at = 2;
        while ($at + 4 <= strlen($bytes) && $bytes[$at] === "\xFF" && $bytes[$at + 1] !== "\xDA") {
            $length = (ord($bytes[$at + 2]) << 8) | ord($bytes[$at + 3]);
            if ($bytes[$at + 1] === "\xE1" && substr($bytes, $at + 4, 6) === "Exif\0\0") {
                return self::orientationIn(substr($bytes, $at + 10, max(0, $length - 8)));
            }
            $at += 2 + max(2, $length);
        }

        return 1;
    }

    private static function orientationIn(string $tiff): int
    {
        $little = str_starts_with($tiff, 'II');
        $read = static function (int $at, int $size) use ($tiff, $little): int {
            $part = substr($tiff, $at, $size);

            return strlen($part) < $size ? 0 : (int) hexdec(bin2hex($little ? strrev($part) : $part));
        };
        $directory = $read(4, 4);
        $entries = min($read($directory, 2), 200);
        for ($i = 0; $i < $entries; $i++) {
            $entry = $directory + 2 + $i * 12;
            if ($read($entry, 2) === 0x0112) {
                $value = $read($entry + 8, 2);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }
}
