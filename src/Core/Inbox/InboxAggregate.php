<?php

declare(strict_types=1);

namespace Whity\Core\Inbox;

use Throwable;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Inbox\InboxCursor;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxOrder;
use Whity\Sdk\Inbox\InboxSource;
use Whity\Sdk\Inbox\KeysetInboxSource;

/**
 * Every inbox source as one list, one page at a time (#881, ADR 0016 §7).
 *
 * WHY THIS IS CORRECT FOR ANY NUMBER OF SOURCES
 * ---------------------------------------------
 * A page asks every source for up to `limit` items strictly after the cursor,
 * merges them in {@see InboxOrder}, keeps the first `limit`, and returns the
 * last kept item as the next cursor. Every item of the true next page is among
 * what was fetched: if one were missing, its source would have returned `limit`
 * items before it, all of which come first, so it would not be on this page.
 * Concatenating page 1 of each source (#867 one level up) cannot happen.
 *
 * Positions, not page numbers: an item arriving between two requests lands
 * before the cursor and never pushes a later item onto a page already read.
 *
 * SOURCES THAT CANNOT SEEK
 * ------------------------
 * A {@see KeysetInboxSource} is asked directly. Any other source is read from
 * its start in chunks and filtered here, scanning at most {@see MAX_SCAN}
 * items. Past that depth such a source is reported in `truncated`, so a client
 * can say "older items from this source are on its own tab" instead of
 * silently ending the list.
 *
 * FAILURE ISOLATION
 * -----------------
 * A source that throws is named in `unavailable`; the rest of the page is
 * still served.
 */
final class InboxAggregate
{
    public const MAX_LIMIT = 100;
    private const MAX_SCAN = 1000;
    private const CHUNK = 100;

    /** @param array<string, InboxSource> $sources by key: the ones the caller sees ({@see VisibleInboxSources}) */
    public function __construct(private readonly array $sources)
    {
    }

    /**
     * `$doneOnly` is what the person has dealt with: a source's history without
     * what still waits. It reads the history whatever `$openOnly` says.
     *
     * @return array{
     *     items: list<array{source: string, item: InboxItem}>,
     *     next: ?string,
     *     unavailable: list<string>,
     *     truncated: list<string>
     * }
     */
    public function page(int $tenantId, int $profileId, bool $openOnly, ?InboxCursor $after, int $limit, bool $doneOnly = false): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));

        $candidates = [];
        $unavailable = [];
        $truncated = [];

        foreach ($this->sources as $key => $source) {
            try {
                [$items, $cut] = $this->after($source, $key, $tenantId, $profileId, $openOnly, $after, $limit, $doneOnly);
            } catch (Throwable $e) {
                error_log("[InboxAggregate] inbox source {$key} failed: " . $e->getMessage());
                $unavailable[] = $key;
                continue;
            }
            if ($cut) {
                $truncated[] = $key;
            }
            foreach ($items as $item) {
                $candidates[] = ['source' => $key, 'item' => $item];
            }
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => InboxOrder::compare($a['source'], $a['item'], $b['source'], $b['item'])
        );

        $page = array_slice($candidates, 0, $limit);
        $next = null;
        if (count($candidates) > $limit && $page !== []) {
            $last = $page[count($page) - 1];
            $next = InboxCursor::fromItem($last['source'], $last['item'])->encode();
        }

        return ['items' => $page, 'next' => $next, 'unavailable' => $unavailable, 'truncated' => $truncated];
    }

    /**
     * What still waits, urgent first and then the longest waiting (WHIT-2151,
     * {@see OldestFirst}), a page at a time.
     *
     * Sources list newest first and some items count from an earlier day than the
     * one they arrived, so each source is read whole. Past {@see MAX_SCAN} items
     * its first chunk (the urgent ones) and its oldest are read, and the source is
     * named in `truncated`: then it is newer items that are missing.
     *
     * @return array{
     *     items: list<array{source: string, item: InboxItem}>,
     *     next: ?string,
     *     unavailable: list<string>,
     *     truncated: list<string>
     * }
     */
    public function oldest(int $tenantId, int $profileId, ?OldestFirst $after, int $limit): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $found = [];
        $unavailable = [];
        $truncated = [];
        foreach ($this->sources as $key => $source) {
            try {
                [$items, $cut] = self::whole($source, $tenantId, $profileId);
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure("[InboxAggregate] inbox source {$key} failed", $e);
                $unavailable[] = $key;
                continue;
            }
            if ($cut) {
                $truncated[] = $key;
            }
            foreach ($items as $item) {
                $place = OldestFirst::at($key, $item);
                if ($after === null || $place->compare($after) > 0) {
                    $found[] = ['source' => $key, 'item' => $item, 'place' => $place];
                }
            }
        }
        usort($found, static fn (array $a, array $b): int => $a['place']->compare($b['place']));
        $page = array_slice($found, 0, $limit);

        return [
            'items' => array_map(static fn (array $row): array => ['source' => $row['source'], 'item' => $row['item']], $page),
            'next' => count($found) > $limit ? $page[$limit - 1]['place']->encode() : null,
            'unavailable' => $unavailable,
            'truncated' => $truncated,
        ];
    }

    /**
     * Everything one source has waiting, and whether some had to be left out.
     *
     * @return array{0: array<string, InboxItem>, 1: bool}
     */
    private static function whole(InboxSource $source, int $tenantId, int $profileId): array
    {
        $items = [];
        $cut = false;
        for ($offset = 0, $read = 0; $read <= self::MAX_SCAN; $offset += self::CHUNK, $read += self::CHUNK) {
            $chunk = $source->list($tenantId, $profileId, true, self::CHUNK, $offset);
            foreach (self::items($chunk) as $item) {
                $items[$item->id] = $item;
            }
            if (count($chunk) < self::CHUNK) {
                break;
            }
            if ($offset === 0) {
                $skip = $source->count($tenantId, $profileId, true) - self::MAX_SCAN - self::CHUNK;
                if ($skip > 0) {
                    $cut = true;
                    $offset = $skip;
                }
            }
        }

        return [$items, $cut];
    }

    /**
     * Up to `limit + 1` of one source's items after the cursor, in order (one
     * extra so the page knows whether anything follows). The flag says the scan
     * stopped at {@see MAX_SCAN} before the source ran out.
     *
     * @return array{0: list<InboxItem>, 1: bool}
     */
    private function after(
        InboxSource $source,
        string $key,
        int $tenantId,
        int $profileId,
        bool $openOnly,
        ?InboxCursor $after,
        int $limit,
        bool $doneOnly,
    ): array {
        $want = $limit + 1;
        $waiting = $doneOnly ? self::waitingIds($source, $tenantId, $profileId) : [];
        $openOnly = $openOnly && !$doneOnly;

        if ($source instanceof KeysetInboxSource && !$doneOnly) {
            $items = $source->listAfter($tenantId, $profileId, $openOnly, $after, $want);

            return [self::onlyAfter($key, self::items($items), $after, $want), false];
        }

        $kept = [];
        $offset = 0;
        while ($offset < self::MAX_SCAN) {
            $chunk = self::items($source->list($tenantId, $profileId, $openOnly, self::CHUNK, $offset));
            foreach (self::onlyAfter($key, $chunk, $after, PHP_INT_MAX) as $item) {
                if (!isset($waiting[$item->id])) {
                    $kept[] = $item;
                }
            }
            if (count($kept) >= $want || count($chunk) < self::CHUNK) {
                return [self::onlyAfter($key, $kept, null, $want), false];
            }
            $offset += self::CHUNK;
        }

        return [self::onlyAfter($key, $kept, null, $want), true];
    }

    /**
     * The ids that still wait for the person, to leave out of what is done.
     *
     * @return array<string, true>
     */
    private static function waitingIds(InboxSource $source, int $tenantId, int $profileId): array
    {
        $ids = [];
        for ($offset = 0; $offset < self::MAX_SCAN; $offset += self::CHUNK) {
            $chunk = self::items($source->list($tenantId, $profileId, true, self::CHUNK, $offset));
            foreach ($chunk as $item) {
                $ids[$item->id] = true;
            }
            if (count($chunk) < self::CHUNK) {
                break;
            }
        }

        return $ids;
    }

    /**
     * The items strictly after the cursor, sorted, at most `$max`. Sorting here
     * as well means a source that returns its items slightly out of order costs
     * nothing within a page.
     *
     * @param list<InboxItem> $items
     *
     * @return list<InboxItem>
     */
    private static function onlyAfter(string $key, array $items, ?InboxCursor $after, int $max): array
    {
        if ($after !== null) {
            $items = array_values(array_filter(
                $items,
                static fn (InboxItem $i): bool => InboxOrder::isAfter($key, $i, $after)
            ));
        }
        usort($items, static fn (InboxItem $a, InboxItem $b): int => InboxOrder::compare($key, $a, $key, $b));

        return array_slice($items, 0, $max);
    }

    /**
     * Drop anything a plugin returned that is not an item, rather than let one
     * stray value break the whole page.
     *
     * @param array<mixed> $items
     *
     * @return list<InboxItem>
     */
    private static function items(array $items): array
    {
        return array_values(array_filter($items, static fn (mixed $i): bool => $i instanceof InboxItem));
    }
}
