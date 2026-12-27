<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Printing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Printing\LabelDocument;

final class LabelDocumentTest extends TestCase
{
    private const PLACE = ['x' => 1, 'y' => 1, 'width' => 20, 'height' => 8];

    public function testItPassesOnWhatItKnowsAndNothingElse(): void
    {
        $label = LabelDocument::read(['width' => 50, 'height' => 30, 'command' => 'SELFTEST', 'labels' => [[
            ['type' => 'text', 'value' => 'خبز "Bread" \\["]', 'command' => 'CUT'] + self::PLACE,
            ['type' => 'barcode', 'code' => 'ean13', 'value' => '4006381333931'] + self::PLACE,
            ['type' => 'barcode', 'code' => 'code128', 'value' => 'A-12/3', 'text' => false] + self::PLACE,
            ['type' => 'qr', 'value' => 'https://example.com/خبز', 'x' => 30, 'y' => 1, 'width' => 20],
            ['type' => 'box'] + self::PLACE,
            ['type' => 'fill', 'x' => 0, 'y' => 29.8, 'width' => 50, 'height' => 0.2],
            ['type' => 'picture', 'png' => base64_encode("\x89PNG\r\n\x1a\nrest")] + self::PLACE,
        ]]]);
        self::assertInstanceOf(LabelDocument::class, $label);
        $document = $label->document();
        self::assertSame(LabelDocument::TYPE, $document['type']);
        self::assertStringNotContainsString('command', $document['bytes']);
        $parts = json_decode($document['bytes'], true, 512, JSON_THROW_ON_ERROR)['labels'][0];
        self::assertSame(['خبز "Bread" \\["]', 'start'], [$parts[0]['value'], $parts[0]['align']]);
        self::assertSame([true, false], [$parts[1]['text'], $parts[2]['text']]);
        self::assertCount(7, $parts);
    }

    /** @param array<string, mixed> $part */
    #[DataProvider('refused')]
    public function testItRefusesWhatItDoesNotKnow(array $part): void
    {
        self::assertIsString(LabelDocument::read(['width' => 50, 'height' => 30, 'labels' => [[$part]]]));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function refused(): array
    {
        $text = ['type' => 'text', 'value' => 'Bread'] + self::PLACE;

        return array_map(static fn (array $part): array => [$part], [
            'a command' => ['type' => 'raw', 'value' => 'PRINT 1'] + self::PLACE,
            'no kind' => self::PLACE,
            'a new line' => ['value' => "Bread\r\nPRINT 1"] + $text,
            'an escape' => ['value' => "\x1B!R"] + $text,
            'no letters' => ['value' => '  '] + $text,
            'too long' => ['value' => str_repeat('a', 201)] + $text,
            'not utf-8' => ['value' => "\xFF"] + $text,
            'over the edge' => ['x' => 31] + $text,
            'under the edge' => ['y' => 23] + $text,
            'before the edge' => ['x' => -1] + $text,
            'a place in words' => ['x' => '1'] + $text,
            'not a number' => ['x' => NAN] + $text,
            'nowhere' => ['width' => 0] + $text,
            'an unknown side' => ['align' => 'left'] + $text,
            'bars for Arabic' => ['type' => 'barcode', 'code' => 'code128', 'value' => 'خبز'] + self::PLACE,
            'a wrong check digit' => ['type' => 'barcode', 'code' => 'ean13', 'value' => '4006381333932'] + self::PLACE,
            'other bars' => ['type' => 'barcode', 'code' => 'code39', 'value' => 'A'] + self::PLACE,
            'a QR code with a new line' => ['type' => 'qr', 'value' => "a\nb"] + self::PLACE,
            'a QR code that is too full' => ['type' => 'qr', 'value' => str_repeat('a', 501)] + self::PLACE,
            'not a PNG' => ['type' => 'picture', 'png' => base64_encode('GIF89a')] + self::PLACE,
            'a thick box' => ['type' => 'box', 'line' => 6] + self::PLACE,
        ]);
    }

    public function testItRefusesTooMuchOfIt(): void
    {
        $text = ['type' => 'text', 'value' => 'Bread'] + self::PLACE;
        $read = static fn (array $over): LabelDocument|string => LabelDocument::read($over + ['width' => 50, 'height' => 30, 'labels' => [[$text]]]);
        self::assertInstanceOf(LabelDocument::class, $read([]));
        $picture = ['type' => 'picture', 'png' => base64_encode("\x89PNG\r\n\x1a\n" . str_repeat('x', 600000))] + self::PLACE;
        foreach ([
            ['width' => 121], ['height' => 4], ['width' => null], ['labels' => []], ['labels' => [[]]], ['labels' => ['a' => [$text]]],
            ['labels' => array_fill(0, 101, [$text])], ['labels' => [array_fill(0, 41, $text)]], ['labels' => [[$picture, $picture]]],
        ] as $over) {
            self::assertIsString($read($over));
        }
        self::assertIsString(LabelDocument::read('SIZE 50 mm'));
    }
}
