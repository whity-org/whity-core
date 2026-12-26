<?php

declare(strict_types=1);

namespace Whity\Sdk\Documents;

use Whity\Sdk\SdkException;

/** A PDF over {@see DocumentFiles::MAX_BYTES} (SDK 1.284). It is refused before it is read. */
final class DocumentTooLarge extends \RuntimeException implements SdkException
{
    public function __construct(public readonly int $bytes)
    {
        parent::__construct(sprintf('This PDF is %d MB; a plugin can read up to %d MB.', (int) ceil($bytes / 1048576), intdiv(DocumentFiles::MAX_BYTES, 1048576)));
    }
}
