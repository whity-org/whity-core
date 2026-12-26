<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * One Whity record for {@see Connector::push()} (SDK 1.214).
 *
 * `reference` (SDK 1.280) keeps a new record from being made twice. It is
 * random, says nothing about the workspace, a person or the record, and is the
 * same each time core sends that record. It is empty when the record is linked
 * already. Do one of these with it:
 *
 *  - The other system takes a key against repeats: send it as that key.
 *
 *        $connection->http()->send('POST', $url, ['Idempotency-Key' => $record->reference], $body);
 *
 *  - It has only a free field: write it there, look for it before making a new
 *    one, and give it back on every record you read.
 *
 *        $found = $this->findBy('whity_reference', $record->reference);
 *        if ($found !== null) {
 *            return new Pushed($found['id'], $found['version']);
 *        }
 *        $made = $this->create($record->fields + ['whity_reference' => $record->reference]);
 *        // in pull():
 *        new OutsideRecord($id, $version, $fields, reference: $row['whity_reference'] ?? null);
 *
 * With neither, ignore it. After a sync was cut off, or no answer came three times, core then asks a person
 * before it sends that record again.
 */
final class OutboundRecord
{
    /**
     * @param string|null          $externalId the other side's id when it is linked; null to make it there
     * @param array<string, mixed> $fields     already turned into the other side's fields by the job's mapper
     * @param string               $reference  for a new record, the same random text on every try; empty for a linked one (SDK 1.280)
     */
    public function __construct(
        public readonly int $whityId,
        public readonly ?string $externalId,
        public readonly array $fields,
        public readonly string $reference = '',
    ) {
    }
}
