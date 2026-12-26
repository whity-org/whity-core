<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * A {@see Connector} that can look one record up by its id (SDK 1.284). When a
 * sync was cut off and a record on the other side looks like the one Whity was
 * sending, a person can say "It's already there"; core asks here first whether
 * it still is, and then links the two. Without this, that isn't offered.
 */
interface FindsRecord
{
    /**
     * The record with this id on the other side, or null when it isn't there or
     * was deleted. `$job` is the job that sends this kind of record. Throw
     * {@see ConnectorException} when the other side gives no answer: null means
     * it surely isn't there.
     */
    public function find(Connection $connection, SyncJob $job, string $externalId): ?OutsideRecord;
}
