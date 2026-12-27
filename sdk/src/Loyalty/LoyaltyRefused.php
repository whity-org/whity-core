<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

use Whity\Sdk\SdkException;

/**
 * Why loyalty didn't do what a plugin asked (SDK 1.212, WHIT-1576). Branch on
 * `reason`, which is stable and the same code the API answers; the message is
 * written for the person and safe to show.
 */
final class LoyaltyRefused extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace. */
    public const NO_WORKSPACE = 'no_workspace';
    /** No such account, programme, reward or contact here. */
    public const NOT_FOUND = 'not_found';
    /** Something given doesn't look right; {@see self::$field} names it. */
    public const INVALID = 'invalid';
    /** The acting person doesn't hold `loyalty:write` here. */
    public const NOT_ALLOWED = 'not_allowed';
    /** Nothing can be added to this programme now. */
    public const NOT_LIVE = 'not_live';
    /** The reward was removed, or its programme is a draft or ended. */
    public const NOT_GIVEN = 'not_given';
    /** They have fewer than the reward costs. */
    public const NOT_ENOUGH = 'not_enough';
    /** Nobody asked the customer their name yet: ask, then send `checked` (SDK 1.278). */
    public const NEEDS_CHECK = 'needs_check';
    /** Only a signed-in person making the request themselves can check the name: pass them as `$actingProfileId` (SDK 1.278). */
    public const PERSON_ONLY = 'person_only';
    /** The contact is archived and isn't collecting yet. */
    public const ARCHIVED = 'archived';
    /** The reference was used for another account or kind. */
    public const EXTERNAL_REF = 'external_ref';
    /** Some of what it added has been used: undo the reward first. */
    public const USED = 'used';
    /** Some of what it added has expired. */
    public const EXPIRED = 'expired';
    /** An entry of this kind can't be undone. */
    public const NOT_UNDONE = 'not_undone';
    /** The acting person may undo only their own, for a day. */
    public const NOT_YOURS = 'not_yours';

    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }
}
