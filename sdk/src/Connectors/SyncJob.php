<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * One thing a connector keeps in step: one record type, one direction (SDK
 * 1.214). A two-way sync is two jobs.
 *
 * Record types are Whity's, written and read by core: `contact` in 1.214.
 * Others are added as additive minors.
 */
final class SyncJob
{
    public const IN = 'in';
    public const OUT = 'out';

    public const CONTACT = 'contact';
    public const RECORD_TYPES = [self::CONTACT];

    public const LEADS_WHITY = 'whity';
    public const LEADS_OUTSIDE = 'outside';
    public const LEADS_NEWEST = 'newest';

    /**
     * @param array<string, string> $label  what people read, `en` and `ar`
     * @param int                   $every  minutes between runs; core never runs one more often than every 5
     * @param string                $leads  who wins when both sides changed a linked record, until a person chooses
     */
    public function __construct(
        public readonly string $key,
        public readonly string $recordType,
        public readonly string $direction,
        public readonly Mapper $mapper,
        public readonly array $label,
        public readonly int $every = 15,
        public readonly string $leads = self::LEADS_NEWEST,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,39}$/', $key) !== 1) {
            throw new \InvalidArgumentException("SyncJob: key '{$key}' is not 1 to 40 lowercase letters, digits, '.', '_' and '-'.");
        }
        if (!in_array($recordType, self::RECORD_TYPES, true)) {
            throw new \InvalidArgumentException("SyncJob: '{$recordType}' is not a record type this SDK knows.");
        }
        if ($direction !== self::IN && $direction !== self::OUT) {
            throw new \InvalidArgumentException("SyncJob: direction is 'in' or 'out'.");
        }
        if (!in_array($leads, [self::LEADS_WHITY, self::LEADS_OUTSIDE, self::LEADS_NEWEST], true)) {
            throw new \InvalidArgumentException("SyncJob: leads is 'whity', 'outside' or 'newest'.");
        }
    }

    /** How often it runs, in minutes, never under 5. */
    public function minutes(): int
    {
        return max(5, $this->every);
    }
}
