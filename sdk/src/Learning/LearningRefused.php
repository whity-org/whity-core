<?php

declare(strict_types=1);

namespace Whity\Sdk\Learning;

/**
 * Core refused a learning call (SDK 1.280): `status` is 404 for something
 * not in this workspace, 409 for a step that isn't possible now, 422 for a
 * value that doesn't look right (`field` says which). The message is safe to
 * show a person.
 */
final class LearningRefused extends \RuntimeException implements \Whity\Sdk\SdkException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
