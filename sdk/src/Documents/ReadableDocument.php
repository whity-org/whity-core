<?php

declare(strict_types=1);

namespace Whity\Sdk\Documents;

use DateTimeImmutable;

/** An issued document somebody may see, as {@see DocumentFiles} lists it (SDK 1.285). */
final class ReadableDocument
{
    /**
     * @param string $number its number; empty when it has none
     * @param bool $withdrawn whether it was withdrawn since; its PDF is then no longer given
     * @param string $checksum SHA-256 of the current PDF, which changes when the PDF is printed again; empty while there is no PDF
     * @param int $bytes the size of the current PDF; 0 while there is none
     */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly string $number,
        public readonly DateTimeImmutable $createdAt,
        public readonly bool $withdrawn,
        public readonly string $checksum,
        public readonly int $bytes,
    ) {
    }
}
