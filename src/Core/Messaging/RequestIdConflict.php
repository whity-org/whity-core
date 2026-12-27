<?php

declare(strict_types=1);

namespace Whity\Core\Messaging;

/**
 * A customer's app sent a `request_id` it already used, with other words
 * (WHIT-2082). Nothing is filed.
 */
final class RequestIdConflict extends \RuntimeException
{
    public const SENTENCE = 'This request_id was already used for another message.';

    public function __construct()
    {
        parent::__construct(self::SENTENCE);
    }
}
