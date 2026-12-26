<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Printing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Printing\ReceiptPayload;
use Whity\Sdk\Printing\PrintRefused;
use Whity\Sdk\Printing\Receipt;

/** A plugin's receipt as the print service draws it (WHIT-2155, SDK 1.291). */
final class ReceiptPayloadTest extends TestCase
{
    public function testTheLinesBecomeBlocksOnAnEightyMillimetreRoll(): void
    {
        $payload = ReceiptPayload::of(
            Receipt::make()->title('Example Bakery')->text('Thank you', Receipt::CENTER, true)->line()
                ->pair('Bread', '$3.00')->pair('Cake', '$2.00')->total('Total', '$5.00')->pair('Card', '$5.00')
                ->qr('https://example.com', 'Scan me')->barcode('RCT-1')
        );
        self::assertSame(['ltr', 80.0, 4.0], [$payload['direction'], $payload['page']['widthMm'], $payload['page']['margin']['leftMm']]);
        self::assertSame(['heading', 'paragraph', 'table', 'table', 'table', 'table', 'qr', 'paragraph', 'barcode'], array_column($payload['content'], 'type'));
        self::assertSame([['Bread', '$3.00'], ['Cake', '$2.00']], $payload['content'][3]['rows']);
        self::assertSame(['Total', '$5.00'], $payload['content'][4]['columns']);
        self::assertSame([['text' => 'Thank you', 'bold' => true]], $payload['content'][1]['runs']);
        self::assertSame(['https://example.com', 'RCT-1'], [$payload['content'][6]['value'], $payload['content'][8]['value']]);
        self::assertSame('rtl', ReceiptPayload::of(Receipt::rightToLeft()->title('مخبز المثال'))['direction']);
    }

    public function testAReceiptIsNeverChangedByWhatIsAddedToACopy(): void
    {
        $head = Receipt::make()->title('Example Bakery');
        $head->text('One');
        self::assertCount(1, $head->lines());
    }

    /** @return array<string, array{callable(Receipt): Receipt}> */
    public static function wrong(): array
    {
        return [
            'nothing' => [static fn (Receipt $r): Receipt => $r->text('  ')],
            'a printer command' => [static fn (Receipt $r): Receipt => $r->text("Bread\x1Bp0")],
            'a line break' => [static fn (Receipt $r): Receipt => $r->pair("Bread\nCake", '1')],
            'too many words' => [static fn (Receipt $r): Receipt => $r->text(str_repeat('a', Receipt::MAX_TEXT + 1))],
            'not text' => [static fn (Receipt $r): Receipt => $r->title("\xFF\xFE")],
            'an unknown side' => [static fn (Receipt $r): Receipt => $r->text('Bread', 'left')],
            'a barcode a till cannot read' => [static fn (Receipt $r): Receipt => $r->barcode('خبز')],
            'a QR code too large' => [static fn (Receipt $r): Receipt => $r->qr(str_repeat('a', Receipt::MAX_QR_BYTES + 1))],
            'too many lines' => [static function (Receipt $r): Receipt {
                for ($i = 0; $i <= Receipt::MAX_LINES; $i++) {
                    $r = $r->line();
                }

                return $r;
            }],
        ];
    }

    /** @param callable(Receipt): Receipt $add */
    #[DataProvider('wrong')]
    public function testWhatCannotBePrintedIsRefused(callable $add): void
    {
        try {
            $add(Receipt::make());
        } catch (PrintRefused $refused) {
            self::assertSame(PrintRefused::BAD_CONTENT, $refused->reason);

            return;
        }
        self::fail('it was taken');
    }
}
