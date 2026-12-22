<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Chat\ChatLists;
use Whity\Sdk\Chat\ConversationRefused;

/**
 * {@see ChatLists} for a plugin's own tests (SDK 1.243, WHIT-1741): remembers
 * which lists were said to have changed.
 */
final class FakeChatLists implements ChatLists
{
    /** @var list<array{type: string, id: string}> every call, in order */
    public array $changed = [];

    /** @var array<string, int> */
    private array $groups = [];

    /** @param list<string> $types the types your plugin supplies; another is refused */
    public function __construct(private readonly array $types)
    {
    }

    /** Say that the list has a group. */
    public function withGroup(string $type, string $id, int $conversationId): self
    {
        $this->groups[$type . ':' . $id] = $conversationId;

        return $this;
    }

    public function changed(string $type, string $id): void
    {
        if (!in_array($type, $this->types, true)) {
            throw new ConversationRefused('No plugin supplies this kind of list.', ConversationRefused::INVALID);
        }
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new ConversationRefused('That is not a list id.', ConversationRefused::INVALID);
        }
        $this->changed[] = ['type' => $type, 'id' => $id];
    }

    public function group(string $type, string $id): ?int
    {
        return $this->groups[$type . ':' . $id] ?? null;
    }
}
