<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/** Where a refund is (SDK 1.193). */
enum RefundState: string
{
    /** Asked for, and the provider hasn't said it is done. */
    case Pending = 'pending';
    case Done = 'done';
    case Failed = 'failed';
}
