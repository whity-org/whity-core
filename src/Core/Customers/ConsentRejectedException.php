<?php

declare(strict_types=1);

namespace Whity\Core\Customers;

/** A consent that can't be given or taken back, with what to tell the person (WHIT-1593). */
final class ConsentRejectedException extends \RuntimeException
{
    /** @param string $words what the person reads: fixed text written here, never from elsewhere */
    private function __construct(public readonly string $words, public readonly int $status, public readonly string $reason)
    {
        parent::__construct($words);
    }

    /** Not a workspace or platform the person is a customer of, or none at all: the same answer. */
    public static function notFound(): self
    {
        return new self('This page is not here.', 404, 'not_found');
    }

    public static function purpose(string $purpose): self
    {
        return $purpose === 'fulfil'
            ? new self('What your orders need is always shared with the vendor that fulfils them, so there is nothing to turn off.', 422, 'not_a_choice')
            : new self('Choose something from the list.', 422, 'unknown_purpose');
    }
}
