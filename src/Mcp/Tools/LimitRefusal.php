<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

/** What a {@see LimitCheck} said: the reason in the person's language, and how many are left when known. */
final class LimitRefusal
{
    public function __construct(
        public readonly string $say,
        public readonly ?int $left = null,
    ) {
    }

    /** What the app that asked is told. Nothing was stored, and it can ask for fewer. */
    public function forApp(): string
    {
        return "Nothing was asked for. {$this->say} " . match (true) {
            $this->left === null => 'Tell the person you act for.',
            $this->left === 0    => 'None are left. Tell the person you act for, and do not ask again until there is room.',
            default              => "Left: {$this->left}. Tell the person you act for, and ask for no more than that.",
        };
    }
}
