<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * A tool the model may ask for (SDK 1.222). `inputSchema` is a JSON Schema
 * object for its arguments. The model only asks; nothing runs a tool for it
 * (see {@see Models}).
 */
final class ModelTool
{
    /** @param array<string, mixed> $inputSchema */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema = ['type' => 'object', 'properties' => new \stdClass()],
    ) {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) !== 1) {
            throw new \InvalidArgumentException('A tool name is 1 to 64 letters, digits, _ or -.');
        }
        if (($inputSchema['type'] ?? null) !== 'object') {
            throw new \InvalidArgumentException('inputSchema is a JSON Schema with type object.');
        }
    }
}
