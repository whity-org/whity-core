<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

use Whity\Sdk\SdkException;

/**
 * Something a caller of {@see Listings}, or whoever chose what to buy, can fix
 * (SDK 1.196, WHIT-1520).
 *
 * Branch on `reason`, which is stable; the message is for people.
 */
final class CatalogueRejected extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace. */
    public const NO_WORKSPACE = 'no_workspace';
    /** The acting person is not in the workspace or lacks the permission. */
    public const FORBIDDEN = 'forbidden';
    /** No such listing in this workspace. */
    public const NOT_FOUND = 'not_found';
    /** An input that doesn't look right; see `field`. */
    public const INVALID = 'invalid';
    /** It can't be sold now: not on sale, sold out, outside its hours, or its pricing rule's plugin is off. */
    public const NOT_ON_SALE = 'not_on_sale';
    /** The add-ons chosen don't fit: one is missing, too many, or run out. */
    public const ADD_ONS = 'add_ons';
    /** Less or more than it is sold in, or a part of something sold whole. */
    public const QUANTITY = 'quantity';

    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly ?string $field = null,
        public readonly string $reason = self::INVALID,
    ) {
        parent::__construct($message, $status);
    }
}
