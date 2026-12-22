<?php

declare(strict_types=1);

namespace Whity\Core\Setup;

/**
 * Something about this installation its operator should change (WHIT-1760).
 * Shown on the admin Stats page and by `whity-cli doctor`.
 */
final class SetupCheck
{
    /**
     * @param string                    $key     Stable id; the web app has its words in each language.
     * @param string                    $problem What is wrong, in plain words.
     * @param string                    $fix     Exactly what to change.
     * @param array<string, string|int> $values  What the words name, such as an address.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $problem,
        public readonly string $fix,
        public readonly array $values = [],
    ) {
    }

    /** @return array{key: string, problem: string, fix: string, values: object} */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'problem' => $this->problem,
            'fix' => $this->fix,
            'values' => (object) $this->values,
        ];
    }
}
