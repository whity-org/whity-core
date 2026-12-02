<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Keys;

/**
 * Who a feed request is, once its key has been checked (WHIT-1470): the
 * workspace and person the key belongs to, the person's capability closure
 * as it stands now, and the datasets the key was limited to.
 */
final class FeedCaller
{
    /**
     * @param callable(string, int|null=): bool $can      the person's permissions now
     * @param list<string>|null                 $datasets null when the key reads every dataset the person may
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly int $profileId,
        public readonly int $keyId,
        private readonly mixed $can,
        public readonly ?array $datasets,
    ) {
    }

    public function can(string $permission, ?int $ouId = null): bool
    {
        return ($this->can)($permission, $ouId);
    }

    /** @return callable(string, int|null=): bool */
    public function permissions(): callable
    {
        return $this->can;
    }

    /** Whether the key was made for this dataset. */
    public function covers(string $entitySet): bool
    {
        return $this->datasets === null || in_array($entitySet, $this->datasets, true);
    }
}
