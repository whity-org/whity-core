<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/**
 * Where a payment is (SDK 1.193, design section 45 §7.1). A gateway reports the
 * ones a provider knows; core alone works out `PartlyRefunded` and `Refunded`
 * from the refunds it keeps.
 */
enum IntentState: string
{
    case Created = 'created';
    /** Waiting for the customer: a page to pay on, or a transfer to make. */
    case RequiresAction = 'requires_action';
    /** Reserved, or promised in cash. Not taken yet. */
    case Authorised = 'authorised';
    case Captured = 'captured';
    case PartlyRefunded = 'partly_refunded';
    case Refunded = 'refunded';
    /** Let go without taking anything. */
    case Voided = 'voided';
    case Failed = 'failed';
    /** The customer didn't pay in time, or the reservation ran out. */
    case Expired = 'expired';
}
