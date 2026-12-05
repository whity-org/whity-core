<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/** When the money is taken (SDK 1.193, MK.14). */
enum CaptureMode: string
{
    /** When the customer pays. */
    case Now = 'now';
    /** Reserved when the customer pays, taken when the work is done. */
    case Later = 'later';
}
