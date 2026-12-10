<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * Turns one record's fields from the other system's into Whity's, and back
 * (SDK 1.214). Pure: no calls, no state.
 *
 * Whity's fields are the ones its API takes for the record type. For a
 * `contact`: `kind` (`person` or `company`), `name`, `email`, `phone`,
 * `company_name`, `notes`. Leave out what the other side doesn't have; core
 * changes only the fields given.
 */
interface Mapper
{
    /**
     * @param array<string, mixed> $outside the other system's fields, as {@see OutsideRecord::$fields}
     * @return array<string, mixed> Whity's fields
     */
    public function toWhity(array $outside): array;

    /**
     * @param array<string, mixed> $whity Whity's fields for the record
     * @return array<string, mixed> the other system's fields, handed to {@see Connector::push()}
     */
    public function toOutside(array $whity): array;

    /**
     * Whity fields that find the same record before a new one is made, in
     * order: `['email']` for contacts. Empty: always make a new one.
     *
     * @return list<string>
     */
    public function matchFields(): array;
}
