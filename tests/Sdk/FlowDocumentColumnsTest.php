<?php

declare(strict_types=1);

namespace Tests\Sdk;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Render\FlowDocument;
use Whity\Sdk\Render\RenderRejectedException;

/** Two columns, a letterhead with a code, and facts (SDK 1.298). */
final class FlowDocumentColumnsTest extends TestCase
{
    public function testAPluginPutsItsOwnPictureInAColumn(): void
    {
        $payload = FlowDocument::create()
            ->letterhead('Example Bakery', title: 'Job order', code: 'https://example.com/1', codeCaption: 'Scan for status')
            ->columns(
                static fn (FlowDocument $c) => $c->facts(['Customer' => 'Northwind'])->figure('data:image/svg+xml;base64,PHN2Zy8+'),
                static fn (FlowDocument $c) => $c->paragraph('Steps'),
            )
            ->toPayload();

        self::assertSame(['value' => 'https://example.com/1', 'caption' => 'Scan for status'], $payload['content'][0]['qr']);
        self::assertSame([['facts', 'figure'], ['paragraph']], array_map(
            static fn (array $column): array => array_column($column, 'type'),
            $payload['content'][1]['columns'],
        ));
    }

    public function testALetterheadWithoutACodeHasNone(): void
    {
        self::assertArrayNotHasKey('qr', FlowDocument::create()->letterhead('Example Bakery')->toPayload()['content'][0]);
    }

    public function testRefusesWhatCannotPrint(): void
    {
        $nothing = static fn (FlowDocument $c) => $c;
        $tries = [
            static fn () => FlowDocument::create()->columns($nothing, $nothing),
            static fn () => FlowDocument::create()->columns(static fn (FlowDocument $c) => $c->pageBreak(), $nothing),
            static fn () => FlowDocument::create()->columns(static fn (FlowDocument $c) => $c->columns(static fn (FlowDocument $d) => $d->paragraph('x'), $nothing), $nothing),
            static fn () => FlowDocument::create()->columns(static fn (FlowDocument $c) => $c->figure('https://example.com/a.svg'), $nothing),
            static fn () => FlowDocument::create()->letterhead('Example Bakery', logo: 'https://example.com/a.png'),
            static fn () => FlowDocument::create()->facts([]),
        ];
        foreach ($tries as $i => $try) {
            try {
                $try();
                self::fail("number {$i} was taken");
            } catch (RenderRejectedException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
