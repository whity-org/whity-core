<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * One record from the other side, in a {@see Page} (SDK 1.214).
 *
 * `version` is the other side's change mark (a modified time, an etag, a
 * revision): core skips a record whose version it has already seen, so a page
 * read twice writes nothing twice. `gone` says it was deleted there: core
 * unlinks it and deletes nothing in Whity. `reference` is what the other side
 * kept of {@see OutboundRecord::$reference} (SDK 1.283): after a sync was cut
 * off, only that says surely that this is the record Whity sent.
 */
final class OutsideRecord
{
    /** @param array<string, mixed> $fields the other side's fields, for {@see Mapper::toWhity()} */
    public function __construct(
        public readonly string $id,
        public readonly string $version,
        public readonly array $fields,
        public readonly bool $gone = false,
        public readonly ?string $changedAt = null,
        public readonly ?string $reference = null,
    ) {
        if ($id === '' || strlen($id) > 255 || strlen($version) > 255) {
            throw new \InvalidArgumentException('OutsideRecord: the id is 1 to 255 bytes and the version at most 255.');
        }
    }
}
