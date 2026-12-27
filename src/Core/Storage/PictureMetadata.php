<?php

declare(strict_types=1);

namespace Whity\Core\Storage;

/**
 * Takes the camera's notes (EXIF, XMP, comments: place, time, device) out of
 * a JPEG, PNG or WebP that the public will see. The picture itself is not
 * redrawn; a JPEG keeps which way up it is. Bytes it cannot follow come back
 * unchanged: whether they are a picture is the caller's check.
 */
final class PictureMetadata
{
    public static function strip(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8") => self::jpeg($bytes),
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => self::png($bytes),
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => self::webp($bytes),
            default => $bytes,
        };
    }

    private static function jpeg(string $bytes): string
    {
        $out = '';
        $turn = null;
        $at = 2;
        $length = strlen($bytes);
        while ($at + 4 <= $length) {
            if ($bytes[$at] !== "\xFF") {
                return $bytes;
            }
            $marker = ord($bytes[$at + 1]);
            if ($marker === 0xFF) {
                $at++;
                continue;
            }
            if ($marker === 0xDA) {
                $exif = $turn === null ? '' : "\xFF\xE1" . pack('n', 34) . "Exif\0\0MM\0\x2A" . pack('Nnnn', 8, 1, 0x0112, 3) . pack('Nnn', 1, $turn, 0) . pack('N', 0);

                return "\xFF\xD8" . $exif . $out . substr($bytes, $at);
            }
            $size = self::int('n', $bytes, $at + 2);
            if ($size < 2 || $at + 2 + $size > $length) {
                return $bytes;
            }
            $segment = substr($bytes, $at, 2 + $size);
            if ($marker === 0xE1) {
                $turn ??= self::orientation(substr($segment, 4));
            } elseif ($marker !== 0xED && $marker !== 0xFE) {
                $out .= $segment;
            }
            $at += 2 + $size;
        }

        return $bytes;
    }

    /** Which way up an EXIF part says the picture is; null when upright or unsaid. */
    private static function orientation(string $exif): ?int
    {
        if (!str_starts_with($exif, "Exif\0\0") || strlen($exif) < 16) {
            return null;
        }
        $tiff = substr($exif, 6);
        [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
        $at = self::int($long, $tiff, 4);
        $entries = self::int($short, $tiff, $at);
        for ($i = 0; $i < $entries && $at + 14 + $i * 12 <= strlen($tiff); $i++) {
            if (self::int($short, $tiff, $at + 2 + $i * 12) === 0x0112) {
                $turn = self::int($short, $tiff, $at + 10 + $i * 12);

                return $turn >= 2 && $turn <= 8 ? $turn : null;
            }
        }

        return null;
    }

    private static function png(string $bytes): string
    {
        $out = substr($bytes, 0, 8);
        $at = 8;
        while ($at + 12 <= strlen($bytes)) {
            $size = self::int('N', $bytes, $at) + 12;
            if ($at + $size > strlen($bytes)) {
                return $bytes;
            }
            $kind = substr($bytes, $at + 4, 4);
            if (!in_array($kind, ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'], true)) {
                $out .= substr($bytes, $at, $size);
            }
            if ($kind === 'IEND') {
                return $out;
            }
            $at += $size;
        }

        return $bytes;
    }

    private static function webp(string $bytes): string
    {
        $out = '';
        $at = 12;
        while ($at + 8 <= strlen($bytes)) {
            $size = self::int('V', $bytes, $at + 4);
            if ($at + 8 + $size > strlen($bytes)) {
                return $bytes;
            }
            $kind = substr($bytes, $at, 4);
            $chunk = str_pad(substr($bytes, $at, 8 + $size), 8 + $size + $size % 2, "\0");
            if ($kind === 'VP8X' && $size >= 1) {
                // The two flags that say EXIF and XMP follow.
                $chunk[8] = chr(ord($chunk[8]) & ~0x0C);
            }
            if ($kind !== 'EXIF' && $kind !== 'XMP ') {
                $out .= $chunk;
            }
            $at += 8 + $size + $size % 2;
        }

        return 'RIFF' . pack('V', strlen($out) + 4) . 'WEBP' . $out;
    }

    private static function int(string $format, string $bytes, int $at): int
    {
        $width = $format === 'n' || $format === 'v' ? 2 : 4;
        $part = $at < 0 ? '' : substr($bytes, $at, $width);

        return strlen($part) === $width ? (int) (unpack($format, $part)[1] ?? 0) : 0;
    }
}
