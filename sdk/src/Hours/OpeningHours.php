<?php

declare(strict_types=1);

namespace Whity\Sdk\Hours;

/**
 * The opening hours people keep in Whity, for a plugin (SDK 1.196, WHIT-1520,
 * register MK.9).
 *
 * A host service, resolved from the container:
 *
 *     $hours = \Whity\app(\Whity\Sdk\Hours\OpeningHours::class);
 *     $open = $hours?->of(OpeningHours::BRANCH, $branchId)->isOpen(new \DateTimeImmutable());
 *
 * THE WORKSPACE is the one the call runs in; without one every method throws
 * `\RuntimeException`. Reading only: people write them on Menu, Opening hours.
 *
 * In tests build a {@see Schedule} yourself, or use
 * {@see \Whity\Sdk\Testing\FakeOpeningHours}. Absent (null from the
 * container) on a host older than 1.196.
 */
interface OpeningHours
{
    /** The workspace itself; its id is 0. */
    public const WORKSPACE = 'workspace';
    /** An organizational unit. */
    public const BRANCH = 'ou';
    /** Something the workspace sells. */
    public const LISTING = 'listing';

    /**
     * The hours of one subject, in its own time zone: a branch's, else the
     * workspace's. A branch with none of its own has the workspace's hours.
     * Anything with no hours at all is always open ({@see Schedule::isSet()}).
     */
    public function of(string $subjectType, int $subjectId = 0): Schedule;
}
