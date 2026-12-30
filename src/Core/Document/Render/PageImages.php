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

    /**
     * The pages one by one. "WPG1", dots an inch and the number of pages (two
     * bytes each), then each page's length (four bytes) and its PNG.
     *
     * @return list<string>
     */
    public function pages(): array
    {
        $count = strlen($this->bytes) < 8 ? 0 : (ord($this->bytes[6]) << 8) + ord($this->bytes[7]);
        $pages = [];
        for ($at = 8; count($pages) < $count; $at += 4 + strlen($page)) {
            $length = unpack('N', substr($this->bytes, $at, 4) . "\0\0\0\0");
            $page = substr($this->bytes, $at + 4, is_array($length) ? (int) $length[1] : 0);
            if ($page === '') {
                throw new RenderServiceUnavailableException('The pictures of the pages end too early');
            }
            $pages[] = $page;
        }

        return $pages;
    }
}
