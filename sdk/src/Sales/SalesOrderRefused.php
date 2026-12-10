<?php

declare(strict_types=1);

namespace Whity\Sdk\Sales;

use Whity\Sdk\SdkException;

/**
 * Why sales orders didn't do what a plugin asked (SDK (working), WHIT-1584).
 * Branch on `reason`, which is stable; the message is written for the person
 * and safe to show.
 */
final class SalesOrderRefused extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace. */
    public const NO_WORKSPACE = 'no_workspace';
    /** No such order, contact, deal, item or place here. */
    public const NOT_FOUND = 'not_found';
    /** Something given doesn't look right; {@see self::$field} names it. */
    public const INVALID = 'invalid';
    /** The acting person doesn't hold `sales_orders:write` here. */
    public const NOT_ALLOWED = 'not_allowed';
    /** A plugin's filter hook refused it. */
    public const VETOED = 'vetoed';

    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }
}
