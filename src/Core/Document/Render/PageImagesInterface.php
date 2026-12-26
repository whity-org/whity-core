<?php

declare(strict_types=1);

namespace Whity\Core\Document\Render;

/**
 * The render service's pictures of pages (WHIT-2155). Apart from
 * {@see RenderServiceClientInterface}, because a render service from before
 * them still makes every PDF: only printing from the browser needs this.
 */
interface PageImagesInterface
{
    /**
     * @param int  $dpi  dots an inch, 72 to 300
     * @param bool $roll cut the empty end off each page, for paper without a page end
     * @return PageImages|null null when this render service can't make pictures yet
     * @throws DocumentRenderRejectedException   It won't draw this PDF, and says why.
     * @throws RenderServiceUnavailableException It can't be reached or failed.
     */
    public function pageImages(string $pdf, int $dpi, bool $roll): ?PageImages;
}
