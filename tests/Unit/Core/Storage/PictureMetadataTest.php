<?php

declare(strict_types=1);

namespace Whity\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use Whity\Core\Storage\PictureMetadata;

final class PictureMetadataTest extends TestCase
{
    private const NOTE = 'place 31.95N 35.91E';

    public function testAJpegLosesItsNotesAndKeepsWhichWayUpItIs(): void
    {
        foreach (['II' => ['v', 'V'], 'MM' => ['n', 'N']] as $order => [$short, $long]) {
            $tiff = $order . pack($short, 42) . pack($long, 8) . pack($short, 1)
                . pack($short, 0x0112) . pack($short, 3) . pack($long, 1) . pack($short, 6) . pack($short, 0) . pack($long, 0) . self::NOTE;
            $kept = self::segment("\xE0", "JFIF\0\1\1\0\0\1\0\1\0\0") . self::segment("\xDB", str_repeat("\1", 65));
            $scan = "\xFF\xDA\0\2picture\xFF\xD9";
            $clean = PictureMetadata::strip("\xFF\xD8" . self::segment("\xE1", "Exif\0\0" . $tiff) . self::segment("\xE1", 'http://ns.adobe.com/xap/1.0/' . self::NOTE)
                . self::segment("\xFE", self::NOTE) . $kept . $scan);

            self::assertStringNotContainsString(self::NOTE, $clean);
            self::assertStringEndsWith($kept . $scan, $clean);
            // Read back the one note that stays: orientation 6.
            self::assertSame("\xFF\xE1" . pack('n', 34) . "Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0", substr($clean, 2, 36));
            self::assertSame($clean, PictureMetadata::strip($clean));
        }
    }

    public function testAPngLosesItsNotes(): void
    {
        $plain = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $chunk = static fn (string $kind, string $data): string => pack('N', strlen($data)) . $kind . $data . pack('N', crc32($kind . $data));
        $noted = substr($plain, 0, 33) . $chunk('eXIf', self::NOTE) . $chunk('iTXt', self::NOTE) . substr($plain, 33);

        self::assertSame($plain, PictureMetadata::strip($noted));
        self::assertSame($plain, PictureMetadata::strip($plain));
    }

    public function testAWebpLosesItsNotesAndStopsNamingThem(): void
    {
        $chunk = static fn (string $kind, string $data): string => $kind . pack('V', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\0" : '');
        $file = static fn (string $body): string => 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body;
        $noted = $file($chunk('VP8X', "\x1C" . str_repeat("\0", 9)) . $chunk('VP8L', 'pic') . $chunk('EXIF', self::NOTE) . $chunk('XMP ', self::NOTE));

        self::assertSame($file($chunk('VP8X', "\x10" . str_repeat("\0", 9)) . $chunk('VP8L', 'pic')), PictureMetadata::strip($noted));
    }

    public function testWhatItCannotFollowStaysAsItIs(): void
    {
        foreach (['', 'plain text', "\xFF\xD8\xFF", "\xFF\xD8\xFF\xE1\xFF\xFFshort", "\x89PNG\r\n\x1A\n\0\0\xFF\xFFeXIf"] as $bytes) {
            self::assertSame($bytes, PictureMetadata::strip($bytes));
        }
    }

    private static function segment(string $marker, string $data): string
    {
        return "\xFF" . $marker . pack('n', strlen($data) + 2) . $data;
    }
}
