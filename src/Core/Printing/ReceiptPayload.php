<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Whity\Core\Document\Print\PageSizes;
use Whity\Sdk\Printing\Receipt;

/**
 * A plugin's receipt, line by line, as the print service draws it (WHIT-2155,
 * SDK 1.291). It only ever becomes words, rules and codes on an 80 mm roll:
 * nothing a plugin writes reaches a printer as a command.
 */
final class ReceiptPayload
{
    /** @return array<string, mixed> for {@see \Whity\Core\Document\Render\RenderServiceClient::renderFlow()} */
    public static function of(Receipt $receipt): array
    {
        $roll = PageSizes::resolve(PageSizes::ROLL_80);
        $margin = $roll['marginMm'];

        return [
            'page' => [
                'widthMm' => $roll['widthMm'],
                'heightMm' => $roll['heightMm'],
                'margin' => ['topMm' => $margin, 'rightMm' => $margin, 'bottomMm' => $margin, 'leftMm' => $margin],
            ],
            'direction' => $receipt->isRightToLeft() ? 'rtl' : 'ltr',
            'content' => self::blocks($receipt->lines()),
        ];
    }

    /**
     * @param list<array<string, string|bool>> $lines
     * @return list<array<string, mixed>>
     */
    private static function blocks(array $lines): array
    {
        $blocks = [];
        foreach ($lines as $line) {
            $text = (string) ($line['text'] ?? '');
            $pair = [(string) ($line['label'] ?? ''), (string) ($line['value'] ?? '')];
            $last = array_key_last($blocks);
            if ($line['type'] === 'pair' && $last !== null && $blocks[$last]['type'] === 'table' && ($blocks[$last]['columns'] ?? null) === []) {
                $blocks[$last]['rows'][] = $pair;
                continue;
            }
            $blocks[] = match ($line['type']) {
                // An older print service leaves it at the start of the line.
                'title' => ['type' => 'heading', 'level' => 2, 'text' => $text, 'align' => 'center', 'unnumbered' => true, 'inContents' => false, 'spaceBeforeMm' => 1, 'spaceAfterMm' => 1],
                'text' => ['type' => 'paragraph', 'text' => $text, 'spaceAfterMm' => 1]
                    + ($line['align'] === Receipt::START ? [] : ['align' => $line['align']])
                    + ($line['bold'] === true ? ['runs' => [['text' => $text, 'bold' => true]]] : []),
                'pair' => ['type' => 'table', 'columns' => [], 'rows' => [$pair], 'align' => ['start', 'end'], 'spaceAfterMm' => 1],
                // The head of a table is bold with a strong rule under it.
                'total' => ['type' => 'table', 'columns' => $pair, 'rows' => [], 'align' => ['start', 'end'], 'spaceAfterMm' => 2],
                // A divider is grey, which a till's printer has not got.
                'line' => ['type' => 'table', 'columns' => [''], 'rows' => [], 'spaceAfterMm' => 2],
                'qr' => ['type' => 'qr', 'value' => $pair[1]],
                'barcode' => ['type' => 'barcode', 'symbology' => 'code128', 'value' => $pair[1], 'showText' => true],
                default => throw new \LogicException('A receipt has a line this Whity does not know.'),
            };
            if ($line['type'] === 'qr' && $line['under'] !== '') {
                $blocks[] = ['type' => 'paragraph', 'text' => (string) $line['under'], 'align' => 'center', 'spaceAfterMm' => 1];
            }
        }

        return $blocks;
    }
}
