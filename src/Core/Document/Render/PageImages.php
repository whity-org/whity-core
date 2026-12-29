<?php

declare(strict_types=1);

namespace Whity\Core\Document\Render;

/**
 * Pictures of a PDF's pages in one file (render-service/src/images.js), for a
 * printer that can't read a PDF (WHIT-2155).
 */
final class PageImages
{
    public const TYPE = 'application/vnd.whity.pages';

    public function __construct(
        public readonly string $bytes,
        public readonly int $pageCount,
        /** Of the widest page. */
        public readonly int $widthMm,
    ) {
    }
}
