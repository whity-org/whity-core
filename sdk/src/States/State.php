<?php

declare(strict_types=1);

namespace Whity\Sdk\States;

/**
 * One state a record can be in (SDK 1.195, WHIT-1520). See {@see Machine}.
 *
 * `key` is core's (`ready`) or a plugin's under its own namespace
 * (`delivery.on_the_way`). `kind` says what it means for lists and colours:
 * `open` still has work to do, `done` ended well, `stopped` ended badly or early.
 */
final class State
{
    public const OPEN = 'open';
    public const DONE = 'done';
    public const STOPPED = 'stopped';

    public const KINDS = [self::OPEN, self::DONE, self::STOPPED];

    /** @param array{en: string, ar: string} $label */
    public function __construct(
        public readonly string $key,
        public readonly array $label,
        public readonly string $kind = self::OPEN,
    ) {
    }

    /** The namespace of the plugin a state belongs to, read from its key, or null for core's. */
    public static function pluginOf(string $key): ?string
    {
        $dot = strpos($key, '.');

        return $dot === false ? null : substr($key, 0, $dot);
    }

    /** @return array{key: string, label: array{en: string, ar: string}, kind: string} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'kind' => $this->kind];
    }
}
