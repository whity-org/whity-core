<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

/** Where one run of {@see WorkspacePurge} left a workspace (WHIT-1368). */
final class PurgeResult
{
    /** Nothing was deleted: something has to happen first. Tried again on the next run. */
    public const HELD = 'held';
    /** Some of it is gone and the rest follows on the next run. */
    public const WORKING = 'working';
    /** Nothing is left; it is looked at once more an hour later. */
    public const CHECKING = 'checking';
    /** Something keeps coming back or won't go. The operator has to look. */
    public const STUCK = 'stuck';
    public const DELETED = 'deleted';

    /** @param list<DeletionWait> $reasons what it waits for or what is left; for the operator */
    public function __construct(public readonly string $state, public readonly array $reasons = [])
    {
    }
}
