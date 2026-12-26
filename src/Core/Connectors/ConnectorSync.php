<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use PDO;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Core\RateLimit\RateLimitStoreInterface;
use Whity\Sdk\Connectors\Connector;
use Whity\Sdk\Connectors\ConnectorException;
use Whity\Sdk\Connectors\OAuth2SignIn;
use Whity\Sdk\Connectors\OutboundRecord;
use Whity\Sdk\Connectors\OutsideRecord;
use Whity\Sdk\Connectors\SyncJob;
use Whity\Sdk\Http\Outbound\HttpClient;

/**
 * The sync engine (WHIT-1583, docs/design/46-connector-framework.md §4): runs
 * one sync job of one connection.
 *
 * - **Pages.** At most {@see PAGES} pages a run. Each page's writes, links and
 *   cursor commit together, so a run cut off repeats one page at most, and
 *   that repeat writes nothing: the link's outside version says it was seen.
 * - **Cut off while sending** (WHIT-2036). A new record is noted before the call
 *   ({@see SendingRecords}). One that may have arrived isn't sent again by
 *   itself: our own reference coming back links it, or a person decides.
 * - **Rate limits.** Each page read and each record written takes one call
 *   from the connection's bucket and, where the connector has one, the
 *   product's. An empty bucket parks the job until it has room.
 * - **Retries.** A failed run waits 1, 5, 15, 60 minutes, then 6 hours; after
 *   {@see FAILING_AFTER} in a row the connection is `failing`.
 * - **The schedule** lives on the job rows: {@see ConnectorsDueJob} queues what
 *   is due each minute, and a job never queues itself (the queue would drop
 *   that as a repeat of the one running).
 *
 * Nothing here throws to the queue: every outcome is written to the job row
 * and the log. Only a run whose worker was gone is dead-lettered; the next one
 * is then up to {@see ConnectorsDueJob}.
 *
 * @phpstan-import-type Link from ExternalLinks
 */
final class ConnectorSync
{
    public const PAGES = 10;
    public const OUT_BATCH = 50;
    public const FAILING_AFTER = 8;
    private const BACKOFF = [60, 300, 900, 3600];
    private const BACKOFF_MAX = 21600;

    private readonly LoggerInterface $logger;
    private readonly SendingRecords $sending;

    /**
     * @param \Closure(): int|null $clock unix seconds
     */
    public function __construct(
        private readonly ConnectionStore $store,
        private readonly ExternalLinks $links,
        private readonly Connectors $connectors,
        private readonly OAuth $oauth,
        private readonly HttpClient $http,
        private readonly RateLimitStoreInterface $limits,
        ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->sending = new SendingRecords($store->pdo());
    }

    /**
     * Run one job now.
     *
     * @return array<string, mixed> what happened, for the queue's record
     */
    public function run(int $tenantId, int $connectionId, string $jobKey): array
    {
        $connection = $this->store->get($tenantId, $connectionId);
        if ($connection === null || !in_array($connection['status'], [ConnectionStore::ACTIVE, ConnectionStore::FAILING, ConnectionStore::PREVIEW], true)) {
            return ['skipped' => 'not_running'];
        }
        $connector = $this->connectors->usable($tenantId, $connection['provider']);
        $job = $connector === null ? null : Connectors::job($connector, $jobKey);
        $records = $job === null ? null : $this->connectors->recordType($job->recordType);
        if ($connector === null || $job === null || $records === null) {
            return ['skipped' => 'not_offered'];
        }
        $row = $this->store->job($tenantId, $connectionId, $jobKey);
        $now = $this->now();
        if ($row === null || in_array($jobKey, (array) ($connection['settings']['off'] ?? []), true)) {
            return ['skipped' => 'off'];
        }
        if ($row['waiting_until'] !== null && $row['waiting_until'] > $now) {
            return ['skipped' => 'waiting'];
        }
        $preview = $connection['status'] === ConnectionStore::PREVIEW;
        if (!$preview && $job->direction === SyncJob::OUT) {
            foreach ($this->sending->cutOff($tenantId, $connectionId, $jobKey, $now) as $whityId) {
                $this->store->log($tenantId, $connectionId, $jobKey, 'record', 'error', 'The sync was stopped while it sent this record, so it wasn\'t sent again. Check whether the other system has it.', $now, null, $job->recordType, $whityId);
            }
        }
        if (!$preview && $job->direction === SyncJob::OUT && !$this->inboundCaughtUp($connection, $connector, $job)) {
            // Records coming in are matched first, so a record both sides have is linked, not sent twice.
            return ['skipped' => 'waiting_for_in'];
        }
        $counts = ['read' => 0, 'created' => 0, 'updated' => 0, 'linked' => 0, 'unlinked' => 0, 'skipped' => 0, 'failed' => 0];

        try {
            $host = $this->connection($connection, $connector);
            $more = $job->direction === SyncJob::IN
                ? $this->pullPages($connection, $connector, $job, $records, $host, $row['cursor'], $preview, $counts)
                : $this->pushRecords($connection, $connector, $job, $records, $host, $row['cursor'], $preview, $counts);
        } catch (Waiting $wait) {
            $until = ConnectionStore::later($this->now(), $wait->seconds);
            $this->store->jobWaits($tenantId, $connectionId, $jobKey, $until, $this->now());
            $this->finishedSome($connection, $job, $counts, $preview);

            return ['waiting' => $wait->seconds] + $counts;
        } catch (ConnectorException $e) {
            return $this->failed($connection, $job, $e, $counts, $preview);
        } catch (\Throwable $e) {
            // The class only: a message can carry a token or a customer's details.
            $this->logger->warning('Connector sync failed', ['provider' => $connection['provider'], 'connection' => $connectionId, 'job' => $jobKey, 'error' => $e::class]);

            return $this->failed($connection, $job, ConnectorException::temporary('The other system\'s answer couldn\'t be read.', $e), $counts, $preview);
        }

        $now = $this->now();
        if ($preview) {
            $this->savePreview($connection, $job, $records, $counts, $more);
            $this->store->jobSucceeded($tenantId, $connectionId, $jobKey, $now, $now);
            $this->parkPreviewJob($tenantId, $connectionId, $jobKey, $now);

            return ['preview' => true] + $counts;
        }
        $next = $more ? $now : ConnectionStore::later($now, $job->minutes() * 60);
        $this->store->jobSucceeded($tenantId, $connectionId, $jobKey, $next, $now);
        $this->store->synced($tenantId, $connectionId, $now);
        if ($connection['status'] === ConnectionStore::FAILING) {
            $this->store->syncFound($tenantId, $connectionId, ConnectionStore::ACTIVE, null, $now);
            $this->store->log($tenantId, $connectionId, $jobKey, 'recovered', 'info', 'Working again.', $now);
        }
        $this->finishedSome($connection, $job, $counts, false);

        return $counts;
    }

    /**
     * A `Connection` for one call: the access token refreshed when it is about
     * to run out, and saved again.
     *
     * @param array<string, mixed> $connection a row of {@see ConnectionStore}
     */
    public function connection(array $connection, Connector $connector): HostConnection
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        $secret = $this->store->secret($tenantId, $id);
        if ($connection['auth_kind'] === 'oauth2') {
            $signIn = $connector->signIn();
            if (!$signIn instanceof OAuth2SignIn) {
                throw ConnectorException::signInNeeded('This product now signs in another way. Sign in again.');
            }
            $refresh = $secret['refresh_token'] ?? null;
            if (OAuth::needsRefresh(['token_expires_at' => $connection['token_expires_at'] ?? null], $this->clock())) {
                if (!is_string($refresh) || $refresh === '') {
                    throw ConnectorException::signInNeeded('The sign-in ran out. Sign in again.');
                }
                $tokens = $this->oauth->refresh($signIn, $refresh, $this->clock());
                $secret = ['access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token']];
                $this->store->saveRenewed($tenantId, $id, $secret, $tokens['expires_at'], $tokens['scopes'], $this->now());
            }
        }

        return $this->connectionWith($connection, $secret);
    }

    /**
     * A `Connection` for one call with this secret, which need not be saved:
     * a new sign-in is checked with the product before it replaces the old one.
     *
     * @param array<string, mixed> $connection a row of {@see ConnectionStore}
     * @param array<string, mixed> $secret
     */
    public function connectionWith(array $connection, #[\SensitiveParameter] array $secret): HostConnection
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        if ($connection['auth_kind'] === 'oauth2') {
            $access = $secret['access_token'] ?? null;

            return new HostConnection($tenantId, $id, $connection['account_id'] ?? null, is_string($access) && $access !== '' ? $access : null, [], $this->http);
        }
        $typed = is_array($secret['fields'] ?? null) ? array_map('strval', $secret['fields']) : [];

        return new HostConnection($tenantId, $id, $connection['account_id'] ?? null, null, $typed, $this->http);
    }

    /** The time a call counts against the connector's rate limit; throws {@see Waiting} when there is no room. */
    public function take(Connector $connector, int $connectionId): void
    {
        $limit = $connector->rateLimit();
        $mine = $this->limits->hit('connector:' . $connector->key() . ':' . $connectionId, $limit->calls, $limit->seconds);
        if (!$mine->allowed) {
            throw new Waiting(max(1, $mine->retryAfter));
        }
        if ($limit->productCalls !== null) {
            $all = $this->limits->hit('connector:' . $connector->key(), $limit->productCalls, $limit->productSeconds);
            if (!$all->allowed) {
                throw new Waiting(max(1, $all->retryAfter));
            }
        }
    }

    /**
     * Whether every inbound job for the same record type has read the other side once since the
     * cursors were reset. Until then an outbound job waits, so nothing is created twice.
     *
     * @param array<string, mixed> $connection
     */
    private function inboundCaughtUp(array $connection, Connector $connector, SyncJob $out): bool
    {
        $off = (array) ($connection['settings']['off'] ?? []);
        foreach ($connector->syncJobs() as $in) {
            if ($in->direction !== SyncJob::IN || $in->recordType !== $out->recordType || in_array($in->key, $off, true)) {
                continue;
            }
            $row = $this->store->job((int) $connection['tenant_id'], (int) $connection['id'], $in->key);
            if ($row !== null && $row['last_success_at'] === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, int> $counts
     * @return bool whether more is ready now
     */
    private function pullPages(array $connection, Connector $connector, SyncJob $job, WhityRecordType $records, HostConnection $host, ?string $cursor, bool $preview, array &$counts): bool
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        $leads = $this->leads($connection, $job);
        $seen = [];
        for ($i = 0; $i < self::PAGES; $i++) {
            $this->take($connector, $id);
            $page = $connector->pull($host, $job, $cursor);
            if ($preview) {
                foreach ($page->records as $record) {
                    $this->previewOne($tenantId, $id, $job, $records, $record, $counts, $seen);
                }
            } else {
                $references = array_count_values(array_filter(array_map(static fn (OutsideRecord $r): string => $r->gone ? '' : ($r->reference ?? ''), $page->records), static fn (string $r): bool => $r !== ''));
                $this->inTransaction(function () use ($connection, $job, $records, $page, $leads, $references, &$counts): void {
                    foreach ($page->records as $record) {
                        if (!$record->gone && $this->links->byExternal((int) $connection['tenant_id'], (int) $connection['id'], $job->recordType, $record->id) === null
                            && $this->ours($connection, $job, $records, $record, ($references[$record->reference ?? ''] ?? 0) > 1, $counts)) {
                            $counts['read']++;
                            continue;
                        }
                        $this->pullOne($connection, $job, $records, $record, $leads, $counts);
                    }
                    if ($page->cursor !== null) {
                        $this->store->saveCursor((int) $connection['tenant_id'], (int) $connection['id'], $job->key, $page->cursor, $this->now());
                    }
                });
            }
            $cursor = $page->cursor ?? $cursor;
            if (!$page->more) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, int> $counts
     */
    private function pullOne(array $connection, SyncJob $job, WhityRecordType $records, OutsideRecord $record, string $leads, array &$counts): void
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        $actor = (int) ($connection['profile_id'] ?? 0);
        $now = $this->now();
        $counts['read']++;
        $link = $this->links->byExternal($tenantId, $id, $job->recordType, $record->id);

        // Nothing is deleted across systems: unlink, and say so.
        if ($record->gone) {
            $this->sending->notFound($tenantId, $id, $job->recordType, $record->id);
            if ($link !== null) {
                $this->links->remove($tenantId, $link['id']);
                // A new one there gets a new reference.
                $this->sending->settled($tenantId, $id, $job->recordType, $link['whity_id']);
                $counts['unlinked']++;
                $this->store->log($tenantId, $id, $job->key, 'unlinked', 'info', 'Deleted in the other system, so no longer linked. Nothing was deleted in Whity.', $now, null, $job->recordType, $link['whity_id'], $record->id);
            } else {
                $counts['skipped']++;
            }

            return;
        }
        // A page read again, or a record that didn't change: nothing to write.
        if ($link !== null && $record->version !== '' && $link['external_version'] === $record->version) {
            $counts['skipped']++;

            return;
        }
        try {
            $fields = $job->mapper->toWhity($record->fields);
            if ($link !== null) {
                $current = $records->find($tenantId, $link['whity_id']);
                if ($current === null) {
                    // Archived or gone in Whity: unlink, never bring it back.
                    $this->links->remove($tenantId, $link['id']);
                    $counts['unlinked']++;

                    return;
                }
                $changedHere = $link['whity_version'] !== null && $current['version'] !== $link['whity_version'];
                if ($leads === SyncJob::LEADS_WHITY && $changedHere) {
                    $this->links->link($tenantId, $id, $job->recordType, $link['whity_id'], $record->id, $record->version, $link['whity_version'], SyncJob::IN, $now);
                    $counts['skipped']++;

                    return;
                }
                if ($leads === SyncJob::LEADS_NEWEST && $changedHere && $record->changedAt !== null
                    && (int) strtotime($record->changedAt) < (int) strtotime($current['version'] . ' UTC')) {
                    $counts['skipped']++;

                    return;
                }
                $version = $records->update($tenantId, $link['whity_id'], $fields, $actor);
                $this->links->link($tenantId, $id, $job->recordType, $link['whity_id'], $record->id, $record->version, $version, SyncJob::IN, $now);
                $counts['updated']++;

                return;
            }
            $match = $records->match($tenantId, $fields, $job->mapper->matchFields());
            $held = $match === null ? null : $this->sending->of($tenantId, $id, $job->recordType, $match);
            if ($match !== null && $held !== null && $held['state'] !== SendingRecords::LEFT && in_array($held['state'], SendingRecords::HELD, true)) {
                // The same email isn't proof that this is the one we sent: a person says so.
                $this->sending->found($tenantId, $held['id'], $record->id, is_string($fields['name'] ?? null) ? $fields['name'] : null, $now);
                $counts['failed']++;
                $this->store->log($tenantId, $id, $job->key, 'record', 'error', 'This looks like the record Whity was sending when the sync was stopped. It wasn\'t linked, because only its details match. Check it.', $now, null, $job->recordType, $match, $record->id);

                return;
            }
            if ($match !== null && $this->links->byWhity($tenantId, $id, $job->recordType, $match) === null) {
                $version = $leads === SyncJob::LEADS_WHITY ? ($records->find($tenantId, $match)['version'] ?? null) : $records->update($tenantId, $match, $fields, $actor);
                $this->links->link($tenantId, $id, $job->recordType, $match, $record->id, $record->version, $version, SyncJob::IN, $now);
                if ($held !== null) {
                    $this->sending->become($tenantId, $held['id'], SendingRecords::LINKED, $now);
                }
                $counts['linked']++;

                return;
            }
            $made = $records->create($tenantId, $fields, $actor);
            $this->links->link($tenantId, $id, $job->recordType, $made['id'], $record->id, $record->version, $made['version'], SyncJob::IN, $now);
            $counts['created']++;
        } catch (RecordRefused $e) {
            $counts['failed']++;
            $this->store->log($tenantId, $id, $job->key, 'record', 'error', $e->getMessage(), $now, null, $job->recordType, $link['whity_id'] ?? null, $record->id);
        } catch (ConnectorException $e) {
            if ($e->reason !== ConnectorException::REFUSED) {
                throw $e;
            }
            $counts['failed']++;
            $this->store->log($tenantId, $id, $job->key, 'record', 'error', $e->getMessage(), $now, null, $job->recordType, $link['whity_id'] ?? null, $record->id);
        }
    }

    /**
     * What the record would come to, counted and not written.
     *
     * @param array<string, int> $counts
     * @param array<string, true> $seen
     */
    private function previewOne(int $tenantId, int $connectionId, SyncJob $job, WhityRecordType $records, OutsideRecord $record, array &$counts, array &$seen): void
    {
        $counts['read']++;
        if ($record->gone || isset($seen[$record->id])) {
            $counts['skipped']++;

            return;
        }
        $seen[$record->id] = true;
        if ($this->links->byExternal($tenantId, $connectionId, $job->recordType, $record->id) !== null) {
            $counts['updated']++;

            return;
        }
        try {
            $fields = $job->mapper->toWhity($record->fields);
        } catch (\Throwable) {
            $counts['failed']++;

            return;
        }
        if ($records->match($tenantId, $fields, $job->mapper->matchFields()) !== null) {
            $counts['linked']++;
        } else {
            $counts['created']++;
        }
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, int> $counts
     * @return bool whether more is ready now
     */
    private function pushRecords(array $connection, Connector $connector, SyncJob $job, WhityRecordType $records, HostConnection $host, ?string $cursor, bool $preview, array &$counts): bool
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        if ($preview) {
            $counts['read'] = $records->count($tenantId);
            $counts['created'] = $counts['read'];

            return false;
        }
        $leads = $this->leads($connection, $job);
        // First what got no answer, or what a person asked for: the cursor may be past it.
        foreach ($this->sending->again($tenantId, $id, $job->key, self::OUT_BATCH) as $held) {
            $current = $records->find($tenantId, $held['whity_id']);
            $link = $this->links->byWhity($tenantId, $id, $job->recordType, $held['whity_id']);
            if ($current === null) {
                $this->sending->become($tenantId, $held['id'], SendingRecords::GONE, $this->now());
                continue;
            }
            if ($link !== null && ($leads === SyncJob::LEADS_OUTSIDE || $link['whity_version'] === $current['version'])) {
                $this->sending->become($tenantId, $held['id'], SendingRecords::LINKED, $this->now());
                continue;
            }
            $counts['read']++;
            $this->pushOne($connection, $connector, $job, $host, ['id' => $held['whity_id'], 'cursor' => null] + $current, $link, $counts);
        }
        $changes = $records->changedSince($tenantId, $cursor, self::OUT_BATCH);
        foreach ($changes['records'] as $record) {
            $now = $this->now();
            $counts['read']++;
            $link = $this->links->byWhity($tenantId, $id, $job->recordType, $record['id']);
            $echo = $link !== null && $link['whity_version'] === $record['version'];
            // It may be there already: an edit never makes it a second time, a person decides.
            $held = $this->sending->of($tenantId, $id, $job->recordType, $record['id']);
            $unsure = $link === null && $held !== null && in_array($held['state'], SendingRecords::HELD, true);
            // Set aside: a newer edit goes out, the same one waits for a person.
            $aside = $link !== null && $held !== null && $held['state'] === SendingRecords::NOT_SENT && $held['whity_version'] === $record['version'];
            if ($unsure && $held['state'] === SendingRecords::GONE) {
                $this->sending->become($tenantId, $held['id'], SendingRecords::UNSURE, $now);
            }
            if ($echo || $unsure || $aside || ($leads === SyncJob::LEADS_OUTSIDE && $link !== null)) {
                $counts['skipped']++;
                $this->store->saveCursor($tenantId, $id, $job->key, $record['cursor'], $now);
                continue;
            }
            $this->pushOne($connection, $connector, $job, $host, $record, $link, $counts);
        }

        return $changes['more'];
    }

    /**
     * One record out. A new one is noted before the call and forgotten in the
     * transaction that keeps its link, so a cut in between leaves its name.
     *
     * @param array<string, mixed> $connection
     * @param array{id: int, version: string, cursor: ?string, fields: array<string, mixed>} $record
     * @param Link|null $link
     * @param array<string, int> $counts
     */
    private function pushOne(array $connection, Connector $connector, SyncJob $job, HostConnection $host, array $record, ?array $link, array &$counts): void
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        $this->take($connector, $id);
        $before = $this->sending->of($tenantId, $id, $job->recordType, $record['id']);
        try {
            $fields = $job->mapper->toOutside($record['fields']);
            $reference = $link === null ? $this->sending->start($tenantId, $id, $job->key, $job->recordType, $record['id'], $record['version'], $this->now()) : '';
            $pushed = $connector->push($host, $job, new OutboundRecord($record['id'], $link['external_id'] ?? null, $fields, $reference));
        } catch (\Throwable $e) {
            $refused = $e instanceof ConnectorException && $e->reason === ConnectorException::REFUSED;
            $nothingMade = $e instanceof ConnectorException && $e->reason !== ConnectorException::TEMPORARY;
            if ($link !== null && !$nothingMade) {
                $this->inTransaction(fn (): int => $this->sending->change($tenantId, $id, $job->key, $job->recordType, $record['id'], $record['version'], $this->now()));
            }
            $held = $this->sending->of($tenantId, $id, $job->recordType, $record['id']);
            $enough = $held !== null && !$nothingMade && $this->sending->noAnswer($tenantId, $held['id'], $this->now()) >= SendingRecords::MOST_TRIES;
            if ($link === null && ($refused || ($nothingMade && $before === null))) {
                $this->sending->settled($tenantId, $id, $job->recordType, $record['id']);
            } elseif ($enough) {
                // Not without end: each try may have made one there, and the records behind it wait.
                $this->sending->become($tenantId, $held['id'], $link === null ? SendingRecords::UNSURE : SendingRecords::NOT_SENT, $this->now());
            } elseif ($held !== null && ($link === null || !$refused)) {
                $this->sending->become($tenantId, $held['id'], SendingRecords::AGAIN, $this->now());
            } elseif ($held !== null) {
                $this->sending->become($tenantId, $held['id'], SendingRecords::LINKED, $this->now());
            }
            if (!$refused && !$enough) {
                throw $e;
            }
            $counts['failed']++;
            $message = match (true) {
                !$enough => $e->getMessage(),
                $link === null => 'No answer came three times, so this record isn\'t sent again by itself. Check whether the other system has it.',
                default => 'No answer came three times, so the last change to this record wasn\'t sent. It waits on the connection\'s page.',
            };
            $this->store->log($tenantId, $id, $job->key, 'record', 'error', $message, $this->now(), null, $job->recordType, $record['id'], $link['external_id'] ?? null);
            if ($record['cursor'] !== null) {
                $this->store->saveCursor($tenantId, $id, $job->key, $record['cursor'], $this->now());
            }

            return;
        }
        $this->inTransaction(function () use ($tenantId, $id, $job, $record, $pushed, $before): void {
            $this->links->link($tenantId, $id, $job->recordType, $record['id'], $pushed->externalId, $pushed->version === '' ? null : $pushed->version, $record['version'], SyncJob::OUT, $this->now());
            if ($before === null) {
                $this->sending->settled($tenantId, $id, $job->recordType, $record['id']);
            } else {
                // More than one try: an earlier one may have arrived too, and would come in with the same reference.
                $this->sending->become($tenantId, $before['id'], SendingRecords::LINKED, $this->now());
            }
            if ($record['cursor'] !== null) {
                $this->store->saveCursor($tenantId, $id, $job->key, $record['cursor'], $this->now());
            }
        });
        $counts[$link === null ? 'created' : 'updated']++;
    }

    /**
     * A record that came in with a reference of ours: the one that was on its
     * way when a run was cut off. This is the only sure match. When two have
     * the same one, together or one after the other, neither stays linked.
     *
     * @param array<string, mixed> $connection
     * @param array<string, int> $counts
     * @return bool whether it was dealt with
     */
    private function ours(array $connection, SyncJob $job, WhityRecordType $records, OutsideRecord $record, bool $twice, array &$counts): bool
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        $held = $record->reference === null || $record->reference === '' ? null : $this->sending->byReference($tenantId, $id, $job->recordType, $record->reference);
        if ($held === null) {
            return false;
        }
        $now = $this->now();
        // Linked already, and not with this one: so there are two.
        $link = $this->links->byWhity($tenantId, $id, $job->recordType, $held['whity_id']);
        if ($twice || $link !== null) {
            if ($link !== null) {
                $this->links->remove($tenantId, $link['id']);
            }
            $this->sending->become($tenantId, $held['id'], SendingRecords::TWICE, $now);
            $counts['failed']++;
            $this->store->log($tenantId, $id, $job->key, 'record', 'error', 'The other system has this record more than once, so none of them is linked. Keep one there, and change something in it so it comes in again.', $now, null, $job->recordType, $held['whity_id'], $record->id);

            return true;
        }
        $current = $records->find($tenantId, $held['whity_id']);
        if ($current === null) {
            $this->sending->settled($tenantId, $id, $job->recordType, $held['whity_id']);
            $counts['skipped']++;

            return true;
        }
        $this->links->link($tenantId, $id, $job->recordType, $held['whity_id'], $record->id, $record->version, $held['whity_version'], SyncJob::OUT, $now);
        // Edited here since: the edit goes out as a change.
        $this->sending->become($tenantId, $held['id'], $current['version'] === $held['whity_version'] ? SendingRecords::LINKED : SendingRecords::AGAIN, $now);
        $counts['linked']++;

        return true;
    }

    /**
     * A person said that this record there is the one that may have arrived.
     * Nothing is overwritten: what was edited here since goes out as a change.
     *
     * @param array{id: int, record_type: string, whity_id: int, whity_version: ?string} $held
     * @return bool false when it isn't waiting any more, or either side is linked by now
     */
    public function linkFound(int $tenantId, int $connectionId, array $held, OutsideRecord $record): bool
    {
        $current = $this->connectors->recordType($held['record_type'])?->find($tenantId, $held['whity_id']);
        if ($current === null) {
            return false;
        }
        $linked = false;
        $this->inTransaction(function () use ($tenantId, $connectionId, $held, $record, $current, &$linked): void {
            $now = $this->now();
            if ($this->links->byExternal($tenantId, $connectionId, $held['record_type'], $record->id) !== null
                || $this->links->byWhity($tenantId, $connectionId, $held['record_type'], $held['whity_id']) !== null
                || !$this->sending->decided($tenantId, $held['id'], $current['version'] === $held['whity_version'] ? SendingRecords::LINKED : SendingRecords::AGAIN, $now)) {
                return;
            }
            $this->links->link($tenantId, $connectionId, $held['record_type'], $held['whity_id'], $record->id, $record->version, $held['whity_version'], SyncJob::OUT, $now);
            $linked = true;
        });

        return $linked;
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, int> $counts
     * @return array<string, mixed>
     */
    private function failed(array $connection, SyncJob $job, ConnectorException $e, array $counts, bool $preview): array
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        $now = $this->now();
        $this->finishedSome($connection, $job, $counts, $preview);
        if ($e->reason === ConnectorException::RATE_LIMITED) {
            $this->store->jobWaits($tenantId, $id, $job->key, ConnectionStore::later($now, $e->retryAfter), $now);

            return ['waiting' => $e->retryAfter] + $counts;
        }
        if ($e->reason === ConnectorException::SIGN_IN) {
            $this->store->syncFound($tenantId, $id, ConnectionStore::NEEDS_SIGN_IN, $e->getMessage(), $now);
            $this->store->log($tenantId, $id, $job->key, 'sign_in', 'error', $e->getMessage(), $now);

            return ['needs_sign_in' => true] + $counts;
        }
        $row = $this->store->job($tenantId, $id, $job->key);
        $failures = ($row['failures'] ?? 0) + 1;
        $wait = self::pause($failures);
        $this->store->jobFailed($tenantId, $id, $job->key, $e->getMessage(), ConnectionStore::later($now, $wait), $now);
        $this->store->log($tenantId, $id, $job->key, 'run', 'error', $e->getMessage(), $now);
        if ($failures >= self::FAILING_AFTER && $connection['status'] !== ConnectionStore::FAILING && !$preview) {
            $this->store->syncFound($tenantId, $id, ConnectionStore::FAILING, $e->getMessage(), $now);
        }

        return ['failed' => $failures, 'retry_in' => $wait] + $counts;
    }

    /**
     * A run that changed something is written to the log.
     *
     * @param array<string, mixed> $connection
     * @param array<string, int> $counts
     */
    private function finishedSome(array $connection, SyncJob $job, array $counts, bool $preview): void
    {
        if ($preview) {
            return;
        }
        $changed = $counts['created'] + $counts['updated'] + $counts['linked'] + $counts['unlinked'] + $counts['failed'];
        if ($changed > 0) {
            $this->store->log((int) $connection['tenant_id'], (int) $connection['id'], $job->key, 'run', 'info', null, $this->now(), $counts, $job->recordType);
        }
    }

    /**
     * @param array<string, mixed> $connection
     * @param array<string, int> $counts
     */
    private function savePreview(array $connection, SyncJob $job, WhityRecordType $records, array $counts, bool $more): void
    {
        $tenantId = (int) $connection['tenant_id'];
        $id = (int) $connection['id'];
        $fresh = $this->store->get($tenantId, $id);
        $preview = $fresh['preview'] ?? [];
        $preview[$job->key] = [
            'record_type' => $job->recordType,
            'direction' => $job->direction,
            'matched' => $counts['linked'] + $counts['updated'],
            'created' => $counts['created'],
            'skipped' => $counts['skipped'],
            'failed' => $counts['failed'],
            'at_least' => $more,
            'at' => $this->now(),
        ];
        $this->store->savePreview($tenantId, $id, $preview, $this->now());
    }

    /** A preview job waits for a person's Accept. */
    private function parkPreviewJob(int $tenantId, int $connectionId, string $jobKey, string $now): void
    {
        $this->store->pdo()->prepare('UPDATE connection_sync_jobs SET next_run_at = NULL, updated_at = :now WHERE tenant_id = :tid AND connection_id = :cid AND job = :job')
            ->execute([':now' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $jobKey]);
    }

    /** Seconds to the next try after so many failures in a row. */
    public static function pause(int $failures): int
    {
        return self::BACKOFF[max(1, $failures) - 1] ?? self::BACKOFF_MAX;
    }

    /** @param array<string, mixed> $connection */
    private function leads(array $connection, SyncJob $job): string
    {
        $chosen = $connection['settings']['leads'][$job->recordType] ?? null;

        return in_array($chosen, [SyncJob::LEADS_WHITY, SyncJob::LEADS_OUTSIDE, SyncJob::LEADS_NEWEST], true) ? $chosen : $job->leads;
    }

    private function inTransaction(\Closure $work): void
    {
        $pdo = $this->store->pdo();
        if ($pdo->inTransaction()) {
            $work();

            return;
        }
        $pdo->beginTransaction();
        try {
            $work();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function clock(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', $this->clock());
    }
}
