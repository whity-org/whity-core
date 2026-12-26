<?php

declare(strict_types=1);

namespace Whity\Sdk\Documents;

/**
 * {@see DocumentFiles::switchOn()} was not asked by the person themself, signed
 * in to this workspace and allowed to read documents here (SDK 1.282).
 */
final class DocumentsRefused extends \RuntimeException implements \Whity\Sdk\SdkException
{
}
