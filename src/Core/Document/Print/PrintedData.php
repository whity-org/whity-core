<?php

declare(strict_types=1);

namespace Whity\Core\Document\Print;

/**
 * What one PDF prints beyond the document's values (#3475): the record's name,
 * the language, and its Record and Chart blocks. A block that is already here
 * prints as it stands; any other is read once and kept, also when the reader
 * may not see it.
 */
final class PrintedData
{
    /** @param array<string, array<string, mixed>|null> $blocks "record type:id" or "chart key" => what was read */
    public function __construct(
        public readonly ?string $recordLabel,
        public readonly string $lang,
        private array $blocks = [],
        /**
         * Whether its columns print side by side. They printed one under the
         * other until contract 10, and a document printed then stays that way.
         */
        public bool $columnsBeside = true,
    ) {
    }

    /** For a correction: the same name and language, with the blocks read again (E.16). */
    public function readAgain(): self
    {
        return new self($this->recordLabel, $this->lang, [], $this->columnsBeside);
    }

    /**
     * @param \Closure(): ?array<string, mixed> $read
     * @return array<string, mixed>|null
     */
    public function record(string $type, string $id, \Closure $read): ?array
    {
        return $this->block("record {$type}:{$id}", $read);
    }

    /**
     * @param \Closure(): ?array<string, mixed> $read
     * @return array<string, mixed>|null
     */
    public function chart(string $key, \Closure $read): ?array
    {
        return $this->block("chart {$key}", $read);
    }

    /** @return array<string, array<string, mixed>|null> */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /**
     * @param \Closure(): ?array<string, mixed> $read
     * @return array<string, mixed>|null
     */
    private function block(string $name, \Closure $read): ?array
    {
        if (!array_key_exists($name, $this->blocks)) {
            $this->blocks[$name] = $read();
        }

        return $this->blocks[$name];
    }
}
