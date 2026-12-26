<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\PageImages;
use Whity\Core\Document\Render\PageImagesInterface;
use Whity\Core\Document\Render\RenderServiceUnavailableException;

/**
 * A finished PDF, made ready for one printer (WHIT-2155, whity-desktop ADR
 * 0011, section 6). The computer gets pictures of the pages and never a PDF:
 * people can add one made elsewhere to a document, and no program on a
 * counter's computer should have to read that.
 *
 * @phpstan-import-type Printer from Printers
 */
final class PagesForPrinter
{
    /** What a till's receipt printer prints with. */
    private const RECEIPT_DPI = 203;
    /** Sharp first; the second when a long document would be too much to send. */
    private const DOCUMENT_DPI = [300, 200];
    /** An 80 mm roll, and a little for rounding. */
    private const ROLL_MM = 82;

    public function __construct(private readonly PageImagesInterface $images)
    {
    }

    /**
     * @param Printer $printer
     * @return array{type: string, bytes: string}|string the document, or why not
     */
    public function make(string $pdf, array $printer): array|string
    {
        $receipt = $printer['kind'] === Printers::RECEIPT;
        if (!$receipt && $printer['kind'] !== Printers::DOCUMENT) {
            return 'wrong_kind';
        }
        try {
            foreach ($receipt ? [self::RECEIPT_DPI] : self::DOCUMENT_DPI as $dpi) {
                $pages = $this->images->pageImages($pdf, $dpi, $receipt);
                if ($pages === null) {
                    return 'renderer_outdated';
                }
                if ($receipt && $pages->widthMm > self::ROLL_MM) {
                    return 'not_a_receipt';
                }
                if (strlen($pages->bytes) <= PrintJobs::MAX_DOCUMENT_BYTES) {
                    return ['type' => PageImages::TYPE, 'bytes' => $pages->bytes];
                }
            }
        } catch (DocumentRenderRejectedException) {
            return 'bad_document';
        } catch (RenderServiceUnavailableException) {
            return 'renderer_away';
        }

        return 'too_long';
    }
}
