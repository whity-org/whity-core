<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

/** Why a workspace can't be deleted, or kept, now (WHIT-1368). */
final class DeletionRefused extends \RuntimeException
{
    public const NOT_AVAILABLE = 'deletion_not_available';
    public const BLOCKED = 'deletion_blocked';
    public const ALREADY_CLOSING = 'already_closing';
    public const NOT_CLOSING = 'not_closing';
    public const WRONG_HANDLE = 'wrong_handle';
    public const COPY_FIRST = 'copy_first';
    /** The payment service didn't stop the renewal. */
    public const BILLING = 'billing_unavailable';
    /** It has a subscription, and no payment plugin is on that could stop it (WHIT-2130). */
    public const BILLING_OFF = 'billing_off';

    /** @param list<string> $blocks codes of {@see DeletionBlocks} */
    public function __construct(public readonly string $reason, public readonly array $blocks = [])
    {
        parent::__construct($reason);
    }
}
